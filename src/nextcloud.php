<?php
/*
 * Copies of received faxes in a client's Nextcloud, over WebDAV with an app password (Admin > Clients > Nextcloud copy).
 *
 * The every-minute job uploads each fax once its PDF is here. A copy stays in Nextcloud whatever happens to the fax in the
 * portal: deleting it, or the keep-for period running out, doesn't touch it. Junk isn't copied, and nothing is for clients
 * whose faxes are encrypted, since the copy wouldn't be.
 */

/** Nextcloud said no, or couldn't be reached. $wait: nothing else will work either for now, so leave the rest for later. */
class NextcloudException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $wait = true)
    {
        parent::__construct($message);
    }
}

/** A fax Nextcloud keeps refusing by itself is left alone after this many tries */
const NEXTCLOUD_COPY_TRIES = 10;

/** "https://cloud.example.com" from whatever was pasted: a page in it, its WebDAV address. Throws when it can't be used. */
function nextcloudAddress(string $typed): string
{
    $url = trim($typed);
    if (!preg_match('#^https?://#i', $url)) {
        if (str_contains($url, '://')) {
            throw new NextcloudException('The address must start with https://.');
        }
        $url = 'https://' . $url;
    }
    $url = preg_replace('#/(index\.php|remote\.php|apps|login|settings|f|s)(/.*)?$#i', '', strtok($url, '?#'));
    $url = rtrim((string) $url, '/');
    $host = (string) parse_url($url, PHP_URL_HOST);
    if ($host === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        throw new NextcloudException('That isn\'t a web address.');
    }
    $private = $host === 'localhost' || (filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE));
    if (stripos($url, 'https://') !== 0 && !$private) {
        throw new NextcloudException('The address must start with https://, or the password and the faxes would travel unprotected.');
    }
    return $url;
}

/** "Office/Faxes" from what was typed, without empty or dotted parts */
function nextcloudFolder(string $typed): string
{
    $parts = array_filter(array_map('trim', preg_split('#[/\\\\]+#', $typed)), fn ($p) => $p !== '' && $p !== '.' && $p !== '..');
    return implode('/', array_map(fn ($p) => trim(preg_replace('/[<>:"|?*\x00-\x1F]+/', ' ', $p)), $parts)) ?: 'Faxes';
}

/**
 * One WebDAV request. $path is below the user's files, or starts with / for anywhere under remote.php/dav.
 * Returns [HTTP status, body]. Throws only when there's no answer.
 */
function nextcloudRequest(array $nc, string $method, string $path, array $headers = [], ?string $uploadFile = null, string $body = ''): array
{
    $parts = str_starts_with($path, '/') ? $path : '/files/' . rawurlencode($nc['nc_uid']) . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
    $ch = curl_init($nc['nc_url'] . '/remote.php/dav' . $parts);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_USERPWD => $nc['nc_user'] . ':' . $nc['password'],
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false, // the password goes to the address that was entered, and nowhere else
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => array_merge(['OCS-APIRequest: true', 'Expect:'], $headers),
        CURLOPT_USERAGENT => 'PittPC Fax',
    ];
    $in = null;
    if ($uploadFile !== null) {
        $in = fopen($uploadFile, 'rb');
        $opts += [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $in, CURLOPT_INFILESIZE => filesize($uploadFile)];
    } elseif ($body !== '') {
        $opts[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($ch, $opts);
    $answer = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $goto = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    $error = curl_error($ch);
    curl_close($ch);
    $in && fclose($in);
    $host = parse_url($nc['nc_url'], PHP_URL_HOST);
    if ($answer === false) {
        throw new NextcloudException('Couldn\'t reach ' . $host . ': ' . $error);
    }
    if ($status >= 300 && $status < 400) {
        throw new NextcloudException($host . ' sent us on to ' . (parse_url($goto, PHP_URL_SCHEME) . '://' . parse_url($goto, PHP_URL_HOST)) . '. Enter the address it ends up at.');
    }
    return [$status, (string) $answer];
}

/** Throws in plain words when a request didn't work */
function nextcloudMustBe(array $ok, int $status, string $doing): void
{
    if (in_array($status, $ok, true)) {
        return;
    }
    throw match (true) {
        $status === 401 => new NextcloudException('Nextcloud refused the username or app password.'),
        $status === 403 => new NextcloudException('Nextcloud doesn\'t let this user ' . $doing . '.'),
        $status === 423 => new NextcloudException('The file is locked in Nextcloud right now.', false),
        $status === 429 => new NextcloudException('Nextcloud is turning us away for too many tries. It\'s tried again later.'),
        $status === 507 => new NextcloudException('The Nextcloud account is out of space.'),
        $status === 503 => new NextcloudException('Nextcloud is down for maintenance.'),
        $status >= 500 => new NextcloudException('Nextcloud had an error of its own (HTTP ' . $status . ').'),
        default => new NextcloudException('Nextcloud didn\'t ' . $doing . ' (HTTP ' . $status . ').', false),
    };
}

/** Makes a folder and the ones above it. Existing ones are fine. */
function nextcloudMakeFolder(array $nc, string $folder): void
{
    $path = '';
    foreach (explode('/', $folder) as $part) {
        $path = ltrim($path . '/' . $part, '/');
        [$status] = nextcloudRequest($nc, 'MKCOL', $path);
        nextcloudMustBe([201, 405], $status, 'make the folder ' . $path);
    }
}

/**
 * Tries out an address, username and app password: signs in, makes the folder, puts a small file there and removes it.
 * Returns the user's id, which can differ from the name they sign in with. Throws with what's wrong.
 */
function nextcloudTest(string $url, string $user, string $password, string $folder): string
{
    $nc = ['nc_url' => $url, 'nc_user' => $user, 'nc_uid' => $user, 'password' => $password];
    [$status, $body] = nextcloudRequest($nc, 'PROPFIND', '/', ['Depth: 0', 'Content-Type: application/xml'], null,
        '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:current-user-principal/></d:prop></d:propfind>');
    if ($status !== 207 && !in_array($status, [401, 429, 503], true)) {
        throw new NextcloudException('That address answers, but not like a Nextcloud (HTTP ' . $status . '). Use the address people open in their browser.');
    }
    nextcloudMustBe([207], $status, 'sign in');
    if (!preg_match('#principals/users/([^/<]+)/?<#', $body, $m)) {
        throw new NextcloudException('Nextcloud didn\'t say which user this is. Check the username.');
    }
    $nc['nc_uid'] = rawurldecode($m[1]);
    nextcloudMakeFolder($nc, $folder);
    $name = $folder . '/PittPC Fax test ' . bin2hex(random_bytes(3)) . '.txt';
    [$status] = nextcloudRequest($nc, 'PUT', $name, ['Content-Type: text/plain'], null, 'Faxes will be copied to this folder.');
    nextcloudMustBe([201, 204], $status, 'save files in ' . $folder);
    nextcloudRequest($nc, 'DELETE', $name);
    return $nc['nc_uid'];
}

/** "2026-12-23 1542 Valley Lab 4125551234 fax 185.pdf": sorts by time, and the same fax always gets the same name */
function nextcloudFileName(array $fax): string
{
    $name = trim(preg_replace(['/[^\p{L}\p{N} .&\'()_-]+/u', '/ {2,}/'], ' ', (string) contactName((int) $fax['fax_client_id'], $fax['fax_from'])), ' .');
    return implode(' ', array_filter([date('Y-m-d Hi', strtotime($fax['fax_time'])), mb_substr($name, 0, 80), preg_replace('/\D+/', '', $fax['fax_from']), 'fax ' . (int) $fax['fax_id']])) . '.pdf';
}

function copyFaxToNextcloud(array $nc, array $fax): void
{
    $folder = $nc['nc_folder'] . ($nc['nc_monthly'] ? '/' . date('Y-m', strtotime($fax['fax_time'])) : '');
    $path = $folder . '/' . nextcloudFileName($fax);
    $file = openFaxPdf($fax);
    if (!$file) {
        throw new NextcloudException('The fax\'s document is missing from storage.', false);
    }
    $put = fn () => nextcloudRequest($nc, 'PUT', $path, ['Content-Type: application/pdf', 'X-OC-MTime: ' . strtotime($fax['fax_time'])], $file)[0];
    $status = $put();
    if ($status === 404 || $status === 409) { // the folder isn't there: a new month, or someone moved it
        nextcloudMakeFolder($nc, $folder);
        $status = $put();
    }
    nextcloudMustBe([201, 204], $status, 'save the fax');
    q('UPDATE faxes SET fax_copied_at = NOW() WHERE fax_id = ?', [$fax['fax_id']]);
    audit('fax_copied', 'To Nextcloud: ' . $path, (int) $fax['fax_id'], (int) $fax['fax_client_id']);
}

/** Poller step: copies what's waiting, for up to 20 seconds. After a problem, a client's Nextcloud gets 5 minutes' rest. */
function copyFaxesToNextcloud(): string
{
    $until = time() + 20;
    $copied = 0;
    $problems = [];
    foreach (all(
        'SELECT nc.*, c.client_name FROM client_nextcloud nc JOIN clients c ON c.client_id = nc.nc_client_id
         WHERE nc.nc_on = 1 AND c.client_encrypt_faxes = 0 AND c.client_archived_at IS NULL
           AND (nc.nc_error IS NULL OR nc.nc_tried_at IS NULL OR nc.nc_tried_at < NOW() - INTERVAL 5 MINUTE)'
    ) as $nc) {
        $faxes = all(
            "SELECT * FROM faxes WHERE fax_client_id = ? AND fax_direction = 'in' AND fax_status = 'received' AND fax_junk = 0 AND fax_deleted_at IS NULL
               AND fax_file IS NOT NULL AND fax_copied_at IS NULL AND fax_copy_tries < ? AND fax_created_at >= ? ORDER BY fax_id LIMIT 100",
            [$nc['nc_client_id'], NEXTCLOUD_COPY_TRIES, $nc['nc_since']]
        );
        if (!$faxes) {
            continue;
        }
        $error = null;
        $nc['password'] = decryptSecret($nc['nc_pass']);
        if ($nc['password'] === null) {
            $error = 'The saved app password can\'t be read. Enter it again.';
        }
        foreach ($error === null ? $faxes : [] as $fax) {
            if (time() >= $until) {
                break;
            }
            try {
                copyFaxToNextcloud($nc, $fax);
                $copied++;
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
                if (!$e instanceof NextcloudException || !$e->wait) {
                    q('UPDATE faxes SET fax_copy_tries = fax_copy_tries + 1 WHERE fax_id = ?', [$fax['fax_id']]);
                    continue; // only this one
                }
                break;
            }
        }
        if ($error !== null) {
            q('UPDATE client_nextcloud SET nc_error = ?, nc_error_since = COALESCE(nc_error_since, NOW()), nc_tried_at = NOW() WHERE nc_client_id = ?', [mb_substr($error, 0, 500), $nc['nc_client_id']]);
            $problems[] = $nc['client_name'] . ': ' . $error;
        } else {
            q('UPDATE client_nextcloud SET nc_error = NULL, nc_error_since = NULL, nc_tried_at = NOW(), nc_ok_at = NOW() WHERE nc_client_id = ?', [$nc['nc_client_id']]);
        }
    }
    // Shown on the dashboard, Clients and the status page, not as an error of the whole check: faxes themselves are fine
    return implode(', ', array_filter([$copied ? $copied . ' copied to Nextcloud' : '', $problems ? 'Nextcloud problem, ' . implode('; ', $problems) : '']));
}

/** Clients whose copies have been failing for a while: [client_id, client_name, nc_error, nc_error_since, waiting] */
function nextcloudFailing(): array
{
    return all(
        "SELECT nc.nc_client_id AS client_id, c.client_name, nc.nc_error, nc.nc_error_since,
            (SELECT COUNT(*) FROM faxes f WHERE f.fax_client_id = nc.nc_client_id AND f.fax_direction = 'in' AND f.fax_status = 'received' AND f.fax_junk = 0 AND f.fax_deleted_at IS NULL
               AND f.fax_file IS NOT NULL AND f.fax_copied_at IS NULL AND f.fax_created_at >= nc.nc_since) AS waiting
         FROM client_nextcloud nc JOIN clients c ON c.client_id = nc.nc_client_id
         WHERE nc.nc_on = 1 AND nc.nc_error_since < NOW() - INTERVAL 15 MINUTE AND c.client_encrypt_faxes = 0 AND c.client_archived_at IS NULL"
    );
}

/** Saves a client's settings from the form, once they've been tried out. Returns what to tell the admin. Throws NextcloudException. */
function saveNextcloud(array $client, array $form): string
{
    $id = (int) $client['client_id'];
    $was = one('SELECT * FROM client_nextcloud WHERE nc_client_id = ?', [$id]);
    if (empty($form['on'])) {
        if ($was) {
            q('UPDATE client_nextcloud SET nc_on = 0, nc_error = NULL, nc_error_since = NULL WHERE nc_client_id = ?', [$id]);
            audit('nextcloud_off', $client['client_name'], null, $id);
        }
        return 'Faxes for ' . $client['client_name'] . ' aren\'t copied to Nextcloud' . ($was && $was['nc_on'] ? ' any more. The copies already there stay.' : '.');
    }
    if ($client['client_encrypt_faxes']) {
        throw new NextcloudException('This client\'s faxes are encrypted, and copies in Nextcloud wouldn\'t be. Turn one of the two off.');
    }
    $url = nextcloudAddress($form['url']);
    $folder = nextcloudFolder($form['folder']);
    $user = trim($form['user']);
    $password = $form['pass'] !== '' ? $form['pass'] : ($was ? decryptSecret($was['nc_pass']) : null);
    if ($user === '' || $password === null || $password === '') {
        throw new NextcloudException('Enter the username and an app password.');
    }
    // A saved password is only for the address and user it was saved for
    if ($was && $form['pass'] === '' && ($was['nc_url'] !== $url || $was['nc_user'] !== $user)) {
        throw new NextcloudException('Enter the app password again, since the address or username changed.');
    }
    $uid = nextcloudTest($url, $user, $password, $folder);
    $since = !empty($form['existing']) ? '2000-01-01 00:00:00' : ($was && $was['nc_on'] ? $was['nc_since'] : now());
    q(
        'REPLACE INTO client_nextcloud (nc_client_id, nc_on, nc_url, nc_user, nc_uid, nc_pass, nc_folder, nc_monthly, nc_since, nc_ok_at) VALUES (?, 1, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $url, $user, $uid, encryptSecret($password), $folder, empty($form['monthly']) ? 0 : 1, $since, now()]
    );
    // Faxes it gave up on get another chance, now that something changed
    q('UPDATE faxes SET fax_copy_tries = 0 WHERE fax_client_id = ? AND fax_copied_at IS NULL AND fax_copy_tries > 0', [$id]);
    audit($was && $was['nc_on'] ? 'nextcloud_changed' : 'nextcloud_on', $client['client_name'] . ': ' . $user . ' at ' . $url . ', folder ' . $folder . (!empty($form['existing']) ? ', earlier faxes too' : ''), null, $id);
    return 'It works. Faxes for ' . $client['client_name'] . ' are copied to ' . $folder . ' in Nextcloud' . (!empty($form['existing']) ? ', earlier ones too over the next few minutes.' : ', from the next one on.');
}
