<?php
/*
 * The Users page. Opened two ways, with $me already checked:
 *   public/admin/users.php  a global admin: every client's users, and the global admins
 *   public/users.php        a client admin: their own office's users, up to the client's user limit
 * Everything a client admin sends is held to their own client here, whatever the form says.
 */
$global = isAdmin($me);
$myClient = (int) $me['user_client_id'];
$clients = $global
    ? all('SELECT * FROM clients WHERE client_archived_at IS NULL ORDER BY client_name')
    : all('SELECT * FROM clients WHERE client_id = ?', [$myClient]);

$numbersByClient = [];
foreach (all(
    'SELECT number_id, number_client_id, number_digits, number_label FROM fax_numbers' . ($global ? '' : ' WHERE number_client_id = ?') . ' ORDER BY number_label, number_digits',
    $global ? [] : [$myClient]
) as $n) {
    $numbersByClient[$n['number_client_id']][] = [
        'id' => (int) $n['number_id'],
        'text' => formatPhone($n['number_digits']) . ($n['number_label'] ? ' - ' . $n['number_label'] : ''),
    ];
}

/** Sends an invite, and when email fails hands the admin the link to pass on */
function inviteOrShowLink(array $user): void
{
    if (sendInvite($user)) {
        flash('success', 'Invite emailed to ' . $user['user_email'] . '.');
        return;
    }
    $token = createPasswordToken((int) $user['user_id'], 72);
    flash('warning', 'The invite email couldn\'t be sent' . (isAdmin() ? ' (see System status)' : '') . '. Give ' . $user['user_name'] . ' this link to set a password: ' . absUrl('reset.php', ['token' => $token]));
}

/** Makes a link that lets this person choose their password, to pass on some other way than by email. Shown once, on the next page. */
function makeInviteLink(array $user): void
{
    $_SESSION['invite_link'] = [
        'name' => $user['user_name'],
        'link' => absUrl('reset.php', ['token' => createPasswordToken((int) $user['user_id'], 72)]),
    ];
    audit('invite_link_made', $user['user_email'], null, $user['user_client_id'] ? (int) $user['user_client_id'] : null);
}

/** "new faxes on (with PDF), sent results off" for the audit log */
function emailAlertsSummary(array $alerts, string $role): string
{
    $parts = [];
    if ($role !== 'admin') {
        $parts[] = 'new faxes ' . ($alerts['user_notify_received'] ? 'on' : 'off')
            . (!empty($alerts['user_attach_pdf']) && $alerts['user_notify_received'] ? ' (with PDF)' : '');
    }
    $parts[] = 'sent results ' . ($alerts['user_notify_sent'] ? 'on' : 'off');
    $parts[] = 'problems ' . ($alerts['user_notify_problems'] ? 'on' : 'off');
    return implode(', ', $parts);
}

/** What to tell a client admin whose office is at its limit */
function userLimitText(array $client): string
{
    return $client['client_name'] . ' can have ' . (int) $client['client_user_limit'] . ' user' . ((int) $client['client_user_limit'] === 1 ? '' : 's')
        . ' at a time. Turn someone off first, or ' . supportContact() . ' for more.';
}

if (isPost()) {
    csrfCheck();
    $action = post('action');
    $id = (int) post('user_id');
    $target = $id ? one('SELECT * FROM users WHERE user_id = ?', [$id]) : null;

    // A client admin reaches their own office's people only, never a global admin or another client's
    if ($target && !$global && ((int) $target['user_client_id'] !== $myClient || $target['user_role'] === 'admin')) {
        $target = null;
    }
    if ($id && !$target) {
        flash('error', 'That user isn\'t there any more.');
        redirect(queryWith([]));
    }
    // Their own account: the password and second step are changed under My account, which asks for the current password.
    // A global admin using the portal as this client admin can't change any of it from here.
    if ($target && !$global && $id === (int) $me['user_id'] && (impersonating() || in_array($action, ['set_password', 'two_step_reset', 'passkeys_remove'], true))) {
        flash('error', impersonating()
            ? 'You\'re using the portal as ' . $target['user_name'] . ', so their own account can\'t be changed here. Stop first, then use Admin > Users.'
            : 'Change your own password and two-step sign-in under My account.');
        redirect(queryWith([]));
    }

    if ($action === 'save') {
        $name = mb_substr(post('user_name'), 0, 200);
        $email = mb_strtolower(post('user_email'));
        $roles = $global ? ['admin', 'client_admin', 'user'] : ['client_admin', 'user'];
        $role = in_array(post('user_role'), $roles, true) ? post('user_role') : 'user';
        $clientId = !$global ? $myClient : ($role !== 'admin' ? (int) post('client_id') : null);
        $client = $clientId ? one('SELECT * FROM clients WHERE client_id = ?', [$clientId]) : null;
        // Counts toward the limit: new here, and on
        $joins = $client && (!$target || ((int) $target['user_client_id'] !== $clientId && !$target['user_disabled_at']));
        $validNumbers = array_column($numbersByClient[$clientId] ?? [], 'id');
        $picked = array_values(array_intersect(array_map('intval', (array) ($_POST['numbers'] ?? [])), $validNumbers));
        $clash = one('SELECT user_id FROM users WHERE user_email = ? AND user_id <> ?', [$email, $id]);
        // New users only: how they get in. An invite by email, a link to pass on, or a password set here.
        $access = $target ? '' : (in_array(post('access'), ['link', 'password'], true) ? post('access') : 'email');
        $setPassword = $access === 'password';
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $passwordError = $setPassword ? passwordProblem($newPassword, $newPassword) : null;

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Enter a name and a valid email.');
        } elseif ($passwordError) {
            flash('error', 'Password: ' . $passwordError);
        } elseif ($clash) {
            flash('error', $email . ' already has an account.');
        } elseif ($role !== 'admin' && !$client) {
            flash('error', 'Choose which client this user works for.');
        } elseif ($target && (int) $target['user_id'] === (int) $me['user_id'] && $role !== $me['user_role']) {
            flash('error', 'You can\'t take admin away from your own account.');
        } elseif (!withClientLock((int) $clientId, function () use ($joins, $client, $global, $target, $id, $name, $email, $role, $clientId, $setPassword, $newPassword, &$newId): bool {
            // The limit holds client admins to it. A global admin set it, so they're only told.
            if ($joins && userLimitReached($client)) {
                if (!$global) {
                    return false;
                }
                flash('info', $client['client_name'] . ' is now over its limit of ' . (int) $client['client_user_limit'] . ' users.');
            }
            if (!$target) {
                q(
                    'INSERT INTO users (user_client_id, user_role, user_name, user_email, user_password_hash, user_attach_pdf, user_created_at) VALUES (?, ?, ?, ?, ?, 0, NOW())',
                    [$clientId, $role, $name, $email, $setPassword ? password_hash($newPassword, PASSWORD_DEFAULT) : null]
                );
                $newId = lastId();
            } else {
                q('UPDATE users SET user_name = ?, user_email = ?, user_role = ?, user_client_id = ? WHERE user_id = ?', [$name, $email, $role, $clientId, $id]);
            }
            return true;
        })) {
            flash('error', userLimitText($client));
        } else {
            if ($target) {
                audit('user_updated', $name . ' <' . $email . '>' . ($target['user_role'] !== $role ? ', now ' . strtolower(roleName($role)) : ''), null, $clientId, null);
                flash('success', 'Saved ' . $name . '.');
            } else {
                $id = $newId;
                audit('user_created', $name . ' <' . $email . '>' . ($role !== 'user' ? ' as ' . strtolower(roleName($role)) : '') . ($setPassword ? ', password set by admin' : ''), null, $clientId);
                if ($setPassword) {
                    flash('success', 'Added ' . $name . ' with the password you set. Give it to them yourself; it isn\'t emailed.');
                } elseif ($access === 'link') {
                    makeInviteLink(one('SELECT * FROM users WHERE user_id = ?', [$id]));
                } else {
                    inviteOrShowLink(one('SELECT * FROM users WHERE user_id = ?', [$id]));
                }
            }

            // Email alerts. The attach-the-PDF choice is only changed when the site and the client allow attachments.
            $alerts = [
                'user_notify_received' => post('user_notify_received') === '1' ? 1 : 0,
                'user_notify_sent' => post('user_notify_sent') === '1' ? 1 : 0,
                'user_notify_problems' => post('user_notify_problems') === '1' ? 1 : 0,
            ];
            if ($client && attachmentsAllowed($client)) {
                $alerts['user_attach_pdf'] = post('user_attach_pdf') === '1' ? 1 : 0;
            }
            q(
                'UPDATE users SET ' . implode(', ', array_map(fn ($col) => "$col = ?", array_keys($alerts))) . ' WHERE user_id = ?',
                array_merge(array_values($alerts), [$id])
            );
            if ($target && array_map('intval', array_intersect_key($target, $alerts)) != $alerts) {
                audit('user_email_alerts_changed', $name . ' <' . $email . '>: ' . emailAlertsSummary($alerts, $role), null, $clientId);
            }

            q('DELETE FROM user_numbers WHERE user_id = ?', [$id]);
            if ($role === 'user' && post('limit_numbers') === '1') {
                foreach ($picked as $nid) {
                    q('INSERT INTO user_numbers (user_id, number_id) VALUES (?, ?)', [$id, $nid]);
                }
                if (!$picked) {
                    flash('warning', 'No numbers were ticked, so ' . $name . ' sees all of the client\'s numbers.');
                }
            }
        }
    }

    if ($target && $action === 'invite') {
        if ($target['user_password_hash'] === null) {
            inviteOrShowLink($target);
        } else {
            sendPasswordReset($target)
                ? flash('success', 'Password reset link emailed to ' . $target['user_email'] . '.')
                : flash('error', 'The email couldn\'t be sent. ' . ($global ? 'Check System status.' : ucfirst(supportContact()) . '.'));
        }
        audit($target['user_password_hash'] === null ? 'invite_sent' : 'password_reset_sent', $target['user_email'], null, $target['user_client_id'] ? (int) $target['user_client_id'] : null);
    }

    // Only for someone who hasn't chosen a password yet
    if ($target && $action === 'invite_link') {
        if ($target['user_password_hash'] !== null || $target['user_disabled_at']) {
            flash('error', $target['user_name'] . ' doesn\'t need an invite any more.');
        } else {
            makeInviteLink($target);
        }
    }

    if ($target && $action === 'set_password') {
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $problem = passwordProblem($newPassword, $newPassword);
        if ($problem) {
            flash('error', 'Password: ' . $problem);
        } else {
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            q('UPDATE users SET user_password_hash = ? WHERE user_id = ?', [$hash, $id]);
            // Any invite or reset link still out there stops working
            q('DELETE FROM password_tokens WHERE token_user_id = ?', [$id]);
            forgetTrustedDevices($id);
            forgetPushDevices($id, $id === (int) $me['user_id']);
            if ((int) $target['user_id'] === (int) $me['user_id']) {
                $_SESSION['pw_sig'] = passwordSignature($hash);
            }
            audit('password_set_by_admin', $target['user_name'] . ' <' . $target['user_email'] . '>', null, $target['user_client_id'] ? (int) $target['user_client_id'] : null);
            flash('success', 'Password set for ' . $target['user_name'] . '. They\'re signed out everywhere else. Give them the password yourself; it isn\'t emailed.');
        }
    }

    if ($target && $action === 'two_step_reset' && twoStepOn($target)) {
        turnOffTwoStep($id);
        audit('two_step_reset', $target['user_name'] . ' <' . $target['user_email'] . '>', null, $target['user_client_id'] ? (int) $target['user_client_id'] : null);
        $client = $target['user_client_id'] ? one('SELECT * FROM clients WHERE client_id = ?', [$target['user_client_id']]) : [];
        flash('success', 'Two-step sign-in reset for ' . $target['user_name'] . '. ' . (hasPasskey($target)
            ? 'They still have a passkey. Use Remove passkeys too if it was on a lost device.'
            : 'They sign in with their password, ' . (twoStepRequired($target + ($client ?? [])) ? 'then set it up again.' : 'and can set it up again under My account.')));
    }

    if ($target && $action === 'passkeys_remove') {
        if ($gone = removePasskeys($id)) {
            audit('passkeys_removed_by_admin', $target['user_name'] . ' <' . $target['user_email'] . '>: ' . implode(', ', $gone), null, $target['user_client_id'] ? (int) $target['user_client_id'] : null);
            flash('success', 'Removed ' . (count($gone) === 1 ? '1 passkey' : count($gone) . ' passkeys') . ' from ' . $target['user_name'] . '. They sign in with their password.');
        }
    }

    if ($target && ($action === 'disable' || $action === 'enable')) {
        if ((int) $target['user_id'] === (int) $me['user_id']) {
            flash('error', 'You can\'t turn off your own account.');
        } elseif ($action === 'enable' && $target['user_disabled_at'] && $target['user_client_id']
            && !withClientLock((int) $target['user_client_id'], function () use ($target, $id, $global): bool {
                $client = one('SELECT * FROM clients WHERE client_id = ?', [$target['user_client_id']]);
                if (userLimitReached($client) && !$global) {
                    return false;
                }
                q('UPDATE users SET user_disabled_at = NULL WHERE user_id = ?', [$id]);
                return true;
            })) {
            flash('error', userLimitText(one('SELECT * FROM clients WHERE client_id = ?', [$target['user_client_id']])));
        } else {
            q('UPDATE users SET user_disabled_at = ' . ($action === 'disable' ? 'NOW()' : 'NULL') . ' WHERE user_id = ?', [$id]);
            if ($action === 'disable') {
                q('DELETE FROM password_tokens WHERE token_user_id = ?', [$id]);
            }
            audit('user_' . $action . 'd', $target['user_email'], null, $target['user_client_id'] ? (int) $target['user_client_id'] : null);
            flash('success', ($action === 'disable' ? 'Turned off ' : 'Turned on ') . $target['user_name'] . '.');
        }
    }

    if ($target && $action === 'delete') {
        if ((int) $target['user_id'] === (int) $me['user_id']) {
            flash('error', 'You can\'t delete your own account.');
        } else {
            q('DELETE FROM users WHERE user_id = ?', [$id]);
            audit('user_deleted', $target['user_name'] . ' <' . $target['user_email'] . '>', null, $target['user_client_id'] ? (int) $target['user_client_id'] : null);
            flash('success', 'Deleted ' . $target['user_name'] . '. Faxes they sent stay.');
        }
    }

    redirect(queryWith(['invite' => null]));
}

// List
$clientFilter = $global ? (int) get('client') : $myClient;
$roleFilter = get('role');
$statusFilter = get('status');
$search = get('q');
$where = ['1 = 1'];
$params = [];
if ($clientFilter) {
    $where[] = 'u.user_client_id = ?';
    $params[] = $clientFilter;
}
if (!$global) {
    $where[] = "u.user_role <> 'admin'";
}
if (in_array($roleFilter, ['admin', 'client_admin', 'user'], true)) {
    $where[] = 'u.user_role = ?';
    $params[] = $roleFilter;
}
if ($statusFilter === 'active') {
    $where[] = 'u.user_disabled_at IS NULL AND u.user_password_hash IS NOT NULL';
} elseif ($statusFilter === 'invited') {
    $where[] = 'u.user_disabled_at IS NULL AND u.user_password_hash IS NULL';
} elseif ($statusFilter === 'off') {
    $where[] = 'u.user_disabled_at IS NOT NULL';
}
if ($search !== '') {
    $where[] = '(u.user_name LIKE ? OR u.user_email LIKE ? OR c.client_name LIKE ?)';
    array_push($params, '%' . $search . '%', '%' . $search . '%', '%' . $search . '%');
}
$whereSql = implode(' AND ', $where);

[$sortKey, $sortDir, $sortSql] = sortParams([
    'name' => 'u.user_name',
    'email' => 'u.user_email',
    'client' => 'c.client_name',
    'login' => 'u.user_last_login_at',
], 'name', 'ASC');

$perPage = perPage();
$page = currentPage();
$total = (int) val("SELECT COUNT(*) FROM users u LEFT JOIN clients c ON c.client_id = u.user_client_id WHERE $whereSql", $params);
$offset = ($page - 1) * $perPage;
$users = all(
    "SELECT u.*, c.client_name, c.client_archived_at, c.client_allow_attachments, c.client_encrypt_faxes, c.client_require_two_step,
        " . (schemaAtLeast(8) ? '(SELECT COUNT(*) FROM passkeys p WHERE p.passkey_user_id = u.user_id AND p.passkey_site = ?)' : '?') . " AS passkey_count,
        (SELECT GROUP_CONCAT(un.number_id) FROM user_numbers un WHERE un.user_id = u.user_id) AS number_ids
     FROM users u LEFT JOIN clients c ON c.client_id = u.user_client_id
     WHERE $whereSql ORDER BY $sortSql $sortDir, u.user_id LIMIT $perPage OFFSET $offset",
    array_merge([schemaAtLeast(8) ? passkeySite()['id'] : 0], $params)
);
$numberText = [];
foreach ($numbersByClient as $list) {
    foreach ($list as $n) {
        $numberText[$n['id']] = $n['text'];
    }
}

$limit = null;
if (!$global) {
    $limit = (int) $clients[0]['client_user_limit'] ?: null;
    $on = clientUserCount($myClient);
}
$full = $limit && $on >= $limit;
$inviteLink = $_SESSION['invite_link'] ?? null;
unset($_SESSION['invite_link']);

pageHeader('Users', $global ? 'admin' : 'users');
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-5">
    <div>
        <h1 class="h3 mb-0">Users</h1>
        <?php if ($limit): ?>
            <div class="small <?= $full ? 'fg-danger' : 'fg-secondary' ?>"><?= $on ?> of <?= $limit ?> used<?= $full ? '. Turn someone off to add another, or ' . e(supportContact()) . ' for more' : '' ?>.</div>
        <?php endif; ?>
    </div>
    <button class="btn btn-solid theme-primary" type="button"<?= $full ? ' disabled' : '' ?> data-bs-toggle="dialog" data-bs-target="#userModal" data-title="Invite user" data-mode="new"<?= get('invite') === '1' && !$full ? ' data-open-now' : '' ?>
            data-fill="<?= e(json_encode(['user_role' => 'user', 'client_id' => $clientFilter ?: ($global ? '' : $myClient), 'numbers' => [],
                'user_notify_received' => true, 'user_notify_sent' => true, 'user_notify_problems' => true, 'user_attach_pdf' => false])) ?>">
        <i class="bi bi-person-plus"></i>Invite user
    </button>
</div>

<?php if ($inviteLink): ?>
    <div class="alert theme-success" id="inviteLinkBox">
        <div class="fw-semibold mb-1">Invite link for <?= e($inviteLink['name']) ?></div>
        <div class="small mb-3">Send it to them yourself. It works once, for 3 days, and lets whoever opens it choose the password, so don't post it where others can see it.
            It isn't shown again, and any earlier invite of theirs stops working.</div>
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-link-45deg"></i></span>
            <span class="form-control text-truncate font-monospace small" id="inviteLink"><?= e($inviteLink['link']) ?></span>
            <button class="btn btn-solid theme-success" type="button" data-copy="#inviteLink">Copy</button>
        </div>
    </div>
<?php endif; ?>

<form class="card card-body mb-5 py-5" method="get">
    <div class="row g-3 align-items-center">
        <div class="col-12 lg:col">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="<?= $global ? 'Search by name, email or client' : 'Search by name or email' ?>">
            </div>
        </div>
        <?php if ($global): ?>
        <div class="col-6 lg:col-auto">
            <select class="form-control" name="client" onchange="this.form.submit()">
                <option value="">All clients</option>
                <?php foreach ($clients as $c): ?>
                    <option value="<?= (int) $c['client_id'] ?>" <?= $clientFilter === (int) $c['client_id'] ? 'selected' : '' ?>><?= e($c['client_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="col-6 lg:col-auto">
            <select class="form-control" name="role" onchange="this.form.submit()">
                <option value="">Everyone</option>
                <option value="user" <?= $roleFilter === 'user' ? 'selected' : '' ?>>Users</option>
                <option value="client_admin" <?= $roleFilter === 'client_admin' ? 'selected' : '' ?>>Client admins</option>
                <?php if ($global): ?><option value="admin" <?= $roleFilter === 'admin' ? 'selected' : '' ?>>Global admins</option><?php endif; ?>
            </select>
        </div>
        <div class="col-6 lg:col-auto">
            <select class="form-control" name="status" onchange="this.form.submit()">
                <option value="">Any status</option>
                <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                <option value="invited" <?= $statusFilter === 'invited' ? 'selected' : '' ?>>Invited</option>
                <option value="off" <?= $statusFilter === 'off' ? 'selected' : '' ?>>Turned off</option>
            </select>
        </div>
        <div class="col-auto"><button class="btn btn-outline theme-secondary" type="submit">Search</button></div>
    </div>
</form>

<div class="card">
    <?php if (!$users): ?>
        <div class="card-body text-center fg-secondary py-12">No users match.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-head">
                <tr>
                    <th><?= sortLink('Name', 'name', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Email', 'email', $sortKey, $sortDir) ?></th>
                    <?php if ($global): ?><th><?= sortLink('Client', 'client', $sortKey, $sortDir) ?></th><?php endif; ?>
                    <th>Numbers</th>
                    <th>Email alerts</th>
                    <th>Status</th>
                    <th><?= sortLink('Last sign-in', 'login', $sortKey, $sortDir) ?></th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u):
                    $ids = $u['number_ids'] ? array_map('intval', explode(',', $u['number_ids'])) : [];
                    $fill = [
                        'user_id' => $u['user_id'], 'user_name' => $u['user_name'], 'user_email' => $u['user_email'],
                        'user_role' => $u['user_role'], 'client_id' => $u['user_client_id'] ?? '', 'numbers' => $ids, 'limit_numbers' => (bool) $ids,
                        'user_notify_received' => (bool) $u['user_notify_received'], 'user_notify_sent' => (bool) $u['user_notify_sent'], 'user_notify_problems' => (bool) $u['user_notify_problems'], 'user_attach_pdf' => (bool) $u['user_attach_pdf'],
                    ];
                    $alertsOn = [];
                    if ($u['user_role'] !== 'admin' && $u['user_notify_received']) {
                        $alertsOn[] = ['bi-inbox', 'New faxes' . ($u['user_attach_pdf'] && attachmentsAllowed($u) ? ', PDF attached' : '')];
                    }
                    if ($u['user_notify_sent']) {
                        $alertsOn[] = ['bi-send', 'Delivered or failed'];
                    }
                    if ($u['user_notify_problems']) {
                        $alertsOn[] = ['bi-exclamation-triangle', 'Problems'];
                    }
                    ?>
                    <tr class="<?= $u['user_disabled_at'] ? 'fg-secondary' : '' ?>">
                        <td><span class="fw-semibold"><?= e($u['user_name']) ?></span>
                            <?php if ($u['user_role'] === 'client_admin'): ?><div><span class="badge theme-info">Client admin</span></div><?php endif; ?></td>
                        <td><?= e($u['user_email']) ?></td>
                        <?php if ($global): ?><td><?= $u['user_role'] === 'admin' ? '<span class="badge theme-inverse">Global admin</span>' : e($u['client_name']) ?></td><?php endif; ?>
                        <td class="small">
                            <?php if ($u['user_role'] === 'admin'): ?>
                                All
                            <?php elseif ($ids): ?>
                                <?= e(implode(', ', array_map(fn ($i) => $numberText[$i] ?? '', $ids))) ?>
                            <?php else: ?>
                                All<?= $global ? ' of the client\'s' : '' ?>

                            <?php endif; ?>
                        </td>
                        <td class="small text-nowrap">
                            <?php if (!$alertsOn): ?>
                                <span class="fg-secondary">None</span>
                            <?php endif; ?>
                            <?php foreach ($alertsOn as [$icon, $label]): ?>
                                <div><i class="bi <?= $icon ?> me-1"></i><?= e($label) ?></div>
                            <?php endforeach; ?>
                        </td>
                        <td>
                            <?php if ($u['user_disabled_at']): ?>
                                <span class="badge theme-secondary">Turned off</span>
                            <?php elseif ($u['user_password_hash'] === null): ?>
                                <span class="badge theme-warning">Invited</span>
                            <?php else: ?>
                                <span class="badge theme-success">Active</span>
                            <?php endif; ?>
                            <?php if (twoStepOn($u)): ?>
                                <div class="small fg-secondary text-nowrap mt-1"><i class="bi bi-shield-check me-1"></i>Two-step on</div>
                            <?php elseif (twoStepRequired($u) && !$u['passkey_count'] && !$u['user_disabled_at'] && $u['user_password_hash'] !== null): ?>
                                <div class="small fg-emphasis-warning text-nowrap mt-1"><i class="bi bi-shield-exclamation me-1"></i>Two-step not set up yet</div>
                            <?php endif; ?>
                            <?php if ($u['passkey_count']): ?>
                                <div class="small fg-secondary text-nowrap mt-1"><i class="bi bi-fingerprint me-1"></i><?= (int) $u['passkey_count'] ?> passkey<?= (int) $u['passkey_count'] === 1 ? '' : 's' ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="text-nowrap small"><?= $u['user_last_login_at'] ? e(fmtDateShort($u['user_last_login_at'])) : '<span class="fg-secondary">Never</span>' ?></td>
                        <td class="text-end">
                            <div>
                                <button class="btn btn-sm btn-outline theme-secondary" data-bs-toggle="menu" data-bs-placement="bottom-end" aria-label="Actions"><i class="bi bi-three-dots"></i></button>
                                <div class="menu">
                                    <button class="menu-item" type="button" data-bs-toggle="dialog" data-bs-target="#userModal" data-title="Edit <?= e($u['user_name']) ?>" data-fill="<?= e(json_encode($fill)) ?>"><i class="bi bi-pencil"></i>Edit</button>
                                    <?php if ($global && $u['user_role'] !== 'admin' && !$u['user_disabled_at'] && !$u['client_archived_at']): ?>
                                        <form method="post" action="/impersonate.php">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                            <input type="hidden" name="back" value="<?= e(queryWith([])) ?>">
                                            <button class="menu-item" type="submit"><i class="bi bi-person-badge"></i>Use the portal as <?= e(explode(' ', $u['user_name'])[0]) ?></button>
                                        </form>
                                    <?php endif; ?>
                                    <?php $own = !$global && (int) $u['user_id'] === (int) $me['user_id']; // Their own sign-in is under My account ?>
                                    <?php if ($own): ?>
                                        <a class="menu-item" href="/account.php"><i class="bi bi-person-gear"></i>My account</a>
                                    <?php else: ?>
                                    <button class="menu-item" type="button" data-bs-toggle="dialog" data-bs-target="#passwordModal" data-title="Set password for <?= e($u['user_name']) ?>" data-fill="<?= e(json_encode(['user_id' => $u['user_id']])) ?>"><i class="bi bi-key"></i>Set password</button>
                                    <?php endif; ?>
                                    <?php if (twoStepOn($u) && !$own): ?>
                                        <form method="post" data-confirm="Reset two-step sign-in for <?= e($u['user_name']) ?>? Do this when they've lost their phone and their recovery codes. Make sure it's really them asking: until they set it up again, their password is all it takes.">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                            <input type="hidden" name="action" value="two_step_reset">
                                            <button class="menu-item" type="submit"><i class="bi bi-phone"></i>Reset two-step sign-in</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($u['passkey_count'] && !$own): ?>
                                        <form method="post" data-confirm="Remove every passkey <?= e($u['user_name']) ?> has? Do this when a device of theirs is lost, or someone else may have got in. They sign in with their password and can add new ones.">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                            <input type="hidden" name="action" value="passkeys_remove">
                                            <button class="menu-item" type="submit"><i class="bi bi-fingerprint"></i>Remove passkeys</button>
                                        </form>
                                    <?php endif; ?>
                                    <a class="menu-item" href="<?= $global ? '/admin/audit.php' : '/activity.php' ?>?user=<?= (int) $u['user_id'] ?>"><i class="bi bi-journal-text"></i>Activity</a>
                                    <?php if (!$u['user_disabled_at'] && $u['user_password_hash'] === null): ?>
                                        <form method="post">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                            <input type="hidden" name="action" value="invite_link">
                                            <button class="menu-item" type="submit"><i class="bi bi-link-45deg"></i>Get an invite link</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if (!$u['user_disabled_at']): ?>
                                        <form method="post">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                            <input type="hidden" name="action" value="invite">
                                            <button class="menu-item" type="submit"><i class="bi bi-envelope"></i><?= $u['user_password_hash'] === null ? 'Send the invite again' : 'Email a password reset link' ?></button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ((int) $u['user_id'] !== (int) $me['user_id']): ?>
                                        <form method="post">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                            <input type="hidden" name="action" value="<?= $u['user_disabled_at'] ? 'enable' : 'disable' ?>">
                                            <button class="menu-item" type="submit"><i class="bi bi-<?= $u['user_disabled_at'] ? 'person-check' : 'person-slash' ?>"></i><?= $u['user_disabled_at'] ? 'Turn on' : 'Turn off' ?></button>
                                        </form>
                                        <hr class="menu-divider">
                                        <form method="post" data-confirm="Delete <?= e($u['user_name']) ?>? Faxes they sent stay. Turning the account off keeps their name on them.">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <button class="menu-item fg-danger" type="submit"><i class="bi bi-trash"></i>Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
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

<dialog class="dialog dialog-lg dialog-scrollable" id="userModal" aria-labelledby="userModalTitle">
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="user_id" value="">
        <div class="dialog-header">
            <h2 id="userModalTitle" class="dialog-title h5">User</h2>
            <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="Close"></button>
        </div>
        <div class="dialog-body">
            <div class="row g-5">
                <div class="md:col-6">
                    <label class="form-label">Name</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-person"></i></span>
                        <input class="form-control" name="user_name" maxlength="200" required>
                    </div>
                </div>
                <div class="md:col-6">
                    <label class="form-label">Email</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                        <input class="form-control" type="email" name="user_email" maxlength="254" required>
                    </div>
                </div>
                <div class="md:col-6">
                    <label class="form-label">Type</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-shield"></i></span>
                        <select class="form-control" name="user_role" id="userRole">
                            <option value="user">User</option>
                            <option value="client_admin">Client admin</option>
                            <?php if ($global): ?><option value="admin">Global admin</option><?php endif; ?>
                        </select>
                    </div>
                    <div class="form-text role-help" data-role="client_admin">Sees every fax <?= $global ? 'at their client' : 'in the office' ?>, and adds, changes and turns off its users.</div>
                    <?php if ($global): ?><div class="form-text role-help" data-role="admin">Sees and changes everything, for every client.</div><?php endif; ?>
                </div>
                <div class="md:col-6 user-only<?= $global ? '' : ' d-none-always' ?>">
                    <label class="form-label">Client</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-building"></i></span>
                        <select class="form-control" name="client_id" id="userClient">
                            <?php if ($global): ?><option value="">Choose a client</option><?php endif; ?>
                            <?php foreach ($clients as $c): ?>
                                <option value="<?= (int) $c['client_id'] ?>"<?= attachmentsAllowed($c) ? '' : ' data-no-attachments' ?>><?= e($c['client_name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="col-12 plain-user-only">
                    <div class="form-field">
                        <div class="switch"><input type="checkbox" role="switch" switch name="limit_numbers" value="1" id="limitNumbers"></div>
                        <label for="limitNumbers">Only some of the <?= $global ? 'client\'s' : 'office\'s' ?> numbers</label>
                    </div>
                    <div class="form-text mt-0 mb-3">Off: they see faxes on all of the <?= $global ? 'client\'s' : 'office\'s' ?> numbers, including ones added later.</div>
                    <div id="numberChoices" class="border rounded p-3 d-none"></div>
                </div>
                <div class="col-12">
                    <div class="fw-semibold mb-3 border-top pt-5">Email alerts</div>
                    <div class="form-field mb-3 user-only">
                        <div class="switch"><input type="checkbox" role="switch" switch name="user_notify_received" value="1" id="alertReceived"></div>
                        <label for="alertReceived">When a fax comes in</label>
                    </div>
                    <?php if (config('allow_pdf_attachments')): ?>
                        <div class="form-field mb-3 ms-7 user-only" id="alertAttachWrap">
                            <div class="switch"><input type="checkbox" role="switch" switch name="user_attach_pdf" value="1" id="alertAttach"></div>
                            <label for="alertAttach">Attach the fax to the email</label>
                            <div class="form-text mt-0" id="alertAttachText">Leave off if their faxes may hold medical or other private information. They get a link instead.</div>
                        </div>
                    <?php endif; ?>
                    <div class="form-field mb-3">
                        <div class="switch"><input type="checkbox" role="switch" switch name="user_notify_sent" value="1" id="alertSent"></div>
                        <label for="alertSent">When a fax they sent is delivered or fails</label>
                    </div>
                    <div class="form-field">
                        <div class="switch"><input type="checkbox" role="switch" switch name="user_notify_problems" value="1" id="alertProblems"></div>
                        <label for="alertProblems">When something goes wrong</label>
                        <div class="form-text mt-0 user-only">A fax to the office didn't come through, a fax from their fax machine failed, or the fax machine stopped printing.</div>
                        <div class="form-text mt-0 admin-only">A client's fax machine stopped printing, or it's printing again.</div>
                    </div>
                    <div class="form-text">They can also change these themselves under My account.</div>
                </div>
                <div class="col-12 new-only">
                    <div class="fw-semibold mb-3 border-top pt-5">How they get in</div>
                    <div class="form-field mb-3">
                        <input class="radio" type="radio" name="access" value="email" id="sendInvite" checked>
                        <label for="sendInvite">Email them an invite to choose a password</label>
                    </div>
                    <div class="form-field mb-3">
                        <input class="radio" type="radio" name="access" value="link" id="getInviteLink">
                        <label for="getInviteLink">Give me an invite link to send them myself</label>
                    </div>
                    <div class="form-field mb-3">
                        <input class="radio" type="radio" name="access" value="password" id="setPassword">
                        <label for="setPassword">Set their password now</label>
                    </div>
                    <div id="newPasswordWrap" class="d-none ms-7">
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-key"></i></span>
                            <input class="form-control" type="password" name="new_password" id="newPassword" minlength="10" autocomplete="new-password" data-password>
                            <?= showPasswordButton('#newPassword') ?>
                            <button class="btn btn-outline theme-secondary" type="button" data-generate-password="#newPassword">Generate</button>
                        </div>
                        <div class="form-text">At least 10 characters. It isn't emailed, so give it to them yourself. They can change it under My account.</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-outline theme-secondary" data-bs-dismiss="dialog">Cancel</button>
            <button type="submit" class="btn btn-solid theme-primary">Save</button>
        </div>
    </form>
</dialog>

<dialog class="dialog dialog-scrollable" id="passwordModal" aria-labelledby="passwordModalTitle">
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="set_password">
        <input type="hidden" name="user_id" value="">
        <div class="dialog-header">
            <h2 id="passwordModalTitle" class="dialog-title h5">Set password</h2>
            <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="Close"></button>
        </div>
        <div class="dialog-body">
            <label class="form-label" for="setPasswordInput">New password</label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-key"></i></span>
                <input class="form-control" type="password" name="new_password" id="setPasswordInput" minlength="10" autocomplete="new-password" required data-password>
                <?= showPasswordButton('#setPasswordInput') ?>
                <button class="btn btn-outline theme-secondary" type="button" data-generate-password="#setPasswordInput">Generate</button>
            </div>
            <div class="form-text">At least 10 characters. It replaces their current password, cancels any invite or reset link they haven't used, and signs them out on every device.
                It isn't emailed, so give it to them yourself. Their passkeys keep working: use <strong>Remove passkeys</strong> too if someone else may have got in.</div>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-outline theme-secondary" data-bs-dismiss="dialog">Cancel</button>
            <button type="submit" class="btn btn-solid theme-primary">Set password</button>
        </div>
    </form>
</dialog>
<script>window.NUMBERS_BY_CLIENT = <?= json_encode($numbersByClient, JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<?php
pageFooter();
