<?php
/*
 * Admin: clients (the businesses you provide fax to).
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
        $twoStep = post('client_require_two_step') === '1' ? 1 : 0;
        $attach = post('client_allow_attachments') === '1' ? 1 : 0;
        $userLimit = min(65535, max(0, (int) post('client_user_limit'))) ?: null;
        $quotaLimit = min(100000000, max(0, (int) post('client_quota'))) ?: null;
        $quotaCounts = isset(QUOTA_COUNTS[post('client_quota_counts')]) ? post('client_quota_counts') : 'pages';
        $quotaStops = post('client_quota_stops') === '0' ? 0 : 1;
        $encrypt = post('client_encrypt_faxes') === '1' ? 1 : 0;
        $was = $id ? one('SELECT * FROM clients WHERE client_id = ?', [$id]) : null;
        $phone = post('client_phone') !== '' ? officePhone(post('client_phone')) : null;
        $private = post('client_private_alerts') === '1' ? 1 : 0;
        $idle = (int) post('client_idle_minutes') > 0 ? min(1440, max(5, (int) post('client_idle_minutes'))) : null;
        $links = in_array(post('client_links'), ['0', '1', '2'], true) ? (int) post('client_links') : LINKS_ON;
        if ($encrypt && $links === LINKS_ON) {
            $links = LINKS_WITH_PASSWORD; // the only choice besides none, and it stays that way if encryption is turned off later
        }
        // Empty follows the setting for everyone; 0 is forever
        $keep = ctype_digit(post('client_retention_days')) ? min(3650, (int) post('client_retention_days')) : null;
        if ($encrypt && $was) {
            $attach = (int) $was['client_allow_attachments']; // grayed out in the form; encrypted faxes are never attached anyway
        }
        // The key has to be there, both to encrypt what's stored and to decrypt it again
        $keyProblem = null;
        if ($encrypt !== (int) ($was['client_encrypt_faxes'] ?? 0)) {
            try {
                $encrypt ? prepareFaxEncryption() : null;
                $keyProblem = $encrypt ? null : faxKeyProblem();
            } catch (RuntimeException $e) {
                $keyProblem = $e->getMessage();
            }
        }
        $fields = [
            'client_name' => $name,
            'client_phone' => $phone,
            'client_cover_notice' => $notice !== '' ? $notice : null,
            'client_require_two_step' => $twoStep,
            'client_idle_minutes' => $idle,
            'client_allow_attachments' => $attach,
            'client_private_alerts' => $private,
            'client_encrypt_faxes' => $encrypt,
            'client_links' => $links,
            'client_retention_days' => $keep,
            'client_user_limit' => $userLimit,
            'client_quota' => $quotaLimit,
            'client_quota_counts' => $quotaCounts,
            'client_quota_stops' => $quotaStops,
        ];
        if ($name === '') {
            flash('error', 'Enter the client\'s name.');
        } elseif (post('client_phone') !== '' && $phone === null) {
            flash('error', 'Nothing was saved: enter their phone number with its area code, or leave it empty.');
        } elseif ($keyProblem) {
            flash('error', 'Nothing was saved, because encryption can\'t be turned ' . ($encrypt ? 'on' : 'off') . ' right now: ' . $keyProblem);
        } elseif ($id) {
            q('UPDATE clients SET ' . implode(' = ?, ', array_keys($fields)) . ' = ? WHERE client_id = ?', array_merge(array_values($fields), [$id]));
            $changes = array_filter([
                $was && (int) $was['client_require_two_step'] !== $twoStep ? 'two-step sign-in ' . ($twoStep ? 'required' : 'optional') : '',
                $was && (int) $was['client_allow_attachments'] !== $attach ? 'faxes attached to emails ' . ($attach ? 'allowed' : 'not allowed') : '',
                $was && (int) $was['client_encrypt_faxes'] !== $encrypt ? 'stored faxes ' . ($encrypt ? 'encrypted' : 'not encrypted') : '',
                $was && (int) $was['client_private_alerts'] !== $private ? 'names and numbers ' . ($private ? 'kept out of' : 'allowed in') . ' emails' : '',
                $was && (int) $was['client_idle_minutes'] !== (int) $idle ? 'signed out after ' . ($idle ? $idle . ' idle minutes' : 'as long as everyone') : '',
                $was && linkRule($was) !== $links ? 'secure links ' . [LINKS_OFF => 'off', LINKS_ON => 'on', LINKS_WITH_PASSWORD => 'only with a password'][$links] : '',
                $was && (string) $was['client_retention_days'] !== (string) $keep
                    ? 'documents kept ' . ($keep === null ? 'as long as everyone\'s' : ($keep ? $keep . ' days' : 'forever')) : '',
                $was && (int) $was['client_user_limit'] !== (int) $userLimit ? 'user limit ' . ($userLimit ?? 'none') : '',
                $was && [(int) $was['client_quota'], $quotaLimit ? $was['client_quota_counts'] : '', $quotaLimit ? (int) $was['client_quota_stops'] : 0]
                    !== [(int) $quotaLimit, $quotaLimit ? $quotaCounts : '', $quotaLimit ? $quotaStops : 0]
                    ? 'quota ' . ($quotaLimit ? $quotaLimit . ' a month (' . strtolower(QUOTA_COUNTS[$quotaCounts]) . ', ' . ($quotaStops ? 'then sending stops' : 'warns only') . ')' : 'none') : '',
            ]);
            audit('client_updated', implode(', ', array_merge([$name], $changes)), null, $id);
            $toSetUp = $twoStep ? (int) val('SELECT COUNT(*) FROM users WHERE user_client_id = ? AND user_disabled_at IS NULL AND user_totp_enabled_at IS NULL'
                . (schemaAtLeast(8) ? ' AND NOT EXISTS (SELECT 1 FROM passkeys WHERE passkey_user_id = user_id AND passkey_site = ?)' : ' AND ? IS NOT NULL'), [$id, passkeySite()['id']]) : 0;
            $over = $userLimit ? clientUserCount($id) - $userLimit : 0;
            if ($over > 0) {
                flash('info', $name . ' already has ' . $over . ' more user' . ($over === 1 ? '' : 's') . ' than that. They keep working, but their client admin can\'t add anyone until it\'s under the limit.');
            }
            $toConvert = $was && (int) $was['client_encrypt_faxes'] !== $encrypt ? (faxesToConvert()[$id] ?? 0) : 0;
            if ($toConvert) {
                flash('info', $toConvert . ' stored fax' . ($toConvert === 1 ? '' : 'es') . ' will be ' . ($encrypt ? 'encrypted' : 'decrypted') . ' over the next few minutes. They can be opened as usual meanwhile.');
            }
            if ($was && $encrypt && !$was['client_encrypt_faxes'] && val('SELECT 1 FROM client_nextcloud WHERE nc_client_id = ? AND nc_on = 1', [$id])) {
                flash('info', 'Their faxes aren\'t copied to Nextcloud while they\'re encrypted. The copies already there stay, and aren\'t encrypted by the portal.');
            }
            // Documents already past a new, shorter period go at the next daily cleanup, so there's a little time to change it back
            $days = $keep ?? (int) config('retention_days', 0);
            $daysBefore = (int) ($was['client_retention_days'] ?? config('retention_days', 0));
            $going = $days && (!$daysBefore || $days < $daysBefore)
                ? (int) val('SELECT COUNT(*) FROM faxes WHERE fax_client_id = ? AND fax_file IS NOT NULL AND fax_time < NOW() - INTERVAL ? DAY', [$id, $days]) : 0;
            if ($going) {
                flash('warning', $going . ' stored fax document' . ($going === 1 ? ' is' : 's are') . ' older than ' . $days . ' days and will be removed shortly after midnight. Change it back before then to keep ' . ($going === 1 ? 'it.' : 'them.'));
            }
            flash('success', 'Saved ' . $name . '.' . ($was && !$was['client_require_two_step'] && $toSetUp
                ? ' ' . $toSetUp . ' ' . ($toSetUp === 1 ? 'person has' : 'people have') . ' to set up two-step sign-in the next time they open the portal, so let them know.' : ''));
        } else {
            q('INSERT INTO clients (' . implode(', ', array_keys($fields)) . ', client_created_at) VALUES (' . placeholders($fields) . ', NOW())', array_values($fields));
            $id = lastId();
            audit('client_created', $name, null, $id);
            flash('success', 'Added ' . $name . '. Next, give them a fax number and users.');
        }
    }

    if ($action === 'nextcloud' && ($client = one('SELECT * FROM clients WHERE client_id = ?', [$id]))) {
        try {
            flash('success', saveNextcloud($client, [
                'on' => post('nc_on') === '1', 'url' => post('nc_url'), 'user' => post('nc_user'), 'pass' => (string) ($_POST['nc_pass'] ?? ''),
                'folder' => post('nc_folder'), 'monthly' => post('nc_monthly') === '1', 'existing' => post('nc_existing') === '1',
            ]));
        } catch (RuntimeException $e) {
            flash('error', 'Nothing was saved for ' . $client['client_name'] . '\'s Nextcloud: ' . $e->getMessage());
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
        (SELECT COUNT(*) FROM faxes f WHERE f.fax_client_id = c.client_id AND f.fax_direction = 'in' AND f.fax_junk = 0 AND f.fax_time > NOW() - INTERVAL 30 DAY) AS in_30,
        (SELECT COUNT(*) FROM faxes f WHERE f.fax_client_id = c.client_id AND f.fax_direction = 'out' AND f.fax_status <> 'waiting' AND f.fax_time > NOW() - INTERVAL 30 DAY) AS out_30,
        (SELECT COUNT(*) FROM faxes f WHERE f.fax_client_id = c.client_id AND f.fax_junk = 0 AND f.fax_status <> 'waiting' AND f.fax_time > NOW() - INTERVAL 30 DAY) AS faxes_30
     FROM clients c WHERE $whereSql
     ORDER BY $sortSql $sortDir, c.client_id
     LIMIT $perPage OFFSET $offset",
    $params
);

$toConvert = faxesToConvert();
$nextclouds = array_column(all('SELECT * FROM client_nextcloud'), null, 'nc_client_id');
pageHeader('Clients', 'admin');
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h1 class="h3 mb-0">Clients</h1>
    <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#clientModal" data-title="New client" data-fill="<?= e(json_encode(['client_allow_attachments' => true, 'client_links' => '1', 'client_quota_counts' => 'pages', 'client_quota_stops' => '1'])) ?>">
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
                    <th>Quota this month</th>
                    <th><?= sortLink('Added', 'created', $sortKey, $sortDir) ?></th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($clients as $c): ?>
                    <tr>
                        <td>
                            <span class="fw-semibold"><?= e($c['client_name']) ?></span>
                            <?php $rules = array_filter([$c['client_require_two_step'] ? 'Two-step sign-in required' : '', $c['client_encrypt_faxes'] ? 'Stored faxes encrypted' : ($c['client_allow_attachments'] ? '' : 'No faxes in emails'),
                                $c['client_private_alerts'] ? 'No names in emails' : '', $c['client_idle_minutes'] ? 'Signed out after ' . (int) $c['client_idle_minutes'] . ' idle minutes' : '',
                                [LINKS_OFF => 'No secure links', LINKS_ON => '', LINKS_WITH_PASSWORD => 'Links need a password'][linkRule($c)],
                                $c['client_retention_days'] === null ? '' : 'Documents kept ' . ((int) $c['client_retention_days'] ? (int) $c['client_retention_days'] . ' days' : 'forever')]); ?>
                            <?php if ($rules): ?><div class="small text-body-secondary"><?= e(implode(' · ', $rules)) ?></div><?php endif; ?>
                            <?php if (($nc = $nextclouds[(int) $c['client_id']] ?? null) && $nc['nc_on']): ?>
                                <div class="small <?= $nc['nc_error'] ? 'text-danger' : 'text-body-secondary' ?>"><i class="bi bi-cloud-arrow-up me-1"></i><?= $c['client_encrypt_faxes'] ? 'Nextcloud copy paused: faxes are encrypted'
                                    : ($nc['nc_error'] ? 'Nextcloud copy failing: ' . e($nc['nc_error']) : 'Copied to Nextcloud') ?></div>
                            <?php endif; ?>
                            <?php if ($left = $toConvert[(int) $c['client_id']] ?? 0): ?><div class="small text-primary-emphasis"><i class="bi bi-<?= $c['client_encrypt_faxes'] ? 'lock' : 'unlock' ?> me-1"></i><?= $c['client_encrypt_faxes'] ? 'Encrypting' : 'Decrypting' ?> stored faxes, <?= number_format($left) ?> to go</div><?php endif; ?>
                        </td>
                        <td class="text-end"><a href="/admin/numbers.php?client=<?= (int) $c['client_id'] ?>"><?= (int) $c['numbers'] ?></a></td>
                        <td class="text-end text-nowrap"><a href="/admin/users.php?client=<?= (int) $c['client_id'] ?>"><?= (int) $c['users'] ?></a><?php if ($c['client_user_limit']): ?><span class="<?= (int) $c['users'] > (int) $c['client_user_limit'] ? 'text-danger' : 'text-body-secondary' ?>"> of <?= (int) $c['client_user_limit'] ?></span><?php endif; ?></td>
                        <td class="text-end">
                            <a class="text-decoration-none" href="/inbox.php?client=<?= (int) $c['client_id'] ?>" title="Received"><i class="bi bi-box-arrow-in-down"></i> <?= (int) $c['in_30'] ?></a>
                            <a class="text-decoration-none ms-2" href="/inbox.php?box=sent&amp;client=<?= (int) $c['client_id'] ?>" title="Sent"><i class="bi bi-box-arrow-up"></i> <?= (int) $c['out_30'] ?></a>
                        </td>
                        <td><?= ($quota = quotaOf($c)) ? quotaBar($quota, true) : '<span class="small text-body-secondary">No limit</span>' ?></td>
                        <td class="text-nowrap"><?= e(date('M j, Y', strtotime($c['client_created_at']))) ?></td>
                        <td class="text-end">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown" aria-label="Actions"><i class="bi bi-three-dots"></i></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#clientModal" data-title="Edit client"
                                                data-fill="<?= e(json_encode(['client_id' => $c['client_id'], 'client_name' => $c['client_name'], 'client_cover_notice' => $c['client_cover_notice'] ?? '',
                                                    'client_require_two_step' => (bool) $c['client_require_two_step'], 'client_allow_attachments' => (bool) $c['client_allow_attachments'], 'client_encrypt_faxes' => (bool) $c['client_encrypt_faxes'],
                                                    'client_phone' => $c['client_phone'] ?? '', 'client_links' => (string) linkRule($c), 'client_private_alerts' => (bool) $c['client_private_alerts'], 'client_idle_minutes' => $c['client_idle_minutes'] ?? '', 'client_retention_days' => $c['client_retention_days'] ?? '',
                                                    'client_user_limit' => $c['client_user_limit'] ?? '', 'client_quota' => $c['client_quota'] ?? '', 'client_quota_counts' => $c['client_quota_counts'],
                                                    'client_quota_stops' => (string) $c['client_quota_stops']])) ?>"><i class="bi bi-pencil me-2"></i>Edit</button></li>
                                    <li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#nextcloudModal" data-title="Nextcloud copy for <?= e($c['client_name']) ?>"
                                                data-fill="<?= e(json_encode(['client_id' => $c['client_id'], 'nc_on' => $nc ? (bool) $nc['nc_on'] : true, 'nc_url' => $nc['nc_url'] ?? '', 'nc_user' => $nc['nc_user'] ?? '', 'nc_folder' => $nc['nc_folder'] ?? 'Faxes',
                                                    'nc_monthly' => $nc ? (bool) $nc['nc_monthly'] : true])) ?>"><i class="bi bi-cloud-arrow-up me-2"></i>Nextcloud copy</button></li>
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
                <div class="mb-3">
                    <label class="form-label" for="clientPhone">Phone number <span class="text-body-secondary small">(optional)</span></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-telephone"></i></span>
                        <input class="form-control" type="tel" id="clientPhone" name="client_phone" maxlength="40" placeholder="(412) 555-0100">
                    </div>
                    <div class="form-text">Their office's, not a fax number. People who get a secure link from them are told to call it.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Cover page notice <span class="text-body-secondary small">(optional)</span></label>
                    <textarea class="form-control" name="client_cover_notice" rows="4" placeholder="<?= e(config('cover_notice')) ?>"></textarea>
                    <div class="form-text">Printed small at the bottom of their cover pages. Leave empty to use the standard notice shown above.</div>
                </div>
                <div class="fw-semibold mb-2 border-top pt-3">Limits</div>
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="form-label" for="clientUserLimit">Users</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-people"></i></span>
                            <input class="form-control" type="number" id="clientUserLimit" name="client_user_limit" min="0" max="65535" placeholder="No limit">
                        </div>
                        <div class="form-text">How many their client admin can have on at once.</div>
                    </div>
                    <div class="col-md-8">
                        <label class="form-label" for="clientQuota">Faxing a month</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-speedometer2"></i></span>
                            <input class="form-control" type="number" id="clientQuota" name="client_quota" min="0" max="100000000" placeholder="No limit">
                            <select class="form-select" name="client_quota_counts" aria-label="What the quota counts">
                                <?php foreach (QUOTA_COUNTS as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <select class="form-select mt-2" name="client_quota_stops" aria-label="When the quota is used up">
                            <option value="1">When it's used up: stop sending from the portal</option>
                            <option value="0">When it's used up: only warn</option>
                        </select>
                        <div class="form-text">You and their client admins get an email at 80% and 100%. Faxes coming in, and ones sent from a fax machine, are never stopped.</div>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="clientKeep">Keep fax documents for</label>
                    <div class="input-group settings-int">
                        <span class="input-group-text"><i class="bi bi-clock-history"></i></span>
                        <input class="form-control" type="number" id="clientKeep" name="client_retention_days" min="0" max="3650" placeholder="<?= retentionDays() ?: 'Forever' ?>">
                        <span class="input-group-text">days</span>
                    </div>
                    <div class="form-text">Empty follows Settings &gt; Faxes (<?= retentionDays() ? retentionDays() . ' days' : 'forever' ?>). 0 keeps them forever. After that the document is removed for good, and the fax stays listed.</div>
                </div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2 border-top pt-3">
                    <span class="fw-semibold">Security</span>
                    <button class="btn btn-sm btn-outline-secondary" type="button" id="medicalPreset"><i class="bi bi-heart-pulse me-1"></i>Set up for a medical office</button>
                </div>
                <div class="alert alert-info small py-2 px-3 d-none" id="medicalNote">Filled in for a medical office. Look it over, then press Save. What HIPAA asks besides this is in <a href="https://github.com/pittpc/fax-portal/blob/main/docs/hipaa.md" target="_blank" rel="noopener noreferrer">the HIPAA guide</a>.</div>
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" role="switch" name="client_require_two_step" value="1" id="clientTwoStep">
                    <label class="form-check-label" for="clientTwoStep">Require two-step sign-in</label>
                    <div class="form-text mt-0">Everyone at this client uses a passkey, or types a code from their phone after their password. They set it up the next time they open the portal.</div>
                </div>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" name="client_encrypt_faxes" value="1" id="clientEncrypt">
                    <label class="form-check-label" for="clientEncrypt">Encrypt stored faxes</label>
                    <div class="form-text mt-0">Their fax documents are encrypted on this server, so a copied disk or backup can't be read without the key. Using the portal stays the same. <?= e(faxProviderNames()) ?> <?= severalFaxProviders() ? 'keep their own copies' : 'keeps its own copy' ?>, which this doesn't change.</div>
                    <div class="alert alert-warning small py-2 px-3 mt-2 mb-0 d-none" id="clientEncryptWarning"><i class="bi bi-key me-1"></i><strong>Back up the key first:</strong> <code class="text-break"><?= e(secretKeyPath()) ?></code>. Keep the copy somewhere other than this server and its backups. If it's lost, nobody can open these faxes again.</div>
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" name="client_allow_attachments" value="1" id="clientAttachments">
                    <label class="form-check-label" for="clientAttachments">Allow faxes attached to alert emails</label>
                    <div class="form-text mt-0 d-none" id="clientAttachmentsOff">Encrypted faxes are never attached. Users get a link instead.</div>
                    <div class="form-text mt-0" id="clientAttachmentsHelp"><?= config('allow_pdf_attachments')
                        ? 'Each user still chooses. Turn off for medical offices and others whose faxes shouldn\'t be in email: they get a link instead.'
                        : 'Attachments are turned off for everyone under Settings > Faxes, so this has no effect.' ?></div>
                </div>
                <div class="form-check form-switch mt-2">
                    <input class="form-check-input" type="checkbox" role="switch" name="client_private_alerts" value="1" id="clientPrivate">
                    <label class="form-check-label" for="clientPrivate">Keep names and numbers out of emails and notifications</label>
                    <div class="form-text mt-0">They say a fax came in or didn't go through, with a link, but not who it's from or to, or its subject. The fax itself is never attached then.</div>
                </div>
                <div class="mt-3">
                    <label class="form-label" for="clientIdle">Sign people out after</label>
                    <div class="input-group settings-int">
                        <span class="input-group-text"><i class="bi bi-hourglass"></i></span>
                        <input class="form-control" type="number" id="clientIdle" name="client_idle_minutes" min="5" max="1440" placeholder="<?= (int) config('session_idle_minutes', 120) ?>">
                        <span class="input-group-text">idle minutes</span>
                    </div>
                    <div class="form-text">Empty follows Settings &gt; Security (<?= (int) config('session_idle_minutes', 120) ?> minutes). It can only be shorter than that.</div>
                </div>
                <div class="mt-3">
                    <label class="form-label" for="clientLinks">Secure links to faxes</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-link-45deg"></i></span>
                        <select class="form-select" id="clientLinks" name="client_links">
                            <option value="1">Allowed, with or without a password</option>
                            <option value="2">Allowed, always with a password</option>
                            <option value="0">Not allowed</option>
                        </select>
                    </div>
                    <div class="form-text">For sharing a fax with someone who doesn't use the portal. A change applies to links they've already made, too. With encrypted faxes, links always need a password.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<div class="modal fade" id="nextcloudModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="nextcloud">
            <input type="hidden" name="client_id" value="">
            <div class="modal-header">
                <h2 class="modal-title h5">Nextcloud copy</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" name="nc_on" value="1" id="ncOn" data-toggle-target="#ncFields">
                    <label class="form-check-label fw-semibold" for="ncOn">Copy received faxes to Nextcloud</label>
                    <div class="form-text mt-0">Every fax to this client also lands in the folder below, for whoever can open it there. Junk isn't copied.</div>
                </div>
                <div id="ncFields">
                    <div class="mb-3">
                        <label class="form-label" for="ncUrl">Address</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-cloud"></i></span>
                            <input class="form-control" id="ncUrl" name="nc_url" maxlength="300" placeholder="https://cloud.example.com" autocomplete="off">
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6">
                            <label class="form-label" for="ncUser">Username</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="bi bi-person"></i></span>
                                <input class="form-control" id="ncUser" name="nc_user" maxlength="200" autocomplete="off">
                            </div>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="ncPass">App password</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="bi bi-key"></i></span>
                                <input class="form-control" type="password" id="ncPass" name="nc_pass" autocomplete="new-password" data-password>
                                <?= showPasswordButton('#ncPass', true) ?>
                            </div>
                        </div>
                        <div class="form-text mt-1">In Nextcloud, signed in as that user: Settings &gt; Security &gt; Devices &amp; sessions &gt; Create new app password. Leave it blank to keep the one that's saved.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ncFolder">Folder</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-folder"></i></span>
                            <input class="form-control" id="ncFolder" name="nc_folder" maxlength="200" placeholder="Faxes">
                        </div>
                        <div class="form-text">Made if it isn't there. Share it in Nextcloud with whoever should see the faxes.</div>
                    </div>
                    <div class="form-check mb-1">
                        <input class="form-check-input" type="checkbox" name="nc_monthly" value="1" id="ncMonthly">
                        <label class="form-check-label" for="ncMonthly">A folder for each month in it</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="nc_existing" value="1" id="ncExisting">
                        <label class="form-check-label" for="ncExisting">Also copy the faxes that are already here</label>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Test and save</button>
            </div>
        </form>
    </div>
</div>
<script>
// Nextcloud: the fields go with the switch, also when the window opens
document.getElementById('nextcloudModal').addEventListener('filled', function () {
    document.getElementById('ncFields').classList.toggle('d-none', !document.getElementById('ncOn').checked);
});
// Encryption: show the key warning, and that attaching to emails and links without a password don't go with it
document.addEventListener('DOMContentLoaded', function () {
    var modal = document.getElementById('clientModal');
    var encrypt = document.getElementById('clientEncrypt');
    var attach = document.getElementById('clientAttachments');
    var links = document.getElementById('clientLinks');
    var wasOn = false;
    var apply = function () {
        document.getElementById('clientEncryptWarning').classList.toggle('d-none', !encrypt.checked || wasOn);
        document.getElementById('clientAttachmentsOff').classList.toggle('d-none', !encrypt.checked);
        document.getElementById('clientAttachmentsHelp').classList.toggle('d-none', encrypt.checked);
        attach.disabled = encrypt.checked;
        links.querySelector('[value="1"]').disabled = encrypt.checked;
        if (encrypt.checked && links.value === '1') {
            links.value = '2';
        }
    };
    encrypt.addEventListener('change', apply);
    modal.addEventListener('filled', function () {
        wasOn = encrypt.checked;
        document.getElementById('medicalNote').classList.add('d-none');
        apply();
    });
    // The careful choice for each of these. Nothing is saved until they press Save.
    document.getElementById('medicalPreset').addEventListener('click', function () {
        var idle = document.getElementById('clientIdle');
        document.getElementById('clientTwoStep').checked = true;
        document.getElementById('clientPrivate').checked = true;
        encrypt.checked = true;
        attach.checked = false;
        idle.value = idle.value === '' ? <?= min(30, max(5, (int) config('session_idle_minutes', 120))) ?> : Math.min(30, Number(idle.value));
        if (links.value === '1') {
            links.value = '2';
        }
        apply();
        document.getElementById('medicalNote').classList.remove('d-none');
    });
});
</script>
<?php
pageFooter();
