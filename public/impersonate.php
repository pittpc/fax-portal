<?php
/*
 * Starts and stops using the portal as a client's user (src/impersonate.php).
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
if (!isPost()) {
    redirect('/');
}
csrfCheck();

if (post('action') === 'stop') {
    redirect(impersonating() ? stopImpersonating() : '/');
}

$admin = requireAdmin();
$back = safeNext(post('back'), '/admin/users.php');
$target = signInUser('u.user_id = ?', (int) post('user_id'));
if (!$target || !canImpersonate($admin, $target)) {
    flash('error', 'You can only use the portal as a client\'s user whose account is on.');
    redirect($back);
}
startImpersonating($admin, $target, $back);
redirect('/');
