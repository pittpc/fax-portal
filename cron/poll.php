<?php
/*
 * Run every minute from cron:
 *   * * * * * php /path/to/pittpc-fax/cron/poll.php >/dev/null
 * Add -v to see what it did.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

$verbose = in_array('-v', $argv, true);

$lock = fopen(storagePath('poll.lock'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    if ($verbose) {
        echo "Another poll is still running.\n";
    }
    exit(0);
}

setSetting('poll_last_start', now());
$result = runPoll();
setSetting('poll_last_run', now());
setSetting('poll_last_error', $result['errors'] ? now() . ' ' . implode(' | ', $result['errors']) : null);

if ($verbose) {
    foreach ($result['log'] as $line) {
        echo $line, "\n";
    }
}
foreach ($result['errors'] as $line) {
    fwrite(STDERR, $line . "\n");
}

flock($lock, LOCK_UN);
exit($result['errors'] ? 1 : 0);
