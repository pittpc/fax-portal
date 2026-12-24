<?php
/*
 * Admin: audit log of sign-ins, fax views/downloads/sends/deletes and admin changes.
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

requireAdmin();

$clients = all('SELECT client_id, client_name FROM clients ORDER BY client_name');
$clientFilter = (int) get('client');
$actionFilter = get('action');
$search = get('q');

$where = ['1 = 1'];
$params = [];
if ($clientFilter) {
    $where[] = 'l.log_client_id = ?';
    $params[] = $clientFilter;
}
if ($actionFilter !== '') {
    $where[] = 'l.log_action = ?';
    $params[] = $actionFilter;
}
if ($search !== '') {
    $where[] = '(l.log_details LIKE ? OR u.user_name LIKE ? OR u.user_email LIKE ? OR l.log_ip LIKE ? OR au.user_name LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$whereSql = implode(' AND ', $where);

[$sortKey, $sortDir, $sortSql] = sortParams([
    'time' => 'l.log_created_at',
    'user' => 'u.user_name',
    'action' => 'l.log_action',
    'client' => 'c.client_name',
], 'time');

$joins = 'LEFT JOIN users u ON u.user_id = l.log_user_id LEFT JOIN clients c ON c.client_id = l.log_client_id'
    . (schemaAtLeast(9) ? ' LEFT JOIN users au ON au.user_id = l.log_admin_user_id' : ' LEFT JOIN users au ON 1 = 0');
$perPage = perPage();
$page = currentPage();
$total = (int) val("SELECT COUNT(*) FROM audit_log l $joins WHERE $whereSql", $params);
$offset = ($page - 1) * $perPage;
$rows = all(
    "SELECT l.*, u.user_name, u.user_email, c.client_name, au.user_name AS admin_name FROM audit_log l $joins
     WHERE $whereSql ORDER BY $sortSql $sortDir, l.log_id DESC LIMIT $perPage OFFSET $offset",
    $params
);
$actions = array_column(all('SELECT DISTINCT log_action FROM audit_log ORDER BY log_action'), 'log_action');

pageHeader('Audit log', 'admin');
?>
<h1 class="h3 mb-3">Audit log</h1>

<form class="card card-body mb-3 py-3" method="get">
    <div class="row g-2 align-items-center">
        <div class="col-12 col-lg">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="Search details, user or IP address">
            </div>
        </div>
        <div class="col-6 col-lg-auto">
            <select class="form-select" name="client" onchange="this.form.submit()">
                <option value="">All clients</option>
                <?php foreach ($clients as $c): ?>
                    <option value="<?= (int) $c['client_id'] ?>" <?= $clientFilter === (int) $c['client_id'] ? 'selected' : '' ?>><?= e($c['client_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-lg-auto">
            <select class="form-select" name="action" onchange="this.form.submit()">
                <option value="">All actions</option>
                <?php foreach ($actions as $a): ?>
                    <option value="<?= e($a) ?>" <?= $actionFilter === $a ? 'selected' : '' ?>><?= e(ucfirst(str_replace('_', ' ', $a))) ?></option>
                <?php endforeach; ?>
            </select>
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
                    <th><?= sortLink('User', 'user', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Action', 'action', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Client', 'client', $sortKey, $sortDir) ?></th>
                    <th>Details</th>
                    <th>IP address</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td class="text-nowrap small"><?= e(fmtDate($r['log_created_at'])) ?></td>
                        <td class="small"><?= e($r['user_name'] ?? ($r['log_user_id'] ? 'Deleted user #' . $r['log_user_id'] : 'System')) ?>
                            <?php if (!empty($r['log_admin_user_id'])): ?><div class="text-body-secondary">really <?= e($r['admin_name'] ?? 'a deleted admin') ?></div><?php endif; ?></td>
                        <td class="small"><?= e(ucfirst(str_replace('_', ' ', $r['log_action']))) ?></td>
                        <td class="small"><?= e($r['client_name'] ?? '') ?></td>
                        <td class="small">
                            <?= e($r['log_details'] ?? '') ?>
                            <?php if ($r['log_fax_id']): ?><a href="/fax.php?id=<?= (int) $r['log_fax_id'] ?>">fax #<?= (int) $r['log_fax_id'] ?></a>
                                <a class="text-body-secondary ms-1" href="/admin/fax_debug.php?id=<?= (int) $r['log_fax_id'] ?>" title="Debug view"><i class="bi bi-bug"></i></a><?php endif; ?>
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
