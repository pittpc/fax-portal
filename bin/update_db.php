<?php
/*
 * Applies pending database updates from sql/updates/. Run after updating the code:
 *   php bin/update_db.php
 * Safe to run any time; it does nothing when the database is current.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

$pending = pendingSchemaUpdates();
if (!$pending) {
    echo 'Database is up to date (version ' . schemaVersion() . '). Fax Portal ' . APP_VERSION . ".\n";
    exit(0);
}

foreach ($pending as $number => $path) {
    echo 'Applying ' . basename($path) . '... ';
    $sql = (string) file_get_contents($path);
    // One statement per ";" at the end of a line; "--" comment lines are skipped
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    try {
        foreach (preg_split('/;\s*$/m', $sql) as $statement) {
            if (trim($statement) !== '') {
                db()->exec($statement);
            }
        }
    } catch (PDOException $e) {
        echo "failed\n";
        fwrite(STDERR, $e->getMessage() . "\nStopped. The database is at version " . schemaVersion() . ".\n");
        exit(1);
    }
    setSetting('schema_version', (string) $number);
    echo "done\n";
}

echo 'Database is up to date (version ' . schemaVersion() . '). Fax Portal ' . APP_VERSION . ".\n";
