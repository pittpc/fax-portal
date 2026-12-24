<?php
/*
 * Sign-in, roles and what each user may see.
 *
 * Roles
 *   admin         global admin: the MSP's own staff, every client and every setting
 *   client_admin  someone at a client who also looks after its users (public/users.php), up to its user limit
 *   user          anyone else at a client
 * A client user sees the faxes of their client's numbers, or only the numbers
 * listed for them in user_numbers when there are any.
 */

function currentUser(): ?array
{
    static $user = false;

    if ($user !== false) {
        return $user;
    }
    $user = null;

    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $row = signInUser('u.user_id = ?', (int) $_SESSION['user_id']);

    // An admin using the portal as this user: it's the admin's own sign-in that has to hold up
    if (impersonating()) {
        if (!$row || accountOff($row) || !impersonator()) {
            $_SESSION = [];
            return null;
        }
        $user = $row;
        return $user;
    }

    if (!$row || $row['user_password_hash'] === null || accountOff($row)
        // Password changed since this session signed in (by an admin, a reset, or on another device)
        || !hash_equals(passwordSignature($row['user_password_hash']), (string) ($_SESSION['pw_sig'] ?? ''))) {
        unset($_SESSION['user_id'], $_SESSION['pw_sig']);
        return null;
    }

    $user = $row;
    return $user;
}

/** A user with their client's columns (null for admins) */
function signInUser(string $where, mixed $value): ?array
{
    return one("SELECT u.*, c.* FROM users u LEFT JOIN clients c ON c.client_id = u.user_client_id WHERE $where", [$value]);
}

function accountOff(array $user): bool
{
    return $user['user_disabled_at'] || ($user['user_role'] !== 'admin' && ($user['client_archived_at'] || !$user['user_client_id']));
}

/** Short fingerprint of the stored password hash, kept in the session to notice password changes */
function passwordSignature(string $hash): string
{
    return substr(hash('sha256', $hash), 0, 32);
}

function isAdmin(?array $user = null): bool
{
    $user ??= currentUser();
    return $user !== null && $user['user_role'] === 'admin';
}

function isClientAdmin(?array $user = null): bool
{
    $user ??= currentUser();
    return $user !== null && $user['user_role'] === 'client_admin';
}

function roleName(string $role): string
{
    return ['admin' => 'Global admin', 'client_admin' => 'Client admin'][$role] ?? 'User';
}

/** $settingUp: the two-step setup page itself, which people who still have to set it up may open */
function requireLogin(bool $settingUp = false): array
{
    $user = currentUser();
    if (!$user) {
        redirect(url('login.php', ['next' => $_SERVER['REQUEST_URI'] ?? '']));
    }
    // Read before the user is, at the start of the next page (startSession())
    $_SESSION['idle_minutes'] = (int) ($user['client_idle_minutes'] ?? 0);
    $_SESSION['client_id'] = $user['user_client_id'] ? (int) $user['user_client_id'] : null;
    if (!$settingUp && !impersonating() && !twoStepOn($user) && twoStepRequired($user)) {
        $next = isPost() ? [] : ['next' => $_SERVER['REQUEST_URI'] ?? ''];
        if (!hasPasskey($user)) {
            redirect(url('two_step_setup.php', $next));
        }
        if (empty($_SESSION['second_step'])) {
            // Signed in with only a password, before it was required: their passkey is the second step
            unset($_SESSION['user_id'], $_SESSION['pw_sig']);
            startTwoStep($user, (string) $user['user_password_hash']);
            redirect(url('two_step.php', $next));
        }
    }
    return $user;
}

function requireAdmin(): array
{
    $user = requireLogin();
    if (!isAdmin($user)) {
        http_response_code(403);
        exit('You do not have access to this page.');
    }
    return $user;
}

const SIGN_IN_LOCKED = 'Too many failed sign-ins. Wait 15 minutes and try again.';
const SIGN_IN_NEEDS_CODE = 'code';
const ACCOUNT_OFF = 'This account is turned off. Contact ';

/**
 * Counts a sign-in try before its password or code is checked, so a burst of tries at once can't get past the limit:
 * 5 failures for one account, or 20 from one address, in 15 minutes. Returns the try's id, or null when it's over.
 * $email is empty for a passkey on the sign-in page, which doesn't say whose it is until it's checked.
 */
function countSignInTry(string $email): ?int
{
    $ip = clientIp();
    q('INSERT INTO login_attempts (attempt_ip, attempt_email, attempt_success, attempt_at) VALUES (?, ?, 0, NOW())', [$ip, $email]);
    $id = lastId();
    $emailFails = (int) val('SELECT COUNT(*) FROM login_attempts WHERE attempt_email = ? AND attempt_success = 0 AND attempt_at > NOW() - INTERVAL 15 MINUTE', [$email]);
    $ipFails = (int) val('SELECT COUNT(*) FROM login_attempts WHERE attempt_ip = ? AND attempt_success = 0 AND attempt_at > NOW() - INTERVAL 15 MINUTE', [$ip]);
    if (($email !== '' && $emailFails > 5) || $ipFails > 20) {
        // Not counted, so trying during the lockout doesn't make it longer
        q('DELETE FROM login_attempts WHERE attempt_id = ?', [$id]);
        return null;
    }
    return $id;
}

function signInTryPassed(int $tryId): void
{
    q('UPDATE login_attempts SET attempt_success = 1 WHERE attempt_id = ?', [$tryId]);
}

function requireClientAdmin(): array
{
    $user = requireLogin();
    if (!isClientAdmin($user)) {
        http_response_code(403);
        exit('You do not have access to this page.');
    }
    return $user;
}

/**
 * Returns true when signed in, SIGN_IN_NEEDS_CODE when two-step sign-in still wants a code (two_step.php),
 * or a message saying why sign-in was refused.
 */
function attemptLogin(string $email, string $password): bool|string
{
    $email = mb_strtolower(trim($email));
    $try = countSignInTry($email);
    if ($try === null) {
        return SIGN_IN_LOCKED;
    }

    $user = signInUser('u.user_email = ?', $email);

    $ok = $user && $user['user_password_hash'] !== null && password_verify($password, $user['user_password_hash']);
    if (!$user) {
        // Same work as a real check so timing doesn't reveal which emails exist
        password_verify($password, '$2y$10$QFjDOi9fo2583HuDPqxLBO/ZfNG5lIh/oFFVa3KXfbwVtnLtd1uIa');
    }

    if (!$ok) {
        auditFailedSignIn($user, $user ? 'Wrong password' : 'No account with that email');
        return 'That email and password don\'t match.';
    }
    signInTryPassed($try);
    if (accountOff($user)) {
        return ACCOUNT_OFF . config('company_name') . ' for help.';
    }

    $hash = $user['user_password_hash'];
    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        q('UPDATE users SET user_password_hash = ? WHERE user_id = ?', [$hash, $user['user_id']]);
    }

    $trusted = twoStepOn($user) && deviceTrusted((int) $user['user_id']);
    if (needsSecondStep($user) && !$trusted) {
        startTwoStep($user, $hash);
        return SIGN_IN_NEEDS_CODE;
    }
    completeSignIn($user, $hash, $trusted ? 'Two-step code skipped on a trusted computer' : '', $trusted);
    $_SESSION['password_at'] = time();
    return true;
}

/** $secondStep: they gave a code or a passkey (or this computer did before), not just a password */
function completeSignIn(array $user, string $passwordHash, string $details = '', bool $secondStep = false): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['user_id'];
    $_SESSION['pw_sig'] = passwordSignature($passwordHash);
    $_SESSION['last_activity'] = time();
    $_SESSION['second_step'] = $secondStep;
    unset($_SESSION['csrf'], $_SESSION['two_step'], $_SESSION['password_at']);

    dropThisPushDevice((int) $user['user_id']);
    q('UPDATE users SET user_last_login_at = NOW() WHERE user_id = ?', [$user['user_id']]);
    audit('sign_in', $details, null, $user['user_client_id'] ? (int) $user['user_client_id'] : null, (int) $user['user_id']);
}

function logout(): void
{
    if ($user = currentUser()) {
        audit('sign_out', '', null, $user['user_client_id'] ? (int) $user['user_client_id'] : null);
    }
    dropThisPushDevice();
    $_SESSION = [];
    session_regenerate_id(true);
}

/**
 * Numbers this user can send from and see faxes for.
 * Admins get every number of every active client.
 */
function userNumbers(array $user): array
{
    if (isAdmin($user)) {
        return all(
            'SELECT n.*, c.client_name FROM fax_numbers n JOIN clients c ON c.client_id = n.number_client_id
             WHERE c.client_archived_at IS NULL ORDER BY c.client_name, n.number_label, n.number_digits'
        );
    }

    $restricted = (int) val('SELECT COUNT(*) FROM user_numbers WHERE user_id = ?', [$user['user_id']]) > 0;

    if ($restricted) {
        return all(
            'SELECT n.*, c.client_name FROM fax_numbers n
             JOIN user_numbers un ON un.number_id = n.number_id AND un.user_id = ?
             JOIN clients c ON c.client_id = n.number_client_id
             WHERE n.number_client_id = ? ORDER BY n.number_label, n.number_digits',
            [$user['user_id'], $user['user_client_id']]
        );
    }

    return all(
        'SELECT n.*, c.client_name FROM fax_numbers n JOIN clients c ON c.client_id = n.number_client_id
         WHERE n.number_client_id = ? ORDER BY n.number_label, n.number_digits',
        [$user['user_client_id']]
    );
}

/**
 * SQL condition (and its values) limiting a faxes query, aliased as f, to what the user may see.
 */
function faxScope(array $user): array
{
    if (isAdmin($user)) {
        return ['1 = 1', []];
    }

    $restricted = (int) val('SELECT COUNT(*) FROM user_numbers WHERE user_id = ?', [$user['user_id']]) > 0;
    if (!$restricted) {
        return ['f.fax_client_id = ?', [(int) $user['user_client_id']]];
    }

    $ids = array_map(fn ($n) => (int) $n['number_id'], userNumbers($user));
    if (!$ids) {
        return ['0 = 1', []];
    }
    return ['f.fax_client_id = ? AND f.fax_number_id IN (' . placeholders($ids) . ')', array_merge([(int) $user['user_client_id']], $ids)];
}

/** Loads a fax the user is allowed to see, or null */
function findFaxForUser(array $user, int $faxId): ?array
{
    [$scope, $params] = faxScope($user);
    return one(
        "SELECT f.*, n.number_label, n.number_digits, c.client_name, u.user_name AS sent_by_name, " . faxPeopleColumns() . "
         FROM faxes f
         LEFT JOIN fax_numbers n ON n.number_id = f.fax_number_id
         LEFT JOIN clients c ON c.client_id = f.fax_client_id
         LEFT JOIN users u ON u.user_id = f.fax_sent_by_user_id" . faxPeopleJoins() . "
         WHERE f.fax_id = ? AND f.fax_deleted_at IS NULL AND $scope",
        array_merge([$faxId], $params)
    );
}

// ---------------------------------------------------------------- invite and reset links

function createPasswordToken(int $userId, int $hours): string
{
    $token = bin2hex(random_bytes(32));
    q('DELETE FROM password_tokens WHERE token_user_id = ?', [$userId]);
    q(
        'INSERT INTO password_tokens (token_hash, token_user_id, token_expires_at, token_created_at) VALUES (?, ?, NOW() + INTERVAL ? HOUR, NOW())',
        [hash('sha256', $token), $userId, $hours]
    );
    return $token;
}

function findPasswordToken(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    return one(
        'SELECT t.*, u.user_name, u.user_email, u.user_client_id, u.user_password_hash FROM password_tokens t
         JOIN users u ON u.user_id = t.token_user_id
         WHERE t.token_hash = ? AND t.token_expires_at > NOW() AND u.user_disabled_at IS NULL',
        [hash('sha256', $token)]
    );
}

function sendInvite(array $user): bool
{
    $token = createPasswordToken((int) $user['user_id'], 72);
    $link = absUrl('reset.php', ['token' => $token]);
    $html = '<p>Hi ' . e($user['user_name']) . ',</p>'
        . '<p>' . e(config('company_name')) . ' has set you up on ' . e(config('app_name')) . ', where you can send and receive faxes online.</p>'
        . emailButton($link, 'Set your password')
        . '<p style="color:#666;font-size:13px">This link works for 3 days. Sign in afterwards at ' . e(absUrl()) . '</p>';
    return sendMail($user['user_email'], 'You\'re invited to ' . config('app_name'), emailLayout('Welcome', $html));
}

function sendPasswordReset(array $user): bool
{
    $token = createPasswordToken((int) $user['user_id'], 1);
    $link = absUrl('reset.php', ['token' => $token]);
    $html = '<p>Hi ' . e($user['user_name']) . ',</p>'
        . '<p>Someone asked to reset your ' . e(config('app_name')) . ' password. If that was you, choose a new one here:</p>'
        . emailButton($link, 'Choose a new password')
        . '<p style="color:#666;font-size:13px">This link works for 1 hour. If you didn\'t ask for this, you can ignore this email.</p>';
    return sendMail($user['user_email'], config('app_name') . ' password reset', emailLayout('Password reset', $html));
}

function passwordProblem(string $password, string $confirm): ?string
{
    if (mb_strlen($password) < 10) {
        return 'Use at least 10 characters.';
    }
    if ($password !== $confirm) {
        return 'The two passwords don\'t match.';
    }
    return null;
}
