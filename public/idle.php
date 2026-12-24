<?php
/*
 * How long until the person at this screen is signed out for doing nothing (assets/app.js asks). Asking doesn't count
 * as doing something. When they did, on the page itself, it's posted: ago is how many seconds back that was.
 */
define('IDLE_CHECK', true);
require dirname(__DIR__) . '/src/bootstrap.php';

$left = 0;
if (currentUser()) {
    if (isPost()) {
        $_SESSION['last_activity'] = max((int) $_SESSION['last_activity'], time() - max(0, (int) post('ago')));
    }
    $left = max(0, (int) $_SESSION['last_activity'] + idleSeconds() - time());
}
header('Content-Type: application/json');
echo json_encode(['left' => $left]);
