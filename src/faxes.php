<?php
/*
 * Fax records: statuses, stored PDFs, sending, and matching the providers' records to ours.
 *
 * Local statuses
 *   out: (waiting ->) sending -> delivered | failed
 *   in:  receiving -> received | failed
 */

function faxStatus(array $fax): array
{
    switch ($fax['fax_status']) {
        case 'delivered':
            return ['Delivered', 'text-bg-success'];
        case 'received':
            return ['Received', 'text-bg-secondary'];
        case 'receiving':
            return ['Receiving', 'text-bg-info'];
        case 'failed':
            if ($fax['fax_direction'] === 'in') {
                return ['Not received', 'text-bg-danger'];
            }
            if (!empty($fax['fax_resent_fax_id'])) {
                return ['Sent again', 'text-bg-secondary'];
            }
            return [faxNotSent($fax) ? 'Not sent' : 'Failed', 'text-bg-danger'];
        case 'waiting':
            return !empty($fax['fax_send_tries']) ? ['Trying again soon', 'text-bg-warning']
                : (strtotime($fax['fax_time']) > time() + 60 ? ['Scheduled', 'text-bg-light border'] : ['Queued', 'text-bg-info']);
        default:
            if (!empty($fax['fax_remote_error']) && (int) $fax['fax_remote_retries_left'] > 0) {
                return ['Retrying', 'text-bg-warning'];
            }
            if (strtoupper((string) $fax['fax_remote_state']) === 'SCHEDULED' || empty($fax['fax_remote_id'])) {
                return ['Queued', 'text-bg-info'];
            }
            return ['Sending', 'text-bg-info'];
    }
}

/** Badge for lists. Faxes with a problem say what happened on hover (faxHelp()). $unread shows New in place of the status. */
function faxStatusBadge(array $fax, bool $unread = false): string
{
    [$label, $class] = $unread ? ['New', 'text-bg-primary'] : faxStatus($fax);
    $help = faxHelp($fax);
    $reason = $help ? $help['short'] : faxProblem($fax);
    if ($reason === null) {
        return '<span class="badge ' . $class . '">' . e($label) . '</span>';
    }
    return '<span class="badge ' . $class . ' status-reason" tabindex="0" data-bs-toggle="tooltip" data-bs-title="' . e($reason) . '">'
        . e($label) . ' <i class="bi bi-info-circle"></i></span>';
}

/** Why a fax failed, or why it's being retried. Null when nothing went wrong. */
function faxProblem(array $fax): ?string
{
    $error = trim((string) ($fax['fax_remote_error'] ?? ''));
    $detail = trim((string) ($fax['fax_remote_detail'] ?? ''));

    if ($fax['fax_status'] === 'failed') {
        return $error !== '' ? $error : ($detail !== '' ? $detail : 'No reason was given.');
    }
    if ($fax['fax_status'] === 'sending' && $error !== '') {
        $left = (int) ($fax['fax_remote_retries_left'] ?? 0);
        return $error . ($left > 0 ? ' (' . $left . ' more ' . ($left === 1 ? 'try' : 'tries') . ' left)' : '');
    }
    return null;
}

// ---------------------------------------------------------------- how long PDFs are kept (Settings > Faxes, or a client's own period)

/** Days a client's documents are kept, or everyone else's without one. 0: forever. */
function retentionDays(mixed $clientId = null): int
{
    static $own = null;
    $own ??= array_column(all('SELECT client_id, client_retention_days FROM clients WHERE client_retention_days IS NOT NULL'), 'client_retention_days', 'client_id');
    return max(0, (int) ($own[(int) $clientId] ?? config('retention_days', 0)));
}

/** The same in SQL, for faxes joined with their client as c. 0: forever. */
function retentionSql(): string
{
    return 'COALESCE(c.client_retention_days, ' . max(0, (int) config('retention_days', 0)) . ')';
}

/** One line for lists and the dashboard, for a client's people. Empty when their faxes are kept forever. */
function retentionNotice(mixed $clientId): string
{
    $days = retentionDays($clientId);
    if (!$days) {
        return '';
    }
    return 'Faxes are kept here for ' . $days . ' days. After that the fax stays in the list, but its document is removed, so download anything you need to keep.';
}

/** When this fax's stored PDF is due to be removed (timestamp), or null when it's kept */
function faxRemovalTime(array $fax): ?int
{
    $days = retentionDays($fax['fax_client_id']);
    if (!$days || empty($fax['fax_file'])) {
        return null;
    }
    return strtotime($fax['fax_time'] . ' +' . $days . ' days');
}

/** True when the PDF goes within a week, so lists and the fax page can warn about it */
function faxRemovalSoon(array $fax): bool
{
    $when = faxRemovalTime($fax);
    return $when !== null && $when - time() < 7 * 86400;
}

/** "Dec 10, 2026", or "today" once the date has passed (removal happens at the next daily cleanup) */
function faxRemovalDateText(array $fax): string
{
    $when = faxRemovalTime($fax);
    if ($when === null) {
        return '';
    }
    return $when <= time() ? 'today' : date('M j, Y', $when);
}

// ---------------------------------------------------------------- stored PDFs

function storagePath(string $relative = ''): string
{
    return rtrim((string) config('storage_path'), '/') . ($relative !== '' ? '/' . ltrim($relative, '/') : '');
}

/** A new name for a fax's file, relative to storage. Encrypted ones end in .pdf.enc. */
function faxFileName(int $faxId, bool $encrypted, ?string $folder = null): string
{
    return ($folder ?? 'faxes/' . date('Y/m')) . '/' . $faxId . '_' . bin2hex(random_bytes(6)) . ($encrypted ? '.pdf.enc' : '.pdf');
}

/** Moves a PDF into storage, encrypted when the fax's client has that on, and records it on the fax. Returns the path in storage. */
function storeFaxFile(int $faxId, string $src): string
{
    $size = (int) filesize($src);
    $encrypt = faxWantsEncryption($faxId);
    $rel = faxFileName($faxId, $encrypt);
    $abs = storagePath($rel);
    if (!is_dir(dirname($abs))) {
        mkdir(dirname($abs), 0770, true);
    }
    if ($encrypt) {
        encryptFaxFile($src, $abs, $faxId);
        @unlink($src);
    } elseif (!@rename($src, $abs)) {
        copy($src, $abs);
        @unlink($src);
    }
    @chmod($abs, 0640);
    q(
        'UPDATE faxes SET fax_file = ?, fax_file_size = ?' . (schemaAtLeast(11) ? ', fax_encrypted = ' . (int) $encrypt : '') . ' WHERE fax_id = ?',
        [$rel, $size, $faxId]
    );
    return $rel;
}

/** Where a fax's document is stored, or null. It may be encrypted: use openFaxPdf() or faxPieces() to read it. */
function faxFilePath(array $fax): ?string
{
    if (empty($fax['fax_file'])) {
        return null;
    }
    $abs = storagePath($fax['fax_file']);
    return is_file($abs) ? $abs : null;
}

function faxDownloadName(array $fax): string
{
    $other = $fax['fax_direction'] === 'in' ? $fax['fax_from'] : $fax['fax_to'];
    return 'fax-' . date('Y-m-d-Hi', strtotime($fax['fax_time'])) . ($other !== '' ? '-' . $other : '') . '.pdf';
}

/** May received faxes be attached to alert emails? Settings > Faxes for everyone, then each client. Never when they're encrypted, or emails may not even say who they're from. $row has the client's columns. */
function attachmentsAllowed(array $row): bool
{
    return config('allow_pdf_attachments') && ($row['client_allow_attachments'] ?? 1) && empty($row['client_encrypt_faxes']) && empty($row['client_private_alerts']);
}

// ---------------------------------------------------------------- numbers

function numberByDigits(string $digits): ?array
{
    static $cache = [];
    if ($digits === '') {
        return null;
    }
    if (!array_key_exists($digits, $cache)) {
        $cache[$digits] = one('SELECT * FROM fax_numbers WHERE number_digits = ?', [$digits]);
    }
    return $cache[$digits];
}

/** After a number is added, hand it the faxes that arrived before anyone owned it */
function assignUnassignedFaxes(array $number): int
{
    $moved = q(
        "UPDATE faxes SET fax_client_id = ?, fax_number_id = ?,
            fax_notified_at = IF(fax_time < NOW() - INTERVAL 1 DAY, COALESCE(fax_notified_at, NOW()), fax_notified_at)
         WHERE fax_client_id IS NULL AND ((fax_direction = 'in' AND fax_to = ?) OR (fax_direction = 'out' AND fax_from = ?))",
        [$number['number_client_id'], $number['number_id'], $number['number_digits'], $number['number_digits']]
    )->rowCount();
    if ($moved && val("SELECT 1 FROM faxes WHERE fax_number_id = ? AND fax_direction = 'out' AND fax_provider = 'skyetel' AND fax_remote_detail LIKE 'Submitted by%ATA%' LIMIT 1", [$number['number_id']])) {
        noteFaxMachine($number);
    }
    sortJunk('f.fax_number_id = ?', [(int) $number['number_id']]); // the client may have blocked some of the senders
    return $moved;
}

/** A fax ATA just sent a fax from this number, so a fax machine is connected to it */
function noteFaxMachine(array $number): void
{
    if (!schemaAtLeast(5)) {
        return;
    }
    if (q('UPDATE fax_numbers SET number_has_machine = 1 WHERE number_id = ? AND number_has_machine = 0', [$number['number_id']])->rowCount()) {
        audit('number_machine_found', formatPhone($number['number_digits']) . ' sent a fax from a fax machine, so it\'s marked as having one', null, (int) $number['number_client_id']);
    }
}

// ---------------------------------------------------------------- sending

/** A fax that can't be sent right now. The message is for the person sending it. */
class FaxRefused extends RuntimeException
{
}

/** "To (412) 555-1234 from (412) 555-0101, 3 pages" for the audit log */
function faxDescription(array $number, string $toDigits, int $pages): string
{
    return 'To ' . formatPhone($toDigits) . ' from ' . formatPhone($number['number_digits']) . ', ' . $pages . ' page' . ($pages === 1 ? '' : 's');
}

/** Throws FaxRefused when nothing can be sent from this number: its client's key is missing, or its provider's code */
function checkCanSend(array $number): void
{
    checkFaxKey((int) $number['number_client_id']);
    if (!isset(faxProviders()[$number['number_provider']])) {
        throw new FaxRefused(isAdmin()
            ? 'This number is with ' . faxProviderName($number['number_provider']) . ', and there\'s no code for it in src/providers.'
            : 'Faxes can\'t be sent from this number right now because of a problem on our side. Please ' . supportContact() . '.');
    }
}

/** Adds a fax sent from the portal: sending now, or waiting for $waitUntil (see src/outbox.php). Returns its id. */
function insertOutgoingFax(array $user, array $number, string $toDigits, int $pages, string $name, string $subject, ?string $waitUntil = null, ?string $batch = null): int
{
    q(
        "INSERT INTO faxes (fax_provider, fax_client_id, fax_number_id, fax_direction, fax_status, fax_from, fax_to, fax_recipient_name, fax_subject,
            fax_pages, fax_sent_by_user_id, fax_batch, fax_time, fax_created_at, fax_updated_at)
         VALUES (?, ?, ?, 'out', ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
        [
            $number['number_provider'], $number['number_client_id'], $number['number_id'], $waitUntil !== null ? 'waiting' : 'sending', $number['number_digits'], $toDigits,
            $name !== '' ? mb_substr($name, 0, 200) : null, $subject !== '' ? mb_substr($subject, 0, 200) : null, $pages, $user['user_id'], $batch, $waitUntil ?? now(),
        ]
    );
    return lastId();
}

/** Gives a stored fax to the number's provider and keeps what it said. Throws when it wasn't taken. */
function handToProvider(array $number, string $toDigits, array $fax): void
{
    $resp = faxProvider($number['number_provider'])->send($number['number_digits'], $toDigits, openFaxPdf($fax));
    q(
        'UPDATE faxes SET fax_remote_id = ?, fax_remote_callid = ?, fax_remote_status = ?, fax_remote_detail = ?, fax_remote_error = NULL, fax_updated_at = NOW() WHERE fax_id = ?',
        [
            ($resp['id'] ?? '') !== '' ? (string) $resp['id'] : null,
            ($resp['callid'] ?? '') !== '' ? (string) $resp['callid'] : null,
            isset($resp['status']) ? mb_substr((string) $resp['status'], 0, 50) : null,
            isset($resp['detail']) ? mb_substr((string) $resp['detail'], 0, 500) : null,
            $fax['fax_id'],
        ]
    );
}

/**
 * Records and sends one fax right away. The PDF is moved into storage.
 * Returns ['fax_id' => int, 'error' => null|string]. Throws FaxRefused, before anything is recorded, when the client's
 * quota is used up, or when its faxes are encrypted and the key is missing.
 */
function sendFax(array $user, array $number, string $toDigits, string $pdfPath, int $pages, array $meta): array
{
    $clientId = (int) $number['number_client_id'];
    $faxId = withClientLock($clientId, function () use ($user, $number, $clientId, $toDigits, $pages, $meta): int {
        checkQuota($clientId, $pages);
        checkCanSend($number);
        return insertOutgoingFax($user, $number, $toDigits, $pages, (string) ($meta['recipient_name'] ?? ''), (string) ($meta['subject'] ?? ''));
    });

    $file = storeFaxFile($faxId, $pdfPath);
    $desc = faxDescription($number, $toDigits, $pages);
    try {
        handToProvider($number, $toDigits, ['fax_id' => $faxId, 'fax_file' => $file]);
        audit('fax_sent', $desc, $faxId, $clientId);
        return ['fax_id' => $faxId, 'error' => null];
    } catch (Throwable $e) {
        $msg = $e instanceof FaxProviderException ? $e->getMessage() : 'Unexpected error: ' . $e->getMessage();
        q(
            "UPDATE faxes SET fax_status = 'failed', fax_remote_error = ?, fax_finished_at = NOW(), fax_notified_at = NOW(), fax_updated_at = NOW() WHERE fax_id = ?",
            [mb_substr($msg, 0, 500), $faxId]
        );
        audit('fax_send_failed', $desc . ': ' . $msg, $faxId, $clientId);
        return ['fax_id' => $faxId, 'error' => $msg];
    }
}

/**
 * Why a sent fax can't be sent again from the portal, or null when it can.
 * $allowedNumberIds: the numbers the user may send from (see userNumbers()).
 */
function faxResendBlocker(array $fax, array $allowedNumberIds): ?string
{
    if ($fax['fax_direction'] !== 'out' || !$fax['fax_client_id']) {
        return 'Only sent faxes can be sent again.';
    }
    if ($fax['fax_status'] === 'waiting') {
        return 'It hasn\'t been sent yet.';
    }
    if (!faxFilePath($fax)) {
        if ($fax['fax_purged_at']) {
            return 'Its document was removed on ' . date('M j, Y', strtotime($fax['fax_purged_at'])) . ', so it can\'t be sent again. Send it as a new fax.';
        }
        if ($fax['fax_remote_id'] && (int) $fax['fax_download_attempts'] < 10 && in_array($fax['fax_status'], ['delivered', 'failed'], true)) {
            return 'Still getting a copy of this fax from the fax service. Try again in a few minutes.';
        }
        return 'No copy of this fax is stored here, so it can\'t be sent again. Send it as a new fax.';
    }
    if (!$fax['fax_number_id']) {
        return 'The number it was sent from isn\'t set up here any more.';
    }
    if (!in_array((int) $fax['fax_number_id'], array_map('intval', $allowedNumberIds), true)) {
        return 'You can\'t send from the number this fax used.';
    }
    return null;
}

function deleteFax(array $fax): void
{
    $path = faxFilePath($fax);
    if ($path) {
        unlink($path);
    }
    q('UPDATE faxes SET fax_deleted_at = NOW(), fax_file = NULL, fax_updated_at = NOW() WHERE fax_id = ?', [$fax['fax_id']]);
    $other = $fax['fax_direction'] === 'in' ? 'from ' . formatPhone($fax['fax_from']) : 'to ' . formatPhone($fax['fax_to']);
    audit('fax_deleted', ucfirst($fax['fax_direction'] === 'in' ? 'received' : 'sent') . ' fax ' . $other . ' (' . fmtDate($fax['fax_time']) . ')', (int) $fax['fax_id'], $fax['fax_client_id'] ? (int) $fax['fax_client_id'] : null);
}

// ---------------------------------------------------------------- records from providers

/** Finds the fax we sent that a provider's record belongs to */
function matchLocalOutbound(string $provider, string $callid, string $from, string $to): ?array
{
    if ($callid !== '') {
        $fax = one(
            "SELECT * FROM faxes WHERE fax_provider = ? AND fax_direction = 'out' AND fax_remote_id IS NULL AND fax_remote_callid = ? ORDER BY fax_id DESC LIMIT 1",
            [$provider, $callid]
        );
        if ($fax) {
            return $fax;
        }
    }
    // Fallback for when the provider gave no call id at send time
    return one(
        "SELECT * FROM faxes WHERE fax_provider = ? AND fax_direction = 'out' AND fax_remote_id IS NULL AND fax_remote_callid IS NULL
           AND fax_status = 'sending' AND fax_from = ? AND fax_to = ? AND fax_time > NOW() - INTERVAL 2 HOUR
         ORDER BY fax_id ASC LIMIT 1",
        [$provider, $from, $to]
    );
}

/**
 * Adds or updates our copy of one fax a provider told us about.
 * $rec: id, from, to (10 digits) and status are needed; the rest when the provider has it.
 *   id            its id for the fax
 *   callid        the reference it gave when we sent the fax, to find that one by
 *   status        ours (sending, delivered, receiving, received, failed), or a function that works it out from 'in' or 'out'
 *   direction     'in' or 'out', or null when it doesn't say: then it's worked out from whose numbers they are
 *   direction_word  what it says instead, which is learned from the faxes we send
 *   pages, time ('Y-m-d H:i:s', portal time), cost, retries_left
 *   remote_status, remote_state, detail, error   in its own words
 *   via_machine   sent from a fax machine; has_machine: which shows there's one on the number
 * $quiet: imported without email alerts (first import).
 * Returns 'new', 'updated', 'same' or 'skip'.
 */
function saveFaxRecord(string $provider, array $rec, bool $quiet = false): string
{
    $remoteId = (string) ($rec['id'] ?? '');
    if ($remoteId === '') {
        return 'skip';
    }

    $callid = (string) ($rec['callid'] ?? '');
    $from = (string) ($rec['from'] ?? '');
    $to = (string) ($rec['to'] ?? '');
    $word = isset($rec['direction_word']) ? mb_substr((string) $rec['direction_word'], 0, 10) : null;
    $pages = isset($rec['pages']) ? (int) $rec['pages'] : null;
    $statusFor = fn (string $direction): string => $rec['status'] instanceof Closure ? $rec['status']($direction) : (string) $rec['status'];
    $text = fn (string $key, int $max): ?string => (string) ($rec[$key] ?? '') !== '' ? mb_substr((string) $rec[$key], 0, $max) : null;

    $fields = [
        'fax_remote_id' => $remoteId,
        'fax_remote_callid' => $text('callid', 100),
        'fax_remote_status' => isset($rec['remote_status']) ? mb_substr((string) $rec['remote_status'], 0, 50) : null,
        'fax_remote_state' => isset($rec['remote_state']) ? mb_substr((string) $rec['remote_state'], 0, 50) : null,
        'fax_remote_detail' => $text('detail', 500),
        'fax_remote_error' => $text('error', 500),
        'fax_remote_retries_left' => is_numeric($rec['retries_left'] ?? null) ? (int) $rec['retries_left'] : null,
        'fax_remote_cost' => is_numeric($rec['cost'] ?? null) ? number_format((float) $rec['cost'], 4, '.', '') : null,
        'fax_remote_direction' => $word,
    ];
    $handoff = isMachineHandoff(['fax_provider' => $provider] + $fields);

    $fax = one('SELECT * FROM faxes WHERE fax_provider = ? AND fax_remote_id = ?', [$provider, $remoteId]);
    if (!$fax) {
        $fax = matchLocalOutbound($provider, $callid, $from, $to);
        if ($fax && $word !== null) {
            setSetting($provider . '_direction_out', $word);
        }
    }

    if ($fax) {
        $fields['fax_status'] = $statusFor($fax['fax_direction']);
        // A fax machine's hand-off stays SCHEDULED at Skyetel for good; Not sent (hideAtaHandoffs) is ours to keep
        if ($fax['fax_status'] === 'failed' && $fields['fax_status'] === 'sending' && $handoff) {
            $fields['fax_status'] = 'failed';
        }
        // When we heard how it ended: for its confirmation page
        if ($fields['fax_status'] !== $fax['fax_status'] && in_array($fields['fax_status'], ['delivered', 'failed'], true)) {
            $fields['fax_finished_at'] = now();
        }
        if ($pages && ($fax['fax_direction'] === 'in' || !$fax['fax_pages'])) {
            $fields['fax_pages'] = $pages;
        }
        $changed = [];
        foreach ($fields as $col => $value) {
            if ((string) $fax[$col] !== (string) $value) {
                $changed[$col] = $value;
            }
        }
        if (!$changed) {
            return 'same';
        }
        $sets = implode(', ', array_map(fn ($c) => "$c = ?", array_keys($changed)));
        q("UPDATE faxes SET $sets, fax_updated_at = NOW() WHERE fax_id = ?", array_merge(array_values($changed), [$fax['fax_id']]));
        return 'updated';
    }

    // A fax we haven't seen: received, or sent some other way (the provider's own portal, email to fax)
    $fromNumber = numberByDigits($from);
    $toNumber = numberByDigits($to);
    if (!empty($rec['direction'])) {
        $direction = $rec['direction'];
    } elseif ($toNumber && !$fromNumber) {
        $direction = 'in';
    } elseif ($fromNumber && !$toNumber) {
        $direction = 'out';
    } else {
        $learned = setting($provider . '_direction_out');
        $direction = ($learned !== null && $word !== null && $word === $learned) ? 'out' : 'in';
    }
    $number = $direction === 'in' ? $toNumber : $fromNumber;

    $time = $rec['time'] ?? now();
    $stale = strtotime($time) < time() - 86400;
    $viaMachine = $direction === 'out' && !empty($rec['via_machine']);

    $fields['fax_status'] = $statusFor($direction);
    $fields += [
        'fax_provider' => $provider,
        'fax_client_id' => $number['number_client_id'] ?? null,
        'fax_number_id' => $number['number_id'] ?? null,
        'fax_direction' => $direction,
        'fax_from' => mb_substr($from, 0, 20),
        'fax_to' => mb_substr($to, 0, 20),
        'fax_pages' => $pages,
        'fax_via_machine' => $viaMachine ? 1 : 0,
        'fax_time' => $time,
        'fax_finished_at' => !$quiet && !$stale && in_array($fields['fax_status'], ['delivered', 'failed'], true) ? now() : null,
        'fax_junk' => $direction === 'in' && isJunk($number ? (int) $number['number_client_id'] : null, mb_substr($from, 0, 20)) ? 1 : 0,
        'fax_notified_at' => ($quiet || $stale) ? now() : null,
        'fax_created_at' => now(),
        'fax_updated_at' => now(),
    ];

    $cols = implode(', ', array_keys($fields));
    q("INSERT INTO faxes ($cols) VALUES (" . placeholders($fields) . ')', array_values($fields));
    if ($number && $viaMachine && !empty($rec['has_machine'])) {
        noteFaxMachine($number);
    }
    return 'new';
}
