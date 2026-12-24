<?php
/*
 * Is the portal working? The numbers behind the dashboard's Needs attention list, and the status page
 * (public/status.php) that Zabbix or another monitor reads. No client names, fax numbers or error texts here.
 */

/** Counts of things that need attention, for the whole portal */
function portalCounts(): array
{
    return array_map('intval', one(
        "SELECT
            (SELECT COUNT(*) FROM faxes WHERE fax_client_id IS NULL AND fax_deleted_at IS NULL AND fax_junk = 0) AS unassigned,
            (SELECT COUNT(*) FROM faxes WHERE fax_file IS NULL AND fax_purged_at IS NULL AND fax_deleted_at IS NULL AND fax_download_attempts >= 10) AS download_failed,
            (SELECT COUNT(*) FROM faxes WHERE fax_direction = 'out' AND fax_status = 'sending' AND fax_deleted_at IS NULL AND fax_client_id IS NOT NULL AND fax_time < NOW() - INTERVAL 1 HOUR) AS stuck,
            (SELECT COUNT(*) FROM faxes WHERE fax_direction = 'out' AND fax_status = 'failed' AND " . handoffSql('faxes') . " AND fax_resent_fax_id IS NULL
                AND fax_deleted_at IS NULL AND fax_client_id IS NOT NULL AND fax_time >= NOW() - INTERVAL 7 DAY) AS unsent"
    ));
}

/**
 * What a new install still has to fill in under Admin > Settings: [text, tab]. Clients would see the sample values, or
 * couldn't reach anyone.
 */
function settingsToFillIn(): array
{
    $sample = fn (string $value): bool => $value === '' || (bool) preg_match('/(^|[.@\/])example\.(com|org|net)$/i', rtrim($value, '/'));
    $todo = [];
    if (in_array(trim((string) config('company_name')), ['', 'Your Company'], true)) {
        $todo[] = ['Your company\'s name isn\'t filled in. Clients see it all over the portal.', 'general'];
    }
    if ($sample((string) config('base_url'))) {
        $todo[] = ['The portal\'s address isn\'t filled in, so links in emails don\'t work.', 'general'];
    }
    if ($sample((string) config('support_email')) && trim((string) config('support_phone')) === '') {
        $todo[] = ['There\'s no support email or phone, so clients can\'t see how to reach you.', 'general'];
    }
    if ($sample((string) config('mail.from_email'))) {
        $todo[] = ['The address emails are sent from isn\'t filled in.', 'email'];
    }
    return $todo;
}

/** True when an email failed to send in the last 24 hours */
function mailFailedLately(): bool
{
    $error = (string) setting('mail_last_error', '');
    return $error !== '' && strtotime(substr($error, 0, 19)) > time() - 86400;
}

/**
 * The status page's answer. status is:
 *   critical  no faxes are coming in or going out: the check stopped, keeps failing, no provider is set up, or the
 *             key for encrypted faxes is gone (for the clients who have them)
 *   warning   something needs a look, but faxes are moving
 *   ok
 */
function portalStatus(): array
{
    $age = fn (?string $when): ?int => $when ? max(0, time() - strtotime($when)) : null;
    $lastRun = $age(setting('poll_last_run'));
    $lastOk = $age(setting('poll_last_ok'));
    $failing = (bool) setting('poll_last_error');
    $counts = portalCounts();
    $updates = count(pendingSchemaUpdates());
    $machines = count(faxMachinesNotPrinting());

    $critical = [];
    $warning = [];
    $noKey = faxEncryptionInUse() && faxKeyProblem() !== null;
    if ($noKey) {
        $critical[] = 'The key for encrypted faxes is missing or wrong';
    }
    if (!activeFaxProviders()) {
        $critical[] = 'API keys are not set';
    }
    if ($lastRun === null) {
        $critical[] = 'The every-minute check has never run';
    } elseif ($lastRun > 300) {
        $critical[] = 'The every-minute check stopped ' . intdiv($lastRun, 60) . ' minutes ago';
    } elseif ($failing && $lastOk !== null && $lastOk > 900) {
        $critical[] = 'The every-minute check has been failing for ' . intdiv($lastOk, 60) . ' minutes';
    } elseif ($failing) {
        $warning[] = 'The last check had errors';
    }
    if ($updates) {
        $warning[] = $updates . ' database update' . ($updates === 1 ? '' : 's') . ' waiting';
    }
    if ($machines) {
        $warning[] = $machines . ' fax machine' . ($machines === 1 ? '' : 's') . ' not printing';
    }
    if ($counts['stuck']) {
        $warning[] = $counts['stuck'] . ' sending for over an hour';
    }
    if ($counts['unsent']) {
        $warning[] = $counts['unsent'] . ' from fax machines never sent on, last 7 days';
    }
    if ($counts['download_failed']) {
        $warning[] = $counts['download_failed'] . ' could not be downloaded';
    }
    $copies = count(nextcloudFailing());
    if ($copies) {
        $warning[] = $copies . ' Nextcloud cop' . ($copies === 1 ? 'y' : 'ies') . ' failing';
    }
    if (mailFailedLately()) {
        $warning[] = 'An email failed to send in the last 24 hours';
    }

    return [
        'status' => $critical ? 'critical' : ($warning ? 'warning' : 'ok'),
        'problems' => array_merge($critical, $warning),
        'check_age_seconds' => $lastRun,
        'check_failing' => $failing ? 1 : 0,
        'machines_not_printing' => $machines,
        'stuck_sending' => $counts['stuck'],
        'never_sent_on' => $counts['unsent'],
        'downloads_failed' => $counts['download_failed'],
        'unassigned' => $counts['unassigned'],
        'email_failing' => mailFailedLately() ? 1 : 0,
        'nextcloud_failing' => $copies,
        'database_updates_waiting' => $updates,
        'encryption_key_missing' => $noKey ? 1 : 0,
    ];
}

/** The status page's address, key included, or null while it's turned off */
function statusUrl(): ?string
{
    $key = (string) setting('status_key', '');
    return $key !== '' ? absUrl('status.php', ['key' => $key]) : null;
}
