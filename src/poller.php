<?php
/*
 * The every-minute job. Skyetel has no web hooks for faxes, so we ask it.
 *
 * 1. Read the newest faxes from GET /vfaxes and add or update our copies
 * 2. Download the PDFs of received faxes (and of faxes sent outside the portal)
 * 3. Email received-fax alerts, sent-fax results and problems (src/alerts.php)
 * 4. Encrypt or decrypt stored faxes for a client whose setting changed (src/fax_crypt.php)
 * 5. Once a day: tidy up, and remove old PDFs when retention_days is set
 *
 * Each step runs even if an earlier one failed, so a Skyetel outage doesn't hold up emails.
 */

function runPoll(): array
{
    $api = new Skyetel();
    $log = [];
    $errors = [];

    $steps = [
        'poll' => fn () => pollFaxes($api),
        'download' => fn () => downloadPendingFaxes($api),
        'machines' => fn () => alertFaxMachines(),
        'quotas' => fn () => alertQuotas(),
        'notify' => fn () => sendFaxNotifications(),
        'housekeeping' => fn () => dailyHousekeeping(),
        'encryption' => fn () => convertStoredFaxes(),
    ];

    // Between updating the code and running bin/update_db.php, faxes keep coming in and emails wait their turn
    if (pendingSchemaUpdates()) {
        unset($steps['machines'], $steps['quotas'], $steps['notify']);
        $errors[] = 'Emails are waiting for a database update. Run: php ' . APP_ROOT . '/bin/update_db.php';
    }

    foreach ($steps as $name => $step) {
        try {
            $result = $step();
            if ($result !== '') {
                $log[] = $name . ': ' . $result;
            }
        } catch (Throwable $e) {
            $errors[] = $name . ': ' . $e->getMessage();
        }
    }

    return ['log' => $log, 'errors' => $errors];
}

/** Keeps when the check last ran, and when it last ran without errors (cron/poll.php and System status) */
function recordPoll(array $result): void
{
    setSetting('poll_last_run', now());
    setSetting('poll_last_error', $result['errors'] ? now() . ' ' . implode(' | ', $result['errors']) : null);
    if (!$result['errors']) {
        setSetting('poll_last_ok', now());
    }
}

function pollFaxes(Skyetel $api): string
{
    if (!$api->configured()) {
        throw new SkyetelException('Skyetel API keys aren\'t set (Admin > Settings > Skyetel)');
    }

    $maxSeen = (int) setting('poll_max_id', '0');
    $initial = setting('poll_initialized') === null;
    $limit = 100;
    $maxPages = $initial ? max(1, (int) config('initial_import_pages', 1)) : 10;
    $sort = setting('poll_sort_unsupported') ? null : '-id';
    $ascending = false;
    $counts = ['new' => 0, 'updated' => 0];
    $seen = [];
    $newMax = $maxSeen;

    for ($page = 0; $page < $maxPages; $page++) {
        try {
            $records = $api->listFaxes($limit, $page * $limit, $sort);
        } catch (SkyetelException $e) {
            if ($sort !== null && $page === 0 && in_array($e->getCode(), [400, 422], true)) {
                // Sorting refused: remember that and read pages in whatever order Skyetel uses
                setSetting('poll_sort_unsupported', '1');
                $sort = null;
                $records = $api->listFaxes($limit, 0, null);
            } else {
                throw $e;
            }
        }
        if (!$records) {
            break;
        }

        $ids = array_values(array_filter(array_map(fn ($r) => (int) ($r['id'] ?? 0), $records)));
        if ($page === 0 && count($ids) > 1 && $ids[0] < $ids[count($ids) - 1]) {
            // Oldest first: the newest faxes are on the last page, so read to the end
            $ascending = true;
            $maxPages = 50;
        }

        foreach ($records as $rec) {
            $result = syncSkyetelRecord($rec, $initial);
            if (isset($counts[$result])) {
                $counts[$result]++;
            }
            $id = (int) ($rec['id'] ?? 0);
            $seen[$id] = true;
            $newMax = max($newMax, $id);
        }

        if (count($records) < $limit) {
            break;
        }
        if (!$ascending && $ids && min($ids) <= $maxSeen) {
            break;
        }
    }

    setSetting('poll_max_id', (string) $newMax);
    setSetting('poll_initialized', '1');
    setSetting('poll_order', $ascending ? 'ascending' : 'descending');

    // Faxes still in progress that dropped off the pages we read
    foreach (faxesToRecheck() as $row) {
        if (isset($seen[(int) $row['fax_skyetel_id']])) {
            continue;
        }
        foreach ($api->listFaxes(5, 0, null, ['id' => (int) $row['fax_skyetel_id']]) as $rec) {
            if ((int) ($rec['id'] ?? 0) === (int) $row['fax_skyetel_id'] && syncSkyetelRecord($rec) === 'updated') {
                $counts['updated']++;
            }
        }
        q('UPDATE faxes SET fax_updated_at = NOW() WHERE fax_id = ?', [$row['fax_id']]);
    }

    $recovered = recoverIncomingFaxes();
    $merged = hideAtaHandoffs();
    $unsent = markUnsentHandoffs();

    // Sent from here but never showed up at Skyetel
    $lost = q(
        "UPDATE faxes SET fax_status = 'failed', fax_updated_at = NOW(),
            fax_skyetel_error = 'Skyetel never reported on this fax. Check it in the Skyetel portal before sending it again.'
         WHERE fax_direction = 'out' AND fax_status = 'sending' AND fax_skyetel_id IS NULL AND fax_created_at < NOW() - INTERVAL 1 DAY"
    )->rowCount();

    $parts = [];
    if ($counts['new']) {
        $parts[] = $counts['new'] . ' new';
    }
    if ($counts['updated']) {
        $parts[] = $counts['updated'] . ' updated';
    }
    if ($recovered) {
        $parts[] = $recovered . ' incoming fax' . ($recovered === 1 ? '' : 'es') . ' recovered (came in, not printed)';
    }
    if ($merged) {
        $parts[] = $merged . ' fax machine hand-off' . ($merged === 1 ? '' : 's') . ' merged';
    }
    if ($unsent) {
        $parts[] = $unsent . ' fax machine fax' . ($unsent === 1 ? '' : 'es') . ' not sent on by Skyetel';
    }
    if ($lost) {
        $parts[] = $lost . ' marked failed (no report)';
    }
    return implode(', ', $parts);
}

/**
 * Incoming faxes stored as Not received that came in after all - Skyetel marks the whole fax FAILED when the
 * fax machine can't be reached - worked out again from what's stored (statusFromSkyetel()), so their PDFs are
 * fetched. Within the keep-for period only; their alerts were already handled, so no emails go out for them.
 */
function recoverIncomingFaxes(): int
{
    $days = retentionDays();
    $n = 0;
    foreach (all(
        "SELECT fax_id, fax_skyetel_status, fax_skyetel_state, fax_skyetel_error, fax_skyetel_retries_left, fax_pages FROM faxes
         WHERE fax_direction = 'in' AND fax_status = 'failed' AND fax_pages > 0 AND fax_deleted_at IS NULL AND fax_purged_at IS NULL"
            . ($days ? ' AND fax_time >= NOW() - INTERVAL ' . (int) $days . ' DAY' : '')
    ) as $f) {
        $rec = ['fax_status' => $f['fax_skyetel_status'], 'delivery_state' => $f['fax_skyetel_state'], 'fax_error' => $f['fax_skyetel_error'],
            'retries_left' => $f['fax_skyetel_retries_left'], 'fax_pages' => $f['fax_pages']];
        if (statusFromSkyetel('in', $rec) === 'received') {
            q("UPDATE faxes SET fax_status = 'received', fax_download_attempts = 0, fax_download_error = NULL, fax_updated_at = NOW() WHERE fax_id = ?", [$f['fax_id']]);
            $n++;
        }
    }
    return $n;
}

/** Faxes still in progress, oldest check first (hidden fax machine hand-offs never finish, so they're left out) */
function faxesToRecheck(int $limit = 10): array
{
    return all(
        "SELECT fax_id, fax_skyetel_id FROM faxes
         WHERE fax_status IN ('sending', 'receiving') AND fax_skyetel_id IS NOT NULL AND fax_deleted_at IS NULL
           AND fax_updated_at < NOW() - INTERVAL 5 MINUTE
         ORDER BY fax_updated_at LIMIT $limit"
    );
}

/*
 * A fax sent from a fax machine through Skyetel's fax ATA comes back from the API as two records:
 * the machine handing it to Skyetel (fax_detail "Submitted by Faxback ATA", stays SCHEDULED for good)
 * and the delivery a few seconds later (same numbers, pages and file; carries the result and the cost).
 * Once the delivery record is here, the hand-off is hidden so each fax is one row, and the delivery is
 * marked as sent from the fax machine. A hand-off with no delivery after MACHINE_HANDOFF_TIMEOUT_MINUTES
 * is marked failed, which shows as Not sent with what to do (faxHelp()). If the delivery turns up later
 * after all, the hand-off is hidden then.
 */
function hideAtaHandoffs(): int
{
    $pairs = all(
        "SELECT h.fax_id, h.fax_file, d.fax_id AS delivery_id FROM faxes h
         JOIN faxes d ON d.fax_id <> h.fax_id
            AND d.fax_direction = 'out' AND d.fax_sent_by_user_id IS NULL AND d.fax_deleted_at IS NULL
            AND (d.fax_skyetel_detail IS NULL OR d.fax_skyetel_detail NOT LIKE 'Submitted by%')
            AND d.fax_from = h.fax_from AND d.fax_to = h.fax_to
            AND (d.fax_pages = h.fax_pages OR d.fax_pages IS NULL OR h.fax_pages IS NULL)
            AND d.fax_skyetel_id > h.fax_skyetel_id
            AND d.fax_time BETWEEN h.fax_time AND h.fax_time + INTERVAL 30 MINUTE
         WHERE h.fax_direction = 'out' AND h.fax_sent_by_user_id IS NULL AND h.fax_deleted_at IS NULL
           AND h.fax_skyetel_detail LIKE 'Submitted by%'"
    );
    $hidden = [];
    foreach ($pairs as $p) {
        q('UPDATE faxes SET fax_via_machine = 1 WHERE fax_id = ?', [$p['delivery_id']]);
        if (isset($hidden[$p['fax_id']])) {
            continue;
        }
        $hidden[$p['fax_id']] = true;
        if ($p['fax_file'] && is_file(storagePath($p['fax_file']))) {
            @unlink(storagePath($p['fax_file']));
        }
        q('UPDATE faxes SET fax_deleted_at = NOW(), fax_file = NULL, fax_via_machine = 1, fax_updated_at = NOW() WHERE fax_id = ?', [$p['fax_id']]);
    }
    return count($hidden);
}

/** Fax machine hand-offs Skyetel never sent on: marked failed (shown as Not sent), which also fetches the PDF for Send again */
function markUnsentHandoffs(): int
{
    return q(
        "UPDATE faxes SET fax_status = 'failed', fax_via_machine = 1, fax_updated_at = NOW()
         WHERE fax_direction = 'out' AND fax_status = 'sending' AND fax_deleted_at IS NULL AND fax_sent_by_user_id IS NULL
           AND fax_skyetel_detail LIKE 'Submitted by%' AND fax_time < NOW() - INTERVAL " . MACHINE_HANDOFF_TIMEOUT_MINUTES . ' MINUTE'
    )->rowCount();
}

function downloadPendingFaxes(Skyetel $api): string
{
    // Without the key, faxes for clients who have them encrypted stay at Skyetel (and don't use up their tries) until it's back
    $noKey = schemaAtLeast(11) && val('SELECT 1 FROM clients WHERE client_encrypt_faxes = 1 LIMIT 1') ? faxKeyProblem() : null;
    $skip = $noKey ? ' AND COALESCE(fax_client_id, 0) NOT IN (SELECT client_id FROM clients WHERE client_encrypt_faxes = 1)' : '';

    // Retry with a growing gap: 2, 4, 8 ... minutes, up to 10 tries. 40 a run keeps well under the 120 requests a minute limit.
    $rows = all(
        "SELECT * FROM faxes
         WHERE fax_skyetel_id IS NOT NULL AND fax_file IS NULL AND fax_purged_at IS NULL AND fax_deleted_at IS NULL
           AND fax_download_attempts < 10
           AND (fax_download_attempts = 0 OR fax_updated_at < NOW() - INTERVAL POW(2, fax_download_attempts) MINUTE)
           AND ((fax_direction = 'in' AND fax_status = 'received')
             -- Sent from a fax machine or by email: keep a copy, and for failed ones so they can be sent again from here
             OR (fax_direction = 'out' AND fax_status IN ('delivered', 'failed') AND fax_sent_by_user_id IS NULL))$skip
         ORDER BY fax_id LIMIT 40"
    );

    $done = 0;
    $failed = 0;
    foreach ($rows as $fax) {
        fetchFaxFile($api, $fax) ? $done++ : $failed++;
    }
    if ($noKey) {
        throw new RuntimeException('Faxes for clients with encryption on aren\'t being downloaded: ' . $noKey);
    }

    return trim(($done ? $done . ' downloaded ' : '') . ($failed ? $failed . ' failed' : ''));
}

/** Downloads one fax's PDF from Skyetel and stores it. A failure is counted on the fax (fax_download_attempts) and returns false. */
function fetchFaxFile(Skyetel $api, array $fax): bool
{
    $dir = makeTempDir();
    try {
        $tmp = $dir . '/fax.pdf';
        $api->downloadFax((int) $fax['fax_skyetel_id'], $tmp);
        $pages = pdfPageCount($tmp);
        storeFaxFile((int) $fax['fax_id'], $tmp);
        q(
            'UPDATE faxes SET fax_pages = IF(fax_pages IS NULL OR fax_pages = 0, ?, fax_pages), fax_download_error = NULL, fax_updated_at = NOW() WHERE fax_id = ?',
            [$pages ?: null, $fax['fax_id']]
        );
        return true;
    } catch (Throwable $e) {
        q(
            'UPDATE faxes SET fax_download_attempts = fax_download_attempts + 1, fax_download_error = ?, fax_updated_at = NOW() WHERE fax_id = ?',
            [mb_substr($e->getMessage(), 0, 500), $fax['fax_id']]
        );
        return false;
    } finally {
        removeDir($dir);
    }
}

/** Active users of a client who can see faxes on a number and want this alert: user_notify_received or user_notify_problems */
function recipientsForNumber(int $clientId, ?int $numberId, string $alert = 'user_notify_received'): array
{
    $alert = $alert === 'user_notify_problems' ? 'user_notify_problems' : 'user_notify_received';
    return all(
        "SELECT u.* FROM users u
         WHERE u.user_client_id = ? AND u.user_role <> 'admin' AND u.$alert = 1
           AND u.user_disabled_at IS NULL AND u.user_password_hash IS NOT NULL
           AND (NOT EXISTS (SELECT 1 FROM user_numbers un WHERE un.user_id = u.user_id)
                OR EXISTS (SELECT 1 FROM user_numbers un WHERE un.user_id = u.user_id AND un.number_id = ?))",
        [$clientId, $numberId ?? 0]
    );
}

/** "Kept in the portal until ..." line for alert emails, when retention_days is set */
function emailKeptLine(array $fax): string
{
    if (faxRemovalTime($fax) === null) {
        return '';
    }
    return '<p style="color:#666;font-size:13px">It\'s kept in the portal until ' . e(faxRemovalDateText($fax))
        . ', then the document is removed. Download it if you need to keep it longer.</p>';
}

function sendFaxNotifications(): string
{
    $sent = 0;

    // Received faxes (ones that didn't come through are handled in sendMissedFaxAlerts())
    $rows = all(
        "SELECT f.*, n.number_label, c.client_archived_at, c.client_allow_attachments, c.client_encrypt_faxes FROM faxes f
         LEFT JOIN fax_numbers n ON n.number_id = f.fax_number_id
         LEFT JOIN clients c ON c.client_id = f.fax_client_id
         WHERE f.fax_notified_at IS NULL AND f.fax_deleted_at IS NULL AND f.fax_direction = 'in' AND f.fax_status = 'received'
         ORDER BY f.fax_id LIMIT 50"
    );
    foreach ($rows as $fax) {
        $quiet = !$fax['fax_client_id'] || $fax['client_archived_at'];
        // Give the download a few minutes so the alert can carry the PDF
        if (!$quiet && !$fax['fax_file'] && $fax['fax_download_attempts'] < 4 && strtotime($fax['fax_created_at']) > time() - 900) {
            continue;
        }
        q('UPDATE faxes SET fax_notified_at = NOW() WHERE fax_id = ?', [$fax['fax_id']]);
        if ($quiet) {
            continue;
        }

        $pages = (int) $fax['fax_pages'];
        $from = formatPhone($fax['fax_from']);
        $fromName = phoneWithName((int) $fax['fax_client_id'], $fax['fax_from']);
        $line = formatPhone($fax['fax_to']) . ($fax['number_label'] ? ' (' . $fax['number_label'] . ')' : '');
        $path = faxFilePath($fax);

        foreach (recipientsForNumber((int) $fax['fax_client_id'], $fax['fax_number_id'] ? (int) $fax['fax_number_id'] : null) as $user) {
            $attach = $path && $user['user_attach_pdf'] && attachmentsAllowed($fax);
            $html = '<p>Hi ' . e($user['user_name']) . ', a fax just came in.</p>'
                . emailDetails([
                    'From' => $fromName,
                    'To' => $line,
                    'Pages' => $pages ?: 'Unknown',
                    'Received' => fmtDate($fax['fax_time']),
                ])
                . emailButton(absUrl('fax.php', ['id' => $fax['fax_id']]), 'View the fax')
                . ($attach ? '<p style="color:#666;font-size:13px">The fax is attached as a PDF.</p>' : '')
                . emailKeptLine($fax)
                . '<p style="color:#666;font-size:13px">You can change these alerts under My account.</p>';
            $attachments = $attach ? [['path' => $path, 'name' => faxDownloadName($fax)]] : [];
            if (sendMail($user['user_email'], 'New fax from ' . $from . ($pages ? ' (' . $pages . ' page' . ($pages === 1 ? '' : 's') . ')' : ''), emailLayout('New fax', $html), $attachments)) {
                $sent++;
            }
        }
    }

    $sent += sendMissedFaxAlerts();

    // Results of sent faxes: to whoever sent it from the portal, or to the office when a fax from the fax machine fails
    $rows = all(
        "SELECT f.*, u.user_name, u.user_email, u.user_notify_sent, u.user_disabled_at, n.number_label, n.number_digits, c.client_archived_at FROM faxes f
         LEFT JOIN users u ON u.user_id = f.fax_sent_by_user_id
         LEFT JOIN clients c ON c.client_id = f.fax_client_id
         LEFT JOIN fax_numbers n ON n.number_id = f.fax_number_id
         WHERE f.fax_notified_at IS NULL AND f.fax_direction = 'out' AND f.fax_status IN ('delivered', 'failed')
         ORDER BY f.fax_id LIMIT 50"
    );
    foreach ($rows as $fax) {
        q('UPDATE faxes SET fax_notified_at = NOW() WHERE fax_id = ?', [$fax['fax_id']]);
        if (!$fax['fax_sent_by_user_id']) {
            $sent += alertOutsideFaxFailed($fax);
            continue;
        }
        if (!$fax['user_email'] || !$fax['user_notify_sent'] || $fax['user_disabled_at'] || $fax['fax_deleted_at']) {
            continue;
        }

        $to = formatPhone($fax['fax_to']) . ($fax['fax_recipient_name'] ? ' (' . $fax['fax_recipient_name'] . ')' : '');
        $ok = $fax['fax_status'] === 'delivered';
        $details = [
            'To' => $to,
            'From' => formatPhone($fax['fax_from']) . ($fax['number_label'] ? ' (' . $fax['number_label'] . ')' : ''),
            'Pages' => (int) $fax['fax_pages'],
            'Sent' => fmtDate($fax['fax_time']),
        ];
        if ($fax['fax_subject']) {
            $details['Subject'] = $fax['fax_subject'];
        }
        $help = $ok ? null : faxHelp($fax);
        $html = '<p>Hi ' . e($fax['user_name']) . ',</p>'
            . '<p>' . ($ok ? 'Your fax was delivered.' : 'Your fax didn\'t go through. ' . helpText($help ? $help['what'] : '')) . '</p>'
            . emailDetails($details)
            . ($help && $help['steps'] ? emailSteps($help['steps']) : '')
            . emailButton(absUrl('fax.php', ['id' => $fax['fax_id']]), $ok ? 'View the fax' : 'View it and send again')
            . emailKeptLine($fax);
        $subject = $ok ? 'Fax delivered to ' . formatPhone($fax['fax_to']) : 'Fax to ' . formatPhone($fax['fax_to']) . ' didn\'t go through';
        if (sendMail($fax['user_email'], $subject, emailLayout($ok ? 'Fax delivered' : 'Fax failed', $html))) {
            $sent++;
        }
    }

    return $sent ? $sent . ' emails' : '';
}

function dailyHousekeeping(): string
{
    if (setting('housekeeping_date') === date('Y-m-d')) {
        return '';
    }
    setSetting('housekeeping_date', date('Y-m-d'));

    q('DELETE FROM login_attempts WHERE attempt_at < NOW() - INTERVAL 1 DAY');
    q('DELETE FROM password_tokens WHERE token_expires_at < NOW()');
    if (schemaAtLeast(6)) {
        q('DELETE FROM trusted_devices WHERE device_expires_at < NOW()');
    }

    // Leftover work folders
    $tmp = storagePath('tmp');
    if (is_dir($tmp)) {
        foreach (glob($tmp . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < time() - 86400) {
                removeDir($dir);
            }
        }
    }

    $purged = 0;
    $days = (int) config('retention_days', 0);
    if ($days > 0) {
        $rows = all('SELECT fax_id, fax_file FROM faxes WHERE fax_file IS NOT NULL AND fax_time < NOW() - INTERVAL ? DAY', [$days]);
        foreach ($rows as $fax) {
            $path = faxFilePath($fax);
            if ($path) {
                unlink($path);
            }
            q('UPDATE faxes SET fax_file = NULL, fax_purged_at = NOW() WHERE fax_id = ?', [$fax['fax_id']]);
            $purged++;
        }
        if ($purged) {
            audit('retention_purge', 'Removed ' . $purged . ' fax PDFs older than ' . $days . ' days');
        }
    }

    return 'done' . ($purged ? ', ' . $purged . ' PDFs removed' : '');
}
