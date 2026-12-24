<?php
/*
 * Database access. Everything goes through prepared statements.
 */

function db(): PDO
{
    static $pdo = null;
    static $offset = null;

    if ($pdo === null) {
        $c = config('db');
        $pdo = new PDO(
            'mysql:host=' . $c['host'] . ';dbname=' . $c['name'] . ';charset=utf8mb4',
            $c['user'],
            $c['pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    }

    // Keep NOW() on the same clock as PHP, including after the time zone setting is applied
    // (Settings page) and across a daylight saving change in a long-running job
    $now = (new DateTime())->format('P');
    if ($now !== $offset) {
        $pdo->exec("SET time_zone = '" . $now . "'");
        $offset = $now;
    }

    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function val(string $sql, array $params = []): mixed
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function lastId(): int
{
    return (int) db()->lastInsertId();
}

/** Builds "?, ?, ?" for an IN () list */
function placeholders(array $values): string
{
    return implode(', ', array_fill(0, count($values), '?'));
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

/*
 * Database updates live in sql/updates/NNNN_name.sql. settings.schema_version holds the
 * number of the last one applied; sql/schema.sql sets it for new installs.
 * bin/update_db.php applies whatever is pending.
 */

/** [number => file path] for every update file, in order */
function schemaUpdateFiles(): array
{
    $files = [];
    foreach (glob(APP_ROOT . '/sql/updates/*.sql') ?: [] as $path) {
        if (preg_match('/^(\d+)_/', basename($path), $m)) {
            $files[(int) $m[1]] = $path;
        }
    }
    ksort($files);
    return $files;
}

function schemaVersion(): int
{
    return (int) setting('schema_version', '0');
}

/** Guards the pages everyone uses, in the moment between updating the code and running bin/update_db.php */
function schemaAtLeast(int $version): bool
{
    static $current = null;
    if ($current === null || $current < $version) {
        $current = schemaVersion();
    }
    return $current >= $version;
}

/** The code can't work with tables older than this. Raise it with every update that adds, renames or removes something the pages use. */
const SCHEMA_NEEDED = 21;

/** Between updating the code and running bin/update_db.php: a short wait page, instead of errors */
function waitForDatabaseUpdate(): void
{
    try {
        if (schemaAtLeast(SCHEMA_NEEDED)) {
            return;
        }
    } catch (PDOException) {
        return; // no tables yet, or no database: the page itself says so
    }
    $command = 'php ' . APP_ROOT . '/bin/update_db.php';
    error_log('The portal is waiting for a database update. Run: ' . $command);
    http_response_code(503);
    header('Retry-After: 60');
    header('Cache-Control: no-store');
    $user = currentUser();
    echo '<!doctype html><html lang="en" data-bs-theme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta http-equiv="refresh" content="20">'
        . '<title>Back in a minute</title><link rel="stylesheet" href="' . e(asset('vendor/bootstrap-6.0.0-alpha.2/bootstrap.min.css')) . '"></head><body class="bg-1"><main class="container py-12 text-center" style="max-width:34rem">'
        . '<h1 class="h3">Back in a minute</h1><p>' . e(config('app_name')) . ' is being updated. This page tries again by itself. Faxes to you are safe and show up afterwards.</p>'
        . ($user && $user['user_role'] === 'admin' ? '<p class="mb-1">The database needs an update. On the server, run:</p><pre class="border rounded bg-body p-3 text-start user-select-all">' . e($command) . '</pre>'
            : '<p class="fg-secondary small">If it goes on for more than a few minutes, ' . e(supportContact()) . '.</p>')
        . '</main></body></html>';
    exit;
}

function pendingSchemaUpdates(): array
{
    $current = schemaVersion();
    return array_filter(schemaUpdateFiles(), fn ($n) => $n > $current, ARRAY_FILTER_USE_KEY);
}
