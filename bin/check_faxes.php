<?php
/*
 * Can every stored fax still be opened? Run on a restored backup to know that it's complete, or any time:
 *   php bin/check_faxes.php
 * It only reads: nothing is changed, sent or downloaded. It ends with code 1 when something is wrong.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

$problems = 0;
echo 'Fax Portal ', APP_VERSION, "\n";
$line = function (string $what, string $text) {
    echo str_pad($what, 12), $text, "\n";
};
$wrong = function (string $what, string $text) use (&$problems, $line) {
    $problems++;
    $line($what, 'PROBLEM: ' . $text);
};

// ---- The database
try {
    $version = schemaVersion();
} catch (PDOException $e) {
    $wrong('Database', $e->getMessage());
    exit(1);
}
$pending = pendingSchemaUpdates();
if ($version < SCHEMA_NEEDED || $pending) {
    $wrong('Database', "it's at version $version and this code needs " . max([SCHEMA_NEEDED, ...array_keys($pending)]) . '. Run php bin/update_db.php first, then this again.');
    exit(1);
}
$last = val('SELECT MAX(fax_time) FROM faxes');
$line('Database', "version $version, " . number_format((int) val('SELECT COUNT(*) FROM faxes')) . ' faxes' . ($last ? ', the last one from ' . fmtDate($last) : ''));

// ---- secret.key, against everything that was locked with it
$locked = [];
foreach (all("SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'cfg.%'") as $row) {
    $value = json_decode((string) $row['setting_value'], true);
    if (is_string($value) && str_starts_with($value, 'enc:')) {
        $locked[settingsSchemaLabel(substr($row['setting_key'], 4))] = [$value];
    }
}
$locked['two-step sign-in'] = array_column(all('SELECT user_totp_secret FROM users WHERE user_totp_secret IS NOT NULL'), 'user_totp_secret');
$locked['Nextcloud passwords'] = array_column(all('SELECT nc_pass FROM client_nextcloud'), 'nc_pass');
$locked['notifications'] = array_filter([explode(' ', (string) setting('push_keys', ''), 2)[1] ?? '']);
$locked = array_filter($locked);
$closed = array_keys(array_filter($locked, fn ($values) => in_array(null, array_map('decryptSecret', $values), true)));
if ($closed) {
    $wrong('Secret key', secretKeyPath() . (is_file(secretKeyPath()) ? ' isn\'t the right one' : ' is missing') . '. It doesn\'t open: ' . implode(', ', $closed) . '.');
} elseif ($locked) {
    $line('Secret key', 'opens everything saved with it: ' . implode(', ', array_keys($locked)));
} else {
    $line('Secret key', 'nothing is saved with it yet');
}
if (faxEncryptionInUse() && ($key = faxKeyProblem()) !== null) {
    $wrong('Secret key', $key);
}

// ---- The documents
$total = (int) val('SELECT COUNT(*) FROM faxes WHERE fax_file IS NOT NULL');
$qpdf = qpdfBinary();
$dir = makeTempDir();
$checked = $encrypted = $bad = 0;
$after = 0;
try {
    while ($rows = all(
        'SELECT f.fax_id, f.fax_file, f.fax_file_size, f.fax_encrypted, f.fax_direction, f.fax_time, c.client_name FROM faxes f
         LEFT JOIN clients c ON c.client_id = f.fax_client_id WHERE f.fax_file IS NOT NULL AND f.fax_id > ? ORDER BY f.fax_id LIMIT 500',
        [$after]
    )) {
        foreach ($rows as $fax) {
            $after = (int) $fax['fax_id'];
            $checked++;
            $encrypted += (int) $fax['fax_encrypted'];
            $why = faxFileProblem($fax, $qpdf, $dir);
            if ($why !== null) {
                $bad++;
                if ($bad <= 50) {
                    echo '  Fax ', $fax['fax_id'], ', ', $fax['fax_direction'] === 'in' ? 'received ' : 'sent ', fmtDate($fax['fax_time']), ', ', $fax['client_name'] ?? 'unassigned', ': ', $why, "\n";
                }
            }
            if ($checked % 100 === 0 && stream_isatty(STDERR)) {
                fwrite(STDERR, "\r  $checked of $total ");
            }
        }
    }
} finally {
    removeDir($dir);
    if (stream_isatty(STDERR)) {
        fwrite(STDERR, "\r" . str_repeat(' ', 40) . "\r");
    }
}
$summary = number_format($checked) . ' checked' . ($encrypted ? ', ' . number_format($encrypted) . ' of them encrypted' : '');
if ($bad) {
    $wrong('Documents', $summary . '. ' . number_format($bad) . ' can\'t be opened' . ($bad > 50 ? ' (the first 50 are listed)' : '') . '.');
} else {
    $line('Documents', $summary . ($checked ? '. All of them open.' : ''));
}

echo $problems ? "\nSomething is missing from this copy, or damaged.\n" : "\nEverything is here.\n";
exit($problems ? 1 : 0);

/** What's wrong with a fax's stored document, or null */
function faxFileProblem(array $fax, ?string $qpdf, string $dir): ?string
{
    $path = faxFilePath($fax);
    if (!$path) {
        return 'the file is missing (' . $fax['fax_file'] . ')';
    }
    $open = $path;
    try {
        if ($fax['fax_encrypted'] || isEncryptedFile($path)) {
            $open = $dir . '/fax.pdf';
            decryptFaxFile($path, $open, (int) $fax['fax_id']);
        }
        if (!is_readable($open)) {
            return 'the file can\'t be read by this user (' . $fax['fax_file'] . ')';
        }
        if ((int) filesize($open) !== (int) $fax['fax_file_size']) {
            return 'the file is ' . number_format((int) filesize($open)) . ' bytes instead of the ' . number_format((int) $fax['fax_file_size']) . ' that were stored';
        }
        if (!str_contains((string) file_get_contents($open, false, null, 0, 1024), '%PDF')) {
            return 'the file isn\'t a PDF any more';
        }
        // 3 is "readable, with warnings": some fax servers write PDFs that way
        if ($qpdf && !in_array(runCommand([$qpdf, '--check', $open])[0], [0, 3], true)) {
            return 'the PDF is damaged';
        }
        return null;
    } catch (RuntimeException $e) {
        return $e->getMessage();
    } finally {
        if ($open !== $path) {
            @unlink($open);
        }
    }
}

/** "SMTP password" for mail.smtp_pass */
function settingsSchemaLabel(string $key): string
{
    foreach (settingsSchema() as $tab) {
        if (isset($tab['fields'][$key])) {
            return $tab['fields'][$key]['label'];
        }
    }
    return $key;
}
