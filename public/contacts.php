<?php
/*
 * Contacts: the fax numbers an office sends to, with names. Shared by everyone at the client.
 * Admins see every client's.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
$admin = isAdmin($user);
$clients = contactClients($user);

if (isPost()) {
    csrfCheck();
    $action = post('action');
    $back = safeNext(post('back'), '/contacts.php');
    $contact = post('contact_id') !== '' ? findContactForUser($user, (int) post('contact_id')) : null;
    $clientId = $contact ? (int) $contact['contact_client_id'] : ($admin ? (int) post('client_id') : (int) $user['user_client_id']);

    if ($action === 'save') {
        if (post('contact_id') !== '' && !$contact) {
            flash('error', 'That contact isn\'t there any more.');
        } elseif (!isset($clients[$clientId])) {
            flash('error', 'Choose which client this contact is for.');
        } else {
            $problem = saveContact($clientId, post('contact_name'), post('contact_fax'), post('contact_note'), $contact ? (int) $contact['contact_id'] : 0);
            flash($problem ? 'error' : 'success', $problem ?? 'Saved ' . post('contact_name') . '.');
        }
    }

    if ($action === 'delete' && $contact) {
        q('DELETE FROM contacts WHERE contact_id = ?', [$contact['contact_id']]);
        audit('contact_deleted', $contact['contact_name'] . ', ' . formatPhone($contact['contact_fax']), null, $clientId);
        flash('success', 'Deleted ' . $contact['contact_name'] . '. Their faxes stay.');
    }

    if ($action === 'import') {
        $file = $_FILES['file'] ?? null;
        if (!isset($clients[$clientId])) {
            flash('error', 'Choose which client these contacts are for.');
        } elseif (!$file || is_array($file['error']) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            flash('error', 'Choose a CSV file.');
        } elseif ($file['size'] > 1048576 || str_contains((string) file_get_contents($file['tmp_name'], false, null, 0, 4096), "\0")) {
            flash('error', 'That isn\'t a CSV file. In Excel, use Save As and pick CSV.');
        } else {
            $r = importContacts($clientId, $file['tmp_name']);
            $bad = count($r['problems']);
            $msg = 'Added ' . $r['added'] . ' contact' . ($r['added'] === 1 ? '' : 's') . '.'
                . ($r['kept'] ? ' ' . $r['kept'] . ' already saved, left as ' . ($r['kept'] === 1 ? 'it was.' : 'they were.') : '');
            if ($bad) {
                $shown = array_slice($r['problems'], 0, 5, true);
                $msg .= ' ' . $bad . ' line' . ($bad === 1 ? '' : 's') . ' couldn\'t be added: '
                    . implode(' ', array_map(fn ($l, $why) => 'Line ' . $l . ': ' . $why, array_keys($shown), $shown)) . ($bad > 5 ? ' And ' . ($bad - 5) . ' more.' : '');
            }
            flash($bad ? 'warning' : 'success', $msg);
        }
    }

    redirect($back);
}

$search = get('q');
$clientFilter = $admin ? (int) get('client') : 0;
$ids = $clientFilter && isset($clients[$clientFilter]) ? [$clientFilter] : array_keys($clients);
$where = $ids ? 'ct.contact_client_id IN (' . placeholders($ids) . ')' : '0 = 1';
$params = $ids;
if ($search !== '') {
    $cond = 'ct.contact_name LIKE ? OR ct.contact_note LIKE ?';
    array_push($params, '%' . $search . '%', '%' . $search . '%');
    $digits = preg_replace('/\D+/', '', $search);
    if (strlen($digits) >= 3) {
        $cond .= ' OR ct.contact_fax LIKE ?';
        $params[] = '%' . normalizeNumber($digits) . '%';
    }
    $where .= " AND ($cond)";
}

[$sortKey, $sortDir, $sortSql] = sortParams(['name' => 'ct.contact_name', 'fax' => 'ct.contact_fax', 'client' => 'c.client_name', 'last' => 'last_sent'], 'name', 'ASC');
$perPage = perPage();
$page = currentPage();
$total = (int) val("SELECT COUNT(*) FROM contacts ct WHERE $where", $params);
$offset = ($page - 1) * $perPage;
[$scope, $scopeParams] = faxScope($user);
$contacts = all(
    "SELECT ct.*, c.client_name,
        (SELECT MAX(f.fax_time) FROM faxes f WHERE f.fax_client_id = ct.contact_client_id AND f.fax_direction = 'out' AND f.fax_to = ct.contact_fax AND f.fax_status <> 'waiting' AND f.fax_deleted_at IS NULL AND $scope) AS last_sent
     FROM contacts ct JOIN clients c ON c.client_id = ct.contact_client_id
     WHERE $where ORDER BY $sortSql $sortDir, ct.contact_id LIMIT $perPage OFFSET $offset",
    array_merge($scopeParams, $params)
);

pageHeader('Contacts', $admin ? 'admin' : 'contacts');
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h1 class="h3 mb-0">Contacts</h1>
    <div class="d-flex gap-2">
        <button class="btn btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="#importModal"><i class="bi bi-upload me-1"></i>Import</button>
        <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#contactModal" data-title="New contact" data-mode="new"
                data-fill="<?= e(json_encode(['client_id' => $clientFilter ?: ''])) ?>"><i class="bi bi-plus-lg me-1"></i>New contact</button>
    </div>
</div>

<form class="card card-body mb-3 py-3" method="get">
    <div class="row g-2 align-items-center">
        <div class="col-12 col-lg">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="Search by name, fax number or note">
            </div>
        </div>
        <?php if ($admin): ?>
            <div class="col-auto">
                <select class="form-select" name="client" onchange="this.form.submit()">
                    <option value="">All clients</option>
                    <?php foreach ($clients as $id => $name): ?>
                        <option value="<?= (int) $id ?>" <?= $clientFilter === (int) $id ? 'selected' : '' ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <div class="col-auto"><button class="btn btn-outline-secondary" type="submit">Search</button></div>
    </div>
</form>

<div class="card">
    <?php if (!$contacts): ?>
        <div class="card-body text-center text-body-secondary py-5">
            <i class="bi bi-person-rolodex display-6 d-block mb-2"></i>
            <?= $search !== '' || $clientFilter ? 'No contacts match.' : 'No contacts yet. Save the offices you fax often, and pick them when you send. Everyone at ' . e($admin ? 'the client' : $user['client_name']) . ' shares them.' ?>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                <tr>
                    <th><?= sortLink('Name', 'name', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Fax number', 'fax', $sortKey, $sortDir) ?></th>
                    <?php if ($admin): ?><th><?= sortLink('Client', 'client', $sortKey, $sortDir) ?></th><?php endif; ?>
                    <th>Note</th>
                    <th><?= sortLink('Last sent', 'last', $sortKey, $sortDir) ?></th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($contacts as $c): ?>
                    <tr>
                        <td class="fw-semibold"><?= e($c['contact_name']) ?></td>
                        <td class="text-nowrap"><?= e(formatPhone($c['contact_fax'])) ?></td>
                        <?php if ($admin): ?><td><?= e($c['client_name']) ?></td><?php endif; ?>
                        <td class="small"><?= e($c['contact_note'] ?? '') ?></td>
                        <td class="text-nowrap small"><?= $c['last_sent'] ? e(fmtDateShort($c['last_sent'])) : '<span class="text-body-secondary">Never</span>' ?></td>
                        <td class="text-end text-nowrap">
                            <a class="btn btn-sm btn-outline-primary" href="<?= e(url('send.php', ['to' => $c['contact_fax'], 'to_name' => $c['contact_name']] + ($admin ? ['client' => $c['contact_client_id']] : []))) ?>"><i class="bi bi-send me-1"></i>Send</a>
                            <div class="dropdown d-inline-block">
                                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown" aria-label="Actions"><i class="bi bi-three-dots"></i></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#contactModal" data-title="Edit contact"
                                                data-fill="<?= e(json_encode(['contact_id' => $c['contact_id'], 'contact_name' => $c['contact_name'], 'contact_fax' => formatPhone($c['contact_fax']), 'contact_note' => $c['contact_note'] ?? ''])) ?>"><i class="bi bi-pencil me-2"></i>Edit</button></li>
                                    <li><a class="dropdown-item" href="<?= e(url('inbox.php', ['box' => 'all', 'q' => $c['contact_fax']] + ($admin ? ['client' => $c['contact_client_id']] : []))) ?>"><i class="bi bi-files me-2"></i>Faxes</a></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li>
                                        <form method="post" data-confirm="Delete <?= e($c['contact_name']) ?> from the contacts? Their faxes stay.">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="contact_id" value="<?= (int) $c['contact_id'] ?>">
                                            <input type="hidden" name="back" value="<?= e(queryWith([])) ?>">
                                            <button class="dropdown-item text-danger" type="submit"><i class="bi bi-trash me-2"></i>Delete</button>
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

<?= contactModal($clients, queryWith([])) ?>

<div class="modal fade" id="importModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="post" enctype="multipart/form-data">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="import">
            <div class="modal-header">
                <h2 class="modal-title h5">Import contacts</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php if ($admin): ?>
                    <div class="mb-3">
                        <label class="form-label" for="importClient">Client</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-building"></i></span>
                            <select class="form-select" id="importClient" name="client_id" required>
                                <option value="">Choose a client</option>
                                <?php foreach ($clients as $id => $name): ?>
                                    <option value="<?= (int) $id ?>" <?= $clientFilter === (int) $id ? 'selected' : '' ?>><?= e($name) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                <?php endif; ?>
                <label class="form-label" for="importFile">CSV file</label>
                <input class="form-control" type="file" id="importFile" name="file" accept=".csv,text/csv,text/plain" required>
                <div class="form-text">One contact per line: name, fax number, and a note if you like. An Outlook export works too. From Excel, use Save As and pick CSV. Numbers you already have are left as they are.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Import</button>
            </div>
        </form>
    </div>
</div>
<?php
pageFooter();
