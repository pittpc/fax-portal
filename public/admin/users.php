<?php
/*
 * Admin: every client's users, and the global admins. The page itself is src/users_page.php.
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

$me = requireAdmin();
require APP_ROOT . '/src/users_page.php';
