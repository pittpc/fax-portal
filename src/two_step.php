<?php
/*
 * Two-step sign-in: a 6-digit code from an authenticator app (TOTP, RFC 6238) after the password.
 *
 * Anyone can turn it on under My account. A client can require it for their staff, and Settings > Security
 * can require it for global admins; people it's required for are walked through setting it up before they can
 * open anything else. A passkey (src/passkeys.php) does instead of the app. The secret is stored encrypted (storage/secret.key). Recovery codes and trusted-computer
 * cookies are stored as hashes.
 */

const TWO_STEP_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; // base32
const TWO_STEP_PERIOD = 30;
const TWO_STEP_PENDING_MINUTES = 10;
const RECOVERY_CODE_COUNT = 8;
// An old name. Changing it would make every trusted computer ask for a code again.
const TRUSTED_DEVICE_COOKIE = 'pittpcfax_device';

// ---------------------------------------------------------------- codes

function base32Encode(string $bytes): string
{
    $bits = '';
    foreach (str_split($bytes) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= TWO_STEP_ALPHABET[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

function base32Decode(string $text): string
{
    $bits = '';
    foreach (str_split(strtoupper(preg_replace('/[\s=-]+/', '', $text))) as $c) {
        $pos = strpos(TWO_STEP_ALPHABET, $c);
        if ($pos === false) {
            return '';
        }
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $out .= chr(bindec($chunk));
        }
    }
    return $out;
}

/** The code an authenticator app shows for a secret during a 30-second step */
function totpCode(string $secret, int $step): string
{
    $hash = hash_hmac('sha1', pack('J', $step), base32Decode($secret), true);
    $at = ord($hash[19]) & 0x0F;
    $n = unpack('N', substr($hash, $at, 4))[1] & 0x7FFFFFFF;
    return str_pad((string) ($n % 1000000), 6, '0', STR_PAD_LEFT);
}

/** The step a code belongs to, allowing for a clock that's up to 30 seconds off. Null when it's wrong. */
function totpMatch(string $secret, string $code): ?int
{
    if ($secret === '' || !preg_match('/^\d{6}$/', $code)) {
        return null;
    }
    $now = intdiv(time(), TWO_STEP_PERIOD);
    $found = null;
    foreach ([$now - 1, $now, $now + 1] as $step) {
        if (hash_equals(totpCode($secret, $step), $code)) {
            $found = $step;
        }
    }
    return $found;
}

function newTotpSecret(): string
{
    return base32Encode(random_bytes(20));
}

/** otpauth:// address behind the QR code */
function totpUri(string $secret, string $email): string
{
    $issuer = (string) config('app_name');
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $email) . '?' . http_build_query(
        ['secret' => $secret, 'issuer' => $issuer, 'algorithm' => 'SHA1', 'digits' => 6, 'period' => TWO_STEP_PERIOD], '', '&', PHP_QUERY_RFC3986
    );
}

// ---------------------------------------------------------------- who has it, who needs it

function twoStepOn(array $user): bool
{
    return !empty($user['user_totp_enabled_at']);
}

/** $user as currentUser() returns it (with the client's columns) */
function twoStepRequired(array $user): bool
{
    return $user['user_role'] === 'admin' ? (bool) config('two_step_admins', false) : !empty($user['client_require_two_step']);
}

/** Is a password not enough to sign in? With the app set up, never. With only a passkey, not where two-step is required. */
function needsSecondStep(array $user): bool
{
    return twoStepOn($user) || (twoStepRequired($user) && hasPasskey($user));
}

/** Required, and they have neither the app nor a passkey */
function mustSetUpTwoStep(array $user): bool
{
    return twoStepRequired($user) && !needsSecondStep($user);
}

/** Signed in with their password in the last few minutes, so there's no need to ask for it again */
function passwordJustTyped(): bool
{
    return time() - (int) ($_SESSION['password_at'] ?? 0) < TWO_STEP_PENDING_MINUTES * 60;
}

/** Turns it on with a secret whose first code was just checked. Returns the recovery codes, to show once. */
function turnOnTwoStep(int $userId, string $secret, int $step): array
{
    q(
        'UPDATE users SET user_totp_secret = ?, user_totp_enabled_at = NOW(), user_totp_last_step = ? WHERE user_id = ?',
        [encryptSecret($secret), $step, $userId]
    );
    return newRecoveryCodes($userId);
}

function turnOffTwoStep(int $userId): void
{
    q('UPDATE users SET user_totp_secret = NULL, user_totp_enabled_at = NULL, user_totp_last_step = NULL WHERE user_id = ?', [$userId]);
    q('DELETE FROM recovery_codes WHERE code_user_id = ?', [$userId]);
    forgetTrustedDevices($userId);
}

/** Replaces a user's recovery codes. Returns them as typed: "abcd-efgh-jkmn" */
function newRecoveryCodes(int $userId): array
{
    q('DELETE FROM recovery_codes WHERE code_user_id = ?', [$userId]);
    $codes = [];
    for ($i = 0; $i < RECOVERY_CODE_COUNT; $i++) {
        $raw = '';
        for ($j = 0; $j < 12; $j++) {
            $raw .= strtolower(TWO_STEP_ALPHABET[random_int(0, 31)]);
        }
        q('INSERT INTO recovery_codes (code_user_id, code_hash) VALUES (?, ?)', [$userId, hash('sha256', $raw)]);
        $codes[] = implode('-', str_split($raw, 4));
    }
    return $codes;
}

function recoveryCodesLeft(int $userId): int
{
    return (int) val('SELECT COUNT(*) FROM recovery_codes WHERE code_user_id = ? AND code_used_at IS NULL', [$userId]);
}

/** Checks and uses up a code. Returns 'app', 'recovery' or null. Each code works once, even when sent twice at once. */
function useTwoStepCode(array $user, string $typed): ?string
{
    $typed = strtolower(preg_replace('/[\s-]+/', '', $typed));

    if (preg_match('/^\d{6}$/', $typed)) {
        $secret = $user['user_totp_secret'] ? decryptSecret($user['user_totp_secret']) : null;
        $step = $secret !== null ? totpMatch($secret, $typed) : null;
        if ($step === null) {
            return null;
        }
        $used = q(
            'UPDATE users SET user_totp_last_step = ? WHERE user_id = ? AND (user_totp_last_step IS NULL OR user_totp_last_step < ?)',
            [$step, $user['user_id'], $step]
        )->rowCount();
        return $used ? 'app' : null;
    }

    if (preg_match('/^[a-z2-7]{12}$/', $typed)) {
        $used = q(
            'UPDATE recovery_codes SET code_used_at = NOW() WHERE code_user_id = ? AND code_hash = ? AND code_used_at IS NULL',
            [$user['user_id'], hash('sha256', $typed)]
        )->rowCount();
        return $used ? 'recovery' : null;
    }
    return null;
}

// ---------------------------------------------------------------- between the password and the code

/** Password accepted: remember who's signing in, without signing them in */
function startTwoStep(array $user, string $passwordHash): void
{
    session_regenerate_id(true);
    $_SESSION['two_step'] = ['user_id' => (int) $user['user_id'], 'pw_sig' => passwordSignature($passwordHash), 'at' => time()];
}

/** The user who still has to give a code or use their passkey, or null when there's none (or it took too long, or their account changed) */
function twoStepPending(): ?array
{
    $p = $_SESSION['two_step'] ?? null;
    if (!$p || time() - $p['at'] > TWO_STEP_PENDING_MINUTES * 60) {
        unset($_SESSION['two_step']);
        return null;
    }
    $user = signInUser('u.user_id = ?', $p['user_id']);
    if (!$user || accountOff($user) || !needsSecondStep($user) || !hash_equals(passwordSignature((string) $user['user_password_hash']), $p['pw_sig'])) {
        unset($_SESSION['two_step']);
        return null;
    }
    return $user;
}

// ---------------------------------------------------------------- "Don't ask here again"

function trustedDeviceDays(): int
{
    return max(0, (int) config('two_step_remember_days', 30));
}

function trustThisDevice(int $userId): void
{
    $days = trustedDeviceDays();
    if (!$days) {
        return;
    }
    $token = bin2hex(random_bytes(32));
    q(
        'INSERT INTO trusted_devices (device_token_hash, device_user_id, device_expires_at, device_created_at) VALUES (?, ?, NOW() + INTERVAL ? DAY, NOW())',
        [hash('sha256', $token), $userId, $days]
    );
    setcookie(TRUSTED_DEVICE_COOKIE, $token, [
        'expires' => time() + $days * 86400,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function deviceTrusted(int $userId): bool
{
    $token = $_COOKIE[TRUSTED_DEVICE_COOKIE] ?? '';
    // Fewer days (or none) in Settings applies to computers already trusted, too
    if (!trustedDeviceDays() || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return false;
    }
    return (bool) val(
        'SELECT 1 FROM trusted_devices WHERE device_token_hash = ? AND device_user_id = ? AND device_expires_at > NOW()
            AND device_created_at > NOW() - INTERVAL ? DAY',
        [hash('sha256', $token), $userId, trustedDeviceDays()]
    );
}

function forgetTrustedDevices(int $userId): int
{
    return schemaAtLeast(6) ? q('DELETE FROM trusted_devices WHERE device_user_id = ?', [$userId])->rowCount() : 0;
}
