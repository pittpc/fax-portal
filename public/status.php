<?php
/*
 * Status for monitoring (Zabbix, Uptime Kuma...): JSON, no sign-in, but the key from Admin > System status is needed,
 * as ?key= or an X-Status-Key header. HTTP 200 while faxes are moving (status ok or warning), 503 when they aren't.
 * It only holds counts: no client names, fax numbers or error texts.
 */
define('NO_SESSION', true);

try {
    require dirname(__DIR__) . '/src/bootstrap.php';

    $key = (string) setting('status_key', '');
    $given = (string) ($_SERVER['HTTP_X_STATUS_KEY'] ?? (is_string($_GET['key'] ?? null) ? $_GET['key'] : ''));
    if ($key === '' || !hash_equals($key, $given)) {
        http_response_code(404);
        exit('Not found');
    }
    $status = schemaAtLeast(SCHEMA_NEEDED) ? portalStatus() : ['status' => 'critical', 'problems' => ['Everything is waiting for a database update']];
} catch (Throwable $e) {
    // Usually the database being down, so the key can't be checked: say no more than that
    error_log('Status page: ' . $e->getMessage());
    $status = ['status' => 'critical', 'problems' => ['The portal can\'t reach its database']];
}

http_response_code($status['status'] === 'critical' ? 503 : 200);
header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
