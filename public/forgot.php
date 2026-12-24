<?php
require dirname(__DIR__) . '/src/bootstrap.php';

if (isPost()) {
    csrfCheck();
    $email = mb_strtolower(post('email'));

    // Counts toward the same limit as failed sign-ins so this can't be used to flood someone's inbox
    $recent = (int) val('SELECT COUNT(*) FROM login_attempts WHERE (attempt_email = ? OR attempt_ip = ?) AND attempt_success = 0 AND attempt_at > NOW() - INTERVAL 15 MINUTE', [$email, clientIp()]);
    q('INSERT INTO login_attempts (attempt_ip, attempt_email, attempt_success, attempt_at) VALUES (?, ?, 0, NOW())', [clientIp(), $email]);

    if ($recent < 5) {
        $user = one(
            "SELECT u.* FROM users u LEFT JOIN clients c ON c.client_id = u.user_client_id
             WHERE u.user_email = ? AND u.user_disabled_at IS NULL AND (u.user_role = 'admin' OR c.client_archived_at IS NULL)",
            [$email]
        );
        if ($user) {
            $user['user_password_hash'] === null ? sendInvite($user) : sendPasswordReset($user);
            audit('password_reset_requested', '', null, $user['user_client_id'] ? (int) $user['user_client_id'] : null, (int) $user['user_id']);
        }
    }

    // Same answer either way, so this page can't be used to find out who has an account
    flash('success', 'If that email has an account, a link to set a new password is on its way.');
    redirect('/login.php');
}

authCardStart('Reset your password');
?>
<p class="small fg-secondary">Enter your email and we'll send you a link to choose a new password.</p>
<form method="post" action="/forgot.php">
    <?= csrfField() ?>
    <div class="mb-5">
        <label class="form-label" for="email">Email</label>
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-envelope"></i></span>
            <input class="form-control" type="email" id="email" name="email" required autofocus>
        </div>
    </div>
    <button class="btn btn-solid theme-primary w-100" type="submit">Send the link</button>
    <div class="text-center mt-5"><a class="small" href="/login.php">Back to sign in</a></div>
</form>
<?php
authCardEnd();
