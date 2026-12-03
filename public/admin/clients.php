<?php
/*
 * Admin: clients (the businesses PittPC provides fax to).
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

$admin = requireAdmin();

if (isPost()) {
    csrfCheck();
    $action = post('action');
    $id = (int) post('client_id');

    if ($action === 'save') {
        $name = mb_substr(post('client_name'), 0, 200);
        $notice = post('client_cover_notice');
        if ($name === '') {
            flash('error', 'Enter the client\'s name.');
        } elseif ($id) {
            q('UPDATE clients SET client_name = ?, client_cover_notice = ? WHERE client_id = ?', [$name, $notice !== '' ? $notice : null, $id]);
            audit('client_updated', $name, null, $id);
            flash('success', 'Saved ' . $name . '.');
        } else {
            q('INSERT INTO clients (client_name, client_cover_notice, client_created_at) VALUES (?, ?, NOW())', [$name, $notice !== '' ? $notice : null]);
            $id = lastId();
            audit('client_created', $name, null, $id);
            flash('success', 'Added ' . $name . '. Next, give them a fax number and users.');
        }
    }

    if ($action === 'archive' || $action === 'unarchive') {
        $client = one('SELECT * FROM clients WHERE client_id = ?', [$id]);
        if ($client) {
            q('UPDATE clients SET client_archived_at = ' . ($action === 'archive' ? 'NOW()' : 'NULL') . ' WHERE client_id = ?', [$id]);
            audit('client_' . $action . 'd', $client['client_name'], null, $id);
            flash('success', $action === 'archive'
                ? 'Archived ' . $client['client_name'] . '. Their users can\'t sign in and their numbers stop alerting.'
                : 'Restored ' . $client['client_name'] . '.');
        }
    }

    redirect(queryWith([]));
}

$showArchived = get('archived') === '1';
$search = get('q');
$where = [$showArchived ? 'c.client_archived_at IS NOT NULL' : 'c.client_archived_at IS NULL'];
$params = [];
if ($search !== '') {
    $where[] = 'c.client_name LIKE ?';
    $params[] = '%' . $search . '%';
}
$whereSql = implode(' AND ', $where);

[$sortKey, $sortDir, $sortSql] = sortParams([
    'name' => 'c.client_name',
    'numbers' => 'numbers',
    'users' => 'users',
    'faxes' => 'faxes_30',
    'created' => 'c.client_created_at',
], 'name', 'ASC');

$perPage = perPage();
$page = currentPage();
$total = (int) val("SELECT COUNT(*) FROM clients c WHERE $whereSql", $params);
$offset = ($page - 1) * $perPage;
$clients = all(
    "SELECT c.*,
        (SELECT COUNT(*) FROM fax_numbers n WHERE n.number_client_id = c.client_id) AS numbers,
        (SELECT COUNT(*) FROM users u WHERE u.user_client_id = c.client_id AND u.user_disabled_at IS NULL) AS users,
        (SELECT COUNT(*) FROM faxes f WHERE f.fax_client_id = c.client_id AND f.fax_direction = 'in' AND f.fax_time > NOW() - INTERVAL 30 DAY) AS in_30,
        (SELECT COUNT(*) FROM faxes f WHERE f.fax_client_id = c.client_id AND f.fax_direction = 'out' AND f.fax_time > NOW() - INTERVAL 30 DAY) AS out_30,
        (SELECT COUNT(*) FROM faxes f WHERE f.fax_client_id = c.client_id AND f.fax_time > NOW() - INTERVAL 30 DAY) AS faxes_30
     FROM clients c WHERE $whereSql
     ORDER BY $sortSql $sortDir, c.client_id
     LIMIT $perPage OFFSET $offset",
    $params
);

pageHeader('Clients', 'admin');
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h1 class="h3 mb-0">Clients</h1>
    <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#clientModal" data-title="New client" data-fill='{}'>
        <i class="bi bi-plus-lg me-1"></i>New client
    </button>
</div>

<form class="card card-body mb-3 py-3" method="get">
    <div class="row g-2 align-items-center">
        <div class="col-12 col-lg">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="Search clients">
            </div>
        </div>
        <div class="col-auto">
            <div class="btn-group">
                <a class="btn btn-outline-secondary<?= $showArchived ? '' : ' active' ?>" href="/admin/clients.php">Active</a>
                <a class="btn btn-outline-secondary<?= $showArchived ? ' active' : '' ?>" href="/admin/clients.php?archived=1">Archived</a>
            </div>
        </div>
        <div class="col-auto"><button class="btn btn-outline-secondary" type="submit">Search</button></div>
    </div>
</form>

<div class="card">
    <?php if (!$clients): ?>
        <div class="card-body text-center text-body-secondary py-5">
            <?= $search !== '' ? 'No clients match.' : ($showArchived ? 'No archived clients.' : 'No clients yet. Add your first one.') ?>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                <tr>
                    <th><?= sortLink('Client', 'name', $sortKey, $sortDir) ?></th>
                    <th class="text-end"><?= sortLink('Numbers', 'numbers', $sortKey, $sortDir) ?></th>
                    <th class="text-end"><?= sortLink('Users', 'users', $sortKey, $sortDir) ?></th>
                    <th class="text-end"><?= sortLink('Faxes (30 days)', 'faxes', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Added', 'created', $sortKey, $sortDir) ?></th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($clients as $c): ?>
                    <tr>
                        <td class="fw-semibold"><?= e($c['client_name']) ?></td>
                        <td class="text-end"><a href="/admin/numbers.php?client=<?= (int) $c['client_id'] ?>"><?= (int) $c['numbers'] ?></a></td>
                        <td class="text-end"><a href="/admin/users.php?client=<?= (int) $c['client_id'] ?>"><?= (int) $c['users'] ?></a></td>
                        <td class="text-end">
                            <a class="text-decoration-none" href="/inbox.php?client=<?= (int) $c['client_id'] ?>" title="Received"><i class="bi bi-box-arrow-in-down"></i> <?= (int) $c['in_30'] ?></a>
                            <a class="text-decoration-none ms-2" href="/inbox.php?box=sent&amp;client=<?= (int) $c['client_id'] ?>" title="Sent"><i class="bi bi-box-arrow-up"></i> <?= (int) $c['out_30'] ?></a>
                        </td>
                        <td class="text-nowrap"><?= e(date('M j, Y', strtotime($c['client_created_at']))) ?></td>
                        <td class="text-end">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown" aria-label="Actions"><i class="bi bi-three-dots"></i></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#clientModal" data-title="Edit client"
                                                data-fill="<?= e(json_encode(['client_id' => $c['client_id'], 'client_name' => $c['client_name'], 'client_cover_notice' => $c['client_cover_notice'] ?? ''])) ?>"><i class="bi bi-pencil me-2"></i>Edit</button></li>
                                    <li><a class="dropdown-item" href="/admin/numbers.php?client=<?= (int) $c['client_id'] ?>"><i class="bi bi-telephone me-2"></i>Fax numbers</a></li>
                                    <li><a class="dropdown-item" href="/admin/users.php?client=<?= (int) $c['client_id'] ?>"><i class="bi bi-people me-2"></i>Users</a></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li>
                                        <form method="post" data-confirm="<?= $c['client_archived_at'] ? 'Restore ' . e($c['client_name']) . '?' : 'Archive ' . e($c['client_name']) . '? Their users won\'t be able to sign in.' ?>">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="client_id" value="<?= (int) $c['client_id'] ?>">
                                            <input type="hidden" name="action" value="<?= $c['client_archived_at'] ? 'unarchive' : 'archive' ?>">
                                            <button class="dropdown-item<?= $c['client_archived_at'] ? '' : ' text-danger' ?>" type="submit">
                                                <i class="bi bi-<?= $c['client_archived_at'] ? 'arrow-counterclockwise' : 'archive' ?> me-2"></i><?= $c['client_archived_at'] ? 'Restore' : 'Archive' ?>
                                            </button>
                                        </form>
                                    </li>
                                </ul>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?= paginationNav($total, $perPage, $page) ?>

<div class="modal fade" id="clientModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form class="modal-content" method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="client_id" value="">
            <div class="modal-header">
                <h2 class="modal-title h5">Client</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Name</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-building"></i></span>
                        <input class="form-control" name="client_name" maxlength="200" required>
                    </div>
                    <div class="form-text">Shown at the top of their cover pages.</div>
                </div>
                <div>
                    <label class="form-label">Cover page notice <span class="text-body-secondary small">(optional)</span></label>
                    <textarea class="form-control" name="client_cover_notice" rows="4" placeholder="<?= e(config('cover_notice')) ?>"></textarea>
                    <div class="form-text">Printed small at the bottom of their cover pages. Leave empty to use the standard notice shown above.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<?php
pageFooter();
