<?php
/*
 * Loaded first by every page, cron script and CLI tool.
 */

declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

if (!is_file(APP_ROOT . '/config.php')) {
    http_response_code(500);
    exit("Missing config.php - copy config.sample.php to config.php and fill it in.\n");
}

$GLOBALS['APP_CONFIG'] = require APP_ROOT . '/config.php';

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/version.php';

date_default_timezone_set((string) config('timezone', 'UTC'));

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/impersonate.php';
require_once __DIR__ . '/activity.php';
require_once __DIR__ . '/two_step.php';
require_once __DIR__ . '/passkeys.php';
require_once __DIR__ . '/providers.php';
require_once __DIR__ . '/pdf.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/faxes.php';
require_once __DIR__ . '/fax_help.php';
require_once __DIR__ . '/contacts.php';
require_once __DIR__ . '/bulk.php';
require_once __DIR__ . '/quota.php';
require_once __DIR__ . '/fax_crypt.php';
require_once __DIR__ . '/confirmation.php';
require_once __DIR__ . '/junk.php';
require_once __DIR__ . '/outbox.php';
require_once __DIR__ . '/nextcloud.php';
require_once __DIR__ . '/push.php';
require_once __DIR__ . '/brand.php';
require_once __DIR__ . '/alerts.php';
require_once __DIR__ . '/health.php';
require_once __DIR__ . '/poller.php';
require_once __DIR__ . '/send_form.php';
require_once __DIR__ . '/links.php';
require_once __DIR__ . '/links_html.php';
require_once __DIR__ . '/layout/header.php';
require_once __DIR__ . '/settings.php';
faxProviders();

// Settings saved on Admin > Settings take priority over config.php
applySavedSettings();
date_default_timezone_set((string) config('timezone', 'UTC'));

if (PHP_SAPI !== 'cli') {
    sendSecurityHeaders();
    if (!defined('NO_SESSION')) {
        startSession();
        waitForDatabaseUpdate();
    }
}
