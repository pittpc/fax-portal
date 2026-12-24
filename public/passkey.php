<?php
/*
 * What assets/passkeys.js talks to. POST only, answers in JSON: the asked-for data, or {"error": "..."}.
 *   sign_in_options, sign_in           a passkey instead of a password
 *   second_step_options, second_step   a passkey after the password (two_step.php)
 *   create_options, create             adding one (My account, two-step setup)
 */
require dirname(__DIR__) . '/src/bootstrap.php';

header('Cache-Control: no-store');

function answer(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!isPost()) {
    answer(['error' => 'Not here.'], 405);
}
if (!hash_equals(csrfToken(), post('csrf'))) {
    answer(['error' => 'This page is out of date. Reload it and try again.', 'stale' => true], 400);
}
if (!passkeysAvailable()) {
    answer(['error' => 'Passkeys can\'t be used here yet. Sign in with your password.'], 403);
}

$action = post('action');
$next = safeNext(post('next'));

try {
    // ---- Signing in
    if (in_array($action, ['sign_in_options', 'sign_in', 'second_step_options', 'second_step'], true)) {
        $second = str_starts_with($action, 'second_step');
        $pending = $second ? twoStepPending() : null;
        if ($second && (!$pending || !hasPasskey($pending))) {
            answer(['error' => 'Your sign-in ran out. Start again with your password.', 'next' => '/login.php'], 401);
        }
        if (str_ends_with($action, '_options')) {
            answer(passkeySignInOptions($pending));
        }

        // Failures count toward the same limit as passwords and codes
        $try = countSignInTry($pending ? $pending['user_email'] : '');
        if ($try === null) {
            answer(['error' => SIGN_IN_LOCKED], 429);
        }
        [$user, $name] = checkPasskey($_POST, $pending);
        signInTryPassed($try);
        if (accountOff($user) || $user['user_password_hash'] === null) {
            answer(['error' => ACCOUNT_OFF . config('company_name') . ' for help.'], 403);
        }
        completeSignIn($user, $user['user_password_hash'], 'With a passkey: ' . $name, true);
        if ($second && twoStepOn($user) && post('trust') === '1') {
            trustThisDevice((int) $user['user_id']);
        }
        answer(['next' => $next]);
    }

    // ---- Adding one: takes the password, unless they just typed it to sign in and are setting up two-step
    if ($action === 'create_options' || $action === 'create') {
        $user = currentUser();
        if ($user && impersonating()) {
            answer(['error' => 'Passkeys are for ' . $user['user_name'] . ' to add.'], 403);
        }
        if (!$user) {
            answer(['error' => 'You\'re signed out. Sign in again.', 'next' => '/login.php'], 401);
        }
        if ($action === 'create_options') {
            if (!(mustSetUpTwoStep($user) && passwordJustTyped())) {
                $try = countSignInTry($user['user_email']);
                if ($try === null) {
                    answer(['error' => SIGN_IN_LOCKED], 429);
                }
                if (!password_verify(is_string($_POST['current'] ?? null) ? $_POST['current'] : '', (string) $user['user_password_hash'])) {
                    answer(['error' => post('current') === '' ? 'Type your password.' : 'Your password isn\'t right.', 'password' => true], 403);
                }
                signInTryPassed($try);
            }
            answer(passkeyCreateOptions($user));
        }

        $settingUp = mustSetUpTwoStep($user);
        $name = addPasskey($user, $_POST, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        $_SESSION['second_step'] = true;
        flash('success', 'Added ' . $name . '. Next time, press "Sign in with a passkey".'
            . ($settingUp ? ' Add one on another device too, under My account, so losing this one doesn\'t lock you out.' : ''));
        answer(['next' => $settingUp ? $next : '/account.php#passkeys']);
    }
} catch (PasskeyException $e) {
    answer(['error' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('Passkey: ' . $e->getMessage());
    answer(['error' => 'Something went wrong. Try again, or sign in with your password.'], 500);
}

answer(['error' => 'Not here.'], 400);
