<?php
/*
 * The audit log for people at a client: their own, or the whole office's for a client admin. The page is src/activity_page.php.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$me = requireLogin();
if (isAdmin($me)) {
    redirect('/admin/audit.php' . (empty($_GET) ? '' : '?' . http_build_query($_GET)));
}
require APP_ROOT . '/src/activity_page.php';
