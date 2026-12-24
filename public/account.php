<?php
/*
 * My account: name, email alerts, display, password, notifications, passkeys, two-step sign-in.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();

if (isPost()) {
    csrfCheck();
    $action = post('action');

    // An admin using the portal as this user: how they sign in is theirs to change (or Admin > Users)
    if (impersonating() && !in_array($action, ['profile', 'display'], true)) {
        flash('error', 'You can\'t change how ' . $user['user_name'] . ' signs in from here. Use Admin > Users.');
        redirect('/account.php');
    }

    if ($action === 'profile') {
        $name = mb_substr(post('name'), 0, 200);
        if ($name === '') {
            flash('error', 'Enter your name.');
        } else {
            q(
                'UPDATE users SET user_name = ?, user_notify_received = ?, user_notify_sent = ?, user_notify_problems = ? WHERE user_id = ?',
                [$name, post('notify_received') === '1' ? 1 : 0, post('notify_sent') === '1' ? 1 : 0, post('notify_problems') === '1' ? 1 : 0, $user['user_id']]
            );
            if (attachmentsAllowed($user)) {
                q('UPDATE users SET user_attach_pdf = ? WHERE user_id = ?', [post('attach_pdf') === '1' ? 1 : 0, $user['user_id']]);
            }
            flash('success', 'Saved.');
        }
    }

    if ($action === 'display') {
        $rows = (int) post('rows_per_page');
        try {
            q(
                'UPDATE users SET user_rows_per_page = ?, user_compact_tables = ? WHERE user_id = ?',
                [in_array($rows, ROWS_PER_PAGE_OPTIONS, true) ? $rows : ROWS_PER_PAGE_DEFAULT, post('compact_tables') === '1' ? 1 : 0, $user['user_id']]
            );
            flash('success', 'Display settings saved.');
        } catch (PDOException) {
            flash('error', 'Display settings couldn\'t be saved yet. ' . config('company_name') . ' needs to finish updating the portal.');
        }
    }

    if ($action === 'password') {
        $current = (string) ($_POST['current'] ?? '');
        $new = (string) ($_POST['password'] ?? '');
        $problem = password_verify($current, (string) $user['user_password_hash']) ? passwordProblem($new, (string) ($_POST['password_confirm'] ?? '')) : 'Your current password isn\'t right.';
        if ($problem) {
            flash('error', $problem);
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            q('UPDATE users SET user_password_hash = ? WHERE user_id = ?', [$hash, $user['user_id']]);
            session_regenerate_id(true);
            // Keeps this session signed in; sessions on other devices sign out
            $_SESSION['pw_sig'] = passwordSignature($hash);
            forgetTrustedDevices((int) $user['user_id']);
            forgetPushDevices((int) $user['user_id'], true);
            audit('password_changed', '', null, $user['user_client_id'] ? (int) $user['user_client_id'] : null);
            flash('success', 'Your password is changed. Any other devices signed in as you are signed out.');
        }
    }

    // Two-step sign-in: anything that weakens it asks for the password again
    if (in_array($action, ['two_step_off', 'two_step_codes'], true) && twoStepOn($user)) {
        $clientId = $user['user_client_id'] ? (int) $user['user_client_id'] : null;
        $try = countSignInTry($user['user_email']);
        if ($try === null) {
            flash('error', SIGN_IN_LOCKED);
        } elseif (!password_verify((string) ($_POST['current'] ?? ''), (string) $user['user_password_hash'])) {
            flash('error', 'Your password isn\'t right.');
        } elseif ($action === 'two_step_codes') {
            signInTryPassed($try);
            $_SESSION['recovery_codes'] = newRecoveryCodes((int) $user['user_id']);
            audit('two_step_new_codes', '', null, $clientId);
            redirect('/two_step_setup.php');
        } else {
            signInTryPassed($try);
            turnOffTwoStep((int) $user['user_id']);
            audit('two_step_off', '', null, $clientId);
            flash('success', !twoStepRequired($user) ? 'Two-step sign-in is off. Your password is all it takes to sign in.'
                : (hasPasskey($user) ? 'The app is off. Your passkey is your second step now.' : 'Now set up two-step sign-in on your new phone.'));
        }
    }

    if ($action === 'passkey_rename' && schemaAtLeast(8)) {
        $name = passkeyName(post('passkey_name'));
        if ($name === '') {
            flash('error', 'Enter a name for the passkey.');
        } elseif (q('UPDATE passkeys SET passkey_name = ? WHERE passkey_id = ? AND passkey_user_id = ?', [$name, (int) post('passkey_id'), $user['user_id']])->rowCount()) {
            flash('success', 'Renamed to ' . $name . '.');
        }
        redirect('/account.php#passkeys');
    }

    if ($action === 'passkey_remove') {
        if ($gone = removePasskeys((int) $user['user_id'], (int) post('passkey_id'))) {
            audit('passkey_removed', $gone[0], null, $user['user_client_id'] ? (int) $user['user_client_id'] : null);
            flash('success', 'Removed ' . $gone[0] . '. It no longer signs you in. You can delete it from the device or password manager it\'s kept in, too.');
        }
        redirect('/account.php#passkeys');
    }

    if ($action === 'push_remove') {
        q('DELETE FROM push_devices WHERE push_id = ? AND push_user_id = ?', [(int) post('push_id'), $user['user_id']]);
        flash('success', 'That device doesn\'t get notifications any more.');
        redirect('/account.php#notifications');
    }

    if ($action === 'forget_devices') {
        $n = forgetTrustedDevices((int) $user['user_id']);
        flash('success', $n ? 'Every computer asks for a code again.' : 'No computers were skipping the code.');
    }

    redirect('/account.php');
}

$twoStep = twoStepOn($user);
$codesLeft = $twoStep ? recoveryCodesLeft((int) $user['user_id']) : 0;
$devices = $twoStep ? (int) val('SELECT COUNT(*) FROM trusted_devices WHERE device_user_id = ? AND device_expires_at > NOW()', [$user['user_id']]) : 0;

$passkeys = passkeysOf((int) $user['user_id']);

$pushDevices = pushAvailable() ? pushDevicesOf((int) $user['user_id']) : [];
$thisDevice = $pushDevices ? thisPushDevice() : null;
if ($thisDevice && (int) $thisDevice['push_user_id'] !== (int) $user['user_id']) {
    $thisDevice = null;
}

$numbers = userNumbers($user);
pageHeader('My account', 'account');
?>
<h1 class="h3 mb-3">My account</h1>
<div class="row g-3">
    <div class="col-lg-6">
        <form class="card" method="post" action="/account.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="profile">
            <div class="card-header fw-semibold">Details and email alerts</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="name">Name</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-person"></i></span>
                        <input class="form-control" id="name" name="name" value="<?= e($user['user_name']) ?>" maxlength="200" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Email</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                        <input class="form-control" value="<?= e($user['user_email']) ?>" disabled>
                    </div>
                    <div class="form-text">To change your email, contact <?= e(config('company_name')) ?>.</div>
                </div>
                <?php if (!isAdmin($user)): ?>
                    <div class="form-check form-switch mb-2">
                        <input type="hidden" name="notify_received" value="0">
                        <input class="form-check-input" type="checkbox" role="switch" id="notify_received" name="notify_received" value="1" <?= $user['user_notify_received'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="notify_received">Email me when a fax comes in</label>
                    </div>
                    <?php if (attachmentsAllowed($user)): ?>
                        <div class="form-check form-switch mb-2 ms-4">
                            <input type="hidden" name="attach_pdf" value="0">
                            <input class="form-check-input" type="checkbox" role="switch" id="attach_pdf" name="attach_pdf" value="1" <?= $user['user_attach_pdf'] ? 'checked' : '' ?>>
                            <label class="form-check-label" for="attach_pdf">Attach the fax to the email</label>
                            <div class="form-text">Leave off if faxes may hold medical or other private information. You'll get a link instead.</div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
                <div class="form-check form-switch mb-2">
                    <input type="hidden" name="notify_sent" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="notify_sent" name="notify_sent" value="1" <?= $user['user_notify_sent'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="notify_sent">Email me when a fax I sent is delivered or fails</label>
                </div>
                <div class="form-check form-switch">
                    <input type="hidden" name="notify_problems" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="notify_problems" name="notify_problems" value="1" <?= ($user['user_notify_problems'] ?? 1) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="notify_problems">Email me when something goes wrong</label>
                    <div class="form-text"><?= e(isAdmin($user)
                        ? 'A client\'s fax machine stopped printing, or it\'s printing again.'
                        : (array_filter($numbers, fn ($n) => !empty($n['number_has_machine']))
                            ? 'A fax to you didn\'t come through, a fax from your fax machine failed, or your fax machine stopped printing.'
                            : 'A fax to you didn\'t come through.')) ?></div>
                </div>
            </div>
            <div class="card-footer text-end"><button class="btn btn-primary" type="submit">Save</button></div>
        </form>

        <?php if (pushAvailable() && !impersonating()): ?>
            <div class="card mt-3" id="notifications" data-push="<?= $thisDevice ? 'on' : 'off' ?>" data-csrf="<?= e(csrfToken()) ?>" data-address="<?= e(passkeySite()['origin']) ?>">
                <div class="card-header fw-semibold">Notifications on your phone or computer</div>
                <div class="card-body">
                    <p class="mb-3"><?= isAdmin($user)
                        ? 'Shows a notification when a client\'s fax machine stops printing or a quota is running out, even when the portal isn\'t open.'
                        : 'Shows a notification when a fax comes in or one you sent didn\'t go through, even when the portal isn\'t open. It says who the fax is from, not what\'s in it.' ?></p>
                    <div class="d-none" data-push-off>
                        <button class="btn btn-primary" type="button" data-push-start><i class="bi bi-bell me-1"></i>Turn on for this device</button>
                    </div>
                    <div class="d-none" data-push-on>
                        <span class="d-block mb-2"><i class="bi bi-check-circle-fill text-success me-1"></i>On for this device</span>
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-push-test><i class="bi bi-bell me-1"></i>Send a test</button>
                        <button class="btn btn-sm btn-outline-secondary" type="button" data-push-stop><i class="bi bi-bell-slash me-1"></i>Turn off here</button>
                    </div>
                    <p class="mb-0 text-body-secondary d-none" data-push-cannot></p>
                    <div class="small mt-2 d-none" data-push-message role="status"></div>
                </div>
                <?php if ($others = array_filter($pushDevices, fn ($d) => (int) $d['push_id'] !== (int) ($thisDevice['push_id'] ?? 0))): ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($others as $d): ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                <span><?= e($d['push_name']) ?>
                                    <div class="small text-body-secondary">Added <?= e(date('M j, Y', strtotime($d['push_created_at']))) ?> ·
                                        <?= $d['push_used_at'] ? 'last notification ' . e(timeAgo($d['push_used_at'])) : 'no notifications yet' ?></div></span>
                                <form method="post" action="/account.php">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="push_remove">
                                    <input type="hidden" name="push_id" value="<?= (int) $d['push_id'] ?>">
                                    <button class="btn btn-sm btn-outline-danger" type="submit" title="Turn off" aria-label="Turn off for <?= e($d['push_name']) ?>"><i class="bi bi-trash"></i></button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($numbers && !isAdmin($user)): ?>
            <div class="card mt-3">
                <div class="card-header fw-semibold">Your fax numbers</div>
                <ul class="list-group list-group-flush">
                    <?php foreach ($numbers as $n): ?>
                        <li class="list-group-item d-flex justify-content-between">
                            <span><?= e(formatPhone($n['number_digits'])) ?></span>
                            <span class="text-body-secondary"><?= e($n['number_label'] ?? '') ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </div>
    <div class="col-lg-6">
        <form class="card mb-3" method="post" action="/account.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="display">
            <div class="card-header fw-semibold">Display</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="rows_per_page">Rows per page in lists</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-list-ol"></i></span>
                        <select class="form-select" id="rows_per_page" name="rows_per_page">
                            <?php foreach (ROWS_PER_PAGE_OPTIONS as $n): ?>
                                <option value="<?= $n ?>" <?= perPageSaved($user) === $n ? 'selected' : '' ?>><?= $n ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-text">You can also change this at the bottom of any list.</div>
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" id="compact_tables" name="compact_tables" value="1" <?= !empty($user['user_compact_tables']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="compact_tables">Compact tables</label>
                    <div class="form-text mt-0">Smaller text and tighter rows, so more fits on the screen.</div>
                </div>
            </div>
            <div class="card-footer text-end"><button class="btn btn-primary" type="submit">Save</button></div>
        </form>

        <?php if (impersonating()): ?>
            <div class="alert alert-secondary small mb-0"><?= e($user['user_name']) ?>'s password, passkeys and two-step sign-in aren't shown while you're using the portal as them. Change those under Admin > Users.</div>
        <?php else: ?>
        <form class="card" method="post" action="/account.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="password">
            <div class="card-header fw-semibold">Change password</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="current">Current password</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-lock"></i></span>
                        <input class="form-control" type="password" id="current" name="current" autocomplete="current-password" required>
                        <?= showPasswordButton('#current') ?>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="password">New password</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-key"></i></span>
                        <input class="form-control" type="password" id="password" name="password" minlength="10" autocomplete="new-password" required>
                        <?= showPasswordButton('#password') ?>
                    </div>
                    <div class="form-text">At least 10 characters.</div>
                </div>
                <div>
                    <label class="form-label" for="password_confirm">Type it again</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-key"></i></span>
                        <input class="form-control" type="password" id="password_confirm" name="password_confirm" minlength="10" autocomplete="new-password" required>
                        <?= showPasswordButton('#password_confirm') ?>
                    </div>
                </div>
            </div>
            <div class="card-footer text-end"><button class="btn btn-primary" type="submit">Change password</button></div>
        </form>

        <?php if (passkeysAvailable()): ?>
            <div class="card mt-3" id="passkeys">
                <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
                    <span>Passkeys</span>
                    <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#passkeyModal"><i class="bi bi-plus-lg me-1"></i>Add a passkey</button>
                </div>
                <?php if (!$passkeys): ?>
                    <div class="card-body">
                        <p class="mb-0">Sign in with your fingerprint, face or PIN instead of your password. A passkey is kept on this device, your phone or your password manager, and counts as two-step sign-in.</p>
                    </div>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($passkeys as $p): ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                <span class="text-break"><i class="bi bi-fingerprint me-2 text-body-secondary"></i><?= e($p['passkey_name']) ?>
                                    <div class="small text-body-secondary">Added <?= e(date('M j, Y', strtotime($p['passkey_created_at']))) ?> ·
                                        <?= $p['passkey_used_at'] ? 'last used ' . e(timeAgo($p['passkey_used_at'])) : 'not used yet' ?>
                                        <?php if ($p['passkey_site'] !== passkeySite()['id']): ?><div class="text-warning-emphasis">Made for <?= e($p['passkey_site']) ?>, so it doesn't work here. Remove it and add a new one.</div><?php endif; ?></div></span>
                                <span class="d-flex gap-2">
                                    <button class="btn btn-sm btn-outline-secondary" type="button" title="Rename" aria-label="Rename <?= e($p['passkey_name']) ?>" data-bs-toggle="modal" data-bs-target="#passkeyRenameModal"
                                            data-fill="<?= e(json_encode(['passkey_id' => $p['passkey_id'], 'passkey_name' => $p['passkey_name']])) ?>"><i class="bi bi-pencil"></i></button>
                                    <form method="post" action="/account.php" data-confirm="Remove <?= e($p['passkey_name']) ?>? It won't sign you in any more.<?= count($passkeys) === 1 && !$twoStep && twoStepRequired($user) ? ' It\'s your only second step, so you set up another one right away.' : '' ?>">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="passkey_remove">
                                        <input type="hidden" name="passkey_id" value="<?= (int) $p['passkey_id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger" type="submit" title="Remove" aria-label="Remove <?= e($p['passkey_name']) ?>"><i class="bi bi-trash"></i></button>
                                    </form>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="card mt-3" id="two-step">
            <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
                <span>Two-step sign-in</span>
                <?= $twoStep ? '<span class="badge text-bg-success">On</span>' : '<span class="badge text-bg-secondary">Off</span>' ?>
            </div>
            <?php if (!$twoStep): ?>
                <div class="card-body">
                    <p class="mb-0">After your password, you also type a code from an app on your phone. Someone who gets hold of your password still can't open your faxes.</p>
                    <?php if (hasPasskey($user)): ?>
                        <p class="small text-body-secondary mt-2 mb-0"><?= twoStepRequired($user)
                            ? 'It\'s required for your account, and your passkey already covers it. The app is a second way in if you lose the passkey.'
                            : 'Signing in with your passkey already counts. This protects your password, which still works too.' ?></p>
                    <?php endif; ?>
                </div>
                <div class="card-footer text-end"><a class="btn btn-primary" href="/two_step_setup.php">Set it up</a></div>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                        <span>Recovery codes<div class="small <?= $codesLeft <= 2 ? 'text-danger' : 'text-body-secondary' ?>"><?= $codesLeft ?> of <?= RECOVERY_CODE_COUNT ?> left, for when you don't have your phone</div></span>
                        <button class="btn btn-sm btn-outline-secondary text-nowrap" type="button" data-bs-toggle="modal" data-bs-target="#twoStepModal" data-title="New recovery codes"
                                data-fill="<?= e(json_encode(['action' => 'two_step_codes'])) ?>">New codes</button>
                    </li>
                    <?php if ($devices): ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                            <span>Computers that don't ask for a code<div class="small text-body-secondary"><?= $devices ?></div></span>
                            <form method="post" action="/account.php">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="forget_devices">
                                <button class="btn btn-sm btn-outline-secondary text-nowrap" type="submit">Ask on all</button>
                            </form>
                        </li>
                    <?php endif; ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                        <?php if (twoStepRequired($user)): ?>
                            <span>New phone?<div class="small text-body-secondary">It's required for your account, so you set it up again right away.</div></span>
                        <?php else: ?>
                            <span>New phone, or don't want it?<div class="small text-body-secondary">For a new phone, turn it off, then set it up again.</div></span>
                        <?php endif; ?>
                        <button class="btn btn-sm btn-outline-<?= twoStepRequired($user) ? 'secondary' : 'danger' ?> text-nowrap" type="button" data-bs-toggle="modal" data-bs-target="#twoStepModal"
                                data-title="<?= twoStepRequired($user) ? 'Set up a new phone' : 'Turn off two-step sign-in' ?>" data-fill="<?= e(json_encode(['action' => 'two_step_off'])) ?>"><?= twoStepRequired($user) ? 'Set up again' : 'Turn off' ?></button>
                    </li>
                </ul>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if (passkeysAvailable() && !impersonating()): ?>
<div class="modal fade" id="passkeyModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="post" data-passkey-add data-csrf="<?= e(csrfToken()) ?>" data-next="/account.php" data-address="<?= e(passkeySite()['origin']) ?>">
            <div class="modal-header">
                <h2 class="modal-title h5">Add a passkey</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-body-secondary">Your browser asks where to keep it (this device, your phone, a security key or your password manager), then for your fingerprint, face or PIN.
                    Don't add one on a computer other people unlock.</p>
                <?= passkeyAddFields() ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-fingerprint me-2"></i>Add passkey</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="passkeyRenameModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="post" action="/account.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="passkey_rename">
            <input type="hidden" name="passkey_id" value="">
            <div class="modal-header">
                <h2 class="modal-title h5">Rename passkey</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="passkeyNewName">Name</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-tag"></i></span>
                    <input class="form-control" id="passkeyNewName" name="passkey_name" maxlength="<?= PASSKEY_NAME_MAX ?>" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<script src="<?= e(asset('passkeys.js')) ?>" defer></script>
<?php endif; ?>
<?php if (pushAvailable() && !impersonating()): ?>
<script src="<?= e(asset('push.js')) ?>" defer></script>
<?php endif; ?>

<?php if ($twoStep): ?>
<div class="modal fade" id="twoStepModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="post" action="/account.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="">
            <div class="modal-header">
                <h2 class="modal-title h5">Two-step sign-in</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="twoStepPassword">Your password</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-lock"></i></span>
                    <input class="form-control" type="password" id="twoStepPassword" name="current" autocomplete="current-password" required data-password>
                    <?= showPasswordButton('#twoStepPassword') ?>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Continue</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php
pageFooter();
