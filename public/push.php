<?php
/*
 * What assets/push.js and sw.js talk to: notifications for one browser. POST only, answers in JSON.
 *   key, on, off, test   for whoever is signed in
 *   renew                from sw.js, when the browser changes its address by itself. It may be signed out by then.
 */
if (($_POST['action'] ?? '') === 'renew') {
    define('NO_SESSION', true);
}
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
if (!pushAvailable()) {
    answer(['error' => 'Notifications can\'t be used here yet.'], 403);
}
$action = post('action');

if ($action === 'renew') {
    answer(['ok' => renewPushDevice(post('old'), post('endpoint'), post('key'), post('secret'))]);
}

if (!hash_equals(csrfToken(), post('csrf'))) {
    answer(['error' => 'This page is out of date. Reload it and try again.'], 400);
}
$user = currentUser();
if (!$user) {
    answer(['error' => 'You\'re signed out. Sign in again.', 'next' => '/login.php'], 401);
}
if (impersonating()) {
    answer(['error' => 'Notifications are for ' . $user['user_name'] . ' to turn on.'], 403);
}

try {
    if ($action === 'key') {
        answer(['key' => base64urlEncode(pushKeys(true)['public'])]);
    }
    if ($action === 'on') {
        $problem = pushDeviceProblem(post('endpoint'), post('key'), post('secret'));
        if ($problem !== null) {
            answer(['error' => $problem], 422);
        }
        $name = browserName((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 'Browser');
        addPushDevice((int) $user['user_id'], post('endpoint'), post('key'), post('secret'), $name);
        audit('notifications_on', $name, null, $user['user_client_id'] ? (int) $user['user_client_id'] : null);
        flash('success', 'Notifications are on for this device. Press "Send a test" to see one.');
        answer(['ok' => true]);
    }
    if ($action === 'off') {
        dropThisPushDevice();
        answer(['ok' => true]);
    }
    if ($action === 'test') {
        $sent = pushTo((int) $user['user_id'], [
            'title' => 'It works',
            'body' => 'Notifications from ' . config('app_name') . ' look like this.',
            'url' => '/account.php#notifications',
            'tag' => 'test',
        ]);
        answer($sent ? ['ok' => true] : ['error' => 'The test couldn\'t be sent. Turn notifications off here and on again.'], $sent ? 200 : 502);
    }
} catch (Throwable $e) {
    error_log('Notifications: ' . $e->getMessage());
    answer(['error' => 'Something went wrong. Try again, or ' . supportContact() . '.'], 500);
}

answer(['error' => 'Not here.'], 400);
