<?php
/*
 * Secure links (src/links.php): what the buttons on a fax's page do, and the list of every link this user may see.
 * Client users see the links to faxes they can see themselves, global admins everyone's.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
$admin = isAdmin($user);

if (isPost()) {
    csrfCheck();
    $action = post('action');

    if ($action === 'make') {
        $fax = findFaxForUser($user, (int) post('fax_id'));
        $client = $fax && $fax['fax_client_id'] ? one('SELECT * FROM clients WHERE client_id = ?', [$fax['fax_client_id']]) : null;
        if (!$client) {
            redirect('/inbox.php');
        }
        try {
            $form = ['for' => post('for'), 'email' => post('email'), 'expiry' => post('expiry'), 'until' => post('until'), 'views' => post('views'),
                'access' => post('access'), 'password' => post('password'), 'phone' => post('phone'), 'notify' => post('notify') === '1'];
            $made = makeFaxLink($user, $fax, $client, $form);
            $link = one(linkSql() . ' WHERE l.link_id = ?', [$made['id']]);
            $_SESSION['link_made'] = $made + ['for' => $link['link_for'], 'email' => $link['link_email'], 'phone' => $link['link_phone'], 'until' => $link['link_expires_at']];
        } catch (FaxFormException $e) {
            flash('error', 'No link was made: ' . $e->getMessage());
        } catch (RuntimeException $e) {
            error_log('Making a link to fax ' . $fax['fax_id'] . ': ' . $e->getMessage()); // secret.key is missing, say
            flash('error', 'No link was made. ' . ($admin ? $e->getMessage() : 'Please ' . supportContact() . '.'));
        }
        redirect('/fax.php?id=' . (int) $fax['fax_id']);
    }

    $link = findLinkForUser($user, (int) post('link_id'));
    if ($link && $action === 'off' && endFaxLink((int) $link['link_id'], 'off')) {
        audit('link_off', 'For ' . $link['link_for'], (int) $link['fax_id'], (int) $link['fax_client_id']);
        flash('success', 'The link for ' . $link['link_for'] . ' is turned off.');
    }
    // They called: whoever took the call checked who it was, so the password can be read out, or it's written down that they got it
    if ($link && $action === 'called' && post('checked') === '1') {
        $first = q('UPDATE fax_links SET link_called_at = NOW(), link_called_by = ? WHERE link_id = ? AND link_called_at IS NULL', [$user['user_name'], $link['link_id']])->rowCount() > 0;
        if ($link['link_password_hash'] === null) {
            audit('link_called', $link['link_for'] . ' confirmed they received it', (int) $link['fax_id'], (int) $link['fax_client_id']);
            flash('success', 'Written down that ' . $link['link_for'] . ' called to confirm.');
        } elseif (linkState($link) === 'active' && ($password = decryptSecret((string) $link['link_password'])) !== null) {
            audit('link_password_shown', 'After checking who called, for ' . $link['link_for'], (int) $link['fax_id'], (int) $link['fax_client_id']);
            $_SESSION['link_password'] = ['for' => $link['link_for'], 'password' => $password];
        } else {
            flash('error', 'That password can\'t be shown any more. Make a new link instead.');
        }
    }
    redirect(safeNext(post('back'), '/links.php'));
}

$perPage = perPage();
[$scope, $params] = faxScope($user);
$where = ['f.fax_deleted_at IS NULL', $scope];

$clients = $admin ? all('SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL ORDER BY client_name') : [];
if ($clientFilter = $admin ? (int) get('client') : 0) {
    $where[] = 'f.fax_client_id = ?';
    $params[] = $clientFilter;
}
if ($faxFilter = (int) get('fax')) {
    $where[] = 'l.link_fax_id = ?';
    $params[] = $faxFilter;
}
$status = in_array(get('status'), ['active', 'over'], true) ? get('status') : '';
if ($status !== '') {
    $where[] = ($status === 'active' ? '' : 'NOT ') . '(' . linkActiveSql() . ')';
}
if (($search = get('q')) !== '') {
    $digits = preg_replace('/\D+/', '', $search);
    $where[] = '(l.link_for LIKE ? OR l.link_email LIKE ? OR l.link_user_name LIKE ?' . (strlen($digits) >= 3 ? ' OR f.fax_from LIKE ? OR f.fax_to LIKE ?' : '') . ')';
    array_push($params, ...array_fill(0, 3, '%' . $search . '%'), ...(strlen($digits) >= 3 ? array_fill(0, 2, '%' . normalizeNumber($digits) . '%') : []));
}
$whereSql = implode(' AND ', $where);

[$sortKey, $sortDir, $sortSql] = sortParams([
    'made' => 'l.link_created_at',
    'for' => 'l.link_for',
    'client' => 'c.client_name',
    'by' => 'l.link_user_name',
    'views' => 'l.link_views',
    'until' => 'l.link_expires_at',
], 'made');
$page = currentPage();
$total = (int) val('SELECT COUNT(*) FROM ' . LINK_TABLES . " WHERE $whereSql", $params);
$links = all(linkSql() . " WHERE $whereSql ORDER BY $sortSql $sortDir, l.link_id DESC LIMIT $perPage OFFSET " . ($page - 1) * $perPage, $params);
$filtering = $search !== '' || $status !== '' || $clientFilter || $faxFilter;

pageHeader('Secure links', $admin ? 'admin' : 'links');
echo linkBoxes();
?>
<div class="mb-3">
    <h1 class="h3 mb-0">Secure links</h1>
    <div class="small text-body-secondary">Faxes shared with people who don't use this portal. To make one, open a fax and press <strong>Secure link</strong>.</div>
</div>

<form class="card card-body mb-3 py-3" method="get">
    <?php if ($faxFilter): ?>
        <input type="hidden" name="fax" value="<?= $faxFilter ?>">
        <div class="small mb-2">Only links to <a href="/fax.php?id=<?= $faxFilter ?>">fax #<?= $faxFilter ?></a>. <a href="/links.php">Show all links</a></div>
    <?php endif; ?>
    <div class="row g-2 align-items-center">
        <div class="col-12 col-lg">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="Search by who it's for, email, fax number or who made it">
            </div>
        </div>
        <?php if ($admin): ?>
            <div class="col-6 col-lg-auto">
                <select class="form-select" name="client" onchange="this.form.submit()" aria-label="Client">
                    <option value="">All clients</option>
                    <?php foreach ($clients as $c): ?>
                        <option value="<?= (int) $c['client_id'] ?>" <?= $clientFilter === (int) $c['client_id'] ? 'selected' : '' ?>><?= e($c['client_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <div class="col-6 col-lg-auto">
            <select class="form-select" name="status" onchange="this.form.submit()" aria-label="Status">
                <option value="">Any status</option>
                <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Works now</option>
                <option value="over" <?= $status === 'over' ? 'selected' : '' ?>>Doesn't work any more</option>
            </select>
        </div>
        <div class="col-auto d-flex gap-2">
            <button class="btn btn-outline-secondary" type="submit">Search</button>
            <?php if ($filtering): ?><a class="btn btn-link px-1" href="/links.php">Clear</a><?php endif; ?>
        </div>
    </div>
</form>

<div class="card">
    <?php if (!$links): ?>
        <div class="card-body text-center text-body-secondary py-5">
            <i class="bi bi-link-45deg display-6 d-block mb-2"></i>
            <?= $filtering ? 'No links match your filters.' : 'No links yet.' ?>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                <tr>
                    <th><?= sortLink('For', 'for', $sortKey, $sortDir) ?></th>
                    <th>Fax</th>
                    <?php if ($admin): ?><th><?= sortLink('Client', 'client', $sortKey, $sortDir) ?></th><?php endif; ?>
                    <th>Status</th>
                    <th><?= sortLink('Opened', 'views', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Works until', 'until', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Made', 'made', $sortKey, $sortDir) ?></th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($links as $l):
                    $in = $l['fax_direction'] === 'in';
                    $buttons = linkButtons($l, queryWith([]), true);
                    ?>
                    <tr data-href="/fax.php?id=<?= (int) $l['fax_id'] ?>">
                        <td><span class="fw-semibold text-break"><?= e($l['link_for']) ?></span>
                            <?php if ($l['link_email']): ?><div class="small text-body-secondary text-break"><?= e($l['link_email']) ?></div><?php endif; ?></td>
                        <td class="small"><a class="text-reset text-decoration-none" href="/fax.php?id=<?= (int) $l['fax_id'] ?>"><?= ($in ? 'From ' : 'To ') . e(formatPhone($in ? $l['fax_from'] : $l['fax_to'])) ?></a>
                            <div class="text-body-secondary"><?= e(fmtDateShort($l['fax_time'])) ?></div></td>
                        <?php if ($admin): ?><td><?= e($l['client_name']) ?></td><?php endif; ?>
                        <td><?= linkBadge($l) ?><?php if ($call = linkCallText($l)): ?><div class="small text-body-secondary"><?= e($call) ?></div><?php endif; ?></td>
                        <td class="small text-nowrap"><?= (int) $l['link_views'] ?> of <?= (int) $l['link_max_views'] ?><?php if ($l['last_view']): ?><div class="text-body-secondary"><?= e(fmtDateShort($l['last_view'])) ?></div><?php endif; ?></td>
                        <td class="small text-nowrap"><?= e(fmtDate($l['link_expires_at'])) ?></td>
                        <td class="small"><?= e($l['link_user_name']) ?><div class="text-body-secondary text-nowrap"><?= e(fmtDateShort($l['link_created_at'])) ?></div></td>
                        <td class="text-end">
                            <?php if ($buttons !== ''): ?>
                                <div class="dropdown">
                                    <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="dropdown" aria-label="Actions"><i class="bi bi-three-dots"></i></button>
                                    <ul class="dropdown-menu dropdown-menu-end"><?= $buttons ?></ul>
                                </div>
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
<?= calledModal(queryWith([])) ?>
<?php
pageFooter();
