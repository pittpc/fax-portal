<?php
/*
 * Plain-language help for faxes that didn't go as planned: what happened, and what to do next.
 * Used on the fax page, as hover text in the lists, in failed-fax emails and on the dashboard.
 * Providers don't agree on error texts (and Skyetel doesn't document its own), so the cause is worked out from keywords.
 * Clients don't have to know which carrier the MSP uses: everything here calls it "the fax service", and any
 * text that comes from a provider goes through carrierless(). Only admins see its own words.
 */

// A fax machine's hand-off with no delivery record after this long is marked Not sent.
// Skyetel normally starts the delivery within seconds.
const MACHINE_HANDOFF_TIMEOUT_MINUTES = 15;

/** Skyetel's record of a fax machine handing a fax over to it (see hideAtaHandoffs()) */
function isMachineHandoff(array $fax): bool
{
    return $fax['fax_provider'] === 'skyetel' && str_starts_with((string) ($fax['fax_remote_detail'] ?? ''), 'Submitted by');
}

/** The same in SQL, on faxes aliased $alias. Never null, so NOT works on it. */
function handoffSql(string $alias = 'f'): string
{
    return "($alias.fax_provider = 'skyetel' AND COALESCE($alias.fax_remote_detail, '') LIKE 'Submitted by%')";
}

/** How a sent fax left: 'portal', 'machine' (fax machine through Skyetel's fax ATA) or 'other' (the provider's portal, email) */
function faxSource(array $fax): string
{
    if (!empty($fax['fax_sent_by_user_id'])) {
        return 'portal';
    }
    return !empty($fax['fax_via_machine']) || isMachineHandoff($fax) ? 'machine' : 'other';
}

/** "Sent by" for faxes nobody sent from the portal */
function faxSourceLabel(array $fax): string
{
    return faxSource($fax) === 'machine' ? 'Fax machine' : 'Outside the portal';
}

/** True when a fax machine is connected to this number through a fax ATA (Admin > Fax numbers) */
function numberHasMachine(mixed $numberId): bool
{
    static $with = null;
    if ($with === null) {
        $with = schemaAtLeast(5) ? array_flip(array_column(all('SELECT number_id FROM fax_numbers WHERE number_has_machine = 1'), 'number_id')) : [];
    }
    return $numberId && isset($with[(int) $numberId]);
}

/**
 * A received fax that couldn't be passed on to the client's fax machine (it was off or disconnected).
 * Only Skyetel's fax ATAs report this, in delivery_state, and it only matters on numbers with a fax machine: on the rest there's nothing to pass it on to, so the portal is where it's read.
 */
function faxNotPrinted(array $fax): bool
{
    return $fax['fax_provider'] === 'skyetel' && $fax['fax_direction'] === 'in' && $fax['fax_status'] === 'received'
        && (in_array(strtoupper(trim((string) ($fax['fax_remote_state'] ?? ''))), SKYETEL_FAILED_STATUSES, true)
            || in_array(strtoupper(trim((string) ($fax['fax_remote_status'] ?? ''))), SKYETEL_FAILED_STATUSES, true))
        && numberHasMachine($fax['fax_number_id'] ?? null);
}

/** SQL for "this fax couldn't be passed on to the fax machine", on faxes aliased $alias (the number's own row is checked separately) */
function faxNotPrintedSql(string $alias = 'f'): string
{
    $failed = "('" . implode("', '", SKYETEL_FAILED_STATUSES) . "')";
    return "$alias.fax_provider = 'skyetel' AND $alias.fax_direction = 'in' AND $alias.fax_status = 'received' AND (UPPER($alias.fax_remote_state) IN $failed OR UPPER($alias.fax_remote_status) IN $failed)";
}

/** SQL for "fax $later came in on the same number after fax $fax, and was printed". Same-second faxes go by arrival order. */
function faxPrintedAfterSql(string $later, string $fax): string
{
    $ok = "('" . implode("', '", SKYETEL_OK_STATUSES) . "')";
    $failed = "('" . implode("', '", SKYETEL_FAILED_STATUSES) . "')";
    return "$later.fax_number_id = $fax.fax_number_id AND $later.fax_direction = 'in' AND $later.fax_status = 'received'
        AND UPPER($later.fax_remote_state) IN $ok AND UPPER(COALESCE($later.fax_remote_status, '')) NOT IN $failed
        AND ($later.fax_time > $fax.fax_time OR ($later.fax_time = $fax.fax_time AND $later.fax_id > $fax.fax_id))";
}

/**
 * Fax machines that have stopped printing: numbers with a fax machine where faxes in the last 24 hours couldn't
 * be passed on to it, with none printed after them. [number_id => client, number, 'n' faxes, 'since' the first,
 * 'latest' the last] for the faxes in $scopeSql.
 */
function faxMachinesNotPrinting(string $scopeSql = '1=1', array $scopeParams = []): array
{
    if (!schemaAtLeast(5)) {
        return [];
    }
    $out = [];
    foreach (all(
        "SELECT n.number_id, n.number_digits, n.number_label, n.number_machine_alerted_at, c.client_id, c.client_name,
            COUNT(*) AS n, MIN(f.fax_time) AS since, MAX(f.fax_time) AS latest, MAX(f.fax_created_at) AS latest_seen
         FROM faxes f
         JOIN fax_numbers n ON n.number_id = f.fax_number_id AND n.number_has_machine = 1
         JOIN clients c ON c.client_id = f.fax_client_id AND c.client_archived_at IS NULL
         WHERE " . faxNotPrintedSql('f') . " AND f.fax_deleted_at IS NULL AND f.fax_time >= NOW() - INTERVAL 24 HOUR AND $scopeSql
           AND NOT EXISTS (SELECT 1 FROM faxes o WHERE " . faxPrintedAfterSql('o', 'f') . ")
         GROUP BY n.number_id, n.number_digits, n.number_label, n.number_machine_alerted_at, c.client_id, c.client_name
         ORDER BY c.client_name, n.number_digits",
        $scopeParams
    ) as $r) {
        $out[(int) $r['number_id']] = $r;
    }
    return $out;
}

/** "(412) 555-0101 (Front office)" */
function numberText(array $number): string
{
    return formatPhone($number['number_digits']) . (!empty($number['number_label']) ? ' (' . $number['number_label'] . ')' : '');
}

/** A machine fax Skyetel took but never sent on */
function faxNotSent(array $fax): bool
{
    return $fax['fax_direction'] === 'out' && $fax['fax_status'] === 'failed' && isMachineHandoff($fax);
}

/** "call Example IT at 412-555-1234 or email support@example.com" */
function supportContact(): string
{
    $who = (string) config('company_name');
    $phone = trim((string) config('support_phone', ''));
    $email = trim((string) config('support_email', ''));
    if ($phone && $email) {
        return 'call ' . $who . ' at ' . $phone . ' or email ' . $email;
    }
    if ($phone) {
        return 'call ' . $who . ' at ' . $phone;
    }
    if ($email) {
        return 'email ' . $who . ' at ' . $email;
    }
    return 'contact ' . $who;
}

/** "at 3:00 PM" today, "on Dec 3 at 3:00 PM" otherwise */
function whenText(?string $dt): string
{
    $ts = strtotime((string) $dt);
    if (!$ts) {
        return '';
    }
    return date('Y-m-d', $ts) === date('Y-m-d') ? 'at ' . date('g:i A', $ts) : 'on ' . date('M j', $ts) . ' at ' . date('g:i A', $ts);
}

/** Text from a provider (an error, a reason) made fit for clients: no carrier is named */
function carrierless(string $text): string
{
    $text = preg_replace('/\s*\(Admin >[^)]*\)/', '', $text);
    foreach (faxProviders() as $key => $provider) {
        $name = '(?:' . preg_quote($provider->name(), '/') . '|' . preg_quote($key, '/') . ')';
        $text = preg_replace("/\b(your|our|a|the)\s+$name\b/i", '$1 fax service', $text);
        $text = preg_replace("/\b$name(?:'s)?\s+portal\b/i", 'the fax service', $text);
        $text = preg_replace("/\b$name's\b/i", "the fax service's", $text);
        $text = preg_replace("/\b$name\b/i", 'the fax service', $text);
    }
    return preg_replace_callback('/(^|[.!?:]\s+)the fax service/', fn ($m) => $m[1] . 'The fax service', $text);
}

/** What went wrong, from the provider's error and detail text */
function faxCause(array $fax): string
{
    $error = (string) ($fax['fax_remote_error'] ?? '');
    if (str_contains($error, ' never reported on this fax')) {
        return 'lost';
    }
    $text = ' ' . strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', ' ', $error . ' ' . ($fax['fax_remote_detail'] ?? '')))) . ' ';
    $has = function (array $words) use ($text): bool {
        foreach ($words as $w) {
            if (str_contains($text, $w)) {
                return true;
            }
        }
        return false;
    };
    return match (true) {
        $has(['BUSY']) => 'busy',
        $has(['UNALLOCATED', 'INVALID NUMBER', 'INVALID NUMBER FORMAT', 'NOT IN SERVICE', 'NO ROUTE', 'UNASSIGNED NUMBER', 'NUMBER CHANGED']) => 'number',
        $has(['REJECT', 'DECLINE', 'BLOCKED', 'FORBIDDEN', 'NOT ALLOWED']) => 'rejected',
        $has(['ANSWER', 'NO USER RESPONSE', 'NO RESPONSE', 'TIMEOUT', 'TIMED OUT', 'NOT A FAX', 'VOICE', 'NO FAX']) => 'noanswer',
        $has(['COMPATIB', 'RESOLUTION', 'TRAINING', 'NEGOTIAT', ' ECM ', 'MODEM', 'PAGE', 'DOCUMENT']) => 'pages',
        $has(['HANGUP', 'HANG UP', 'DROP', 'DISCONNECT', 'PREMATURE', ' DCN ', 'INTERRUPT', 'LOST', 'CALL ENDED']) => 'dropped',
        $has(['NETWORK', 'CONGESTION', 'TEMPORARY', 'OUT OF ORDER', 'UNAVAILABLE', 'TIMER EXPIRE', 'CIRCUIT', 'CHANNEL']) => 'network',
        default => 'unknown',
    };
}

/**
 * Help for a fax that needs it, or null when all is well.
 *   tone   danger | warning | info | secondary
 *   title  short heading
 *   what   what happened, in plain words
 *   steps  what to do next, in order (**bold** allowed)
 *   short  one or two sentences for hover text and emails' subject lines
 *   link   [href, label] to follow, or null
 *   raw    the provider's own words, for admins, and says: whose they are
 * $resendBlocker: why Send again isn't available here (faxResendBlocker()), or null when it is.
 */
function faxHelp(array $fax, ?string $resendBlocker = null): ?array
{
    $out = $fax['fax_direction'] === 'out';
    $status = $fax['fax_status'];
    $to = formatPhone($fax['fax_to']);
    $from = formatPhone($fax['fax_from']);
    $raw = trim(implode(' / ', array_filter([(string) ($fax['fax_remote_error'] ?? ''), (string) ($fax['fax_remote_detail'] ?? '')])), ' /');
    $help = fn (string $tone, string $title, string $what, array $steps, string $short, ?array $link = null) =>
        ['tone' => $tone, 'title' => $title, 'what' => $what, 'steps' => array_values(array_filter($steps)), 'short' => $short, 'link' => $link, 'raw' => $raw, 'says' => $fax['fax_provider'] ?? ''];

    // ---- Received
    if (!$out) {
        if ($status === 'failed') {
            return $help(
                'warning',
                'A fax didn\'t come through',
                'Someone at ' . $from . ' tried to fax you ' . whenText($fax['fax_time']) . ', but the fax didn\'t come through completely.',
                [
                    'If you were expecting a fax from ' . $from . ', ask them to send it again.',
                    'If their faxes keep failing, ask them to send at a slower speed (14,400 or lower), or to email it instead.',
                    'If faxes from different senders aren\'t coming through, ' . supportContact() . '.',
                ],
                'Someone tried to fax you, but it didn\'t come through. Ask them to send it again.'
            );
        }
        if ($status === 'received' && empty($fax['fax_file']) && empty($fax['fax_purged_at']) && (int) $fax['fax_download_attempts'] >= 10) {
            return $help(
                'danger',
                'The pages couldn\'t be fetched',
                'This fax reached the fax service, but its pages couldn\'t be downloaded here.',
                [
                    ucfirst(supportContact()) . '. The pages can usually still be fetched.',
                    'Or ask the sender (' . $from . ') to fax it again.',
                ],
                'The fax arrived, but its pages couldn\'t be downloaded. Contact support or ask the sender to fax it again.'
            );
        }
        if (faxNotPrinted($fax)) {
            return $help(
                'info',
                'Not printed on your fax machine',
                'This fax came in fine, but it couldn\'t be passed on to your fax machine, so it didn\'t print there. '
                    . 'Nothing is lost: you can view, print or download it here.',
                [
                    'If several faxes show this, the fax machine or its fax box was probably off or disconnected. '
                        . 'Restart the fax box: unplug its power for 30 seconds, plug it back in, and wait about 2 minutes for its lights to settle. Then restart the fax machine.',
                    'Faxes that come in while it\'s off are kept here and marked **New**, so check here for any you missed.',
                    'If it keeps happening, ' . supportContact() . '.',
                ],
                'Came in fine, but your fax machine didn\'t print it.',
                ['/help.php#not-printed', 'More help with this']
            );
        }
        return null;
    }

    // ---- Sent
    $source = faxSource($fax);
    $machine = $source === 'machine';

    if (!empty($fax['fax_resent_fax_id']) && $status === 'failed') {
        return $help(
            'secondary',
            'Sent again',
            'This fax didn\'t go through the first time, so it was sent again from the portal.',
            [],
            'This fax was sent again from the portal.',
            ['/fax.php?id=' . (int) $fax['fax_resent_fax_id'], 'Open the fax that was sent again']
        );
    }

    if ($status === 'waiting') {
        return empty($fax['fax_send_tries']) ? null : $help(
            'warning',
            'Waiting to try again',
            'The fax service couldn\'t be reached, so this fax hasn\'t gone out yet. It\'s tried again every few minutes. The next try is ' . sendAtText($fax['fax_time']) . '.',
            ['There\'s nothing you need to do. You get an email when it\'s delivered, or if it can\'t be sent.'],
            'The fax service couldn\'t be reached. It\'s tried again every few minutes.'
        );
    }

    // How to send it again, worded for where it came from and whether Send again works here
    $copyComing = $resendBlocker !== null && str_starts_with($resendBlocker, 'Still getting a copy');
    $resend = match (true) {
        $resendBlocker === null && $machine => 'Send it again with the **Send again** button. It uses the copy from your fax machine, so there\'s no need to go back to the machine.',
        $resendBlocker === null => 'Send it again with the **Send again** button.',
        $copyComing => 'A copy of this fax is on its way from the fax service. In a few minutes you can send it again with the **Send again** button.',
        $machine => 'Send it again from the fax machine, or scan it and send it from **Send a fax**.',
        default => 'Send it again from **Send a fax**.',
    };
    $then = fn (string $prefix) => $prefix . lcfirst($resend);

    if (faxNotSent($fax)) {
        return $help(
            'danger',
            'This fax was never sent',
            'Your fax machine handed this fax to our fax service ' . whenText($fax['fax_time']) . ', but it was never sent on to ' . $to . '. '
                . 'If the machine printed a confirmation, that only means the fax service took the fax, not that it was delivered.',
            [
                $resend,
                'The problem was after the fax left your office, so restarting the fax machine or its fax box won\'t help with this one.',
                'If faxes from the machine are marked **Not sent** more than once, ' . supportContact() . ' so we can look into it.',
            ],
            'The fax service took this fax from your fax machine but never sent it on. Open it to send it again.'
        );
    }

    if ($status === 'failed') {
        $cause = faxCause($fax);
        $reason = trim((string) ($fax['fax_remote_error'] ?: $fax['fax_remote_detail']));
        [$what, $short, $steps] = match ($cause) {
            'busy' => [
                'The other fax line was busy every time we tried.',
                'The other line was busy.',
                [$then('Wait a few minutes, then '), 'If it\'s still busy, call them to check their fax line is free.'],
            ],
            'noanswer' => [
                'Nothing answered, or a person or voicemail picked up instead of a fax machine.',
                'No fax machine answered.',
                ['Check that ' . $to . ' is their fax number, not their phone number.', 'Not sure? Call it from a phone. A fax line answers with high-pitched tones.', $resend],
            ],
            'number' => [
                $to . ' isn\'t a working number.',
                'The number isn\'t in service.',
                ['Check the fax number with the recipient.', !empty($fax['fax_file']) ? 'Then use **Forward** to send the same pages to the right number.' : 'Then send it to the right number from **Send a fax**.'],
            ],
            'rejected' => [
                'The other side refused the call. Some offices block calls from numbers they don\'t know.',
                'The other side refused the call.',
                ['Call the recipient and ask them to accept faxes from ' . $from . '.', $then('Then ')],
            ],
            'pages' => [
                'The fax machines connected, but the pages didn\'t get through. The receiving machine may be out of paper or having trouble.',
                'The pages didn\'t get through.',
                [$resend . ' It often works on the second try.', 'If it fails again, call the recipient to check their fax machine.'],
            ],
            'dropped' => [
                'The call dropped before the whole fax got through.',
                'The call dropped partway through.',
                [$resend . ' This is usually a one-off.', 'If it keeps failing on this number, call the recipient to check their fax machine.'],
            ],
            'network' => [
                'A phone network problem stopped the call. It wasn\'t anything on your side.',
                'A phone network problem stopped the call.',
                [$then('Wait a few minutes, then ')],
            ],
            'lost' => [
                'The portal handed this fax to the fax service, but never heard back on it. It may or may not have reached them.',
                'There was no report on whether this fax went through.',
                ['Ask the recipient whether it arrived before sending it again, so they don\'t get it twice.', $then('If it didn\'t, ')],
            ],
            default => [
                'The fax didn\'t go through.' . ($reason !== '' ? ' The reason given: "' . carrierless($reason) . '".' : ''),
                'It didn\'t go through' . ($reason !== '' ? ' ("' . carrierless($reason) . '").' : '.'),
                [$resend],
            ],
        };
        if ($machine) {
            $what .= ' Your fax machine can\'t tell when this happens, because it hands faxes to our fax service and prints its own confirmation. Check here for the real result.';
        }
        $steps[] = 'If faxes keep failing, ' . supportContact() . '.';
        return $help('danger', 'This fax didn\'t go through', $what, $steps, $short . ' Open it to see what to do.');
    }

    if ($status === 'sending') {
        $left = (int) ($fax['fax_remote_retries_left'] ?? 0);
        if (!empty($fax['fax_remote_error']) && $left > 0) {
            $why = rtrim(match (faxCause($fax)) {
                'busy' => 'the line was busy',
                'noanswer' => 'no fax machine answered',
                'dropped' => 'the call dropped',
                'pages' => 'the pages didn\'t get through',
                'network' => 'of a phone network problem',
                default => 'of a problem (' . carrierless((string) $fax['fax_remote_error']) . ')',
            });
            return $help(
                'warning',
                'Trying again',
                'The last try didn\'t go through because ' . $why . '. It\'s tried again automatically, ' . $left . ' more ' . ($left === 1 ? 'time' : 'times') . '.',
                ['Nothing to do yet. This page shows the result once it\'s delivered, or once the retries run out.'],
                'Didn\'t go through yet because ' . $why . '. It\'s tried again automatically, ' . $left . ' more ' . ($left === 1 ? 'time' : 'times') . '.'
            );
        }
        if (!isMachineHandoff($fax) && strtotime((string) $fax['fax_time']) < time() - 1800) {
            return $help(
                'warning',
                'Taking longer than usual',
                'This fax hasn\'t started sending yet. Faxes normally start within a minute or two.',
                [
                    'Give it a little longer. Don\'t send it again yet, or they may get it twice.',
                    'If it\'s still waiting an hour after it was sent, ' . supportContact() . '.',
                ],
                'This fax hasn\'t started sending yet.'
            );
        }
    }
    return null;
}

/** **bold** in help text, everything else escaped */
function helpText(string $text): string
{
    return preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', e($text));
}

/** The help box for the fax page */
function faxHelpBox(array $help, bool $admin): string
{
    $icon = match ($help['tone']) {
        'danger' => 'bi-x-octagon',
        'warning' => 'bi-exclamation-triangle',
        'secondary' => 'bi-arrow-repeat',
        default => 'bi-info-circle',
    };
    $html = '<div class="alert theme-' . e($help['tone']) . ' fax-help" role="status"><div class="d-flex gap-5">'
        . '<i class="bi ' . $icon . ' fs-xl lh-1"></i><div class="flex-grow-1">'
        . '<div class="fw-semibold mb-1">' . e($help['title']) . '</div>'
        . '<p class="mb-3">' . helpText($help['what']) . '</p>';
    if ($help['steps']) {
        $html .= '<div class="small fw-semibold text-uppercase opacity-75 mb-1">What to do</div><ol class="mb-3 ps-5">';
        foreach ($help['steps'] as $s) {
            $html .= '<li>' . helpText($s) . '</li>';
        }
        $html .= '</ol>';
    }
    if ($help['link']) {
        $html .= '<a class="alert-link" href="' . e($help['link'][0]) . '">' . e($help['link'][1]) . '</a>';
    } elseif ($help['steps']) {
        $html .= '<a class="small alert-link" href="/help.php">More help with faxes</a>';
    }
    if ($admin && $help['raw'] !== '') {
        $html .= '<div class="small mt-3 opacity-75">' . e(faxProviderName($help['says'])) . ' said: ' . e($help['raw']) . '</div>';
    }
    return $html . '</div></div></div>';
}
