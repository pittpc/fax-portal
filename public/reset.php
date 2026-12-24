<?php
/*
 * Choosing a password from an invite or reset link.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$token = get('token') ?: post('token');
$row = findPasswordToken($token);

if (!$row) {
    flash('error', 'That link has expired or was already used. Ask for a new one below.');
    redirect('/forgot.php');
}

$isInvite = $row['user_password_hash'] === null;

if (isPost()) {
    csrfCheck();
    $password = (string) ($_POST['password'] ?? '');
    $problem = passwordProblem($password, (string) ($_POST['password_confirm'] ?? ''));

    if ($problem) {
        flash('error', $problem);
    } else {
        q('UPDATE users SET user_password_hash = ? WHERE user_id = ?', [password_hash($password, PASSWORD_DEFAULT), $row['token_user_id']]);
        q('DELETE FROM password_tokens WHERE token_user_id = ?', [$row['token_user_id']]);
        forgetTrustedDevices((int) $row['token_user_id']);
        forgetPushDevices((int) $row['token_user_id']);
        audit($isInvite ? 'invite_accepted' : 'password_reset', '', null, $row['user_client_id'] ? (int) $row['user_client_id'] : null, (int) $row['token_user_id']);

        logout();
        flash('success', 'Your password is set. Sign in with it now.');
        redirect('/login.php');
    }
}

authCardStart($isInvite ? 'Set your password' : 'Choose a new password');
?>
<p class="small fg-secondary mb-5">Signing in as <strong><?= e($row['user_email']) ?></strong>. Use at least 10 characters.</p>
<form method="post" action="/reset.php">
    <?= csrfField() ?>
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <div class="mb-5">
        <label class="form-label" for="password">New password</label>
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-lock"></i></span>
            <input class="form-control" type="password" id="password" name="password" minlength="10" autocomplete="new-password" required autofocus>
            <?= showPasswordButton('#password') ?>
        </div>
    </div>
    <div class="mb-5">
        <label class="form-label" for="password_confirm">Type it again</label>
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-lock"></i></span>
            <input class="form-control" type="password" id="password_confirm" name="password_confirm" minlength="10" autocomplete="new-password" required>
            <?= showPasswordButton('#password_confirm') ?>
        </div>
    </div>
    <button class="btn btn-solid theme-primary w-100" type="submit">Save password</button>
</form>
<?php
authCardEnd();
