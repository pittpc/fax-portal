<?php
/*
 * The every-minute job. Skyetel has no web hooks for faxes, so we ask it (and any other provider that's set up).
 *
 * 0. Send faxes that were waiting to go out (src/outbox.php)
 * 1. Ask each fax provider for its newest faxes, and add or update our copies (src/providers.php)
 * 2. Download the PDFs of received faxes (and of faxes sent outside the portal)
 * 3. Email received-fax alerts, sent-fax results and problems (src/alerts.php)
 *    and tell people what happened to the links they made (src/links.php)
 * 4. Encrypt or decrypt stored faxes for a client whose setting changed (src/fax_crypt.php)
 * 5. Copy received faxes to clients' Nextcloud (src/nextcloud.php)
 * 6. Once a day: tidy up, and remove old PDFs when retention_days is set
 *
 * Each step runs even if an earlier one failed, so an outage at a provider doesn't hold up emails.
 */

function runPoll(): array
{
    $log = [];
    $errors = [];

    // The code is newer than the tables it reads. The faxes stay with the provider until the update is run.
    if (!schemaAtLeast(SCHEMA_NEEDED)) {
        return ['log' => [], 'errors' => ['Everything is waiting for a database update. Run: php ' . APP_ROOT . '/bin/update_db.php']];
    }

    $steps = ['send' => fn () => sendWaitingFaxes()];
    foreach (array_keys(activeFaxProviders()) ?: [defaultFaxProvider()] as $key) {
        $steps['poll' . (severalFaxProviders() ? ' ' . $key : '')] = fn () => pollFaxes($key);
    }
    $steps += [
        'download' => fn () => downloadPendingFaxes(),
        'machines' => fn () => alertFaxMachines(),
        'quotas' => fn () => alertQuotas(),
        'notify' => fn () => sendFaxNotifications(),
        'links' => fn () => tellAboutLinks(),
        'nextcloud' => fn () => copyFaxesToNextcloud(),
        'housekeeping' => fn () => dailyHousekeeping(),
        'encryption' => fn () => convertStoredFaxes(),
    ];

    // Between updating the code and running bin/update_db.php, faxes keep coming in and emails wait their turn
    if (pendingSchemaUpdates()) {
        unset($steps['machines'], $steps['quotas'], $steps['notify'], $steps['links']);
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

/** Checks one provider for new and changed faxes. Returns what to log. */
function pollFaxes(string $key): string
{
    $provider = faxProvider($key);
    $counts = $provider->poll();

    $parts = [];
    if ($counts['new']) {
        $parts[] = $counts['new'] . ' new';
    }
    if ($counts['updated']) {
        $parts[] = $counts['updated'] . ' updated';
    }
    $parts = array_merge($parts, $provider->tidy());

    // Sent from here but the provider never said anything about it (faxCause() knows it by this text)
    $lost = q(
        "UPDATE faxes SET fax_status = 'failed', fax_updated_at = NOW(), fax_remote_error = ?
         WHERE fax_provider = ? AND fax_direction = 'out' AND fax_status = 'sending' AND fax_remote_id IS NULL AND fax_time < NOW() - INTERVAL 1 DAY",
        [$provider->name() . ' never reported on this fax. Check it in the ' . $provider->name() . ' portal before sending it again.', $key]
    )->rowCount();
    if ($lost) {
        $parts[] = $lost . ' marked failed (no report)';
    }
    return implode(', ', $parts);
}

/** A provider's faxes still in progress, oldest check first (hidden fax machine hand-offs never finish, so they're left out) */
function faxesToRecheck(string $provider, int $limit = 10): array
{
    return all(
        "SELECT fax_id, fax_remote_id FROM faxes
         WHERE fax_provider = ? AND fax_status IN ('sending', 'receiving') AND fax_remote_id IS NOT NULL AND fax_deleted_at IS NULL
           AND fax_updated_at < NOW() - INTERVAL 5 MINUTE
         ORDER BY fax_updated_at LIMIT $limit",
        [$provider]
    );
}

function downloadPendingFaxes(): string
{
    $providers = array_keys(activeFaxProviders());
    if (!$providers) {
        return '';
    }

    // Without the key, faxes for clients who have them encrypted stay with the provider (and don't use up their tries) until it's back
    $noKey = schemaAtLeast(11) && val('SELECT 1 FROM clients WHERE client_encrypt_faxes = 1 LIMIT 1') ? faxKeyProblem() : null;
    $skip = $noKey ? ' AND COALESCE(fax_client_id, 0) NOT IN (SELECT client_id FROM clients WHERE client_encrypt_faxes = 1)' : '';

    // Retry with a growing gap: 2, 4, 8 ... minutes, up to 10 tries. 40 a run keeps well under Skyetel's limit of 120 requests a minute.
    $rows = all(
        "SELECT * FROM faxes
         WHERE fax_provider IN (" . placeholders($providers) . ") AND fax_remote_id IS NOT NULL AND fax_file IS NULL AND fax_purged_at IS NULL AND fax_deleted_at IS NULL
           AND fax_download_attempts < 10
           AND (fax_download_attempts = 0 OR fax_updated_at < NOW() - INTERVAL POW(2, fax_download_attempts) MINUTE)
           AND ((fax_direction = 'in' AND fax_status = 'received')
             -- Sent from a fax machine or by email: keep a copy, and for failed ones so they can be sent again from here
             OR (fax_direction = 'out' AND fax_status IN ('delivered', 'failed') AND fax_sent_by_user_id IS NULL))$skip
         ORDER BY fax_id LIMIT 40",
        $providers
    );

    $done = 0;
    $failed = 0;
    foreach ($rows as $fax) {
        fetchFaxFile($fax) ? $done++ : $failed++;
    }
    if ($noKey) {
        throw new RuntimeException('Faxes for clients with encryption on aren\'t being downloaded: ' . $noKey);
    }

    return trim(($done ? $done . ' downloaded ' : '') . ($failed ? $failed . ' failed' : ''));
}

/** Downloads one fax's PDF from its provider and stores it. A failure is counted on the fax (fax_download_attempts) and returns false. */
function fetchFaxFile(array $fax): bool
{
    $dir = makeTempDir();
    try {
        $tmp = $dir . '/fax.pdf';
        faxProvider($fax['fax_provider'])->download((string) $fax['fax_remote_id'], $tmp);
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

/** Active users of a client who can see faxes on a number and want this email: user_notify_received or user_notify_problems (null = all of them) */
function recipientsForNumber(int $clientId, ?int $numberId, ?string $alert = 'user_notify_received'): array
{
    $wants = match ($alert) {
        null => '',
        'user_notify_problems' => ' AND u.user_notify_problems = 1',
        default => ' AND u.user_notify_received = 1',
    };
    return all(
        "SELECT u.* FROM users u
         WHERE u.user_client_id = ? AND u.user_role <> 'admin'$wants
           AND u.user_disabled_at IS NULL AND u.user_password_hash IS NOT NULL
           AND (NOT EXISTS (SELECT 1 FROM user_numbers un WHERE un.user_id = u.user_id)
                OR EXISTS (SELECT 1 FROM user_numbers un WHERE un.user_id = u.user_id AND un.number_id = ?))",
        [$clientId, $numberId ?? 0]
    );
}

/** "Kept in the portal until ..." line for alert emails, when documents are only kept for a while */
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
    $shown = 0; // on phones and computers (src/push.php)

    // Received faxes (ones that didn't come through are handled in sendMissedFaxAlerts())
    $rows = all(
        "SELECT f.*, n.number_label, c.client_archived_at, c.client_allow_attachments, c.client_encrypt_faxes, c.client_private_alerts FROM faxes f
         LEFT JOIN fax_numbers n ON n.number_id = f.fax_number_id
         LEFT JOIN clients c ON c.client_id = f.fax_client_id
         WHERE f.fax_notified_at IS NULL AND f.fax_deleted_at IS NULL AND f.fax_direction = 'in' AND f.fax_status = 'received'
         ORDER BY f.fax_id LIMIT 50"
    );
    foreach ($rows as $fax) {
        $quiet = !$fax['fax_client_id'] || $fax['client_archived_at'] || $fax['fax_junk'];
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
        $private = privateAlerts($fax['fax_client_id']);

        foreach (recipientsForNumber((int) $fax['fax_client_id'], $fax['fax_number_id'] ? (int) $fax['fax_number_id'] : null) as $user) {
            $attach = $path && $user['user_attach_pdf'] && attachmentsAllowed($fax);
            $html = '<p>Hi ' . e($user['user_name']) . ', a fax just came in.</p>'
                . emailDetails(($private ? [] : ['From' => $fromName]) + [
                    'To' => $line,
                    'Pages' => $pages ?: 'Unknown',
                    'Received' => fmtDate($fax['fax_time']),
                ])
                . emailButton(absUrl('fax.php', ['id' => $fax['fax_id']]), 'View the fax')
                . ($attach ? '<p style="color:#666;font-size:13px">The fax is attached as a PDF.</p>' : '')
                . emailKeptLine($fax)
                . '<p style="color:#666;font-size:13px">You can change these alerts under My account.</p>';
            $attachments = $attach ? [['path' => $path, 'name' => faxDownloadName($fax)]] : [];
            if (sendMail($user['user_email'], 'New fax' . ($private ? '' : ' from ' . $from) . ($pages ? ' (' . $pages . ' page' . ($pages === 1 ? '' : 's') . ')' : ''), emailLayout('New fax', $html), $attachments)) {
                $sent++;
            }
        }
        $shown += pushNewFax($fax);
    }

    $sent += sendMissedFaxAlerts();

    // Results of sent faxes: to whoever sent it from the portal, or to the office when a fax from the fax machine fails
    $rows = all(
        "SELECT f.*, u.user_name, u.user_email, u.user_notify_sent, u.user_disabled_at, n.number_label, n.number_digits, c.client_archived_at FROM faxes f
         LEFT JOIN users u ON u.user_id = f.fax_sent_by_user_id
         LEFT JOIN clients c ON c.client_id = f.fax_client_id
         LEFT JOIN fax_numbers n ON n.number_id = f.fax_number_id
         WHERE f.fax_notified_at IS NULL AND f.fax_direction = 'out' AND f.fax_status IN ('delivered', 'failed') AND " . BATCH_IS_DONE . "
         ORDER BY f.fax_id LIMIT 50"
    );
    $toldBatches = [];
    foreach ($rows as $fax) {
        // Sent together: one email for all of them
        if ($fax['fax_batch'] !== null && !$fax['fax_deleted_at']) {
            if (isset($toldBatches[$fax['fax_batch']])) {
                continue;
            }
            $emails = emailBatchResult($fax);
            if ($emails !== null) {
                $toldBatches[$fax['fax_batch']] = true;
                $sent += $emails;
                continue;
            }
        }
        q('UPDATE faxes SET fax_notified_at = NOW() WHERE fax_id = ?', [$fax['fax_id']]);
        if (!$fax['fax_sent_by_user_id']) {
            $sent += alertOutsideFaxFailed($fax);
            continue;
        }
        if (!$fax['user_email'] || $fax['user_disabled_at'] || $fax['fax_deleted_at']) {
            continue;
        }
        if ($fax['fax_status'] === 'failed') {
            $shown += pushFaxFailed($fax);
        }
        if (!$fax['user_notify_sent']) {
            continue;
        }

        $to = formatPhone($fax['fax_to']) . ($fax['fax_recipient_name'] ? ' (' . $fax['fax_recipient_name'] . ')' : '');
        $ok = $fax['fax_status'] === 'delivered';
        $private = privateAlerts($fax['fax_client_id']);
        $details = ($private ? [] : ['To' => $to]) + [
            'From' => formatPhone($fax['fax_from']) . ($fax['number_label'] ? ' (' . $fax['number_label'] . ')' : ''),
            'Pages' => (int) $fax['fax_pages'],
            'Sent' => fmtDate($fax['fax_time']),
        ];
        if ($fax['fax_subject'] && !$private) {
            $details['Subject'] = $fax['fax_subject'];
        }
        $help = $ok ? null : ($private ? ['what' => 'Open it to see why, and what to do next.', 'steps' => []] : faxHelp($fax));
        $html = '<p>Hi ' . e($fax['user_name']) . ',</p>'
            . '<p>' . ($ok ? 'Your fax was delivered.' : 'Your fax didn\'t go through. ' . helpText($help ? $help['what'] : '')) . '</p>'
            . emailDetails($details)
            . ($help && $help['steps'] ? emailSteps($help['steps']) : '')
            . emailButton(absUrl('fax.php', ['id' => $fax['fax_id']]), $ok ? 'View the fax' : 'View it and send again')
            . ($ok ? '<p style="font-size:14px"><a href="' . e(absUrl('confirmation.php', ['id' => $fax['fax_id']])) . '">Get the confirmation page</a> for your files.</p>' : '')
            . emailKeptLine($fax);
        $subject = match (true) {
            $private => $ok ? 'Your fax was delivered' : 'Your fax didn\'t go through',
            $ok => 'Fax delivered to ' . formatPhone($fax['fax_to']),
            default => 'Fax to ' . formatPhone($fax['fax_to']) . ' didn\'t go through',
        };
        if (sendMail($fax['user_email'], $subject, emailLayout($ok ? 'Fax delivered' : 'Fax failed', $html))) {
            $sent++;
        }
    }

    return implode(', ', array_filter([$sent ? $sent . ' emails' : '', $shown ? $shown . ' notifications' : '']));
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
    forgetLinkPasswords();

    // Leftover work folders
    $tmp = storagePath('tmp');
    if (is_dir($tmp)) {
        foreach (glob($tmp . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (filemtime($dir) < time() - 86400) {
                removeDir($dir);
            }
        }
    }

    // Documents past their keep-for period, each client by its own
    $purged = [];
    foreach (all(
        'SELECT f.fax_id, f.fax_file, f.fax_client_id FROM faxes f LEFT JOIN clients c ON c.client_id = f.fax_client_id
         WHERE f.fax_file IS NOT NULL AND ' . retentionSql() . ' > 0 AND f.fax_time < NOW() - INTERVAL ' . retentionSql() . ' DAY'
    ) as $fax) {
        $path = faxFilePath($fax);
        if ($path) {
            unlink($path);
        }
        q('UPDATE faxes SET fax_file = NULL, fax_purged_at = NOW() WHERE fax_id = ?', [$fax['fax_id']]);
        $purged[(int) $fax['fax_client_id']] = ($purged[(int) $fax['fax_client_id']] ?? 0) + 1;
    }
    foreach ($purged as $clientId => $n) {
        audit('retention_purge', 'Removed ' . $n . ' fax PDF' . ($n === 1 ? '' : 's') . ' older than ' . retentionDays($clientId) . ' days', null, $clientId ?: null);
    }

    return 'done' . ($purged ? ', ' . array_sum($purged) . ' PDFs removed' : '');
}
