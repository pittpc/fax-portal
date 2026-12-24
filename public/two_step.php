<?php
/*
 * Second step of signing in: the code from the authenticator app, a passkey, or a recovery code (?recovery=1).
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$next = safeNext(get('next') ?: post('next'));
if (currentUser()) {
    redirect($next);
}
$user = twoStepPending();
if (!$user) {
    flash('info', 'Sign in with your email and password first.');
    redirect(url('login.php', ['next' => $next]));
}
$app = twoStepOn($user); // without it, their passkey is the only second step
$recovery = $app && (get('recovery') ?: post('recovery')) === '1';
$wrong = false;

if (isPost()) {
    csrfCheck();
    if (post('action') === 'cancel') {
        unset($_SESSION['two_step']);
        redirect('/login.php');
    }

    if (!$app) {
        redirect(url('two_step.php', ['next' => $next]));
    }
    $try = countSignInTry($user['user_email']);
    $how = $try !== null ? useTwoStepCode($user, post('code')) : null;
    if ($how !== null) {
        signInTryPassed($try);
        completeSignIn($user, (string) $user['user_password_hash'], $how === 'recovery' ? 'With a recovery code' : 'With a two-step code', true);
        if (post('trust') === '1') {
            trustThisDevice((int) $user['user_id']);
        }
        if ($how === 'recovery') {
            $left = recoveryCodesLeft((int) $user['user_id']);
            flash('warning', 'You signed in with a recovery code. ' . ($left ? $left . ' left.' : 'That was the last one.')
                . ' If you\'ve lost your phone, turn two-step sign-in off and on again under My account to use a new one.');
        }
        redirect($next);
    }
    if ($try !== null) {
        auditFailedSignIn($user, $recovery ? 'Right password, wrong recovery code' : 'Right password, wrong two-step code');
    }
    $wrong = true;
    flash('error', $try === null ? SIGN_IN_LOCKED : ($recovery
        ? 'That recovery code isn\'t right, or it was already used.'
        : 'That code isn\'t right. Codes change every 30 seconds and work once, so use the one showing now.'));
}

authCardStart('Two-step sign-in');
$days = trustedDeviceDays();
?>
<?php if (!$app): ?>
    <p class="small text-body-secondary mb-3">Your account needs a second step after your password. Use the passkey you set up: your browser asks for your fingerprint, face or PIN.</p>
    <?= passkeySignInButton('second_step', $next, true) ?>
    <div class="alert alert-warning small" data-without-passkey>This browser can't use your passkey. Open <?= e(passkeySite()['origin']) ?> in an up-to-date browser, on a device that has it.</div>
    <div class="text-center mt-3 small">
        <form method="post" action="/two_step.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cancel">
            <button class="btn btn-link btn-sm p-0" type="submit">Sign in as someone else</button>
        </form>
    </div>
    <p class="small text-body-secondary mt-3 mb-0">Lost it? <?= e(ucfirst(supportContact())) ?>, and they can reset it for you.</p>
    <script src="<?= e(asset('passkeys.js')) ?>" defer></script>
    <?php authCardEnd(); exit; ?>
<?php endif; ?>
<p class="small text-body-secondary mb-3">
    <?= $recovery ? 'Type one of the recovery codes you saved when you set this up.' : 'Open your authenticator app and type the 6-digit code for ' . e(config('app_name')) . '.' ?>
</p>
<form method="post" action="/two_step.php" novalidate>
    <?= csrfField() ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <input type="hidden" name="recovery" value="<?= $recovery ? '1' : '' ?>">
    <?php if ($recovery): ?>
        <div class="mb-3">
            <label class="form-label" for="code">Recovery code</label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-life-preserver"></i></span>
                <input class="form-control font-monospace" type="text" id="code" name="code" maxlength="20" placeholder="abcd-efgh-jkmn" autocomplete="off" autocapitalize="none" spellcheck="false" required autofocus>
            </div>
        </div>
    <?php else: ?>
<?php // Above the boxes: the form goes by itself after the sixth digit, so there's no ticking it afterwards ?>
        <?php if ($days): ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="trust" value="1" id="trust" <?= post('trust') === '1' ? 'checked' : '' ?>>
                <label class="form-check-label" for="trust">Don't ask on this computer for <?= $days ?> day<?= $days === 1 ? '' : 's' ?></label>
                <div class="form-text mt-0">Leave off on a computer other people use.</div>
            </div>
        <?php endif; ?>
        <div class="mb-3"><?= codeBoxes(true, $wrong) ?></div>
    <?php endif; ?>
    <button class="btn btn-primary w-100" type="submit">Sign in</button>
</form>
<?php if (!$recovery && hasPasskey($user)): ?>
    <?= passkeySignInButton('second_step', $next) ?>
    <script src="<?= e(asset('passkeys.js')) ?>" defer></script>
<?php endif; ?>
<div class="d-flex justify-content-between mt-3 small">
    <?php if ($recovery): ?>
        <a href="<?= e(url('two_step.php', ['next' => $next])) ?>">Use the app instead</a>
    <?php else: ?>
        <a href="<?= e(url('two_step.php', ['recovery' => 1, 'next' => $next])) ?>">Lost your phone?</a>
    <?php endif; ?>
    <form method="post" action="/two_step.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="cancel">
        <button class="btn btn-link btn-sm p-0" type="submit">Sign in as someone else</button>
    </form>
</div>
<?php if ($recovery): ?>
    <p class="small text-body-secondary mt-3 mb-0">No recovery codes either? <?= e(ucfirst(supportContact())) ?>, and they can reset it for you.</p>
<?php endif; ?>
<?php
authCardEnd();
