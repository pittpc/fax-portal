<?php
/*
 * Email alerts for things that went wrong and nobody would otherwise hear about:
 *   - a fax machine that stopped printing (its fax box is off): the global admins and the office
 *   - a fax to the office that didn't come through: the office
 *   - a fax from the fax machine (or sent some other way outside the portal) that failed: the office
 * Office users choose these with user_notify_problems, on the numbers they can see. Emails to the office
 * never name the carrier; the ones to global admins do.
 */

// The sender's machine usually tries again by itself, so a failed incoming fax waits this long before the office is told
const MISSED_FAX_WAIT_MINUTES = 15;

/** Where the MSP's own alerts go: global admins who want them, plus the shared address in Settings (a helpdesk, for example) */
function adminAlertAddresses(): array
{
    $to = array_column(all(
        "SELECT user_email FROM users WHERE user_role = 'admin' AND user_notify_problems = 1 AND user_disabled_at IS NULL AND user_password_hash IS NOT NULL"
    ), 'user_email');
    $shared = trim((string) config('alerts_email', ''));
    if ($shared !== '') {
        $to[] = $shared;
    }
    return array_values(array_unique(array_map('mb_strtolower', $to)));
}

/** "What to do" list for emails (**bold** allowed) */
function emailSteps(array $steps): string
{
    return '<p style="margin:16px 0 4px;font-weight:600">What to do</p><ol style="margin:0;padding-left:20px">'
        . implode('', array_map(fn ($s) => '<li style="margin:4px 0">' . helpText($s) . '</li>', $steps)) . '</ol>';
}

/**
 * Does this client keep names, fax numbers and subjects out of emails and notifications (Admin > Clients)? People then get
 * the same ones, which only say something happened and link to the portal. Anything new that's sent about a fax has to ask this.
 */
function privateAlerts(mixed $clientId): bool
{
    static $private = null;
    $private ??= array_column(all('SELECT client_id FROM clients WHERE client_private_alerts = 1'), 'client_id', 'client_id');
    return isset($private[(int) $clientId]);
}

function emailSmallPrint(string $text): string
{
    return '<p style="color:#666;font-size:13px">' . e($text) . '</p>';
}

// ---------------------------------------------------------------- fax machines that stop printing

/**
 * Emails the global admins and the office when a fax machine stops printing: after the first fax that couldn't be passed on
 * to it, then once a day while more keep coming in. The admins also hear when it prints again.
 */
function alertFaxMachines(): string
{
    $down = faxMachinesNotPrinting();
    $told = 0;
    foreach ($down as $id => $m) {
        $last = $m['number_machine_alerted_at'] ? strtotime($m['number_machine_alerted_at']) : 0;
        if ($last && ($last > time() - 86400 || strtotime($m['latest_seen']) <= $last)) {
            continue;
        }
        q('UPDATE fax_numbers SET number_machine_alerted_at = NOW() WHERE number_id = ?', [$id]);
        emailMachineNotPrinting($m);
        $told++;
    }

    $back = 0;
    foreach (all(
        'SELECT n.*, c.client_name, c.client_archived_at FROM fax_numbers n JOIN clients c ON c.client_id = n.number_client_id
         WHERE n.number_machine_alerted_at IS NOT NULL'
    ) as $n) {
        if (isset($down[(int) $n['number_id']])) {
            continue;
        }
        $watched = $n['number_has_machine'] && !$n['client_archived_at'];
        // No faxes for a day isn't "printing again": only a printed fax after the last one that wasn't is
        $printed = $watched ? val(
            'SELECT o.fax_time FROM faxes f JOIN faxes o ON ' . faxPrintedAfterSql('o', 'f') . '
             WHERE f.fax_id = (SELECT l.fax_id FROM faxes l WHERE l.fax_number_id = ? AND ' . faxNotPrintedSql('l') . ' ORDER BY l.fax_time DESC, l.fax_id DESC LIMIT 1)
             ORDER BY o.fax_time LIMIT 1',
            [$n['number_id']]
        ) : null;
        if ($watched && !$printed) {
            continue;
        }
        q('UPDATE fax_numbers SET number_machine_alerted_at = NULL WHERE number_id = ?', [$n['number_id']]);
        if ($printed) {
            $html = '<p>' . e($n['client_name']) . '\'s fax machine on ' . e(numberText($n)) . ' printed a fax ' . e(whenText($printed)) . ', so its fax box is back online.</p>'
                . '<p>Faxes that came in while it was off aren\'t printed later. They\'re in the portal, where the office can print them.</p>'
                . emailButton(absUrl('inbox.php', ['number' => $n['number_id']]), 'See the faxes');
            foreach (adminAlertAddresses() as $to) {
                sendMail($to, $n['client_name'] . '\'s fax machine is printing again: ' . formatPhone($n['number_digits']), emailLayout('Printing again', $html));
            }
            pushAdmins('Fax machine printing again', $n['client_name'] . "\n" . numberText($n), url('inbox.php', ['number' => $n['number_id']]), 'machine-' . $n['number_id']);
            $back++;
        }
    }

    return implode(', ', array_filter([
        $told ? $told . ' fax machine' . ($told === 1 ? '' : 's') . ' not printing, emailed' : '',
        $back ? $back . ' printing again' : '',
    ]));
}

function emailMachineNotPrinting(array $m): void
{
    $n = (int) $m['n'];
    $faxes = $n === 1 ? 'A fax that came in ' . whenText($m['since']) : $n . ' faxes that came in since ' . preg_replace('/^(at|on) /', '', whenText($m['since']));

    // The office
    $office = recipientsForNumber((int) $m['client_id'], (int) $m['number_id'], 'user_notify_problems');
    foreach ($office as $user) {
        $html = '<p>Hi ' . e($user['user_name']) . ',</p>'
            . '<p>' . e($faxes) . ' couldn\'t be passed on to your fax machine on ' . e(numberText($m)) . ', so ' . ($n === 1 ? 'it' : 'they') . ' didn\'t print. '
            . 'The fax machine or its fax box is probably off or disconnected.</p>'
            . '<p><strong>Nothing is lost.</strong> Faxes keep arriving in the portal, where you can view, print and download them.</p>'
            . emailSteps([
                'Restart the fax box, the small box the fax machine\'s phone cord plugs into: unplug its power for 30 seconds, plug it back in, and wait about 2 minutes for its lights to settle.',
                'Restart the fax machine.',
                'Print any faxes you missed from the portal. They don\'t print by themselves later.',
                'Still not printing? ' . ucfirst(supportContact()) . '.',
            ])
            . emailButton(absUrl('inbox.php', ['status' => 'new']), 'See the new faxes')
            . emailSmallPrint('You can change these alerts under My account.');
        sendMail($user['user_email'], 'Your fax machine isn\'t printing faxes', emailLayout('Fax machine not printing', $html));
    }

    // The MSP
    $error = val(
        'SELECT f.fax_remote_error FROM faxes f WHERE f.fax_number_id = ? AND ' . faxNotPrintedSql('f') . ' ORDER BY f.fax_time DESC, f.fax_id DESC LIMIT 1',
        [$m['number_id']]
    );
    $html = '<p>' . e($m['client_name']) . '\'s fax machine isn\'t printing. Its fax box (ATA) is probably offline.</p>'
        . emailDetails(array_filter([
            'Client' => $m['client_name'],
            'Number' => numberText($m),
            'Not printed' => $n . ' fax' . ($n === 1 ? '' : 'es'),
            'Since' => fmtDate($m['since']),
            'Skyetel says' => (string) $error, // only its fax ATAs report on fax machines
        ]))
        . '<p>' . ($office
            ? 'Also told: ' . e(implode(', ', array_column($office, 'user_name'))) . '.'
            : '<strong>Nobody at the office was told:</strong> no one there has problem alerts turned on for this number.') . '</p>'
        . '<p>The faxes are in the portal, so nothing is lost.</p>'
        . emailButton(absUrl('inbox.php', ['number' => $m['number_id']]), 'See the faxes');
    foreach (adminAlertAddresses() as $to) {
        sendMail($to, $m['client_name'] . '\'s fax machine isn\'t printing: ' . formatPhone($m['number_digits']), emailLayout('Fax machine not printing', $html));
    }
    pushAdmins('Fax machine not printing', $m['client_name'] . "\n" . numberText($m), url('inbox.php', ['number' => $m['number_id']]), 'machine-' . $m['number_id']);
}

// ---------------------------------------------------------------- faxes that failed without anyone hearing

/**
 * Tells the office about incoming faxes that didn't come through. One email per sender: several tries count as one,
 * nothing goes out when the sender got through since, and the same sender isn't mentioned again for a day.
 */
function sendMissedFaxAlerts(): int
{
    $groups = [];
    foreach (all(
        "SELECT f.*, n.number_label, n.number_digits, c.client_archived_at FROM faxes f
         LEFT JOIN fax_numbers n ON n.number_id = f.fax_number_id
         LEFT JOIN clients c ON c.client_id = f.fax_client_id
         WHERE f.fax_notified_at IS NULL AND f.fax_deleted_at IS NULL AND f.fax_direction = 'in' AND f.fax_status = 'failed'
           AND f.fax_created_at <= NOW() - INTERVAL " . MISSED_FAX_WAIT_MINUTES . ' MINUTE
         ORDER BY f.fax_time, f.fax_id LIMIT 200'
    ) as $f) {
        $groups[$f['fax_to'] . '|' . $f['fax_from']][] = $f;
    }

    $sent = 0;
    foreach ($groups as $faxes) {
        $ids = array_map(fn ($f) => (int) $f['fax_id'], $faxes);
        q('UPDATE faxes SET fax_notified_at = NOW() WHERE fax_id IN (' . placeholders($ids) . ')', $ids);

        $first = $faxes[0];
        $last = $faxes[count($faxes) - 1];
        if (!$last['fax_client_id'] || !$last['fax_number_id'] || $last['client_archived_at'] || $last['fax_junk']) {
            continue;
        }
        $gotThrough = val(
            "SELECT 1 FROM faxes WHERE fax_direction = 'in' AND fax_to = ? AND fax_from = ? AND fax_status = 'received' AND fax_time >= ? LIMIT 1",
            [$last['fax_to'], $last['fax_from'], $first['fax_time']]
        );
        $alreadyTold = val(
            "SELECT 1 FROM audit_log l JOIN faxes f ON f.fax_id = l.log_fax_id
             WHERE l.log_action = 'missed_fax_alert' AND l.log_created_at > NOW() - INTERVAL 1 DAY AND f.fax_to = ? AND f.fax_from = ? LIMIT 1",
            [$last['fax_to'], $last['fax_from']]
        );
        $office = $gotThrough || $alreadyTold ? [] : recipientsForNumber((int) $last['fax_client_id'], (int) $last['fax_number_id'], 'user_notify_problems');
        if (!$office) {
            continue;
        }

        $from = formatPhone($last['fax_from']);
        $private = privateAlerts($last['fax_client_id']);
        $tries = count($faxes);
        foreach ($office as $user) {
            $html = '<p>Hi ' . e($user['user_name']) . ',</p>'
                . '<p>Someone' . ($private ? '' : ' at ' . e(phoneWithName((int) $last['fax_client_id'], $last['fax_from']))) . ' tried to fax ' . e(numberText($last)) . ($tries > 1 ? ' ' . $tries . ' times, most recently ' : ' ') . e(whenText($last['fax_time']))
                . ', but it didn\'t come through.</p>'
                . emailSteps([
                    $private ? 'Open it in the portal to see who it was. If you\'re expecting their fax, ask them to send it again.' : 'If you\'re expecting a fax from ' . $from . ', ask them to send it again.',
                    'If you\'re not, you can ignore this. Wrong numbers and sales calls to your fax number show up this way too.',
                    'If faxes from different senders aren\'t coming through, ' . supportContact() . '.',
                ])
                . emailButton(absUrl('fax.php', ['id' => $last['fax_id']]), 'View it in the portal')
                . emailSmallPrint('You won\'t get another email about this sender today. You can change these alerts under My account.');
            if (sendMail($user['user_email'], 'A fax ' . ($private ? 'to you' : 'from ' . $from) . ' didn\'t come through', emailLayout('Fax not received', $html))) {
                $sent++;
            }
        }
        audit('missed_fax_alert', 'Told ' . implode(', ', array_column($office, 'user_name')) . ' that a fax from ' . $from . ' didn\'t come through', (int) $last['fax_id'], (int) $last['fax_client_id']);
    }
    return $sent;
}

/** Tells the office that a fax nobody sent from the portal (from the fax machine, usually) failed. Returns emails sent. */
function alertOutsideFaxFailed(array $fax): int
{
    if ($fax['fax_status'] !== 'failed' || !$fax['fax_client_id'] || !$fax['fax_number_id'] || $fax['fax_deleted_at'] || $fax['fax_resent_fax_id'] || !empty($fax['client_archived_at'])) {
        return 0;
    }
    $machine = faxSource($fax) === 'machine';
    $private = privateAlerts($fax['fax_client_id']);
    $to = $private ? '' : ' to ' . formatPhone($fax['fax_to']);
    $help = $private ? ['what' => 'Open it to see why, and what to do next.'] : faxHelp($fax, faxResendBlocker($fax, [$fax['fax_number_id']]));
    $sent = 0;
    foreach (recipientsForNumber((int) $fax['fax_client_id'], (int) $fax['fax_number_id'], 'user_notify_problems') as $user) {
        $html = '<p>Hi ' . e($user['user_name']) . ',</p>'
            . '<p>A fax ' . ($machine ? 'from your fax machine' : 'sent from your fax number') . e($to) . ' didn\'t go through. ' . helpText($help['what'] ?? '') . '</p>'
            . emailDetails(($private ? [] : ['To' => phoneWithName((int) $fax['fax_client_id'], $fax['fax_to'])]) + [
                'From' => numberText($fax),
                'Pages' => (int) $fax['fax_pages'] ?: 'Unknown',
                'Sent' => fmtDate($fax['fax_time']),
            ])
            . (!empty($help['steps']) ? emailSteps($help['steps']) : '')
            . emailButton(absUrl('fax.php', ['id' => $fax['fax_id']]), 'View it and send again')
            . emailKeptLine($fax)
            . emailSmallPrint('You can change these alerts under My account.');
        $subject = ($machine ? 'Fax from your fax machine' : ($private ? 'Fax from your fax number' : 'Fax')) . $to . (faxNotSent($fax) ? ' was never sent' : ' didn\'t go through');
        if (sendMail($user['user_email'], $subject, emailLayout('Fax failed', $html))) {
            $sent++;
        }
    }
    return $sent;
}
