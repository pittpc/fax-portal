<?php
/*
 * Limits per client: how many users it can have, and how much it can fax in a calendar month.
 *
 * A quota counts pages or faxes, sent only or received too. Faxes that failed don't count, and neither does the
 * extra record Skyetel keeps when a fax machine hands a fax over, nor (unless Settings > Faxes says so) junk faxes. When a quota is used up, sending from the portal
 * stops (or it only warns, if that's how it's set). Faxes coming in, and ones sent from a fax machine, never go
 * through the portal first, so they can't be stopped; they still count.
 */

const QUOTA_COUNTS = [
    'pages' => 'Pages sent and received',
    'pages_sent' => 'Pages sent',
    'faxes' => 'Faxes sent and received',
    'faxes_sent' => 'Faxes sent',
];

/** Runs $do while nobody else can add users or faxes for this client, so two at once can't both take the last place */
function withClientLock(int $clientId, callable $do): mixed
{
    // Locks count for the whole database server, so the name says which portal it's for
    $name = 'fax_portal_' . substr(sha1((string) config('db.name')), 0, 12) . '_client_' . $clientId;
    val('SELECT GET_LOCK(?, 10)', [$name]);
    try {
        return $do();
    } finally {
        val('SELECT RELEASE_LOCK(?)', [$name]);
    }
}

// ---------------------------------------------------------------- users

/** Accounts that are on, invited ones included */
function clientUserCount(int $clientId, int $exceptUserId = 0): int
{
    return (int) val('SELECT COUNT(*) FROM users WHERE user_client_id = ? AND user_disabled_at IS NULL AND user_id <> ?', [$clientId, $exceptUserId]);
}

/** Would one more account (or turning $userId's on) go over the client's limit? */
function userLimitReached(array $client, int $userId = 0): bool
{
    return !empty($client['client_user_limit']) && clientUserCount((int) $client['client_id'], $userId) >= (int) $client['client_user_limit'];
}

// ---------------------------------------------------------------- faxes

/** What a client used in the month $when is in (this one by default), faxes still waiting to go out included */
function quotaUsed(int $clientId, string $counts, ?string $when = null): int
{
    $month = new DateTimeImmutable(date('Y-m-01', $when !== null ? strtotime($when) : time()));
    $what = str_starts_with($counts, 'pages') ? 'COALESCE(f.fax_pages, 0)' : '1';
    $sent = "f.fax_direction = 'out' AND f.fax_status IN ('waiting', 'sending', 'delivered') AND NOT " . handoffSql('f');
    $received = "f.fax_direction = 'in' AND f.fax_status = 'received'" . (config('junk_counts') ? '' : ' AND f.fax_junk = 0');
    $which = str_ends_with($counts, '_sent') ? $sent : "($sent) OR ($received)";
    return (int) val(
        "SELECT COALESCE(SUM($what), 0) FROM faxes f WHERE f.fax_client_id = ? AND f.fax_time >= ? AND f.fax_time < ? AND ($which)",
        [$clientId, $month->format('Y-m-d H:i:s'), $month->modify('+1 month')->format('Y-m-d H:i:s')]
    );
}

/** A client's quota (any row with its columns) for the month $when is in, this one by default. Null when it has none. */
function quotaOf(array $client, ?string $when = null): ?array
{
    $limit = (int) ($client['client_quota'] ?? 0);
    if (!$limit || empty($client['client_id'])) {
        return null;
    }
    $used = quotaUsed((int) $client['client_id'], $client['client_quota_counts'], $when);
    return [
        'limit' => $limit,
        'used' => $used,
        'left' => max(0, $limit - $used),
        'percent' => (int) floor($used / $limit * 100),
        'unit' => str_starts_with($client['client_quota_counts'], 'pages') ? 'page' : 'fax',
        'sent_only' => str_ends_with($client['client_quota_counts'], '_sent'),
        'stops' => (bool) $client['client_quota_stops'],
    ];
}

/** "1 page", "3 faxes" */
function quotaAmount(array $quota, int $n): string
{
    return number_format($n) . ' ' . $quota['unit'] . ($n === 1 ? '' : ($quota['unit'] === 'fax' ? 'es' : 's'));
}

/** "January 1", when it starts over */
function quotaResets(): string
{
    return date('F j', strtotime('first day of next month'));
}

/** Throws when this many pages, in $faxes faxes, can't be sent any more in the month $when is in. Call it inside withClientLock(). */
function checkQuota(int $clientId, int $pages, int $faxes = 1, ?string $when = null): void
{
    $client = one('SELECT * FROM clients WHERE client_id = ?', [$clientId]);
    $quota = $client ? quotaOf($client, $when) : null;
    $needs = $quota && $quota['unit'] === 'page' ? $pages : $faxes;
    if (!$quota || !$quota['stops'] || $quota['used'] + $needs <= $quota['limit']) {
        return;
    }
    // Planned for another month: that month's quota is what counts
    $later = $when !== null && date('Y-m', strtotime($when)) !== date('Y-m');
    $month = $later ? 'in ' . date('F', strtotime($when)) : 'this month';
    throw new FaxRefused(($quota['left'] === 0
        ? $client['client_name'] . ' has used all ' . quotaAmount($quota, $quota['limit']) . ' of its faxing ' . ($later ? $month : 'for this month') . '.'
        : ($faxes === 1 ? 'This fax has ' : 'These ' . $faxes . ' faxes come to ') . quotaAmount($quota, $needs) . ', and ' . $client['client_name'] . ' has ' . number_format($quota['left']) . ' of ' . quotaAmount($quota, $quota['limit']) . ' left ' . $month . '.')
        . ($later ? ' ' : ' It starts over on ' . quotaResets() . '. ')
        . (isAdmin() ? 'You can raise it under Admin > Clients.' : 'To send it sooner, ' . supportContact() . '.'));
}

/** "320 of 500 pages" with a bar, for the dashboard, the Send page and lists */
function quotaBar(array $quota, bool $small = false): string
{
    $tone = $quota['percent'] >= 100 ? 'danger' : ($quota['percent'] >= 80 ? 'warning' : 'primary');
    return '<div class="quota' . ($small ? ' quota-small' : '') . '"><div class="d-flex justify-content-between gap-2 small"><span>'
        . number_format($quota['used']) . ' of ' . e(quotaAmount($quota, $quota['limit'])) . '</span><span class="text-body-secondary">' . $quota['percent'] . '%</span></div>'
        . '<div class="progress" role="progressbar" aria-valuenow="' . min(100, $quota['percent']) . '" aria-valuemin="0" aria-valuemax="100" aria-label="Faxing used this month">'
        . '<div class="progress-bar bg-' . $tone . '" style="width:' . min(100, $quota['percent']) . '%"></div></div></div>';
}

/** Emails the global admins and the client's admins when a quota reaches 80% and 100%, once each a month. Returns what to log. */
function alertQuotas(): string
{
    $told = 0;
    foreach (all('SELECT * FROM clients WHERE client_quota IS NOT NULL AND client_archived_at IS NULL') as $client) {
        $quota = quotaOf($client);
        if (!$quota) {
            continue;
        }
        $level = $quota['percent'] >= 100 ? 100 : ($quota['percent'] >= 80 ? 80 : 0);
        [$month, $last] = array_pad(explode(' ', (string) $client['client_quota_alerted']), 2, '0');
        $last = $month === date('Y-m') ? (int) $last : 0;
        if ($level === $last) {
            continue;
        }
        // Also remembered when it drops (the quota was raised), so the next time it fills up is told again
        q('UPDATE clients SET client_quota_alerted = ? WHERE client_id = ?', [date('Y-m') . ' ' . $level, $client['client_id']]);
        if ($level > $last) {
            emailQuota($client, $quota, $level);
            $told++;
        }
    }
    return $told ? $told . ' quota alert' . ($told === 1 ? '' : 's') : '';
}

function emailQuota(array $client, array $quota, int $level): void
{
    $name = $client['client_name'];
    $full = $level === 100;
    $counted = ($quota['unit'] === 'page' ? 'Pages' : 'Faxes') . ($quota['sent_only'] ? ' sent' : ' sent and received');
    $details = emailDetails([
        'Used' => number_format($quota['used']) . ' of ' . quotaAmount($quota, $quota['limit']) . ' (' . $quota['percent'] . '%)',
        'Counts' => $counted,
        'Starts over' => quotaResets(),
    ]);
    $then = !$quota['stops'] ? 'Faxes can still be sent; this is only a warning.'
        : ($full ? 'Faxes can\'t be sent from the portal until then. Faxes coming in still arrive.' : 'When it\'s used up, faxes can\'t be sent from the portal until it starts over. Faxes coming in still arrive.');

    $office = all(
        "SELECT * FROM users WHERE user_client_id = ? AND user_role = 'client_admin' AND user_notify_problems = 1 AND user_disabled_at IS NULL AND user_password_hash IS NOT NULL",
        [$client['client_id']]
    );
    $subject = $full ? 'Your office has used its faxing for this month' : 'Your office has used ' . $quota['percent'] . '% of its faxing for this month';
    foreach ($office as $user) {
        $html = '<p>Hi ' . e($user['user_name']) . ',</p><p>' . e($name) . ' has used ' . ($full ? 'all' : $quota['percent'] . '%') . ' of its faxing for this month.</p>'
            . $details . '<p>' . e($then) . '</p><p>Need more? ' . e(ucfirst(supportContact())) . '.</p>'
            . emailSmallPrint('You get this because you\'re an admin for your office. You can turn it off under My account.');
        sendMail($user['user_email'], $subject, emailLayout('Faxing this month', $html));
    }
    $html = '<p>' . e($name) . ' has used ' . ($full ? 'all' : $quota['percent'] . '%') . ' of its quota for this month.</p>' . $details
        . '<p>' . e($then) . '</p><p>' . ($office
            ? 'Also told: ' . e(implode(', ', array_column($office, 'user_name'))) . '.'
            : '<strong>Nobody at the office was told:</strong> it has no client admin who gets problem alerts.') . '</p>'
        . emailButton(absUrl('admin/clients.php'), 'See clients');
    foreach (adminAlertAddresses() as $to) {
        sendMail($to, $name . ' has used ' . ($full ? 'its whole fax quota' : $quota['percent'] . '% of its fax quota'), emailLayout('Fax quota', $html));
    }
    pushAdmins($full ? 'Fax quota used up' : 'Fax quota at ' . $quota['percent'] . '%', $name, '/admin/clients.php', 'quota-' . $client['client_id']);
}
