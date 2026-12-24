<?php
/*
 * Admin: the audit log of sign-ins, fax views/downloads/sends/deletes and admin changes. The page is src/activity_page.php.
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

$me = requireAdmin();
require APP_ROOT . '/src/activity_page.php';
