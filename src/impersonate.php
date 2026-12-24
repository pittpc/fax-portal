<?php
/*
 * Using the portal as a client's user, to see what they see and help them with it. Admins only, from Admin > Users.
 *
 * The session becomes the user's, with the admin kept in $_SESSION['impersonator'] and checked on every page, so it
 * ends when the admin's own account is turned off or their password changes. Everything done is in the audit log
 * under both names. Opening faxes doesn't mark them read, and the user's password, passkeys and two-step sign-in
 * can't be touched from here.
 */

/** Any client user whose account is on. Not other admins: there's nothing to see there that an admin can't already. */
function canImpersonate(array $admin, array $target): bool
{
    return isAdmin($admin) && $target['user_role'] !== 'admin' && !accountOff($target);
}

function startImpersonating(array $admin, array $target, string $back): void
{
    audit('impersonation_started', 'Using the portal as ' . $target['user_name'] . ' <' . $target['user_email'] . '>', null, (int) $target['user_client_id']);
    $kept = [
        'user_id' => (int) $admin['user_id'],
        'pw_sig' => $_SESSION['pw_sig'],
        'second_step' => !empty($_SESSION['second_step']),
        'back' => $back,
    ];
    session_regenerate_id(true);
    $_SESSION = ['user_id' => (int) $target['user_id'], 'impersonator' => $kept, 'last_activity' => time()];
}

/** The admin behind this session, or null when it's nobody but the user. Null too when their own sign-in no longer counts. */
function impersonator(): ?array
{
    static $admin = false;
    if ($admin === false) {
        $kept = $_SESSION['impersonator'] ?? null;
        $admin = $kept ? signInUser('u.user_id = ?', (int) $kept['user_id']) : null;
        if ($admin && (!isAdmin($admin) || accountOff($admin) || !hash_equals(passwordSignature((string) $admin['user_password_hash']), (string) $kept['pw_sig']))) {
            $admin = null;
        }
    }
    return $admin;
}

function impersonating(): bool
{
    return !empty($_SESSION['impersonator']);
}

/** Back to the admin's own session. Returns the page they came from. */
function stopImpersonating(): string
{
    $kept = $_SESSION['impersonator'];
    $was = one('SELECT user_name, user_email, user_client_id FROM users WHERE user_id = ?', [(int) $_SESSION['user_id']]);
    session_regenerate_id(true);
    $_SESSION = ['user_id' => $kept['user_id'], 'pw_sig' => $kept['pw_sig'], 'second_step' => $kept['second_step'], 'last_activity' => time()];
    if ($was) {
        audit('impersonation_ended', 'Stopped using the portal as ' . $was['user_name'] . ' <' . $was['user_email'] . '>', null, $was['user_client_id'] ? (int) $was['user_client_id'] : null);
    }
    return $kept['back'];
}

/** The bar across the top of every page meanwhile */
function impersonationBar(array $user): string
{
    return '<div class="act-as-bar"><div class="xl:container d-flex flex-wrap align-items-center gap-3 py-3">'
        . '<i class="bi bi-person-badge"></i><span>You\'re using the portal as <strong>' . e($user['user_name']) . '</strong>'
        . ($user['client_name'] ? ' at ' . e($user['client_name']) : '') . '. What you do is recorded under both names.</span>'
        . '<form method="post" action="/impersonate.php" class="ms-auto">' . csrfField() . '<input type="hidden" name="action" value="stop">'
        . '<button class="btn btn-sm btn-solid theme-inverse" type="submit"><i class="bi bi-x-lg"></i>Stop</button></form></div></div>';
}
