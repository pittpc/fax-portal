<?php
/*
 * A client admin's own office's users. The page itself is src/users_page.php.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$me = requireClientAdmin();
require APP_ROOT . '/src/users_page.php';
