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

function pendingSchemaUpdates(): array
{
    $current = schemaVersion();
    return array_filter(schemaUpdateFiles(), fn ($n) => $n > $current, ARRAY_FILTER_USE_KEY);
}
