<?php
/*
 * Passkeys: signing in with a fingerprint, face or PIN instead of a password. The passkey is kept by the person's
 * device, phone, security key or password manager; only its public key is stored here.
 *
 * A passkey signs someone in by itself, from the button on the sign-in page or the email box's suggestions, and
 * counts as two-step sign-in: it's something they have, unlocked by them (user verification is always required).
 * Passwords keep working. When two-step sign-in is required and a passkey is all someone has set up for it, their
 * password alone isn't enough: two_step.php asks for the passkey after it.
 *
 * public/passkey.php is what the browser talks to (assets/passkeys.js). The checks are done by
 * report-uri/passkeys-php in lib/passkeys.
 *
 * Passkeys belong to the portal address in Settings > General (passkey_site). If its host name changes, the old ones
 * stop counting for anything, and everyone adds theirs again.
 */

use ReportUri\Passkeys\WebAuthn;
use ReportUri\Passkeys\WebAuthnException;

const PASSKEY_CHALLENGE_SECONDS = 600;
const PASSKEYS_PER_USER = 20;
const PASSKEY_NAME_MAX = 60;

// What holds a passkey, from the id it gives (github.com/passkeydeveloper/passkey-authenticator-aaguids), to name new ones
const PASSKEY_HOLDERS = [
    '08987058-cadc-4b81-b6e1-30de50dcbe96' => 'Windows Hello',
    '9ddd1817-af5a-4672-a2b9-3e3dd95000a9' => 'Windows Hello',
    '6028b017-b1d4-4c02-b4b3-afcdafc96bb2' => 'Windows Hello',
    'fbfc3007-154e-4ecc-8c0b-6e020557d7bd' => 'Apple Passwords',
    'dd4ec289-e01d-41c9-bb89-70fa845d4bf2' => 'iCloud Keychain',
    'ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4' => 'Google Password Manager',
    'adce0002-35bc-c60a-648b-0b25f1f05503' => 'Chrome on Mac',
    '771b48fd-d3d4-4f74-9232-fc157ab0507a' => 'Edge on Mac',
    'd3452668-01fd-4c12-926c-83a4204853aa' => 'Microsoft Password Manager',
    '53414d53-554e-4700-0000-000000000000' => 'Samsung Pass',
    'd548826e-79b4-db40-a3d8-11116f7e8349' => 'Bitwarden',
    'bada5566-a7aa-401f-bd96-45619a55120d' => '1Password',
    'b78a0a55-6ef8-d246-a042-ba0f6d55050c' => 'LastPass',
    '531126d6-e717-415c-9320-3d9aa6981239' => 'Dashlane',
    '0ea242b4-43c4-4a1b-8b17-dd6d0b6baec6' => 'Keeper',
    'b84e4048-15dc-4dd0-8640-f4f60813c8af' => 'NordPass',
    '50726f74-6f6e-5061-7373-50726f746f6e' => 'Proton Pass',
    'f3809540-7f14-49c1-a8b3-8f813b225541' => 'Enpass',
    'fdb141b2-5d84-443e-8a35-4698c205a502' => 'KeePassXC',
    'eaecdef2-1c31-5634-8639-f1cbd9c00a08' => 'KeePassDX',
    '35d5ea15-ab24-4416-bdd1-f204c9bce1b6' => 'CyberFOX Password Manager',
];

class PasskeyException extends RuntimeException
{
}

// ---------------------------------------------------------------- where they're for

/** The portal's own address: 'id' is the host passkeys are made for, 'origin' what the browser must sign from */
function passkeySite(): array
{
    $p = parse_url((string) config('base_url'));
    $scheme = strtolower((string) ($p['scheme'] ?? ''));
    $host = strtolower((string) ($p['host'] ?? ''));
    $port = isset($p['port']) && $p['port'] !== ($scheme === 'https' ? 443 : 80) ? ':' . $p['port'] : '';
    return ['id' => $host, 'origin' => $scheme . '://' . $host . $port];
}

/** Browsers only do passkeys on https:// addresses with a name (or on localhost) */
function passkeysAvailable(): bool
{
    $site = passkeySite();
    return schemaAtLeast(8) && $site['id'] !== '' && !filter_var(trim($site['id'], '[]'), FILTER_VALIDATE_IP)
        && (str_starts_with($site['origin'], 'https://') || $site['id'] === 'localhost');
}

function passkeyLibrary(): WebAuthn
{
    require_once APP_ROOT . '/lib/passkeys/src/WebAuthn.php';
    return new WebAuthn((string) config('app_name'), passkeySite()['id'], true);
}

function base64urlEncode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

/** Null when it isn't base64url */
function base64urlDecode(string $text): ?string
{
    if ($text === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $text)) {
        return null;
    }
    $bytes = base64_decode(strtr($text, '-_', '+/'), true);
    return $bytes === false ? null : $bytes;
}

// ---------------------------------------------------------------- a user's passkeys

function passkeysOf(int $userId): array
{
    return schemaAtLeast(8) ? all('SELECT * FROM passkeys WHERE passkey_user_id = ? ORDER BY passkey_created_at DESC, passkey_id DESC', [$userId]) : [];
}

/** Does this user have one that works at this address? */
function hasPasskey(array $user): bool
{
    return passkeysAvailable() && val('SELECT 1 FROM passkeys WHERE passkey_user_id = ? AND passkey_site = ? LIMIT 1', [$user['user_id'], passkeySite()['id']]) !== null;
}

/** Removes one of a user's passkeys, or all of them. Returns the names removed. */
function removePasskeys(int $userId, ?int $passkeyId = null): array
{
    $gone = array_filter(passkeysOf($userId), fn ($p) => $passkeyId === null || (int) $p['passkey_id'] === $passkeyId);
    foreach ($gone as $p) {
        q('DELETE FROM passkeys WHERE passkey_id = ?', [$p['passkey_id']]);
    }
    return array_values(array_column($gone, 'passkey_name'));
}

function passkeyName(string $name): string
{
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 0, PASSKEY_NAME_MAX);
}

/** "Chrome on Windows", for a passkey that doesn't say what holds it and for devices with notifications */
function browserName(string $agent, string $otherwise = 'Passkey'): string
{
    $browser = match (true) {
        str_contains($agent, 'Edg') => 'Edge',
        str_contains($agent, 'Firefox') || str_contains($agent, 'FxiOS') => 'Firefox',
        str_contains($agent, 'Chrome') || str_contains($agent, 'CriOS') => 'Chrome',
        str_contains($agent, 'Safari') => 'Safari',
        default => '',
    };
    $device = match (true) {
        str_contains($agent, 'iPhone') => 'iPhone',
        str_contains($agent, 'iPad') => 'iPad',
        str_contains($agent, 'Android') => 'Android',
        str_contains($agent, 'Windows') => 'Windows',
        str_contains($agent, 'Macintosh') => 'Mac',
        str_contains($agent, 'CrOS') => 'Chromebook',
        str_contains($agent, 'Linux') => 'Linux',
        default => '',
    };
    return implode(' on ', array_filter([$browser, $device])) ?: $otherwise;
}

/** The random id passkeys are made for, created the first time it's needed */
function passkeyHandle(int $userId): string
{
    q('UPDATE users SET user_passkey_handle = ? WHERE user_id = ? AND user_passkey_handle IS NULL', [base64urlEncode(random_bytes(32)), $userId]);
    return (string) val('SELECT user_passkey_handle FROM users WHERE user_id = ?', [$userId]);
}

/** Tells the browser which passkeys are meant */
function passkeyDescriptors(array $passkeys): array
{
    return array_map(fn ($p) => array_filter([
        'type' => 'public-key',
        'id' => $p['passkey_credential_id'],
        'transports' => $p['passkey_transports'] !== '' ? explode(',', $p['passkey_transports']) : null,
    ]), array_values(array_filter($passkeys, fn ($p) => $p['passkey_site'] === passkeySite()['id'])));
}

// ---------------------------------------------------------------- challenges

/** A new challenge, kept in the session for one use. $purpose: sign_in, second_step or create. */
function passkeyChallenge(string $purpose, int $userId = 0): string
{
    $challenge = base64urlEncode(random_bytes(32));
    $_SESSION['passkey_challenge'] = ['value' => $challenge, 'purpose' => $purpose, 'user_id' => $userId, 'at' => time()];
    return $challenge;
}

function takePasskeyChallenge(string $purpose, int $userId = 0): string
{
    $kept = $_SESSION['passkey_challenge'] ?? null;
    unset($_SESSION['passkey_challenge']);
    if (!$kept || $kept['purpose'] !== $purpose || $kept['user_id'] !== $userId || time() - $kept['at'] > PASSKEY_CHALLENGE_SECONDS) {
        throw new PasskeyException('That took too long. Try again.');
    }
    return (string) base64urlDecode($kept['value']);
}

/** The library accepts any address under ours; only the portal's exact address will do */
function checkPasskeyOrigin(string $clientData): void
{
    $data = json_decode($clientData, true);
    if (!is_array($data) || ($data['origin'] ?? '') !== passkeySite()['origin']) {
        throw new PasskeyException('Passkeys only work at ' . passkeySite()['origin'] . '.');
    }
}

// ---------------------------------------------------------------- adding one

function passkeyCreateOptions(array $user): array
{
    $userId = (int) $user['user_id'];
    $mine = passkeysOf($userId);
    if (count($mine) >= PASSKEYS_PER_USER) {
        throw new PasskeyException('You have ' . PASSKEYS_PER_USER . ' passkeys already. Remove one you don\'t use first.');
    }
    return [
        'challenge' => passkeyChallenge('create', $userId),
        'rp' => ['id' => passkeySite()['id'], 'name' => (string) config('app_name')],
        'user' => ['id' => passkeyHandle($userId), 'name' => $user['user_email'], 'displayName' => $user['user_name']],
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
        'attestation' => 'none',
        'timeout' => 180000,
        'excludeCredentials' => passkeyDescriptors($mine),
    ];
}

/** Checks and stores a passkey the browser just made. Returns its name. */
function addPasskey(array $user, array $post, string $agent): string
{
    $post = array_filter($post, 'is_string');
    $userId = (int) $user['user_id'];
    $challenge = takePasskeyChallenge('create', $userId);
    $clientData = base64urlDecode($post['client_data'] ?? '');
    $attestation = base64urlDecode($post['attestation'] ?? '');
    if ($clientData === null || $attestation === null) {
        throw new PasskeyException('The browser didn\'t send the passkey. Try again.');
    }
    checkPasskeyOrigin($clientData);
    try {
        $made = passkeyLibrary()->processCreate($clientData, $attestation, $challenge, true);
    } catch (Throwable $e) {
        error_log('Passkey not added for user ' . $userId . ': ' . $e->getMessage());
        throw new PasskeyException($e instanceof WebAuthnException && $e->getCode() === WebAuthnException::USER_VERIFICATED
            ? 'That security key has no PIN, so it can\'t be used. Set a PIN on it first, then add it again.'
            : 'That passkey couldn\'t be added. Try again.');
    }

    $credential = $made->credentialId;
    if (val('SELECT 1 FROM passkeys WHERE passkey_credential_hash = ?', [hash('sha256', $credential)])) {
        throw new PasskeyException('That passkey is already set up.');
    }
    $transports = array_intersect(explode(',', $post['transports'] ?? ''), ['usb', 'nfc', 'ble', 'hybrid', 'internal', 'smart-card']);
    $holder = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($made->AAGUID), 4));
    $name = passkeyName($post['name'] ?? '') ?: (PASSKEY_HOLDERS[$holder] ?? browserName($agent));
    q(
        'INSERT INTO passkeys (passkey_user_id, passkey_name, passkey_site, passkey_credential_id, passkey_credential_hash, passkey_public_key, passkey_sign_count,
            passkey_transports, passkey_synced, passkey_created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
        [
            $userId, $name, passkeySite()['id'], base64urlEncode($credential), hash('sha256', $credential), $made->credentialPublicKey, (int) $made->signatureCounter,
            implode(',', $transports), $made->isBackedUp ? 1 : 0,
        ]
    );
    audit('passkey_added', $name, null, $user['user_client_id'] ? (int) $user['user_client_id'] : null, $userId);

    // It's a new way in that needs no password, so its owner hears about it
    $html = '<p>Hi ' . e($user['user_name']) . ',</p>'
        . '<p>A passkey was just added to your ' . e(config('app_name')) . ' account. It signs you in with a fingerprint, face or PIN instead of your password.</p>'
        . emailDetails(['Passkey' => $name, 'Added' => fmtDate(now()), 'From' => browserName($agent) . ', ' . clientIp()])
        . '<p><strong>Wasn\'t you?</strong> ' . e(ucfirst(supportContact())) . ' right away.</p>'
        . emailButton(absUrl('account.php') . '#passkeys', 'See your passkeys');
    sendMail($user['user_email'], 'A passkey was added to your account', emailLayout('Passkey added', $html));
    return $name;
}

// ---------------------------------------------------------------- signing in

/** What to ask the browser for. $pending: the user whose password was just checked, or null when it's all they're using. */
function passkeySignInOptions(?array $pending): array
{
    return [
        'challenge' => $pending ? passkeyChallenge('second_step', (int) $pending['user_id']) : passkeyChallenge('sign_in'),
        'rpId' => passkeySite()['id'],
        'userVerification' => 'required',
        'timeout' => 180000,
        'allowCredentials' => $pending ? passkeyDescriptors(passkeysOf((int) $pending['user_id'])) : [],
    ];
}

/**
 * Checks a passkey the browser signed with. Returns [user, passkey name].
 * Throws PasskeyException with something fit to show; the real reason goes to the error log.
 */
function checkPasskey(array $post, ?array $pending): array
{
    $post = array_filter($post, 'is_string');
    $challenge = takePasskeyChallenge($pending ? 'second_step' : 'sign_in', $pending ? (int) $pending['user_id'] : 0);
    $in = [];
    foreach (['id', 'client_data', 'authenticator_data', 'signature'] as $k) {
        $in[$k] = base64urlDecode($post[$k] ?? '');
        if ($in[$k] === null) {
            throw new PasskeyException('The browser didn\'t send the passkey. Try again.');
        }
    }
    checkPasskeyOrigin($in['client_data']);

    $passkey = one('SELECT * FROM passkeys WHERE passkey_credential_hash = ?', [hash('sha256', $in['id'])]);
    if (!$passkey) {
        throw new PasskeyException('That passkey isn\'t set up here any more. Sign in with your password, then add it again under My account.');
    }
    $user = signInUser('u.user_id = ?', (int) $passkey['passkey_user_id']);
    $refused = 'That passkey didn\'t work. Try again, or sign in with your password.';

    // It has to be this user's: the one whose password was just typed, and the one the passkey itself names
    $handle = $post['user_handle'] ?? '';
    if (!$user || ($pending && (int) $pending['user_id'] !== (int) $user['user_id'])
        || ($handle === '' ? !$pending : !hash_equals((string) $user['user_passkey_handle'], $handle))) {
        error_log('Passkey ' . $passkey['passkey_id'] . ' refused: it belongs to someone else');
        throw new PasskeyException($refused);
    }

    $library = passkeyLibrary();
    try {
        $library->processGet(
            $in['client_data'], $in['authenticator_data'], $in['signature'], $passkey['passkey_public_key'], $challenge, (int) $passkey['passkey_sign_count'], true
        );
    } catch (Throwable $e) {
        error_log('Passkey ' . $passkey['passkey_id'] . ' refused: ' . $e->getMessage());
        throw new PasskeyException($refused);
    }
    q(
        'UPDATE passkeys SET passkey_sign_count = ?, passkey_used_at = NOW() WHERE passkey_id = ?',
        [(int) ($library->getSignatureCounter() ?? 0), $passkey['passkey_id']]
    );
    return [$user, $passkey['passkey_name']];
}

// ---------------------------------------------------------------- pieces of pages

/** The passkey button. $step: sign_in (sign-in page) or second_step (after the password). Hidden until the browser is known to do them. */
function passkeySignInButton(string $step, string $next, bool $only = false): string
{
    if (!passkeysAvailable()) {
        return '';
    }
    return '<div data-passkey-sign-in="' . e($step) . '" data-next="' . e($next) . '" data-csrf="' . e(csrfToken()) . '" data-address="' . e(passkeySite()['origin']) . '" hidden>'
        . ($only ? '' : '<div class="or-line"><span>or</span></div>')
        . '<div class="alert alert-danger small d-none" data-passkey-message role="alert"></div>'
        . '<button class="btn btn-' . ($only ? 'primary' : 'outline-primary') . ' w-100" type="button"><i class="bi bi-fingerprint me-2"></i>'
        . ($step === 'sign_in' ? 'Sign in with a passkey' : 'Use your passkey') . '</button></div>';
}

/** Name and password boxes for adding a passkey. passkeys.js does the rest. $setup: from the two-step setup page. */
function passkeyAddFields(bool $setup = false): string
{
    return '<div class="alert alert-danger small d-none" data-passkey-message role="alert"></div>'
        . ($setup ? '' : '<div class="mb-3"><label class="form-label" for="passkeyName">Name <span class="text-body-secondary small">(optional)</span></label>'
            . '<div class="input-group"><span class="input-group-text"><i class="bi bi-tag"></i></span>'
            . '<input class="form-control" id="passkeyName" name="name" maxlength="' . PASSKEY_NAME_MAX . '" placeholder="' . e(browserName((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))) . '"></div>'
            . '<div class="form-text">To tell your passkeys apart.</div></div>')
        . '<div class="mb-3' . ($setup && passwordJustTyped() ? ' d-none' : '') . '" data-passkey-password><label class="form-label" for="passkeyPassword">Your password</label>'
        . '<div class="input-group"><span class="input-group-text"><i class="bi bi-lock"></i></span>'
        . '<input class="form-control" type="password" id="passkeyPassword" name="current" autocomplete="current-password"' . ($setup && passwordJustTyped() ? '' : ' required') . ' data-password>'
        . showPasswordButton('#passkeyPassword') . '</div></div>';
}
