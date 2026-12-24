<?php
/*
 * Setting up two-step sign-in: scan, type the first code, save the recovery codes.
 * People it's required for land here until it's done (requireLogin()), and can add a passkey instead.
 * The secret lives in the session until a code proves the app has it.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin(true);
$userId = (int) $user['user_id'];
$required = twoStepRequired($user);
$next = safeNext(get('next') ?: post('next'), '/account.php');
$codes = $_SESSION['recovery_codes'] ?? null;

if (isPost()) {
    csrfCheck();
    $action = post('action');

    if ($action === 'saved') {
        unset($_SESSION['recovery_codes']);
        flash('success', 'Two-step sign-in is set up.');
        redirect($next);
    }

    if ($action === 'verify' && !twoStepOn($user)) {
        $secret = (string) ($_SESSION['totp_setup'] ?? '');
        $step = totpMatch($secret, preg_replace('/\s+/', '', post('code')));
        if ($step === null) {
            flash('error', 'That code isn\'t right. Use the one the app shows now. If it keeps failing, check that the phone\'s time is set automatically.');
        } else {
            try {
                $_SESSION['recovery_codes'] = turnOnTwoStep($userId, $secret, $step);
                unset($_SESSION['totp_setup']);
                session_regenerate_id(true);
                audit('two_step_on', '', null, $user['user_client_id'] ? (int) $user['user_client_id'] : null);
            } catch (RuntimeException $e) {
                error_log('Two-step setup: ' . $e->getMessage());
                flash('error', 'Two-step sign-in couldn\'t be turned on: ' . (isAdmin($user) ? $e->getMessage() : ucfirst(supportContact()) . '.'));
            }
        }
        redirect(url('two_step_setup.php', ['next' => $next]));
    }
    redirect('/account.php');
}

if (!$codes && twoStepOn($user)) {
    redirect('/account.php');
}
$offerPasskey = !$codes && mustSetUpTwoStep($user) && passkeysAvailable();
if (!$codes && empty($_SESSION['totp_setup'])) {
    $_SESSION['totp_setup'] = newTotpSecret();
}

authCardStart($codes ? 'Save your recovery codes' : 'Set up two-step sign-in');
?>
<?php if ($codes): ?>
    <p class="mb-2"><i class="bi bi-check-circle-fill text-success me-1"></i>Two-step sign-in is on.</p>
    <p class="small text-body-secondary">If you lose your phone, each of these codes signs you in once. Keep them somewhere other than your phone. They aren't shown again.</p>
    <pre class="recovery-codes" id="recoveryCodes"><?= e(implode("\n", $codes)) ?></pre>
    <div class="d-flex gap-2 mb-3">
        <button class="btn btn-outline-secondary btn-sm flex-fill" type="button" data-copy="#recoveryCodes"><i class="bi bi-clipboard me-1"></i>Copy</button>
        <button class="btn btn-outline-secondary btn-sm flex-fill" type="button" data-print><i class="bi bi-printer me-1"></i>Print</button>
    </div>
    <form method="post" action="/two_step_setup.php">
        <?= csrfField() ?>
        <input type="hidden" name="next" value="<?= e($next) ?>">
        <input type="hidden" name="action" value="saved">
        <button class="btn btn-primary w-100" type="submit">I've saved them</button>
    </form>
<?php else: $secret = $_SESSION['totp_setup']; ?>
    <?php if ($required): ?>
        <div class="alert alert-info small"><?= e(isAdmin($user) ? 'Two-step sign-in is required for ' . config('company_name') . ' admins.' : 'Your office\'s fax account now requires two-step sign-in.') ?>
            It takes about a minute to set up.</div>
    <?php endif; ?>
    <?php if ($offerPasskey): ?>
        <h2 class="h6"><i class="bi bi-fingerprint me-1"></i>Quickest: a passkey</h2>
        <p class="small text-body-secondary">Sign in with this device's fingerprint, face or PIN, or your password manager. No codes to type, and no password.</p>
        <form method="post" data-passkey-add data-csrf="<?= e(csrfToken()) ?>" data-next="<?= e($next) ?>" data-address="<?= e(passkeySite()['origin']) ?>">
            <?= passkeyAddFields(true) ?>
            <button class="btn btn-primary w-100" type="submit"><i class="bi bi-fingerprint me-2"></i>Set up a passkey</button>
        </form>
        <div class="or-line"><span>or</span></div>
        <h2 class="h6"><i class="bi bi-phone me-1"></i>An app on your phone</h2>
        <script src="<?= e(asset('passkeys.js')) ?>" defer></script>
    <?php endif; ?>
    <ol class="ps-3 mb-3 two-step-steps">
        <li><strong>Get an authenticator app</strong> on your phone, such as Google Authenticator or Microsoft Authenticator. A password manager that does codes works too.</li>
        <li><strong>Scan this</strong> with the app:
            <div class="qr" id="qr" data-qr="<?= e(totpUri($secret, $user['user_email'])) ?>" role="img" aria-label="QR code for your authenticator app"></div>
            <details class="small"><summary>Can't scan it?</summary>
                Add an account in the app by hand, with this key: <code class="user-select-all"><?= e(implode(' ', str_split($secret, 4))) ?></code></details>
        </li>
        <li><strong>Type the 6-digit code</strong> the app shows:</li>
    </ol>
    <form method="post" action="/two_step_setup.php" novalidate>
        <?= csrfField() ?>
        <input type="hidden" name="next" value="<?= e($next) ?>">
        <input type="hidden" name="action" value="verify">
        <div class="input-group mb-3">
            <span class="input-group-text"><i class="bi bi-phone"></i></span>
            <input class="form-control two-step-code" type="text" inputmode="numeric" id="code" name="code" maxlength="7" autocomplete="one-time-code" aria-label="6-digit code" required<?= $offerPasskey ? '' : ' autofocus' ?>>
        </div>
        <button class="btn btn-<?= $offerPasskey ? 'outline-primary' : 'primary' ?> w-100" type="submit">Turn on</button>
    </form>
    <div class="text-center mt-3 small">
        <?php if ($required): ?>
            <form method="post" action="/logout.php"><?= csrfField() ?><button class="btn btn-link btn-sm p-0" type="submit">Sign out</button></form>
        <?php else: ?>
            <a href="/account.php">Not now</a>
        <?php endif; ?>
    </div>
    <script src="<?= e(asset('vendor/qrcode-generator/qrcode.js')) ?>"></script>
<?php endif; ?>
<?php
authCardEnd();
