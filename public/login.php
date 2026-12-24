<?php
require dirname(__DIR__) . '/src/bootstrap.php';

$next = safeNext(get('next') ?: post('next'));

if (currentUser()) {
    redirect($next);
}

$email = '';
if (isPost()) {
    csrfCheck();
    $email = post('email');
    $result = attemptLogin($email, (string) ($_POST['password'] ?? ''));
    if ($result === true) {
        redirect($next);
    }
    if ($result === SIGN_IN_NEEDS_CODE) {
        redirect(url('two_step.php', ['next' => $next]));
    }
    flash('error', $result);
}

authCardStart('Sign in');
?>
<form method="post" action="/login.php" novalidate>
    <?= csrfField() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <div class="mb-5">
        <label class="form-label" for="email">Email</label>
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-envelope"></i></span>
            <input class="form-control" type="email" id="email" name="email" value="<?= e($email) ?>" autocomplete="username webauthn" required autofocus>
        </div>
    </div>
    <div class="mb-5">
        <label class="form-label" for="password">Password</label>
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-lock"></i></span>
            <input class="form-control" type="password" id="password" name="password" autocomplete="current-password" required>
            <?= showPasswordButton('#password') ?>
        </div>
    </div>
    <button class="btn btn-solid theme-primary w-100" type="submit">Sign in</button>
</form>
<?= passkeySignInButton('sign_in', $next) ?>
<div class="text-center mt-5"><a class="small" href="/forgot.php">Forgot your password?</a></div>
<script src="<?= e(asset('passkeys.js')) ?>" defer></script>
<?php
authCardEnd();
