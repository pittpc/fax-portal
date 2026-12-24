<?php
/*
 * Faxes that wait before they go out: planned for later, or several sent together. They're stored with status 'waiting'
 * and the every-minute job hands each to its provider when fax_send_at comes (sendWaitingFaxes()).
 *
 * fax_time is the planned time until then, so lists and quotas put a fax where it will be, and the real one afterwards.
 * Faxes sent together share fax_batch, and whoever sent them gets one email about all of them (emailBatchResult()).
 */

/** Most people one fax can go to at once */
const FAX_MAX_RECIPIENTS = 25;

/** When the provider can't be reached, try again every 5 minutes for about this many tries before giving up */
const WAITING_FAX_TRIES = 12;

/** The time picked on the Send page as 'Y-m-d H:i:s', or null for now. Throws FaxFormException when it makes no sense. */
function parseSendAt(string $picked): ?string
{
    $when = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', substr($picked, 0, 16));
    if (!$when || $when->format('Y-m-d\TH:i') !== substr($picked, 0, 16)) {
        throw new FaxFormException('Pick a date and time to send it.');
    }
    if ($when->getTimestamp() < time() - 600) {
        throw new FaxFormException('That time has passed. Pick a later one, or send it now.');
    }
    if ($when->getTimestamp() > strtotime('+1 year')) {
        throw new FaxFormException('Faxes can be planned up to a year ahead.');
    }
    return $when->getTimestamp() <= time() ? null : $when->format('Y-m-d H:i:s');
}

/** "today at 5:00 PM", "tomorrow at 8:00 AM", "on Mon, Jan 4 at 8:00 AM" */
function sendAtText(?string $when): string
{
    $ts = strtotime((string) $when);
    $day = date('Y-m-d', $ts);
    return ($day === date('Y-m-d') ? 'today' : ($day === date('Y-m-d', strtotime('tomorrow')) ? 'tomorrow'
        : 'on ' . date(date('Y', $ts) === date('Y') || $ts < strtotime('+6 months') ? 'D, M j' : 'D, M j, Y', $ts))) . ' at ' . date('g:i A', $ts);
}

/**
 * Records faxes to go out later, or as soon as the job runs when $sendAt is null. All of them or none: throws FaxRefused
 * when they don't fit in the client's quota together. $faxes: each to, name, pdf, pages. Returns their ids.
 */
function queueFaxes(array $user, array $number, array $faxes, string $subject, ?string $sendAt): array
{
    $clientId = (int) $number['number_client_id'];
    $when = $sendAt ?? now();
    $batch = count($faxes) > 1 ? bin2hex(random_bytes(6)) : null;
    $ids = withClientLock($clientId, function () use ($user, $number, $faxes, $subject, $clientId, $when, $batch): array {
        checkQuota($clientId, array_sum(array_column($faxes, 'pages')), count($faxes), $when);
        checkCanSend($number);
        return array_map(fn (array $f) => insertOutgoingFax($user, $number, $f['to'], (int) $f['pages'], $f['name'], $subject, $when, $batch), $faxes);
    });
    foreach ($ids as $i => $id) {
        try {
            storeFaxFile($id, $faxes[$i]['pdf']);
            audit('fax_scheduled', faxDescription($number, $faxes[$i]['to'], (int) $faxes[$i]['pages']) . ($sendAt ? ', to go out ' . date('M j, Y g:i A', strtotime($when)) : ''), $id, $clientId);
        } catch (Throwable $e) {
            // Nothing half done: what was recorded so far goes too
            q('UPDATE faxes SET fax_deleted_at = NOW() WHERE fax_id IN (' . placeholders($ids) . ')', $ids);
            throw $e;
        }
    }
    // Only now, with every document stored, may the job take them
    q("UPDATE faxes SET fax_send_at = ? WHERE fax_id IN (" . placeholders($ids) . ')', array_merge([$when], $ids));
    return $ids;
}

/** Poller step: sends what's due, for up to 40 seconds a minute so it doesn't hold up faxes coming in */
function sendWaitingFaxes(): string
{
    // Recorded, but the server stopped before the documents were stored
    q("UPDATE faxes SET fax_status = 'failed', fax_remote_error = 'The portal stopped before this fax was ready to go.', fax_finished_at = NOW()
       WHERE fax_status = 'waiting' AND fax_send_at IS NULL AND fax_created_at < NOW() - INTERVAL 15 MINUTE");

    $until = time() + 40;
    $sent = 0;
    $failed = 0;
    foreach (all("SELECT fax_id FROM faxes WHERE fax_status = 'waiting' AND fax_deleted_at IS NULL AND fax_send_at <= NOW() ORDER BY fax_send_at, fax_id LIMIT 60") as $row) {
        $error = sendWaitingFax((int) $row['fax_id']);
        $error === null ? $sent++ : $failed++;
        if (time() >= $until) {
            break;
        }
    }
    return trim(($sent ? $sent . ' waiting fax' . ($sent === 1 ? '' : 'es') . ' sent ' : '') . ($failed ? $failed . ' not sent' : ''));
}

/**
 * Sends one waiting fax now. Returns null, or why it couldn't be. It's claimed first, so it can't go out twice: not when
 * someone presses Send now while the job is at it, and not when the server stops halfway.
 */
function sendWaitingFax(int $faxId): ?string
{
    if (!q("UPDATE faxes SET fax_status = 'sending', fax_time = NOW(), fax_updated_at = NOW() WHERE fax_id = ? AND fax_status = 'waiting' AND fax_deleted_at IS NULL", [$faxId])->rowCount()) {
        return null; // already gone, or canceled
    }
    $fax = one('SELECT f.*, c.client_archived_at FROM faxes f JOIN clients c ON c.client_id = f.fax_client_id WHERE f.fax_id = ?', [$faxId]);
    $number = $fax['fax_number_id'] ? one('SELECT * FROM fax_numbers WHERE number_id = ? AND number_client_id = ?', [$fax['fax_number_id'], $fax['fax_client_id']]) : null;
    $userId = $fax['fax_sent_by_user_id'] ? (int) $fax['fax_sent_by_user_id'] : null;
    try {
        if ($fax['client_archived_at'] || !$number) {
            throw new FaxProviderException($number ? 'This client was archived before the fax went out.' : 'The number it was to be sent from isn\'t set up here any more.');
        }
        if (!faxFilePath($fax)) {
            throw new FaxProviderException('Its document isn\'t stored here any more.');
        }
        // The number may have moved to another provider since
        q('UPDATE faxes SET fax_provider = ? WHERE fax_id = ?', [$number['number_provider'], $faxId]);
        handToProvider($number, $fax['fax_to'], $fax);
        audit('fax_sent', faxDescription($number, $fax['fax_to'], (int) $fax['fax_pages']), $faxId, (int) $fax['fax_client_id'], $userId);
        return null;
    } catch (Throwable $e) {
        $msg = $e instanceof FaxProviderException ? $e->getMessage() : 'Unexpected error: ' . $e->getMessage();
        // Only when it's certain the provider never took it. Anything else could mean the other side gets it twice.
        if (($e instanceof FaxProviderException && $e->notSent || faxKeyProblem() !== null && !empty($fax['fax_encrypted'])) && (int) $fax['fax_send_tries'] < WAITING_FAX_TRIES) {
            q(
                "UPDATE faxes SET fax_status = 'waiting', fax_send_tries = fax_send_tries + 1, fax_remote_error = ?, fax_send_at = NOW() + INTERVAL 5 MINUTE, fax_time = NOW() + INTERVAL 5 MINUTE WHERE fax_id = ?",
                [mb_substr($msg, 0, 500), $faxId]
            );
            return $msg;
        }
        // fax_notified_at stays empty, so whoever sent it is emailed
        q("UPDATE faxes SET fax_status = 'failed', fax_remote_error = ?, fax_finished_at = NOW(), fax_updated_at = NOW() WHERE fax_id = ?", [mb_substr($msg, 0, 500), $faxId]);
        audit('fax_send_failed', faxDescription($number ?? ['number_digits' => $fax['fax_from']], $fax['fax_to'], (int) $fax['fax_pages']) . ': ' . $msg, $faxId, (int) $fax['fax_client_id'], $userId);
        return $msg;
    }
}

/** Stops a waiting fax and removes it. False when it's already on its way. */
function cancelWaitingFax(array $fax): bool
{
    if (!q("UPDATE faxes SET fax_deleted_at = NOW() WHERE fax_id = ? AND fax_status = 'waiting' AND fax_deleted_at IS NULL", [$fax['fax_id']])->rowCount()) {
        return false;
    }
    audit('fax_canceled', 'To ' . formatPhone($fax['fax_to']) . ', planned for ' . fmtDate($fax['fax_time']), (int) $fax['fax_id'], (int) $fax['fax_client_id']);
    deleteFax($fax);
    return true;
}

/** Moves a waiting fax to another time. False when it's already on its way. Throws FaxRefused when that month's quota is used up. */
function moveWaitingFax(array $fax, string $when): bool
{
    return withClientLock((int) $fax['fax_client_id'], function () use ($fax, $when): bool {
        if (substr($when, 0, 7) !== substr($fax['fax_time'], 0, 7)) {
            checkQuota((int) $fax['fax_client_id'], (int) $fax['fax_pages'], 1, $when);
        }
        $moved = q(
            "UPDATE faxes SET fax_send_at = ?, fax_time = ?, fax_send_tries = 0, fax_remote_error = NULL, fax_updated_at = NOW() WHERE fax_id = ? AND fax_status = 'waiting' AND fax_deleted_at IS NULL",
            [$when, $when, $fax['fax_id']]
        )->rowCount();
        if ($moved) {
            audit('fax_rescheduled', 'To ' . formatPhone($fax['fax_to']) . ', now ' . fmtDate($when), (int) $fax['fax_id'], (int) $fax['fax_client_id']);
        }
        return $moved > 0;
    });
}

/** SQL (faxes as f) that holds back the result email of a fax while others sent with it are still going, for up to 3 hours */
const BATCH_IS_DONE = "(f.fax_batch IS NULL OR f.fax_time < NOW() - INTERVAL 3 HOUR OR NOT EXISTS (
    SELECT 1 FROM faxes o WHERE o.fax_batch = f.fax_batch AND o.fax_deleted_at IS NULL AND o.fax_status IN ('waiting', 'sending')))";

/**
 * One email about faxes sent together. $fax: one of them, with the sender's columns. Returns null when this batch was
 * already told about, so a fax that finished late gets an email of its own; otherwise how many emails went out.
 */
function emailBatchResult(array $fax): ?int
{
    $all = all(
        'SELECT f.*, ct.contact_name FROM faxes f LEFT JOIN contacts ct ON ct.contact_client_id = f.fax_client_id AND ct.contact_fax = f.fax_to
         WHERE f.fax_batch = ? AND f.fax_deleted_at IS NULL ORDER BY f.fax_id',
        [$fax['fax_batch']]
    );
    if (array_filter($all, fn ($f) => $f['fax_notified_at'] !== null)) {
        return null;
    }
    $done = array_filter($all, fn ($f) => in_array($f['fax_status'], ['delivered', 'failed'], true));
    $ids = array_map(fn ($f) => (int) $f['fax_id'], array_values($done));
    q('UPDATE faxes SET fax_notified_at = NOW() WHERE fax_id IN (' . placeholders($ids) . ')', $ids);
    if (!$fax['user_email'] || $fax['user_disabled_at']) {
        return 0;
    }
    $delivered = count(array_filter($all, fn ($f) => $f['fax_status'] === 'delivered'));
    $total = count($all);
    if ($failed = count(array_filter($all, fn ($f) => $f['fax_status'] === 'failed'))) {
        pushBatchFailed($fax, $failed, $total);
    }
    if (!$fax['user_notify_sent']) {
        return 0;
    }
    $rows = '';
    $private = privateAlerts($fax['fax_client_id']); // then only how many, and the rest in the portal
    foreach ($private ? [] : $all as $f) {
        $name = faxOtherName($f);
        $result = match ($f['fax_status']) {
            'delivered' => '<span style="color:#19643c">Delivered</span>',
            'failed' => '<strong style="color:#96191f">Failed</strong><br><span style="color:#666;font-size:13px">' . e(faxHelp($f)['short'] ?? '') . '</span>',
            default => 'Still trying',
        };
        $rows .= '<tr><td style="padding:8px 12px 8px 0;border-top:1px solid #e5e7eb;vertical-align:top"><a href="' . e(absUrl('fax.php', ['id' => $f['fax_id']])) . '">' . e(formatPhone($f['fax_to'])) . '</a>'
            . ($name ? '<br><span style="color:#666;font-size:13px">' . e($name) . '</span>' : '') . '</td><td style="padding:8px 0;border-top:1px solid #e5e7eb;vertical-align:top">' . $result . '</td></tr>';
    }
    $all_ok = $delivered === $total;
    $html = '<p>Hi ' . e($fax['user_name']) . ',</p><p>' . ($all_ok ? 'All ' . $total . ' faxes were delivered.' : $delivered . ' of ' . $total . ' faxes were delivered.') . '</p>'
        . ($fax['fax_subject'] && !$private ? emailDetails(['Subject' => $fax['fax_subject']]) : '')
        . ($rows !== '' ? '<table style="border-collapse:collapse;width:100%;margin:12px 0;font-size:14px">' . $rows . '</table>' : '')
        . emailButton(absUrl('inbox.php', ['box' => 'sent', 'batch' => $fax['fax_batch']]), $all_ok ? 'View them' : 'View them and send again')
        . emailKeptLine($fax);
    return sendMail($fax['user_email'], $all_ok ? 'All ' . $total . ' faxes delivered' : $delivered . ' of ' . $total . ' faxes delivered', emailLayout($all_ok ? 'Faxes delivered' : 'Some faxes didn\'t go through', $html)) ? 1 : 0;
}
