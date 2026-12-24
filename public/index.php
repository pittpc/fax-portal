<?php
/*
 * Dashboard: the home page after signing in.
 * Client users see their own faxes (only their numbers when limited to some).
 * Admins see every client, plus anything in the portal that needs attention.
 * Counts use the same rules as the fax lists, so each tile's number matches the list it opens.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
$admin = isAdmin($user);
[$scope, $scopeParams] = faxScope($user);
$base = "f.fax_deleted_at IS NULL AND f.fax_status <> 'waiting' AND f.fax_junk = 0 AND f.fax_client_id IS NOT NULL AND $scope";

// The last 30 days, today included: the same window as "Last 30 days" on the lists
$fmt = 'Y-m-d H:i:s';
$today = new DateTimeImmutable('today');
$since = $today->modify('-29 days')->format($fmt);
$prevSince = $today->modify('-59 days')->format($fmt);

$t = one(
    "SELECT
        COALESCE(SUM(f.fax_direction = 'in' AND f.fax_time >= ?), 0) AS in_now,
        COALESCE(SUM(f.fax_direction = 'in' AND f.fax_time < ?), 0) AS in_prev,
        COALESCE(SUM(CASE WHEN f.fax_direction = 'in' AND f.fax_time >= ? THEN f.fax_pages END), 0) AS in_pages,
        COALESCE(SUM(f.fax_direction = 'out' AND f.fax_time >= ?), 0) AS out_now,
        COALESCE(SUM(f.fax_direction = 'out' AND f.fax_time < ?), 0) AS out_prev,
        COALESCE(SUM(f.fax_direction = 'out' AND f.fax_status = 'delivered' AND f.fax_time >= ?), 0) AS delivered,
        COALESCE(SUM(f.fax_direction = 'out' AND f.fax_status = 'failed' AND f.fax_time >= ?), 0) AS failed
     FROM faxes f WHERE $base AND f.fax_time >= ?",
    array_merge(array_fill(0, 7, $since), $scopeParams, [$prevSince])
);
$t = array_map('intval', $t);

// Faxes per day, oldest first
$perDay = [];
foreach (all(
    "SELECT DATE(f.fax_time) AS d, SUM(f.fax_direction = 'in') AS i, SUM(f.fax_direction = 'out') AS o
     FROM faxes f WHERE $base AND f.fax_time >= ? GROUP BY DATE(f.fax_time)",
    array_merge($scopeParams, [$since])
) as $r) {
    $perDay[$r['d']] = [(int) $r['i'], (int) $r['o']];
}
$days = [];
for ($i = 29; $i >= 0; $i--) {
    $d = $today->modify("-$i days")->format('Y-m-d');
    $days[$d] = ['in' => $perDay[$d][0] ?? 0, 'out' => $perDay[$d][1] ?? 0];
}

$waiting = one("SELECT COUNT(*) AS n, MIN(f.fax_time) AS next FROM faxes f WHERE f.fax_status = 'waiting' AND f.fax_deleted_at IS NULL AND f.fax_time > NOW() AND $scope", $scopeParams);

$faxSelect = "SELECT f.*, n.number_label, n.number_digits, c.client_name, " . faxPeopleColumns() . "
              FROM faxes f
              LEFT JOIN fax_numbers n ON n.number_id = f.fax_number_id
              LEFT JOIN clients c ON c.client_id = f.fax_client_id" . faxPeopleJoins();

if ($admin) {
    $recent = all("$faxSelect WHERE $base ORDER BY f.fax_time DESC, f.fax_id DESC LIMIT 8", $scopeParams);

    $busiest = all(
        "SELECT c.client_id, c.client_name, COUNT(*) AS n, SUM(f.fax_direction = 'in') AS i, SUM(f.fax_direction = 'out') AS o
         FROM faxes f JOIN clients c ON c.client_id = f.fax_client_id
         WHERE f.fax_deleted_at IS NULL AND f.fax_status <> 'waiting' AND f.fax_junk = 0 AND f.fax_time >= ?
         GROUP BY c.client_id, c.client_name ORDER BY n DESC, c.client_name LIMIT 6",
        [$since]
    );

    $counts = one(
        "SELECT
            (SELECT COUNT(*) FROM clients WHERE client_archived_at IS NULL) AS clients,
            (SELECT COUNT(*) FROM fax_numbers n JOIN clients c ON c.client_id = n.number_client_id WHERE c.client_archived_at IS NULL) AS numbers,
            (SELECT COUNT(*) FROM users WHERE user_disabled_at IS NULL AND user_client_id IS NOT NULL) AS users"
    );
    $counts = array_map('intval', $counts) + portalCounts();

    // What needs attention: [tone, icon, text, link, link text]
    $attention = [];
    $lastRun = setting('poll_last_run');
    $lastError = setting('poll_last_error');
    $providerNames = faxProviderNames();
    foreach (settingsToFillIn() as [$text, $tab]) {
        $attention[] = ['warning', 'bi-pencil-square', $text, '/admin/settings.php?tab=' . $tab, 'Settings'];
    }
    if (!activeFaxProviders()) {
        $attention[] = ['danger', 'bi-key', $providerNames . ' API keys aren\'t set, so no faxes come in or go out.', '/admin/settings.php?tab=' . defaultFaxProvider(), 'Settings'];
    } elseif (!$lastRun) {
        $attention[] = ['danger', 'bi-clock-history', $providerNames . ' hasn\'t been checked for faxes yet. Add the cron job.', '/admin/system.php', 'System status'];
    } elseif (strtotime($lastRun) < time() - 300) {
        $attention[] = ['danger', 'bi-clock-history', $providerNames . ' was last checked ' . timeAgo($lastRun) . '. The cron job may have stopped.', '/admin/system.php', 'System status'];
    } elseif ($lastError) {
        $attention[] = ['warning', 'bi-exclamation-triangle', 'The last ' . $providerNames . ' check had errors.', '/admin/system.php', 'System status'];
    }
    if (faxEncryptionInUse() && faxKeyProblem()) {
        $attention[] = ['danger', 'bi-lock', 'The key for encrypted faxes is missing or wrong, so those clients can\'t send, get or open faxes.', '/admin/system.php', 'System status'];
    }
    if ($pending = count(pendingSchemaUpdates())) {
        $attention[] = ['danger', 'bi-database-exclamation', $pending . ' database update' . ($pending === 1 ? ' is' : 's are') . ' waiting.', '/admin/system.php', 'System status'];
    }
    foreach (faxMachinesNotPrinting() as $nid => $np) {
        $n = (int) $np['n'];
        $attention[] = ['warning', 'bi-printer', $np['client_name'] . '\'s fax machine on ' . formatPhone($np['number_digits']) . ' isn\'t printing: ' . $n . ' incoming fax' . ($n === 1 ? '' : 'es') . ' since '
            . date('g:i A', strtotime($np['since'])) . (date('Y-m-d', strtotime($np['since'])) === date('Y-m-d') ? '' : ' ' . date('M j', strtotime($np['since'])))
            . ' couldn\'t be passed on to it. Its fax box may be offline.', '/inbox.php?number=' . $nid, 'View'];
    }
    if ($counts['unsent']) {
        $attention[] = ['danger', 'bi-printer', $counts['unsent'] . ' fax' . ($counts['unsent'] === 1 ? '' : 'es') . ' from fax machines ' . ($counts['unsent'] === 1 ? 'wasn\'t' : 'weren\'t')
            . ' sent on by Skyetel in the last 7 days. The office may think ' . ($counts['unsent'] === 1 ? 'it' : 'they') . ' went through.', '/inbox.php?box=sent&status=failed&date=7d', 'View'];
    }
    if ($counts['stuck']) {
        $attention[] = ['warning', 'bi-hourglass-split', $counts['stuck'] . ' fax' . ($counts['stuck'] === 1 ? ' has' : 'es have') . ' been sending for over an hour.', '/inbox.php?box=sent&status=sending', 'View'];
    }
    if ($counts['unassigned']) {
        $attention[] = ['warning', 'bi-question-circle', $counts['unassigned'] . ' fax' . ($counts['unassigned'] === 1 ? '' : 'es') . ' on numbers that aren\'t set up for a client.', '/inbox.php?box=unassigned', 'View'];
    }
    if ($counts['download_failed']) {
        $attention[] = ['warning', 'bi-file-earmark-x', $counts['download_failed'] . ' received fax' . ($counts['download_failed'] === 1 ? '' : 'es') . ' couldn\'t be downloaded from ' . faxProviderNames('or') . '.', '/admin/system.php', 'System status'];
    }
    foreach (nextcloudFailing() as $nc) {
        $attention[] = ['warning', 'bi-cloud-slash', $nc['client_name'] . '\'s faxes haven\'t been copied to Nextcloud since ' . fmtDateShort($nc['nc_error_since']) . ' (' . (int) $nc['waiting'] . ' waiting): ' . $nc['nc_error'], '/admin/clients.php?q=' . urlencode($nc['client_name']), 'Clients'];
    }
    if (mailFailedLately()) {
        $attention[] = ['warning', 'bi-envelope-exclamation', 'An email failed to send in the last 24 hours.', '/admin/system.php', 'System status'];
    }
} else {
    $unread = (int) val(
        "SELECT COUNT(*) FROM faxes f WHERE $base AND f.fax_direction = 'in' AND f.fax_status = 'received' AND f.fax_read_at IS NULL",
        $scopeParams
    );
    $recentIn = all("$faxSelect WHERE $base AND f.fax_direction = 'in' ORDER BY f.fax_time DESC, f.fax_id DESC LIMIT 5", $scopeParams);
    $recentOut = all("$faxSelect WHERE $base AND f.fax_direction = 'out' ORDER BY f.fax_time DESC, f.fax_id DESC LIMIT 5", $scopeParams);

    // Faxes from the fax machine that were never sent on: the machine printed a confirmation, so nobody knows
    $unsent = all(
        "SELECT f.fax_id, f.fax_to, f.fax_time FROM faxes f
         WHERE $base AND f.fax_direction = 'out' AND f.fax_status = 'failed' AND " . handoffSql('f') . "
           AND f.fax_resent_fax_id IS NULL AND f.fax_time >= NOW() - INTERVAL 7 DAY
         ORDER BY f.fax_time DESC",
        $scopeParams
    );

    $notPrinting = faxMachinesNotPrinting($scope, $scopeParams);

    $quota = quotaOf($user);

    $numbers = userNumbers($user);
    $perNumber = [];
    foreach (all(
        "SELECT f.fax_number_id, COUNT(*) AS n FROM faxes f WHERE $base AND f.fax_direction = 'in' AND f.fax_time >= ? GROUP BY f.fax_number_id",
        array_merge($scopeParams, [$since])
    ) as $r) {
        $perNumber[(int) $r['fax_number_id']] = (int) $r['n'];
    }
}

// ---------------------------------------------------------------- pieces

function plural(int $n, string $one, string $many = ''): string
{
    return number_format($n) . ' ' . ($n === 1 ? $one : ($many ?: $one . 's'));
}

/** Change against the 30 days before, as a plain count. More faxes isn't good or bad, so it stays neutral. */
function changeNote(int $now, int $prev): string
{
    if ($now === $prev) {
        return 'same as the 30 days before';
    }
    return '<i class="bi bi-arrow-' . ($now > $prev ? 'up' : 'down') . '-short"></i>' . ($now > $prev ? 'up' : 'down') . ' from ' . number_format($prev) . ' the 30 days before';
}

/** A headline number that opens the list behind it. $tone: '', 'accent' or 'critical' */
function statTile(string $label, string $icon, int $value, string $sub, string $href, string $tone = ''): string
{
    return '<div class="col-6 col-xl-3"><a class="card stat-tile h-100 text-reset text-decoration-none' . ($tone ? ' stat-' . $tone : '') . '" href="' . e($href) . '">'
        . '<div class="card-body">'
        . '<div class="stat-label"><i class="bi ' . $icon . ' me-1"></i>' . e($label) . '</div>'
        . '<div class="stat-value">' . number_format($value) . '</div>'
        . '<div class="stat-sub">' . $sub . '</div>'
        . '</div></a></div>';
}

/** Faxes per day as stacked columns (received at the base, sent on top), with a table view */
function activityChart(array $days): string
{
    $max = 0;
    $totalIn = 0;
    $totalOut = 0;
    foreach ($days as $d) {
        $max = max($max, $d['in'] + $d['out']);
        $totalIn += $d['in'];
        $totalOut += $d['out'];
    }
    // Clean steps on the axis, at most four lines above the baseline
    $raw = max(1, $max) / 4;
    $mag = 10 ** floor(log10($raw));
    $step = $mag * 10;
    foreach ([1, 2, 5] as $m) {
        if ($m * $mag >= $raw) {
            $step = $m * $mag;
            break;
        }
    }
    $step = max(1, (int) $step);
    $top = (int) (ceil(max(1, $max) / $step) * $step);

    $html = '<div class="act-chart" role="img" aria-label="' . e('Faxes per day, last 30 days: ' . plural($totalIn, 'received', 'received') . ', ' . plural($totalOut, 'sent', 'sent') . '. Table below.') . '">';
    for ($v = 0; $v <= $top; $v += $step) {
        $html .= '<div class="act-tick' . ($v === 0 ? ' act-base' : '') . '" style="bottom:' . round($v / $top * 100, 2) . '%"><span>' . number_format($v) . '</span></div>';
    }
    $html .= '<div class="act-cols">';
    $labels = '';
    $i = 0;
    $count = count($days);
    foreach ($days as $date => $d) {
        $ts = strtotime($date);
        $sum = $d['in'] + $d['out'];
        $tip = date('D, M j', $ts) . ': ' . plural($d['in'], 'received', 'received') . ', ' . plural($d['out'], 'sent', 'sent');
        $html .= '<div class="act-day" data-bs-toggle="tooltip" data-bs-title="' . e($tip) . '">';
        if ($sum) {
            $html .= '<div class="act-bar" style="height:' . round($sum / $top * 100, 2) . '%">'
                . ($d['out'] ? '<div class="act-seg act-out" style="flex-grow:' . $d['out'] . '"></div>' : '')
                . ($d['in'] ? '<div class="act-seg act-in" style="flex-grow:' . $d['in'] . '"></div>' : '')
                . '</div>';
        }
        $html .= '</div>';
        // A date under every 7th column, ending on today
        $last = $i === $count - 1;
        $labels .= '<span>' . (($count - 1 - $i) % 7 === 0 ? '<span>' . ($last ? 'Today' : date('M j', $ts)) . '</span>' : '') . '</span>';
        $i++;
    }
    $html .= '</div>';
    if ($max === 0) {
        $html .= '<div class="act-empty">No faxes in the last 30 days</div>';
    }
    $html .= '</div><div class="act-x" aria-hidden="true">' . $labels . '</div>';

    $rows = '';
    foreach (array_reverse($days, true) as $date => $d) {
        $rows .= '<tr><td>' . e(date('D, M j', strtotime($date))) . '</td><td class="text-end">' . $d['in'] . '</td><td class="text-end">' . $d['out'] . '</td></tr>';
    }
    $html .= '<details class="act-table mt-3"><summary>Show as a table</summary>'
        . '<table class="table table-sm mt-2 mb-0"><thead><tr><th>Day</th><th class="text-end">Received</th><th class="text-end">Sent</th></tr></thead>'
        . '<tbody>' . $rows . '</tbody><tfoot><tr><th>Total</th><th class="text-end">' . $totalIn . '</th><th class="text-end">' . $totalOut . '</th></tr></tfoot></table></details>';
    return $html;
}

/** One fax as a short row: the other party, a detail line, status and time */
function faxRow(array $f, bool $showClient = false, bool $showType = false): string
{
    $in = $f['fax_direction'] === 'in';
    $unread = $in && $f['fax_status'] === 'received' && !$f['fax_read_at'];
    $href = '/fax.php?id=' . (int) $f['fax_id'];
    $detail = $in
        ? implode(' · ', array_filter([$f['contact_name'], $f['number_label'] ? 'To ' . $f['number_label'] : '']))
        : implode(' · ', array_filter([faxOtherName($f), $f['fax_subject']]));
    if ($showClient) {
        $detail = implode(' · ', array_filter([$f['client_name'], $detail]));
    }
    $type = $showType
        ? '<i class="bi bi-' . ($in ? 'box-arrow-in-down text-primary' : 'box-arrow-up text-success') . ' me-2" title="' . ($in ? 'Received' : 'Sent') . '"></i>'
        : '';
    return '<tr class="' . ($unread ? 'fw-semibold' : '') . '" data-href="' . e($href) . '">'
        . '<td class="ps-3">' . $type . ($unread ? '<span class="unread-dot me-2"></span>' : '')
        . '<a class="text-reset text-decoration-none" href="' . e($href) . '">' . e(formatPhone($in ? $f['fax_from'] : $f['fax_to'])) . '</a>'
        . ($detail !== '' ? '<div class="small text-body-secondary text-truncate fax-sub fw-normal">' . e($detail) . '</div>' : '')
        . '</td>'
        . '<td>' . faxStatusBadge($f, $unread) . '</td>'
        . '<td class="text-end text-nowrap small text-body-secondary pe-3" title="' . e(fmtDate($f['fax_time'])) . '">' . e(fmtDateShort($f['fax_time'])) . '</td>'
        . '</tr>';
}

function faxRowsCard(string $title, string $icon, array $faxes, string $allHref, string $empty, bool $showClient = false, bool $showType = false): string
{
    $html = '<div class="card h-100"><div class="card-header d-flex justify-content-between align-items-center">'
        . '<span class="fw-semibold"><i class="bi ' . $icon . ' me-2"></i>' . e($title) . '</span>'
        . '<a class="small" href="' . e($allHref) . '">View all</a></div>';
    if (!$faxes) {
        return $html . '<div class="card-body text-center text-body-secondary py-4">' . e($empty) . '</div></div>';
    }
    $html .= '<div class="table-responsive"><table class="table table-hover align-middle mb-0 fax-table dash-table"><tbody>';
    foreach ($faxes as $f) {
        $html .= faxRow($f, $showClient, $showType);
    }
    return $html . '</tbody></table></div></div>';
}

// ---------------------------------------------------------------- page

$hour = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$firstName = explode(' ', trim((string) $user['user_name']))[0];

$chartCard = '<div class="card h-100"><div class="card-header d-flex flex-wrap gap-2 justify-content-between align-items-center">'
    . '<span class="fw-semibold"><i class="bi bi-bar-chart me-2"></i>Faxes per day, last 30 days</span>'
    . '<span class="act-legend small"><span class="act-key"><i class="act-swatch act-in"></i>Received</span><span class="act-key"><i class="act-swatch act-out"></i>Sent</span></span>'
    . '</div><div class="card-body">' . activityChart($days) . '</div></div>';

$receivedSub = plural($t['in_pages'], 'page') . ($t['in_now'] || $t['in_prev'] ? '<br>' . changeNote($t['in_now'], $t['in_prev']) : '');
$sentSub = plural($t['delivered'], 'delivered', 'delivered') . ($t['out_now'] || $t['out_prev'] ? '<br>' . changeNote($t['out_now'], $t['out_prev']) : '');
$failedTile = statTile(
    'Failed sends', 'bi-x-octagon', $t['failed'],
    $t['failed'] ? 'Last 30 days · open one to see why' : 'None in the last 30 days',
    '/inbox.php?box=sent&status=failed&date=30d', $t['failed'] ? 'critical' : ''
);

pageHeader('Dashboard', 'dashboard');
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <div>
        <h1 class="h3 mb-1"><?= e($greeting . ', ' . $firstName) ?></h1>
        <div class="text-body-secondary small">
            <?= e(($admin ? config('company_name') . ' global admin' : $user['client_name']) . ' · ' . date('l, F j')) ?>
        </div>
    </div>
</div>
<?php if ((int) $waiting['n']): ?>
    <p class="small mb-3"><i class="bi bi-clock me-1"></i><a href="/inbox.php?box=sent&amp;status=waiting"><?= plural((int) $waiting['n'], 'fax is', 'faxes are') ?> scheduled</a><?= (int) $waiting['n'] === 1 ? ' to go out ' : ', the next one ' ?><?= e(sendAtText($waiting['next'])) ?>.</p>
<?php endif; ?>
<?php foreach ($admin ? [] : $notPrinting as $np): ?>
    <div class="alert alert-warning d-flex gap-3 align-items-start">
        <i class="bi bi-printer fs-4 lh-1"></i>
        <div>
            <strong>Your fax machine<?= count($numbers) > 1 ? ' on ' . e(numberText($np)) : '' ?> isn't printing incoming faxes.</strong>
            <?= (int) $np['n'] === 1 ? 'A fax that came in' : (int) $np['n'] . ' faxes that came in' ?> <?= e(whenText($np['since'])) ?> or later couldn't be passed on to it.
            Nothing is lost: <?= (int) $np['n'] === 1 ? 'it\'s' : 'they\'re all' ?> here, marked New.
            Restarting the fax box usually fixes it: unplug its power for 30 seconds, then plug it back in.
            <a class="alert-link" href="/inbox.php?status=new">See the faxes</a>
        </div>
    </div>
<?php endforeach; ?>
<?php if (!$admin && $unsent): ?>
    <div class="alert alert-danger d-flex gap-3 align-items-start">
        <i class="bi bi-printer fs-4 lh-1"></i>
        <div>
            <?php if (count($unsent) === 1): ?>
                <strong>A fax from your fax machine wasn't sent.</strong>
                Our fax service took your fax to <?= e(formatPhone($unsent[0]['fax_to'])) ?> <?= e(whenText($unsent[0]['fax_time'])) ?> but never sent it on.
                Your machine may have printed a confirmation anyway.
                <a class="alert-link" href="/fax.php?id=<?= (int) $unsent[0]['fax_id'] ?>">Open it to send it again</a>
            <?php else: ?>
                <strong><?= count($unsent) ?> faxes from your fax machine weren't sent</strong> in the last 7 days.
                Our fax service took them from the machine but never sent them on. Your machine may have printed confirmations anyway.
                <a class="alert-link" href="/inbox.php?box=sent&amp;status=failed&amp;date=7d">See them and send them again</a>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>
<?php if (!$admin && $quota && $quota['percent'] >= 80): ?>
    <div class="alert alert-<?= $quota['percent'] >= 100 ? 'danger' : 'warning' ?> d-flex gap-3 align-items-start">
        <i class="bi bi-speedometer2 fs-4 lh-1"></i>
        <div>
            <?php if ($quota['percent'] >= 100): ?>
                <strong>Your office has used all <?= e(quotaAmount($quota, $quota['limit'])) ?> of its faxing for this month.</strong>
                <?= $quota['stops'] ? 'You can send again on ' . e(quotaResets()) . '. Faxes to you still arrive.' : 'You can keep sending.' ?>
            <?php else: ?>
                <strong>Your office has <?= e(quotaAmount($quota, $quota['left'])) ?> left this month.</strong>
                It starts over on <?= e(quotaResets()) ?>.
            <?php endif; ?>
            To get more, <?= e(supportContact()) ?>.
        </div>
    </div>
<?php endif; ?>
<?php if (!$admin && retentionDays($user['user_client_id'])): ?>
    <p class="small text-body-secondary mb-3"><i class="bi bi-clock-history me-1"></i><?= e(retentionNotice($user['user_client_id'])) ?></p>
<?php endif; ?>

<div class="row g-3 mb-3">
    <?php if ($admin): ?>
        <?= statTile('Received', 'bi-inbox', $t['in_now'], 'Last 30 days · ' . $receivedSub, '/inbox.php?date=30d') ?>
        <?= statTile('Sent', 'bi-send', $t['out_now'], 'Last 30 days · ' . $sentSub, '/inbox.php?box=sent&date=30d') ?>
        <?= $failedTile ?>
        <?= statTile('Clients', 'bi-building', $counts['clients'], plural($counts['numbers'], 'fax number') . ' · ' . plural($counts['users'], 'user'), '/admin/clients.php') ?>
    <?php else: ?>
        <?= statTile('New faxes', 'bi-envelope', $unread, $unread ? 'Waiting to be opened' : 'You\'re all caught up', '/inbox.php?status=new', $unread ? 'accent' : '') ?>
        <?= statTile('Received', 'bi-inbox', $t['in_now'], 'Last 30 days · ' . $receivedSub, '/inbox.php?date=30d') ?>
        <?= statTile('Sent', 'bi-send', $t['out_now'], 'Last 30 days · ' . $sentSub, '/inbox.php?box=sent&date=30d') ?>
        <?= $failedTile ?>
    <?php endif; ?>
</div>

<?php if ($admin): ?>
    <div class="row g-3 mb-3">
        <div class="col-lg-8"><?= $chartCard ?></div>
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header fw-semibold"><i class="bi bi-bell me-2"></i>Needs attention</div>
                <?php if ($attention): ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($attention as [$tone, $icon, $text, $href, $linkText]): ?>
                            <li class="list-group-item d-flex gap-2 align-items-start">
                                <i class="bi <?= e($icon) ?> text-<?= e($tone) ?> mt-1"></i>
                                <div class="flex-grow-1 small"><?= e($text) ?></div>
                                <a class="small text-nowrap" href="<?= e($href) ?>"><?= e($linkText) ?></a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <div class="card-body d-flex gap-2 align-items-start">
                        <i class="bi bi-check-circle-fill text-success mt-1"></i>
                        <div class="small">Nothing needs attention. <?= e($providerNames) ?> was checked for faxes <?= e(timeAgo($lastRun)) ?>.</div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-5">
            <div class="card h-100">
                <div class="card-header fw-semibold"><i class="bi bi-trophy me-2"></i>Busiest clients, last 30 days</div>
                <div class="card-body">
                    <?php if (!$busiest): ?>
                        <div class="text-center text-body-secondary py-3">No faxes in the last 30 days</div>
                    <?php else:
                        $most = (int) $busiest[0]['n'];
                        foreach ($busiest as $b): ?>
                            <div class="rank-row" data-bs-toggle="tooltip" data-bs-title="<?= e(plural((int) $b['i'], 'received', 'received') . ', ' . plural((int) $b['o'], 'sent', 'sent')) ?>">
                                <a class="rank-name text-truncate" href="/inbox.php?box=all&amp;client=<?= (int) $b['client_id'] ?>&amp;date=30d"><?= e($b['client_name']) ?></a>
                                <div class="rank-track">
                                    <div class="rank-bar" style="--share: <?= round((int) $b['n'] / $most, 4) ?>"></div>
                                    <span class="rank-value"><?= number_format((int) $b['n']) ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <?= faxRowsCard('Latest faxes', 'bi-clock', $recent, '/inbox.php?box=all', 'No faxes yet', true, true) ?>
        </div>
    </div>
<?php else: ?>
    <div class="row g-3 mb-3">
        <div class="col-lg-8"><?= $chartCard ?></div>
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header fw-semibold"><i class="bi bi-printer me-2"></i>Your fax <?= count($numbers) === 1 ? 'number' : 'numbers' ?></div>
                <?php if (!$numbers): ?>
                    <div class="card-body small text-body-secondary">
                        No fax numbers are set up for you yet.
                        <?php if (config('support_email')): ?>
                            Ask <a href="mailto:<?= e(config('support_email')) ?>"><?= e(config('support_email')) ?></a>.
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($numbers as $n): ?>
                            <li class="list-group-item">
                                <div class="d-flex justify-content-between align-items-baseline gap-2">
                                    <span class="fw-semibold"><?= e(formatPhone($n['number_digits'])) ?></span>
                                    <span class="small text-body-secondary text-nowrap"><?= e(plural($perNumber[(int) $n['number_id']] ?? 0, 'fax', 'faxes')) ?> in 30 days</span>
                                </div>
                                <?php if ($n['number_label']): ?>
                                    <div class="small text-body-secondary"><?= e($n['number_label']) ?></div>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($quota): ?>
                        <div class="card-body border-top">
                            <div class="small fw-semibold mb-1">This month</div>
                            <?= quotaBar($quota) ?>
                        </div>
                    <?php endif; ?>
                    <div class="card-footer bg-transparent">
                        <a class="btn btn-primary btn-sm" href="/send.php"><i class="bi bi-plus-lg me-1"></i>Send a fax</a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-6"><?= faxRowsCard('Latest received', 'bi-inbox', $recentIn, '/inbox.php', 'No faxes received yet') ?></div>
        <div class="col-lg-6"><?= faxRowsCard('Latest sent', 'bi-send', $recentOut, '/inbox.php?box=sent', 'No faxes sent yet') ?></div>
    </div>
<?php endif; ?>
<?php
pageFooter();
