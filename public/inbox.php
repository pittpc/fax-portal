<?php
/*
 * Fax lists: Received (default), Sent, All (both together), and for admins Unassigned
 * (faxes on Skyetel numbers not yet given to a client).
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
$admin = isAdmin($user);
$perPage = perPage();

$box = get('box', 'received');
if (!in_array($box, ['received', 'sent', 'all', 'unassigned'], true) || ($box === 'unassigned' && !$admin)) {
    $box = 'received';
}

$numbers = userNumbers($user);
$myNumberIds = array_map(fn ($n) => (int) $n['number_id'], $numbers);
[$scope, $params] = faxScope($user);

// Mark all as read: client users only (PittPC staff opening faxes doesn't mark them read for the client either)
$unreadSql = "FROM faxes f WHERE f.fax_direction = 'in' AND f.fax_status = 'received' AND f.fax_read_at IS NULL
              AND f.fax_deleted_at IS NULL AND f.fax_client_id IS NOT NULL AND $scope";
$canMarkRead = !$admin && in_array($box, ['received', 'all'], true);
if (isPost()) {
    csrfCheck();
    if (post('action') === 'mark_all_read' && $canMarkRead) {
        $marked = q("UPDATE faxes f SET f.fax_read_at = NOW(), f.fax_read_by_user_id = ? " . substr($unreadSql, strpos($unreadSql, 'WHERE')), array_merge([(int) $user['user_id']], $params))->rowCount();
        if ($marked) {
            audit('faxes_marked_read', 'Marked ' . $marked . ' fax' . ($marked === 1 ? '' : 'es') . ' as read', null, (int) $user['user_client_id']);
        }
        flash('success', $marked ? 'Marked ' . $marked . ' fax' . ($marked === 1 ? '' : 'es') . ' as read.' : 'Nothing was unread.');
    }
    redirect(queryWith([]));
}
$unreadTotal = $canMarkRead ? (int) val("SELECT COUNT(*) $unreadSql", $params) : 0;

$where = ['f.fax_deleted_at IS NULL', $scope];
if ($box === 'received') {
    $where[] = "f.fax_direction = 'in' AND f.fax_client_id IS NOT NULL";
} elseif ($box === 'sent') {
    $where[] = "f.fax_direction = 'out' AND f.fax_client_id IS NOT NULL";
} elseif ($box === 'all') {
    $where[] = 'f.fax_client_id IS NOT NULL';
} else {
    $where[] = 'f.fax_client_id IS NULL';
}

// Filters: search, client (admins), status and date
$clients = $admin ? all('SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL ORDER BY client_name') : [];
$clientFilter = $admin ? (int) get('client') : 0;
if ($clientFilter && $box !== 'unassigned') {
    $where[] = 'f.fax_client_id = ?';
    $params[] = $clientFilter;
}

// One number's faxes: linked from Fax numbers and the fax machine alerts
$numberFilter = null;
foreach ($box === 'unassigned' ? [] : $numbers as $n) {
    if ((int) $n['number_id'] === (int) get('number')) {
        $numberFilter = $n;
        $where[] = 'f.fax_number_id = ?';
        $params[] = (int) $n['number_id'];
    }
}

$statusFilter = get('status');
$statusOptions = match ($box) {
    'sent' => ['sending' => 'Sending', 'delivered' => 'Delivered', 'failed' => 'Failed'],
    'all' => ['new' => 'New', 'received' => 'Received', 'sending' => 'Sending', 'delivered' => 'Delivered', 'failed' => 'Failed'],
    default => ['new' => 'New', 'received' => 'Received', 'failed' => 'Not received'],
};
if (isset($statusOptions[$statusFilter])) {
    if ($statusFilter === 'new') {
        $where[] = "f.fax_status = 'received' AND f.fax_read_at IS NULL";
    } else {
        $where[] = 'f.fax_status = ?';
        $params[] = $statusFilter;
    }
}

$search = get('q');
if ($search !== '') {
    $digits = preg_replace('/\D+/', '', $search);
    $like = '%' . $search . '%';
    $cond = 'f.fax_subject LIKE ? OR f.fax_recipient_name LIKE ? OR n.number_label LIKE ? OR c.client_name LIKE ?';
    $condParams = [$like, $like, $like, $like];
    if (strlen($digits) >= 3) {
        $cond .= ' OR f.fax_from LIKE ? OR f.fax_to LIKE ?';
        $condParams[] = '%' . normalizeNumber($digits) . '%';
        $condParams[] = '%' . normalizeNumber($digits) . '%';
    }
    $where[] = "($cond)";
    $params = array_merge($params, $condParams);
}

// Date: a preset, or "Pick dates" for a from/to range
$datePreset = get('date');
$dateFrom = get('from');
$dateTo = get('to');
if ($datePreset === '' && ($dateFrom !== '' || $dateTo !== '')) {
    $datePreset = 'custom';
}
if (!isset(LIST_DATE_RANGES[$datePreset])) {
    $datePreset = '';
}
$range = $datePreset !== '' ? listDateRange($datePreset, $dateFrom, $dateTo) : null;
if ($range) {
    if ($range[0]) {
        $where[] = 'f.fax_time >= ?';
        $params[] = $range[0];
    }
    if ($range[1]) {
        $where[] = 'f.fax_time < ?';
        $params[] = $range[1];
    }
}

[$sortKey, $sortDir, $sortSql] = sortParams([
    'date' => 'f.fax_time',
    'from' => 'f.fax_from',
    'to' => 'f.fax_to',
    'pages' => 'f.fax_pages',
    'status' => 'f.fax_status',
    'client' => 'c.client_name',
    'line' => 'n.number_label',
    // All: the other side of the fax, and received/sent
    'with' => "CASE WHEN f.fax_direction = 'in' THEN f.fax_from ELSE f.fax_to END",
    'type' => 'f.fax_direction',
], 'date');

$whereSql = implode(' AND ', $where);
$joins = 'LEFT JOIN fax_numbers n ON n.number_id = f.fax_number_id
          LEFT JOIN clients c ON c.client_id = f.fax_client_id
          LEFT JOIN users u ON u.user_id = f.fax_sent_by_user_id';

$page = currentPage();
$total = (int) val("SELECT COUNT(*) FROM faxes f $joins WHERE $whereSql", $params);
$offset = ($page - 1) * $perPage;
$faxes = all(
    "SELECT f.*, n.number_label, n.number_digits, c.client_name, u.user_name AS sent_by_name
     FROM faxes f $joins WHERE $whereSql
     ORDER BY $sortSql $sortDir, f.fax_id $sortDir
     LIMIT $perPage OFFSET $offset",
    $params
);

$titles = ['received' => 'Received faxes', 'sent' => 'Sent faxes', 'all' => 'All faxes', 'unassigned' => 'Unassigned faxes'];
$filtering = $search !== '' || $clientFilter || $numberFilter || isset($statusOptions[$statusFilter]) || $range !== null;
$showClient = $admin && $box !== 'unassigned';
$showLine = count($numbers) > 1 || $admin;

$lineText = function (array $f): string {
    if ($f['number_label']) {
        return $f['number_label'];
    }
    return formatPhone($f['fax_direction'] === 'in' ? $f['fax_to'] : $f['fax_from']);
};

pageHeader($titles[$box], $box);
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-<?= retentionDays() ? '1' : '3' ?>">
    <h1 class="h3 mb-0"><?= e($titles[$box]) ?></h1>
    <?php if ($unreadTotal): ?>
        <form method="post" action="<?= e(queryWith([])) ?>" data-confirm="Mark all <?= $unreadTotal ?> new fax<?= $unreadTotal === 1 ? '' : 'es' ?> as read?">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="mark_all_read">
            <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-envelope-open me-1"></i>Mark all as read (<?= $unreadTotal ?>)</button>
        </form>
    <?php endif; ?>
</div>
<?php if (retentionDays()): ?>
    <p class="small text-body-secondary mb-3"><i class="bi bi-clock-history me-1"></i><?= e(retentionNotice()) ?></p>
<?php endif; ?>

<?php if ($box === 'unassigned'): ?>
    <div class="alert alert-info small">These came in on (or went out from) Skyetel numbers that aren't set up here yet. Add the number under
        <a href="/admin/numbers.php">Fax numbers</a> and its faxes move to that client.</div>
<?php endif; ?>

<form class="card card-body mb-3 py-3" method="get" action="/inbox.php">
    <input type="hidden" name="box" value="<?= e($box) ?>">
    <?php if ($numberFilter): ?>
        <input type="hidden" name="number" value="<?= (int) $numberFilter['number_id'] ?>">
        <div class="small mb-2">Only faxes on <strong><?= e(numberText($numberFilter)) ?></strong>.
            <a href="<?= e(queryWith(['number' => null, 'page' => null])) ?>">Show all numbers</a></div>
    <?php endif; ?>
    <div class="row g-2 align-items-center">
        <div class="col-12 col-lg">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="Search by fax number, name or subject">
            </div>
        </div>
        <?php if ($showClient && $clients): ?>
            <div class="col-6 col-lg-auto">
                <select class="form-select" name="client" onchange="this.form.submit()">
                    <option value="">All clients</option>
                    <?php foreach ($clients as $c): ?>
                        <option value="<?= (int) $c['client_id'] ?>" <?= $clientFilter === (int) $c['client_id'] ? 'selected' : '' ?>><?= e($c['client_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <?php if ($box !== 'unassigned'): ?>
            <div class="col-6 col-lg-auto">
                <select class="form-select" name="status" onchange="this.form.submit()">
                    <option value="">Any status</option>
                    <?php foreach ($statusOptions as $k => $label): ?>
                        <option value="<?= e($k) ?>" <?= $statusFilter === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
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
                <input class="form-control" type="date" name="from" id="dateFrom" value="<?= e($datePreset === 'custom' ? $dateFrom : '') ?>" max="<?= date('Y-m-d') ?>" aria-label="From">
                <span class="input-group-text">to</span>
                <input class="form-control" type="date" name="to" id="dateTo" value="<?= e($datePreset === 'custom' ? $dateTo : '') ?>" max="<?= date('Y-m-d') ?>" aria-label="To">
            </div>
        </div>
        <div class="col-auto d-flex gap-2">
            <button class="btn btn-outline-secondary" type="submit">Search</button>
            <?php if ($filtering): ?>
                <a class="btn btn-link px-1" href="/inbox.php?box=<?= e($box) ?>">Clear</a>
            <?php endif; ?>
        </div>
    </div>
</form>

<div class="card">
    <?php if (!$faxes): ?>
        <div class="card-body text-center text-body-secondary py-5">
            <i class="bi bi-<?= $box === 'sent' ? 'send' : ($box === 'all' ? 'files' : 'inbox') ?> display-6 d-block mb-2"></i>
            <?php if ($filtering): ?>
                No faxes match your filters.
            <?php elseif ($box === 'all' && !$numbers && !$admin): ?>
                Your account doesn't have a fax number yet. Contact <?= e(config('company_name')) ?>.
            <?php elseif ($box === 'all'): ?>
                No faxes yet. Faxes you send and receive will show up here.
            <?php elseif ($box === 'sent'): ?>
                You haven't sent any faxes yet. <a href="/send.php">Send one</a>.
            <?php elseif (!$numbers && !$admin): ?>
                Your account doesn't have a fax number yet. Contact <?= e(config('company_name')) ?>.
            <?php else: ?>
                No faxes yet. They'll show up here as they come in.
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 fax-table">
                <thead class="table-light">
                <tr>
                    <?php if ($box === 'received'): ?>
                        <th><?= sortLink('From', 'from', $sortKey, $sortDir) ?></th>
                        <?php if ($showLine): ?><th><?= sortLink('To', 'line', $sortKey, $sortDir) ?></th><?php endif; ?>
                        <?php if ($showClient): ?><th><?= sortLink('Client', 'client', $sortKey, $sortDir) ?></th><?php endif; ?>
                        <th class="text-end"><?= sortLink('Pages', 'pages', $sortKey, $sortDir) ?></th>
                        <th><?= sortLink('Status', 'status', $sortKey, $sortDir) ?></th>
                        <th><?= sortLink('Received', 'date', $sortKey, $sortDir) ?></th>
                    <?php elseif ($box === 'sent'): ?>
                        <th><?= sortLink('To', 'to', $sortKey, $sortDir) ?></th>
                        <?php if ($showLine): ?><th><?= sortLink('From', 'line', $sortKey, $sortDir) ?></th><?php endif; ?>
                        <?php if ($showClient): ?><th><?= sortLink('Client', 'client', $sortKey, $sortDir) ?></th><?php endif; ?>
                        <th class="text-end"><?= sortLink('Pages', 'pages', $sortKey, $sortDir) ?></th>
                        <th><?= sortLink('Status', 'status', $sortKey, $sortDir) ?></th>
                        <th><?= sortLink('Sent', 'date', $sortKey, $sortDir) ?></th>
                        <th>Sent by</th>
                    <?php elseif ($box === 'all'): ?>
                        <th><?= sortLink('Type', 'type', $sortKey, $sortDir) ?></th>
                        <th><?= sortLink('Fax number', 'with', $sortKey, $sortDir) ?></th>
                        <?php if ($showLine): ?><th><?= sortLink('Our number', 'line', $sortKey, $sortDir) ?></th><?php endif; ?>
                        <?php if ($showClient): ?><th><?= sortLink('Client', 'client', $sortKey, $sortDir) ?></th><?php endif; ?>
                        <th class="text-end"><?= sortLink('Pages', 'pages', $sortKey, $sortDir) ?></th>
                        <th><?= sortLink('Status', 'status', $sortKey, $sortDir) ?></th>
                        <th><?= sortLink('Time', 'date', $sortKey, $sortDir) ?></th>
                    <?php else: ?>
                        <th>Direction</th>
                        <th><?= sortLink('From', 'from', $sortKey, $sortDir) ?></th>
                        <th><?= sortLink('To', 'to', $sortKey, $sortDir) ?></th>
                        <th class="text-end"><?= sortLink('Pages', 'pages', $sortKey, $sortDir) ?></th>
                        <th><?= sortLink('Status', 'status', $sortKey, $sortDir) ?></th>
                        <th><?= sortLink('Time', 'date', $sortKey, $sortDir) ?></th>
                    <?php endif; ?>
                    <th class="text-end"></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($faxes as $f):
                    $unread = $f['fax_direction'] === 'in' && $f['fax_status'] === 'received' && !$f['fax_read_at'];
                    $href = '/fax.php?id=' . (int) $f['fax_id'];
                    ?>
                    <tr class="<?= $unread ? 'fw-semibold' : '' ?>" data-href="<?= e($href) ?>">
                        <?php if ($box === 'received'): ?>
                            <td><?= $unread ? '<span class="unread-dot me-2"></span>' : '' ?><a class="text-reset text-decoration-none" href="<?= e($href) ?>"><?= e(formatPhone($f['fax_from'])) ?></a></td>
                            <?php if ($showLine): ?><td><?= e($lineText($f)) ?></td><?php endif; ?>
                            <?php if ($showClient): ?><td><?= e($f['client_name']) ?></td><?php endif; ?>
                            <td class="text-end"><?= $f['fax_pages'] ? (int) $f['fax_pages'] : '' ?></td>
                            <td><?= faxStatusBadge($f, $unread) ?></td>
                            <td class="text-nowrap" title="<?= e(fmtDate($f['fax_time'])) ?>"><?= e(fmtDateShort($f['fax_time'])) ?></td>
                        <?php elseif ($box === 'sent'): ?>
                            <td>
                                <a class="text-reset text-decoration-none" href="<?= e($href) ?>"><?= e(formatPhone($f['fax_to'])) ?></a>
                                <?php if ($f['fax_recipient_name'] || $f['fax_subject']): ?>
                                    <div class="small text-body-secondary text-truncate fax-sub"><?= e(implode(' · ', array_filter([$f['fax_recipient_name'], $f['fax_subject']]))) ?></div>
                                <?php endif; ?>
                            </td>
                            <?php if ($showLine): ?><td><?= e($lineText($f)) ?></td><?php endif; ?>
                            <?php if ($showClient): ?><td><?= e($f['client_name']) ?></td><?php endif; ?>
                            <td class="text-end"><?= $f['fax_pages'] ? (int) $f['fax_pages'] : '' ?></td>
                            <td><?= faxStatusBadge($f) ?></td>
                            <td class="text-nowrap" title="<?= e(fmtDate($f['fax_time'])) ?>"><?= e(fmtDateShort($f['fax_time'])) ?></td>
                            <td class="small"><?= e($f['sent_by_name'] ?? faxSourceLabel($f)) ?></td>
                        <?php elseif ($box === 'all'):
                            $in = $f['fax_direction'] === 'in';
                            $sub = $in ? [] : array_filter([$f['fax_recipient_name'], $f['fax_subject']]);
                            ?>
                            <td class="text-nowrap small">
                                <?= $unread ? '<span class="unread-dot me-2"></span>' : '' ?>
                                <i class="bi bi-<?= $in ? 'box-arrow-in-down text-primary' : 'box-arrow-up text-success' ?> me-1"></i><?= $in ? 'Received' : 'Sent' ?>
                            </td>
                            <td>
                                <a class="text-reset text-decoration-none" href="<?= e($href) ?>"><?= e(formatPhone($in ? $f['fax_from'] : $f['fax_to'])) ?></a>
                                <?php if ($sub): ?>
                                    <div class="small text-body-secondary text-truncate fax-sub fw-normal"><?= e(implode(' · ', $sub)) ?></div>
                                <?php endif; ?>
                            </td>
                            <?php if ($showLine): ?><td><?= e($lineText($f)) ?></td><?php endif; ?>
                            <?php if ($showClient): ?><td><?= e($f['client_name']) ?></td><?php endif; ?>
                            <td class="text-end"><?= $f['fax_pages'] ? (int) $f['fax_pages'] : '' ?></td>
                            <td><?= faxStatusBadge($f, $unread) ?></td>
                            <td class="text-nowrap" title="<?= e(fmtDate($f['fax_time'])) ?>"><?= e(fmtDateShort($f['fax_time'])) ?></td>
                        <?php else: ?>
                            <td><?= $f['fax_direction'] === 'in' ? '<i class="bi bi-box-arrow-in-down"></i> In' : '<i class="bi bi-box-arrow-up"></i> Out' ?></td>
                            <td><a class="text-reset text-decoration-none" href="<?= e($href) ?>"><?= e(formatPhone($f['fax_from'])) ?></a></td>
                            <td><?= e(formatPhone($f['fax_to'])) ?></td>
                            <td class="text-end"><?= $f['fax_pages'] ? (int) $f['fax_pages'] : '' ?></td>
                            <td><?= faxStatusBadge($f) ?></td>
                            <td class="text-nowrap" title="<?= e(fmtDate($f['fax_time'])) ?>"><?= e(fmtDateShort($f['fax_time'])) ?></td>
                        <?php endif; ?>
                        <td class="text-end text-nowrap">
                            <?php if ($f['fax_direction'] === 'out' && $f['fax_status'] === 'failed' && empty($f['fax_resent_fax_id']) && $box !== 'unassigned' && !faxResendBlocker($f, $myNumberIds)): ?>
                                <form method="post" action="/fax.php" class="d-inline" data-confirm="Send this fax to <?= e(formatPhone($f['fax_to'])) ?> again?">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="id" value="<?= (int) $f['fax_id'] ?>">
                                    <input type="hidden" name="action" value="resend">
                                    <button class="btn btn-sm btn-outline-primary" type="submit" title="Send again"><i class="bi bi-arrow-repeat"></i></button>
                                </form>
                            <?php endif; ?>
                            <?php if ($f['fax_file']): ?>
                                <?php if (faxRemovalSoon($f)): ?>
                                    <span class="text-warning me-2" tabindex="0" data-bs-toggle="tooltip"
                                          data-bs-title="The document is removed <?= e(faxRemovalDateText($f) === 'today' ? 'today' : 'after ' . faxRemovalDateText($f)) ?>. Download it to keep it."><i class="bi bi-hourglass-split"></i></span>
                                <?php endif; ?>
                                <a class="btn btn-sm btn-outline-secondary" href="/file.php?id=<?= (int) $f['fax_id'] ?>&dl=1" title="Download"><i class="bi bi-download"></i></a>
                            <?php elseif ($f['fax_purged_at']): ?>
                                <span class="text-body-secondary" tabindex="0" data-bs-toggle="tooltip"
                                      data-bs-title="Document removed on <?= e(date('M j, Y', strtotime($f['fax_purged_at']))) ?><?= retentionDays() ? ' (faxes are kept ' . retentionDays() . ' days)' : '' ?>"><i class="bi bi-file-earmark-x"></i></span>
                            <?php endif; ?>
                        </td>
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
