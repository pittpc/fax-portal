<?php
/*
 * The audit log. Opened two ways, with $me already checked:
 *   public/admin/audit.php  global admins: everything, by client
 *   public/activity.php     everyone else: their own, or the whole office's for a client admin
 * What each may see is decided by activityScope(). ?csv=1 downloads what the filters show; ?fax= shows one fax's history.
 */
$global = isAdmin($me);
$office = isClientAdmin($me);
[$scopeSql, $scopeParams] = activityScope($me);

$clients = $global ? all('SELECT client_id, client_name FROM clients ORDER BY client_name') : [];
$people = $office ? all("SELECT user_id, user_name FROM users WHERE user_client_id = ? AND user_role <> 'admin' ORDER BY user_name", [$me['user_client_id']]) : [];
$clientFilter = $global ? (int) get('client') : 0;
$userFilter = $global || $office ? (int) get('user') : 0;
$actionFilter = get('action');
$search = get('q');

$where = [$scopeSql];
$params = $scopeParams;
if ($clientFilter) {
    $where[] = 'l.log_client_id = ?';
    $params[] = $clientFilter;
}
if ($userFilter) {
    $where[] = 'l.log_user_id = ?';
    $params[] = $userFilter;
}
if ($actionFilter !== '') {
    $where[] = 'l.log_action = ?';
    $params[] = $actionFilter;
}
if ($faxFilter = (int) get('fax')) {
    $where[] = 'l.log_fax_id = ?';
    $params[] = $faxFilter;
}
$datePreset = isset(LIST_DATE_RANGES[get('date')]) ? get('date') : (get('from') . get('to') !== '' ? 'custom' : '');
if ($range = $datePreset !== '' ? listDateRange($datePreset, get('from'), get('to')) : null) {
    if ($range[0]) {
        $where[] = 'l.log_created_at >= ?';
        $params[] = $range[0];
    }
    if ($range[1]) {
        $where[] = 'l.log_created_at < ?';
        $params[] = $range[1];
    }
}
if (!$global && carrierless($search) !== $search) {
    $where[] = '1 = 0'; // finding rows by a carrier's name would give it away
}
if ($search !== '') {
    $where[] = '(l.log_details LIKE ? OR u.user_name LIKE ? OR l.log_user_name LIKE ? OR u.user_email LIKE ? OR l.log_ip LIKE ? OR au.user_name LIKE ?)';
    array_push($params, ...array_fill(0, 6, '%' . $search . '%'));
}
$whereSql = implode(' AND ', $where);

[$sortKey, $sortDir, $sortSql] = sortParams([
    'time' => 'l.log_created_at',
    'user' => 'COALESCE(u.user_name, l.log_user_name)',
    'action' => 'l.log_action',
    'client' => 'c.client_name',
], 'time');

$joins = 'LEFT JOIN users u ON u.user_id = l.log_user_id LEFT JOIN clients c ON c.client_id = l.log_client_id'
    . ' LEFT JOIN users au ON au.user_id = l.log_admin_user_id';
$columns = 'l.*, u.user_name, u.user_email, u.user_role, c.client_name, au.user_name AS admin_name';
$person = $userFilter ? one('SELECT user_id, user_name FROM users WHERE user_id = ?' . ($global ? '' : ' AND user_client_id = ' . (int) $me['user_client_id']), [$userFilter]) : null;

if (get('csv') === '1') {
    $client = array_column($clients, 'client_name', 'client_id')[$clientFilter] ?? '';
    audit(
        'audit_downloaded',
        $global ? ($client !== '' ? $client : 'Every client') : ($office ? ($person ? $person['user_name'] . '\'s activity' : 'The whole office\'s activity') : 'Their own activity'),
        $faxFilter ?: null,
        $global ? ($clientFilter ?: null) : (int) $me['user_client_id']
    );
    session_write_close();
    set_time_limit(0);
    $out = csvDownload(($global ? 'fax-audit' : 'fax-activity') . ($client !== '' ? '-' . trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($client)), '-') : '') . '-' . date('Y-m-d'));
    csvRow($out, ['Time', 'User', 'Email', 'Used by admin', 'Action', ...($global ? ['Client'] : []), 'Details', 'Fax', 'Fax from', 'Fax to', 'IP address']);
    // Newest first, a few thousand at a time, so a long log doesn't have to fit in memory
    $below = PHP_INT_MAX;
    while ($batch = all(
        "SELECT $columns, f.fax_from, f.fax_to FROM audit_log l $joins
         LEFT JOIN faxes f ON f.fax_id = l.log_fax_id WHERE $whereSql AND l.log_id < ? ORDER BY l.log_id DESC LIMIT 2000",
        array_merge($params, [$below])
    )) {
        foreach ($batch as $r) {
            $below = (int) $r['log_id'];
            csvRow($out, [
                $r['log_created_at'], activityWho($r, $me)[0], $global || $r['user_role'] !== 'admin' ? ($r['user_email'] ?? '') : '',
                $r['log_admin_user_id'] ? ($r['admin_name'] ?? 'a deleted admin') : '', activityName($r['log_action']),
                ...($global ? [$r['client_name'] ?? ''] : []), activityDetails($r, $me), $r['log_fax_id'] ? (int) $r['log_fax_id'] : '',
                $r['fax_from'] ? formatPhone($r['fax_from']) : '', $r['fax_to'] ? formatPhone($r['fax_to']) : '', $r['log_ip'] ?? '',
            ]);
        }
    }
    exit;
}

$perPage = perPage();
$page = currentPage();
$total = (int) val("SELECT COUNT(*) FROM audit_log l $joins WHERE $whereSql", $params);
$offset = ($page - 1) * $perPage;
$rows = all(
    "SELECT $columns FROM audit_log l $joins
     WHERE $whereSql ORDER BY $sortSql $sortDir, l.log_id DESC LIMIT $perPage OFFSET $offset",
    $params
);
$actions = array_column(all("SELECT DISTINCT l.log_action FROM audit_log l LEFT JOIN users u ON u.user_id = l.log_user_id WHERE $scopeSql", $scopeParams), 'log_action');
$actions = array_combine($actions, array_map('activityName', $actions));
asort($actions);
$title = $global ? 'Audit log' : ($office ? 'Activity' : 'My activity');
$self = $global ? '/admin/audit.php' : '/activity.php';

pageHeader($title, $global ? 'admin' : 'activity');
?>
<div class="d-flex flex-wrap flex-lg-nowrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h1 class="h3 mb-0"><?= e($title) ?></h1>
        <?php if (!$global): ?>
            <div class="small text-body-secondary"><?= $office
                ? 'What everyone in your office did here, and what ' . e(config('company_name')) . ' did with your faxes.'
                : 'What you did here, and any sign-ins to your account. Something you don\'t recognize? Change your password and ' . e(supportContact()) . '.' ?></div>
        <?php endif; ?>
    </div>
    <a class="btn btn-outline-secondary text-nowrap<?= $total ? '' : ' disabled' ?>" href="<?= e(queryWith(['csv' => 1, 'page' => null])) ?>"><i class="bi bi-download me-1"></i>CSV (<?= number_format($total) ?>)</a>
</div>

<form class="card card-body mb-3 py-3" method="get">
    <?php if ($faxFilter): ?>
        <input type="hidden" name="fax" value="<?= $faxFilter ?>">
        <div class="small mb-2">Only <a href="/fax.php?id=<?= $faxFilter ?>">fax #<?= $faxFilter ?></a>: who opened, downloaded or changed it. <a href="<?= $self ?>">Show everything</a></div>
    <?php endif; ?>
    <?php if ($global && $person): ?>
        <input type="hidden" name="user" value="<?= $userFilter ?>">
        <div class="small mb-2">Only what <?= e($person['user_name']) ?> did. <a href="<?= $self ?>">Show everything</a></div>
    <?php endif; ?>
    <div class="row g-2 align-items-center">
        <div class="col-12 col-lg">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="<?= $global || $office ? 'Search details, user or IP address' : 'Search details or IP address' ?>">
            </div>
        </div>
        <?php if ($global): ?>
        <div class="col-6 col-lg-auto">
            <select class="form-select" name="client" onchange="this.form.submit()">
                <option value="">All clients</option>
                <?php foreach ($clients as $c): ?>
                    <option value="<?= (int) $c['client_id'] ?>" <?= $clientFilter === (int) $c['client_id'] ? 'selected' : '' ?>><?= e($c['client_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php elseif ($office): ?>
        <div class="col-6 col-lg-auto">
            <select class="form-select" name="user" onchange="this.form.submit()" aria-label="Who">
                <option value="">Everyone</option>
                <?php foreach ($people as $p): ?>
                    <option value="<?= (int) $p['user_id'] ?>" <?= $userFilter === (int) $p['user_id'] ? 'selected' : '' ?>><?= e($p['user_name']) ?><?= (int) $p['user_id'] === (int) $me['user_id'] ? ' (you)' : '' ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="col-6 col-lg-auto">
            <select class="form-select" name="action" onchange="this.form.submit()">
                <option value="">All actions</option>
                <?php foreach ($actions as $a => $label): ?>
                    <option value="<?= e($a) ?>" <?= $actionFilter === $a ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-lg-auto">
            <select class="form-select" name="date" id="dateRange" aria-label="Date">
                <option value="">Any time</option>
                <?php foreach (LIST_DATE_RANGES as $k => $label): ?>
                    <option value="<?= e($k) ?>" <?= $datePreset === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-12 col-lg-auto<?= $datePreset === 'custom' ? '' : ' d-none' ?>" id="customDates">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-calendar3"></i></span>
                <input class="form-control" type="date" name="from" id="dateFrom" value="<?= e($datePreset === 'custom' ? get('from') : '') ?>" max="<?= date('Y-m-d') ?>" aria-label="From">
                <span class="input-group-text">to</span>
                <input class="form-control" type="date" name="to" id="dateTo" value="<?= e($datePreset === 'custom' ? get('to') : '') ?>" max="<?= date('Y-m-d') ?>" aria-label="To">
            </div>
        </div>
        <div class="col-auto"><button class="btn btn-outline-secondary" type="submit">Search</button></div>
    </div>
</form>

<div class="card">
    <?php if (!$rows): ?>
        <div class="card-body text-center text-body-secondary py-5">Nothing logged yet.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0">
                <thead class="table-light">
                <tr>
                    <th><?= sortLink('Time', 'time', $sortKey, $sortDir) ?></th>
                    <?php if ($global || $office): ?><th><?= sortLink('User', 'user', $sortKey, $sortDir) ?></th><?php endif; ?>
                    <th><?= sortLink('Action', 'action', $sortKey, $sortDir) ?></th>
                    <?php if ($global): ?><th><?= sortLink('Client', 'client', $sortKey, $sortDir) ?></th><?php endif; ?>
                    <th>Details</th>
                    <th>IP address</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td class="text-nowrap small"><?= e(fmtDate($r['log_created_at'])) ?></td>
                        <?php [$who, $really] = activityWho($r, $me); ?>
                        <?php if ($global || $office): ?><td class="small"><?= e($who) ?><?php if ($really): ?><div class="text-body-secondary"><?= e($really) ?></div><?php endif; ?></td><?php endif; ?>
                        <td class="small"><?= e(activityName($r['log_action'])) ?>
                            <?php if ($really && !$global && !$office): ?><div class="text-body-secondary"><?= e($really) ?></div><?php endif; ?></td>
                        <?php if ($global): ?><td class="small"><?= e($r['client_name'] ?? '') ?></td><?php endif; ?>
                        <td class="small">
                            <?= e(activityDetails($r, $me)) ?>
                            <?php if ($r['log_fax_id']): ?><a href="/fax.php?id=<?= (int) $r['log_fax_id'] ?>">fax #<?= (int) $r['log_fax_id'] ?></a>
                                <?php if ($global): ?><a class="text-body-secondary ms-1" href="/admin/fax_debug.php?id=<?= (int) $r['log_fax_id'] ?>" title="Debug view"><i class="bi bi-bug"></i></a><?php endif; ?><?php endif; ?>
                        </td>
                        <td class="small text-body-secondary"><?= e($r['log_ip'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?= paginationNav($total, $perPage, $page) ?>
<?php
pageFooter();
