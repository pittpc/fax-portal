<?php
/*
 * Skyetel as a fax provider: reads its fax list every minute, works out what each record means, and tidies up the
 * records its fax ATAs make. The API itself is in skyetel_api.php.
 */

require_once __DIR__ . '/skyetel_api.php';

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

class SkyetelProvider extends FaxProvider
{
    public function name(): string
    {
        return 'Skyetel';
    }

    public function configured(): bool
    {
        return $this->api()->configured();
    }

    /** Made fresh each time, so it always has the settings as they are now */
    private function api(): Skyetel
    {
        return new Skyetel();
    }

    public function settings(): array
    {
        $zones = array_combine(timezone_identifiers_list(), timezone_identifiers_list());
        return ['icon' => 'bi-cloud', 'fields' => [
            'skyetel.sid' => ['label' => 'API SID', 'type' => 'text', 'required' => true, 'max' => 200, 'icon' => 'bi-key',
                'help' => 'Skyetel Portal > Settings > API Keys.'],
            'skyetel.secret' => ['label' => 'API secret', 'type' => 'secret', 'icon' => 'bi-shield-lock'],
            'skyetel.number_format' => ['label' => 'Number format', 'type' => 'select', 'icon' => 'bi-123', 'required' => true,
                'options' => ['11' => '14125551234 (11 digits)', '10' => '4125551234 (10 digits)', 'e164' => '+14125551234 (E.164)'],
                'help' => 'How fax numbers are sent to Skyetel. Change it if sending fails over the number.'],
            'skyetel.timezone' => ['label' => 'Time zone of Skyetel\'s times', 'type' => 'select', 'options' => $zones, 'required' => true, 'icon' => 'bi-clock',
                'help' => 'Used when Skyetel returns a time without an offset. If fax times are off by hours, change this.'],
            'skyetel.base_url' => ['label' => 'API address', 'type' => 'url', 'required' => true, 'icon' => 'bi-link-45deg',
                'help' => 'Leave as https://api.skyetel.com/v1 unless you are testing.'],
            'initial_import_pages' => ['label' => 'First import', 'type' => 'int', 'min' => 1, 'max' => 50, 'suffix' => 'pages of 100 faxes', 'icon' => 'bi-download',
                'help' => 'How much fax history the very first check brings in from Skyetel (no email alerts for it).'],
        ]];
    }

    public function test(): string
    {
        $faxes = $this->api()->listFaxes(5, 0);
        $numbers = $this->numbers();
        return count($numbers) . ' numbers on the account, ' . count(array_filter($numbers, fn ($n) => $n['fax'])) . ' routed to Skyetel fax. Latest fax id: ' . ($faxes[0]['id'] ?? 'none') . '.';
    }

    public function send(string $fromDigits, string $toDigits, string $pdfPath): array
    {
        $resp = $this->api()->sendFax($fromDigits, $toDigits, $pdfPath);
        return ['id' => null, 'callid' => $resp['callid'] ?? null, 'status' => $resp['fax_status'] ?? null, 'detail' => $resp['fax_detail'] ?? null];
    }

    public function download(string $remoteId, string $dest): void
    {
        $this->api()->downloadFax((int) $remoteId, $dest);
    }

    public function find(string $remoteId): ?array
    {
        foreach ($this->api()->listFaxes(5, 0, null, ['id' => (int) $remoteId]) as $rec) {
            if ((string) ($rec['id'] ?? '') === $remoteId) {
                return $rec;
            }
        }
        return null;
    }

    public function numbers(): array
    {
        $on = fn (mixed $flag): bool => !empty($flag) && $flag !== '0';
        return array_map(fn (array $n) => [
            'id' => (string) ($n['id'] ?? ''),
            'digits' => normalizeNumber((string) ($n['number'] ?? '')),
            'note' => (string) ($n['note'] ?? ''),
            'fax' => $on($n['vfax_enabled'] ?? null),
            'elsewhere' => $on($n['vfax_external_enabled'] ?? null) ? 'mFax by Documo' : '',
        ], $this->api()->listPhoneNumbers());
    }

    public function turnOnFax(string $numberId): void
    {
        $this->api()->enableFax((int) $numberId);
    }

    public function facts(): array
    {
        return [
            'Newest Skyetel fax id seen' => (string) setting('poll_max_id', 'none'),
            '"direction" value for sent faxes' => (string) setting('skyetel_direction_out', 'not learned yet (send a fax)'),
        ];
    }

    public function notice(): ?string
    {
        return setting('poll_order') === 'ascending'
            ? 'Skyetel ignored the newest-first sort, so each check reads every page (up to 50 pages of 100). Fine for normal volumes, but checks will slow down as the fax history grows.'
            : null;
    }

    public function poll(): array
    {
        $api = $this->api();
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
                $result = saveFaxRecord('skyetel', $this->read($rec), $initial);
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
        foreach (faxesToRecheck('skyetel') as $row) {
            if (isset($seen[(int) $row['fax_remote_id']])) {
                continue;
            }
            $rec = $this->find($row['fax_remote_id']);
            if ($rec && saveFaxRecord('skyetel', $this->read($rec)) === 'updated') {
                $counts['updated']++;
            }
            q('UPDATE faxes SET fax_updated_at = NOW() WHERE fax_id = ?', [$row['fax_id']]);
        }

        return $counts;
    }

    public function read(array $rec): array
    {
        $handoff = isMachineHandoff(['fax_provider' => 'skyetel', 'fax_remote_detail' => $rec['fax_detail'] ?? '']);
        return [
            'id' => (int) ($rec['id'] ?? 0) > 0 ? (string) (int) $rec['id'] : '',
            'callid' => trim((string) ($rec['callid'] ?? '')),
            'from' => normalizeNumber((string) ($rec['src_route'] ?? '')),
            'to' => normalizeNumber((string) ($rec['dst_route'] ?? '')),
            // Skyetel doesn't document which "direction" value means outbound: saveFaxRecord() learns it from our own sends
            'direction' => null,
            'direction_word' => array_key_exists('direction', $rec) ? json_encode($rec['direction']) : null,
            'status' => fn (string $direction): string => statusFromSkyetel($direction, $rec),
            'pages' => isset($rec['fax_pages']) && is_numeric($rec['fax_pages']) ? (int) $rec['fax_pages'] : null,
            'time' => parseSkyetelTime($rec['start_time'] ?? null) ?? parseSkyetelTime($rec['insert_time'] ?? null),
            'cost' => $rec['cost'] ?? null,
            'remote_status' => $rec['fax_status'] ?? null,
            'remote_state' => $rec['delivery_state'] ?? null,
            'detail' => $rec['fax_detail'] ?? null,
            'error' => $rec['fax_error'] ?? null,
            'retries_left' => $rec['retries_left'] ?? null,
            'via_machine' => $handoff,
            'has_machine' => $handoff && str_contains((string) $rec['fax_detail'], 'ATA'),
        ];
    }

    public function tidy(): array
    {
        $recovered = recoverIncomingFaxes();
        $merged = hideAtaHandoffs();
        $unsent = markUnsentHandoffs();
        return array_values(array_filter([
            $recovered ? $recovered . ' incoming fax' . ($recovered === 1 ? '' : 'es') . ' recovered (came in, not printed)' : '',
            $merged ? $merged . ' fax machine hand-off' . ($merged === 1 ? '' : 's') . ' merged' : '',
            $unsent ? $unsent . ' fax machine fax' . ($unsent === 1 ? '' : 'es') . ' not sent on by Skyetel' : '',
        ]));
    }
}

// ---------------------------------------------------------------- what its records mean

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

/**
 * Incoming faxes stored as Not received that came in after all - Skyetel marks the whole fax FAILED when the
 * fax machine can't be reached - worked out again from what's stored (statusFromSkyetel()), so their PDFs are
 * fetched. Within the keep-for period only; their alerts were already handled, so no emails go out for them.
 */
function recoverIncomingFaxes(): int
{
    $n = 0;
    foreach (all(
        "SELECT fax_id, fax_remote_status, fax_remote_state, fax_remote_error, fax_remote_retries_left, fax_pages
         FROM faxes LEFT JOIN clients c ON c.client_id = fax_client_id
         WHERE fax_provider = 'skyetel' AND fax_direction = 'in' AND fax_status = 'failed' AND fax_pages > 0 AND fax_deleted_at IS NULL AND fax_purged_at IS NULL
           AND (" . retentionSql() . ' = 0 OR fax_time >= NOW() - INTERVAL ' . retentionSql() . ' DAY)'
    ) as $f) {
        $rec = ['fax_status' => $f['fax_remote_status'], 'delivery_state' => $f['fax_remote_state'], 'fax_error' => $f['fax_remote_error'],
            'retries_left' => $f['fax_remote_retries_left'], 'fax_pages' => $f['fax_pages']];
        if (statusFromSkyetel('in', $rec) === 'received') {
            q("UPDATE faxes SET fax_status = 'received', fax_download_attempts = 0, fax_download_error = NULL, fax_updated_at = NOW() WHERE fax_id = ?", [$f['fax_id']]);
            $n++;
        }
    }
    return $n;
}

// ---------------------------------------------------------------- fax machine hand-offs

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
            AND d.fax_provider = 'skyetel' AND NOT " . handoffSql('d') . "
            AND d.fax_from = h.fax_from AND d.fax_to = h.fax_to
            AND (d.fax_pages = h.fax_pages OR d.fax_pages IS NULL OR h.fax_pages IS NULL)
            AND CAST(d.fax_remote_id AS UNSIGNED) > CAST(h.fax_remote_id AS UNSIGNED)
            AND d.fax_time BETWEEN h.fax_time AND h.fax_time + INTERVAL 30 MINUTE
         WHERE h.fax_direction = 'out' AND h.fax_sent_by_user_id IS NULL AND h.fax_deleted_at IS NULL
           AND " . handoffSql('h')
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
           AND " . handoffSql('faxes') . " AND fax_time < NOW() - INTERVAL " . MACHINE_HANDOFF_TIMEOUT_MINUTES . ' MINUTE'
    )->rowCount();
}
