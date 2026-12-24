<?php
/*
 * Admin: is everything working? Poller, fax providers, email, server setup.
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

$me = requireAdmin();

if (isPost()) {
    csrfCheck();
    $action = post('action');

    if ($action === 'test_api') {
        foreach (activeFaxProviders() ?: [faxProvider(defaultFaxProvider())] as $provider) {
            try {
                flash('success', $provider->name() . ' answered. ' . $provider->test());
            } catch (Throwable $e) {
                flash('error', $provider->name() . ' test failed: ' . $e->getMessage());
            }
        }
    }

    if ($action === 'test_email') {
        $ok = sendMail($me['user_email'], config('app_name') . ' test email', emailLayout('Test', '<p>Email from ' . e(config('app_name')) . ' is working.</p>'));
        $ok ? flash('success', 'Test email sent to ' . $me['user_email'] . '.') : flash('error', 'The test email failed: ' . setting('mail_last_error', 'unknown error'));
    }

    if ($action === 'poll') {
        $lock = fopen(storagePath('poll.lock'), 'c');
        if ($lock && flock($lock, LOCK_EX | LOCK_NB)) {
            $result = runPoll();
            recordPoll($result);
            flock($lock, LOCK_UN);
            if ($result['errors']) {
                flash('error', 'Check finished with errors: ' . implode(' | ', $result['errors']));
            } else {
                flash('success', 'Checked ' . faxProviderNames() . '. ' . ($result['log'] ? implode('; ', $result['log']) : 'Nothing new.'));
            }
        } else {
            flash('info', 'A check is running right now. Try again in a moment.');
        }
    }

    if ($action === 'status_key') {
        $had = statusUrl() !== null;
        setSetting('status_key', bin2hex(random_bytes(20)));
        audit('status_page_on', $had ? 'New address; the old one stopped working' : 'Turned on');
        flash('success', $had ? 'New status address made. Update your monitoring; the old one no longer works.' : 'The status page is on. Its address is below.');
    }

    if ($action === 'status_off') {
        setSetting('status_key', null);
        audit('status_page_off');
        flash('success', 'The status page is off.');
    }

    redirect('/admin/system.php');
}

$lastRun = setting('poll_last_run');
$lastError = setting('poll_last_error');
$stale = !$lastRun || strtotime($lastRun) < time() - 300;
$cronLine = '* * * * * php ' . APP_ROOT . '/cron/poll.php >/dev/null';

$toBytes = function (string $v): int {
    $v = trim($v);
    $n = (int) $v;
    return match (strtolower(substr($v, -1))) {
        'g' => $n * 1073741824,
        'm' => $n * 1048576,
        'k' => $n * 1024,
        default => $n,
    };
};
$want = (int) config('max_upload_mb') * 1048576;
$uploadOk = $toBytes((string) ini_get('upload_max_filesize')) >= $want && $toBytes((string) ini_get('post_max_size')) > $want;
$storageOk = is_dir(storagePath('faxes')) && is_writable(storagePath('faxes'));

$sofficeVersion = config('soffice_path') ? programVersion((string) config('soffice_path')) : null;
// Visitor address: a proxy that sent X-Forwarded-For / X-Real-IP but isn't trusted means everyone looks like the proxy
$remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$seenAddr = clientIp();
$proxyHeaders = trim(($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '') . ' ' . ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
$untrustedProxy = $proxyHeaders !== '' && $seenAddr === $remoteAddr && !ipInList($remoteAddr, trustedProxies());

$proxyIsThisServer = ipInList($remoteAddr, array_filter(['127.0.0.0/8', '::1', (string) ($_SERVER['SERVER_ADDR'] ?? '')]));
$proxyFix = $proxyIsThisServer
    ? 'it\'s this server\'s own proxy, and trusting it is turned off. Turn it back on under Settings > Security.'
    : 'a proxy on another machine. Add \'' . $remoteAddr . '\' to Proxies on other machines under Settings > Security.';

$pendingUpdates = pendingSchemaUpdates();
$checks = [
    ['Visitor IP addresses', !$untrustedProxy, 'Every visitor shows up as ' . $remoteAddr . ', so the audit log and sign-in lockout can\'t tell people apart: ' . $proxyFix],
    ...array_map(fn ($todo) => ['Settings filled in', false, $todo[0]], settingsToFillIn()),
    ['Database is up to date', !$pendingUpdates, count($pendingUpdates) . ' update' . (count($pendingUpdates) === 1 ? '' : 's') . ' waiting. Run: php ' . APP_ROOT . '/bin/update_db.php'],
    [faxProviderNames() . ' API keys', (bool) activeFaxProviders(), 'Fill in Settings > ' . faxProviderName(defaultFaxProvider()) . '.'],
    ['qpdf (joins cover pages and documents)', qpdfBinary() !== null, function_exists('proc_open') ? 'Install it (apt install qpdf) and check qpdf_path in config.php.' : 'PHP\'s proc_open is turned off for this site. Remove it from disable_functions.'],
    ['Office and TIFF files (LibreOffice)', $sofficeVersion !== null, config('soffice_path') ? 'soffice_path is set but LibreOffice won\'t run. Check the path, or clear soffice_path.' : 'Optional. Install LibreOffice and set soffice_path to accept Word, Excel and TIFF.'],
    ['PHP zip (downloads several faxes at once)', class_exists('ZipArchive'), 'Install PHP\'s zip extension for this site\'s PHP version (apt install php8.3-zip, for example).'],
    ['PHP sodium (saved passwords and two-step sign-in)', function_exists('sodium_crypto_secretbox'), 'Install PHP\'s sodium extension for this site\'s PHP version.'],
    ...(faxEncryptionInUse() ? [['Key for encrypted faxes', faxKeyProblem() === null, faxKeyProblem() . ' Until then those clients can\'t send, get or open faxes.']] : []),
    ['Fax storage is writable', $storageOk, storagePath('faxes') . ' must exist and be writable by PHP.'],
    ['PHP upload limits fit ' . config('max_upload_mb') . ' MB', $uploadOk, 'upload_max_filesize is ' . ini_get('upload_max_filesize') . ', post_max_size is ' . ini_get('post_max_size') . '. Raise them in the PHP settings for this site.'],
    ['Site address uses HTTPS', str_starts_with((string) config('base_url'), 'https://'), 'Set the portal address to its https:// address under Settings > General. Faxes may hold private information.'],
];

$stats = one(
    "SELECT
        (SELECT COUNT(*) FROM clients WHERE client_archived_at IS NULL) AS clients,
        (SELECT COUNT(*) FROM fax_numbers) AS numbers,
        (SELECT COUNT(*) FROM users WHERE user_disabled_at IS NULL) AS users,
        (SELECT COUNT(*) FROM faxes WHERE fax_direction = 'in' AND fax_time >= CURDATE()) AS in_today,
        (SELECT COUNT(*) FROM faxes WHERE fax_direction = 'out' AND fax_status <> 'waiting' AND fax_time >= CURDATE()) AS out_today,
        (SELECT COUNT(*) FROM faxes WHERE fax_status IN ('sending', 'receiving')) AS in_progress,
        (SELECT COUNT(*) FROM faxes WHERE fax_direction = 'in' AND fax_status = 'received' AND fax_file IS NULL AND fax_purged_at IS NULL AND fax_deleted_at IS NULL AND fax_download_attempts < 10) AS downloading,
        (SELECT COUNT(*) FROM faxes WHERE fax_file IS NULL AND fax_purged_at IS NULL AND fax_deleted_at IS NULL AND fax_download_attempts >= 10) AS download_failed,
        (SELECT COUNT(*) FROM faxes WHERE fax_client_id IS NULL AND fax_deleted_at IS NULL AND fax_junk = 0) AS unassigned"
);
$diskBytes = (int) val('SELECT COALESCE(SUM(fax_file_size), 0) FROM faxes WHERE fax_file IS NOT NULL');

pageHeader('System status', 'admin');
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <h1 class="h3 mb-0">System status</h1>
    <div class="small text-body-secondary">Fax Portal <?= e(APP_VERSION) ?> · <a href="<?= e(APP_SOURCE) ?>/releases" target="_blank" rel="noopener noreferrer">What's new</a></div>
</div>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="fw-semibold">Checking <?= e(faxProviderNames()) ?> for faxes</span>
                <form method="post" class="d-inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="poll">
                    <button class="btn btn-sm btn-outline-primary" type="submit"><i class="bi bi-arrow-repeat me-1"></i>Check now</button>
                </form>
            </div>
            <div class="card-body">
                <?php if ($stale): ?>
                    <div class="alert alert-danger small">
                        <strong><?= $lastRun ? 'The every-minute check hasn\'t run since ' . e(fmtDate($lastRun)) . '.' : 'The every-minute check has never run.' ?></strong>
                        New faxes won't show up and nobody gets alerts until it does. Add this to the site user's crontab (in Hestia: Cron Jobs):
                        <pre class="mb-0 mt-2 user-select-all"><?= e($cronLine) ?></pre>
                    </div>
                <?php else: ?>
                    <p class="mb-2"><i class="bi bi-check-circle-fill text-success me-1"></i>Last checked <?= e(timeAgo($lastRun)) ?>.</p>
                <?php endif; ?>
                <?php if ($lastError): ?>
                    <div class="alert alert-warning small mb-2"><strong>Last error:</strong> <?= e($lastError) ?></div>
                <?php endif; ?>
                <?php foreach (array_filter(array_map(fn ($p) => $p->notice(), activeFaxProviders())) as $notice): ?>
                    <div class="alert alert-info small mb-2"><?= e($notice) ?></div>
                <?php endforeach; ?>
                <dl class="row small mb-0">
                    <dt class="col-sm-5">In progress</dt><dd class="col-sm-7"><?= (int) $stats['in_progress'] ?></dd>
                    <dt class="col-sm-5">Waiting to download</dt><dd class="col-sm-7"><?= (int) $stats['downloading'] ?></dd>
                    <dt class="col-sm-5">Gave up downloading</dt><dd class="col-sm-7"><?= (int) $stats['download_failed'] ?><?= $stats['download_failed'] ? ' <span class="text-body-secondary">(open them in the ' . e(faxProviderNames('or')) . ' portal)</span>' : '' ?></dd>
                    <?php foreach (activeFaxProviders() as $provider): foreach ($provider->facts() as $label => $value): ?>
                        <dt class="col-sm-5"><?= e($label) ?></dt><dd class="col-sm-7"><?= e($value) ?></dd>
                    <?php endforeach; endforeach; ?>
                </dl>
            </div>
        </div>

        <div class="card">
            <div class="card-header fw-semibold">Setup checks</div>
            <ul class="list-group list-group-flush">
                <?php foreach ($checks as [$label, $ok, $fix]): ?>
                    <li class="list-group-item">
                        <i class="bi bi-<?= $ok ? 'check-circle-fill text-success' : 'exclamation-circle-fill text-warning' ?> me-2"></i><?= e($label) ?>
                        <?php if (!$ok): ?><div class="small text-body-secondary ms-4"><?= e($fix) ?></div><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="card-footer d-flex gap-2">
                <form method="post">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="test_api">
                    <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-plug me-1"></i>Test <?= e(faxProviderNames()) ?></button>
                </form>
                <form method="post">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="test_email">
                    <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-envelope me-1"></i>Email me a test</button>
                </form>
            </div>
        </div>
        <?php $statusUrl = statusUrl(); ?>
        <div class="card mt-3">
            <div class="card-header fw-semibold"><i class="bi bi-broadcast me-2"></i>Status page for monitoring</div>
            <div class="card-body small">
                <?php if ($statusUrl): $now = portalStatus(); ?>
                    <p class="mb-2">Point Zabbix, Uptime Kuma or another monitor at this address. It answers with JSON, and with HTTP 503 when faxes have stopped coming in.</p>
                    <div class="input-group input-group-sm mb-2">
                        <span class="input-group-text"><i class="bi bi-link-45deg"></i></span>
                        <span class="form-control text-truncate font-monospace" id="statusUrl"><?= e($statusUrl) ?></span>
                        <button class="btn btn-outline-secondary" type="button" data-copy="#statusUrl">Copy</button>
                    </div>
                    <p class="mb-0">Right now it says
                        <span class="badge text-bg-<?= ['ok' => 'success', 'warning' => 'warning', 'critical' => 'danger'][$now['status']] ?>"><?= e($now['status']) ?></span><?= $now['problems'] ? ' ' . e(implode('. ', $now['problems'])) . '.' : '' ?></p>
                <?php else: ?>
                    <p class="mb-0">If the every-minute check stops, no faxes come in and no emails go out, so the portal can't warn you itself.
                        Turn on a status page for Zabbix, Uptime Kuma or another monitor to read. It holds counts only, no names or fax numbers.</p>
                <?php endif; ?>
            </div>
            <div class="card-footer d-flex gap-2">
                <form method="post"<?= $statusUrl ? ' data-confirm="Make a new address? The current one stops working, so your monitoring needs the new one."' : '' ?>>
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="status_key">
                    <button class="btn btn-sm btn-outline-<?= $statusUrl ? 'secondary' : 'primary' ?>" type="submit"><?= $statusUrl ? 'New address' : 'Turn on' ?></button>
                </form>
                <?php if ($statusUrl): ?>
                    <form method="post" data-confirm="Turn off the status page?">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="status_off">
                        <button class="btn btn-sm btn-outline-secondary" type="submit">Turn off</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($mailError = setting('mail_last_error')): ?>
            <div class="alert alert-warning small mt-3"><strong>Last email error:</strong> <?= e($mailError) ?></div>
        <?php endif; ?>
    </div>

    <div class="col-lg-5">
        <div class="card">
            <div class="card-header fw-semibold">At a glance</div>
            <ul class="list-group list-group-flush">
                <li class="list-group-item d-flex justify-content-between"><span>Active clients</span><a href="/admin/clients.php"><?= (int) $stats['clients'] ?></a></li>
                <li class="list-group-item d-flex justify-content-between"><span>Fax numbers</span><a href="/admin/numbers.php"><?= (int) $stats['numbers'] ?></a></li>
                <li class="list-group-item d-flex justify-content-between"><span>Users</span><a href="/admin/users.php"><?= (int) $stats['users'] ?></a></li>
                <li class="list-group-item d-flex justify-content-between"><span>Received today</span><span><?= (int) $stats['in_today'] ?></span></li>
                <li class="list-group-item d-flex justify-content-between"><span>Sent today</span><span><?= (int) $stats['out_today'] ?></span></li>
                <li class="list-group-item d-flex justify-content-between"><span>Unassigned</span><a href="/inbox.php?box=unassigned"><?= (int) $stats['unassigned'] ?></a></li>
                <li class="list-group-item d-flex justify-content-between"><span>Stored PDFs</span><span><?= e(humanBytes($diskBytes) ?: '0 KB') ?></span></li>
                <?php if (faxEncryptionInUse()): $toConvert = array_sum(faxesToConvert()); ?>
                    <li class="list-group-item d-flex justify-content-between"><span>Encrypted</span><span><?= number_format((int) val('SELECT COUNT(*) FROM faxes WHERE fax_encrypted = 1 AND fax_file IS NOT NULL')) ?> faxes<?= $toConvert ? ', ' . number_format($toConvert) . ' to go' : '' ?></span></li>
                <?php endif; ?>
                <?php if ($convertFailed = setting('fax_convert_failed')): ?>
                    <li class="list-group-item text-danger small"><?= (int) $convertFailed ?> stored fax<?= (int) $convertFailed === 1 ? '' : 'es' ?> couldn't be encrypted or decrypted. <?= e(substr($convertFailed, strpos($convertFailed, ' ') + 1)) ?></li>
                <?php endif; ?>
                <li class="list-group-item d-flex justify-content-between">
                    <span>Your IP address</span>
                    <span class="text-end"><?= e($seenAddr) ?><?= $seenAddr !== $remoteAddr ? '<div class="small text-body-secondary">through proxy ' . e($remoteAddr) . '</div>' : '' ?></span>
                </li>
                <li class="list-group-item d-flex justify-content-between"><span>PDF retention</span><span><?= config('retention_days') ? (int) config('retention_days') . ' days' : 'Keep forever' ?></span></li>
            </ul>
        </div>
    </div>
</div>
<?php
pageFooter();
