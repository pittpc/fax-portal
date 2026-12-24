<?php
/*
 * Fax records: statuses, stored PDFs, sending, and matching Skyetel's records to ours.
 *
 * Local statuses
 *   out: sending -> delivered | failed
 *   in:  receiving -> received | failed
 */

const SKYETEL_OK_STATUSES = ['SUCCESS', 'DELIVERED', 'COMPLETED', 'COMPLETE', 'RECEIVED', 'SENT', 'DONE'];
const SKYETEL_FAILED_STATUSES = ['FAILED', 'FAILURE', 'ERROR', 'CANCELED', 'CANCELLED', 'BUSY', 'NO_ANSWER', 'NOANSWER', 'REJECTED', 'ABORTED'];
// Errors on an incoming fax that are about the call itself (nothing, or only part, came in). Any other failure
// on a fax with pages is Skyetel passing it on to the fax machine: "Not Found" when the fax box isn't registered.
const FAX_RECEPTION_ERRORS = ['DROPPED', 'PREMATURE', 'COULD NOT COMPLETE', 'TIMED OUT', 'TIMEOUT', 'UNEXPECTED', 'DISCONNECT', 'INVALID RESPONSE',
    'NO RESPONSE', 'FAR END', 'DCN', 'TRAINING', 'COMPATIB', 'RESOLUTION', 'NEGOTIAT', 'MODEM', 'PAGE', 'ECM', 'T.30', 'T30', 'HANG'];

function isReceptionError(string $error): bool
{
    $error = strtoupper($error);
    foreach (FAX_RECEPTION_ERRORS as $word) {
        if (str_contains($error, $word)) {
            return true;
        }
    }
    return false;
}

const SKYETEL_PENDING_STATES = ['SCHEDULED', 'QUEUED', 'PENDING', 'SENDING', 'IN_PROGRESS', 'INPROGRESS', 'PROCESSING', 'RETRY', 'RETRYING', 'RECEIVING', 'ACTIVE', 'DIALING'];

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
        default:
            if (!empty($fax['fax_skyetel_error']) && (int) $fax['fax_skyetel_retries_left'] > 0) {
                return ['Retrying', 'text-bg-warning'];
            }
            if (strtoupper((string) $fax['fax_skyetel_state']) === 'SCHEDULED' || empty($fax['fax_skyetel_id'])) {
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
    $error = trim((string) ($fax['fax_skyetel_error'] ?? ''));
    $detail = trim((string) ($fax['fax_skyetel_detail'] ?? ''));

    if ($fax['fax_status'] === 'failed') {
        return $error !== '' ? $error : ($detail !== '' ? $detail : 'No reason was given.');
    }
    if ($fax['fax_status'] === 'sending' && $error !== '') {
        $left = (int) ($fax['fax_skyetel_retries_left'] ?? 0);
        return $error . ($left > 0 ? ' (' . $left . ' more ' . ($left === 1 ? 'try' : 'tries') . ' left)' : '');
    }
    return null;
}

/** Our status for a Skyetel fax record */
function statusFromSkyetel(string $direction, array $rec): string
{
    $status = strtoupper(trim((string) ($rec['fax_status'] ?? '')));
    $state = strtoupper(trim((string) ($rec['delivery_state'] ?? '')));
    $error = trim((string) ($rec['fax_error'] ?? ''));
    $retries = isset($rec['retries_left']) && is_numeric($rec['retries_left']) ? (int) $rec['retries_left'] : null;

    // An incoming fax's own status says whether it came in. delivery_state is Skyetel passing it on to the
    // client's fax machine (fax ATA): when that fails - the machine or its fax box was off - the fax is still
    // here, just not printed (faxNotPrinted())
    if ($direction === 'in' && in_array($status, SKYETEL_OK_STATUSES, true)) {
        return 'received';
    }
    // Skyetel marks the whole fax FAILED when the fax machine can't be reached, though its pages came in
    if ($direction === 'in' && (int) ($rec['fax_pages'] ?? 0) > 0 && !isReceptionError($error)
        && (in_array($status, SKYETEL_FAILED_STATUSES, true) || in_array($state, SKYETEL_FAILED_STATUSES, true))) {
        return 'received';
    }
    if (in_array($status, SKYETEL_FAILED_STATUSES, true) || in_array($state, SKYETEL_FAILED_STATUSES, true)) {
        return 'failed';
    }
    if (in_array($status, SKYETEL_OK_STATUSES, true)) {
        // An outbound fax can report SUCCESS while still scheduled for delivery
        if ($direction === 'out' && in_array($state, SKYETEL_PENDING_STATES, true)) {
            return 'sending';
        }
        return $direction === 'in' ? 'received' : 'delivered';
    }
    if ($error !== '' && $retries !== null && $retries <= 0) {
        return 'failed';
    }
    return $direction === 'in' ? 'receiving' : 'sending';
}

function parseSkyetelTime(mixed $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    try {
        $value = (string) $value;
        if (ctype_digit($value)) {
            $dt = new DateTime('@' . $value);
        } else {
            $dt = new DateTime($value, new DateTimeZone((string) config('skyetel.timezone', 'UTC')));
        }
        $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
        return $dt->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return null;
    }
}

// ---------------------------------------------------------------- how long PDFs are kept (retention_days)

function retentionDays(): int
{
    return max(0, (int) config('retention_days', 0));
}

/** One line for lists, emails and the send page. Empty when faxes are kept forever. */
function retentionNotice(): string
{
    $days = retentionDays();
    if (!$days) {
        return '';
    }
    return 'Faxes are kept here for ' . $days . ' days. After that the fax stays in the list, but its document is removed, so download anything you need to keep.';
}

/** When this fax's stored PDF is due to be removed (timestamp), or null when it's kept */
function faxRemovalTime(array $fax): ?int
{
    $days = retentionDays();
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

/** May received faxes be attached to alert emails? Settings > Faxes for everyone, then each client. Never when they're encrypted. $row has the client's columns. */
function attachmentsAllowed(array $row): bool
{
    return config('allow_pdf_attachments') && ($row['client_allow_attachments'] ?? 1) && empty($row['client_encrypt_faxes']);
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
    if ($moved && val("SELECT 1 FROM faxes WHERE fax_number_id = ? AND fax_direction = 'out' AND fax_skyetel_detail LIKE 'Submitted by%ATA%' LIMIT 1", [$number['number_id']])) {
        noteFaxMachine($number);
    }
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

/**
 * Records and sends a fax. The PDF is moved into storage.
 * Returns ['fax_id' => int, 'error' => null|string]. Throws FaxRefused, before anything is recorded, when the client's
 * quota is used up, or when its faxes are encrypted and the key is missing.
 */
function sendFax(array $user, array $number, string $toDigits, string $pdfPath, int $pages, array $meta): array
{
    $faxId = withClientLock((int) $number['number_client_id'], function () use ($user, $number, $toDigits, $pages, $meta): int {
        checkQuota((int) $number['number_client_id'], $pages);
        checkFaxKey((int) $number['number_client_id']);
        q(
            "INSERT INTO faxes (fax_client_id, fax_number_id, fax_direction, fax_status, fax_from, fax_to, fax_recipient_name, fax_subject,
                fax_pages, fax_sent_by_user_id, fax_time, fax_created_at, fax_updated_at)
             VALUES (?, ?, 'out', 'sending', ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW())",
            [
                $number['number_client_id'], $number['number_id'], $number['number_digits'], $toDigits,
                ($meta['recipient_name'] ?? '') !== '' ? mb_substr($meta['recipient_name'], 0, 200) : null,
                ($meta['subject'] ?? '') !== '' ? mb_substr($meta['subject'], 0, 200) : null,
                $pages, $user['user_id'],
            ]
        );
        return lastId();
    });

    $file = storeFaxFile($faxId, $pdfPath);

    $desc = 'To ' . formatPhone($toDigits) . ' from ' . formatPhone($number['number_digits']) . ', ' . $pages . ' page' . ($pages === 1 ? '' : 's');

    try {
        $resp = (new Skyetel())->sendFax($number['number_digits'], $toDigits, openFaxPdf(['fax_id' => $faxId, 'fax_file' => $file]));
        q(
            'UPDATE faxes SET fax_skyetel_callid = ?, fax_skyetel_status = ?, fax_skyetel_detail = ?, fax_updated_at = NOW() WHERE fax_id = ?',
            [
                ($resp['callid'] ?? '') !== '' ? (string) $resp['callid'] : null,
                isset($resp['fax_status']) ? mb_substr((string) $resp['fax_status'], 0, 50) : null,
                isset($resp['fax_detail']) ? mb_substr((string) $resp['fax_detail'], 0, 500) : null,
                $faxId,
            ]
        );
        audit('fax_sent', $desc, $faxId, (int) $number['number_client_id']);
        return ['fax_id' => $faxId, 'error' => null];
    } catch (Throwable $e) {
        $msg = $e instanceof SkyetelException ? $e->getMessage() : 'Unexpected error: ' . $e->getMessage();
        q(
            "UPDATE faxes SET fax_status = 'failed', fax_skyetel_error = ?, fax_notified_at = NOW(), fax_updated_at = NOW() WHERE fax_id = ?",
            [mb_substr($msg, 0, 500), $faxId]
        );
        audit('fax_send_failed', $desc . ': ' . $msg, $faxId, (int) $number['number_client_id']);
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
    if (!faxFilePath($fax)) {
        if ($fax['fax_purged_at']) {
            return 'Its document was removed on ' . date('M j, Y', strtotime($fax['fax_purged_at'])) . ', so it can\'t be sent again. Send it as a new fax.';
        }
        if ($fax['fax_skyetel_id'] && (int) $fax['fax_download_attempts'] < 10 && in_array($fax['fax_status'], ['delivered', 'failed'], true)) {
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

// ---------------------------------------------------------------- syncing from Skyetel

/** Finds the fax we sent that a Skyetel record belongs to */
function matchLocalOutbound(string $callid, string $from, string $to): ?array
{
    if ($callid !== '') {
        $fax = one(
            "SELECT * FROM faxes WHERE fax_direction = 'out' AND fax_skyetel_id IS NULL AND fax_skyetel_callid = ? ORDER BY fax_id DESC LIMIT 1",
            [$callid]
        );
        if ($fax) {
            return $fax;
        }
    }
    // Fallback for when Skyetel gave no call id at send time
    return one(
        "SELECT * FROM faxes WHERE fax_direction = 'out' AND fax_skyetel_id IS NULL AND fax_skyetel_callid IS NULL
           AND fax_status = 'sending' AND fax_from = ? AND fax_to = ? AND fax_created_at > NOW() - INTERVAL 2 HOUR
         ORDER BY fax_id ASC LIMIT 1",
        [$from, $to]
    );
}

/**
 * Adds or updates our copy of one Skyetel fax record.
 * $quiet = imported without email alerts (first import).
 * Returns 'new', 'updated', 'same' or 'skip'.
 */
function syncSkyetelRecord(array $rec, bool $quiet = false): string
{
    $sid = (int) ($rec['id'] ?? 0);
    if ($sid <= 0) {
        return 'skip';
    }

    $callid = trim((string) ($rec['callid'] ?? ''));
    $from = normalizeNumber((string) ($rec['src_route'] ?? ''));
    $to = normalizeNumber((string) ($rec['dst_route'] ?? ''));
    $dirRaw = array_key_exists('direction', $rec) ? json_encode($rec['direction']) : null;
    $pages = isset($rec['fax_pages']) && is_numeric($rec['fax_pages']) ? (int) $rec['fax_pages'] : null;

    $fields = [
        'fax_skyetel_id' => $sid,
        'fax_skyetel_callid' => $callid !== '' ? mb_substr($callid, 0, 100) : null,
        'fax_skyetel_status' => isset($rec['fax_status']) ? mb_substr((string) $rec['fax_status'], 0, 50) : null,
        'fax_skyetel_state' => isset($rec['delivery_state']) ? mb_substr((string) $rec['delivery_state'], 0, 50) : null,
        'fax_skyetel_detail' => ($rec['fax_detail'] ?? '') !== '' ? mb_substr((string) $rec['fax_detail'], 0, 500) : null,
        'fax_skyetel_error' => ($rec['fax_error'] ?? '') !== '' ? mb_substr((string) $rec['fax_error'], 0, 500) : null,
        'fax_skyetel_retries_left' => isset($rec['retries_left']) && is_numeric($rec['retries_left']) ? (int) $rec['retries_left'] : null,
        'fax_skyetel_cost' => isset($rec['cost']) && is_numeric($rec['cost']) ? number_format((float) $rec['cost'], 4, '.', '') : null,
        'fax_skyetel_direction' => $dirRaw !== null ? mb_substr($dirRaw, 0, 10) : null,
    ];

    $fax = one('SELECT * FROM faxes WHERE fax_skyetel_id = ?', [$sid]);
    if (!$fax) {
        $fax = matchLocalOutbound($callid, $from, $to);
        if ($fax && $dirRaw !== null) {
            // Skyetel doesn't document which "direction" value means outbound, so learn it from our own sends
            setSetting('skyetel_direction_out', $dirRaw);
        }
    }

    if ($fax) {
        $fields['fax_status'] = statusFromSkyetel($fax['fax_direction'], $rec);
        // A fax machine's hand-off stays SCHEDULED at Skyetel for good; Not sent (hideAtaHandoffs) is ours to keep
        if ($fax['fax_status'] === 'failed' && $fields['fax_status'] === 'sending' && isMachineHandoff(['fax_skyetel_detail' => $rec['fax_detail'] ?? ''])) {
            $fields['fax_status'] = 'failed';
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

    // A fax we haven't seen: received, or sent some other way (Skyetel portal, email to fax)
    $fromNumber = numberByDigits($from);
    $toNumber = numberByDigits($to);
    if ($toNumber && !$fromNumber) {
        $direction = 'in';
    } elseif ($fromNumber && !$toNumber) {
        $direction = 'out';
    } else {
        $learned = setting('skyetel_direction_out');
        $direction = ($learned !== null && $dirRaw !== null && $dirRaw === $learned) ? 'out' : 'in';
    }
    $number = $direction === 'in' ? $toNumber : $fromNumber;

    $time = parseSkyetelTime($rec['start_time'] ?? null) ?? parseSkyetelTime($rec['insert_time'] ?? null) ?? now();
    $stale = strtotime($time) < time() - 86400;

    $fields['fax_status'] = statusFromSkyetel($direction, $rec);
    $fields += [
        'fax_client_id' => $number['number_client_id'] ?? null,
        'fax_number_id' => $number['number_id'] ?? null,
        'fax_direction' => $direction,
        'fax_from' => mb_substr($from, 0, 20),
        'fax_to' => mb_substr($to, 0, 20),
        'fax_pages' => $pages,
        'fax_via_machine' => $direction === 'out' && isMachineHandoff(['fax_skyetel_detail' => $rec['fax_detail'] ?? '']) ? 1 : 0,
        'fax_time' => $time,
        'fax_notified_at' => ($quiet || $stale) ? now() : null,
        'fax_created_at' => now(),
        'fax_updated_at' => now(),
    ];

    $cols = implode(', ', array_keys($fields));
    q("INSERT INTO faxes ($cols) VALUES (" . placeholders($fields) . ')', array_values($fields));
    if ($number && $fields['fax_via_machine'] && str_contains((string) $fields['fax_skyetel_detail'], 'ATA')) {
        noteFaxMachine($number);
    }
    return 'new';
}
