<?php
/*
 * Notifications on phones and computers (Web Push), for people who turned them on under My account.
 *
 * The browser gives us an address at its maker's push service (Google, Apple, Mozilla, Microsoft) and a key. What a
 * notification says is encrypted with that key (RFC 8291), so the push service passes it on without being able to read it.
 * We sign each one with the portal's own key pair (VAPID, RFC 8292), made the first time someone turns this on.
 */

/** Push services we'll talk to. The address comes from the browser, so without this it could point anywhere. */
const PUSH_SERVICES = ['fcm.googleapis.com', 'google.com', 'push.services.mozilla.com', 'push.apple.com', 'notify.windows.com'];
const PUSH_DEVICE_COOKIE = 'fax_notify';
const PUSH_MAX_DEVICES = 10;
/** After this many failures in a row a device is dropped. One the push service says is gone goes right away. */
const PUSH_MAX_FAILURES = 20;

/** Browsers only do notifications on https:// addresses (or on localhost) */
function pushAvailable(): bool
{
    $site = passkeySite();
    return schemaAtLeast(18) && (str_starts_with($site['origin'], 'https://') || $site['id'] === 'localhost');
}

/**
 * The portal's key pair: ['public' => 65 bytes, 'pem' => private key]. $make: for turning notifications on; sending
 * never makes one, because browsers only take notifications signed with the key they were given.
 */
function pushKeys(bool $make = false): array
{
    $stored = (string) setting('push_keys', '');
    if ($stored !== '') {
        [$public, $locked] = explode(' ', $stored, 2);
        $pem = decryptSecret($locked);
        if ($pem !== null) {
            return ['public' => (string) base64urlDecode($public), 'pem' => $pem];
        }
        secretKey(); // says so when secret.key is only missing: it can still be put back
        if (!$make) {
            throw new RuntimeException('The key for notifications can\'t be opened with this secret.key. Whoever wants them has to turn them on again.');
        }
    } elseif (!$make) {
        throw new RuntimeException('There\'s no key for notifications yet.');
    }

    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if (!$key || !openssl_pkey_export($key, $pem)) {
        throw new RuntimeException('The key for notifications couldn\'t be made: ' . openssl_error_string());
    }
    $new = base64urlEncode(ecPublicPoint($key)) . ' ' . encryptSecret($pem);
    // Two people at once: the first one's key counts
    if ($stored === '') {
        q("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('push_keys', ?)", [$new]);
    } elseif (q("UPDATE settings SET setting_value = ? WHERE setting_key = 'push_keys' AND setting_value = ?", [$new, $stored])->rowCount()) {
        q('DELETE FROM push_devices'); // made for the key that's gone
    }
    return pushKeys();
}

/** A P-256 key's public point as browsers want it: 04, x, y */
function ecPublicPoint(OpenSSLAsymmetricKey $key): string
{
    $ec = openssl_pkey_get_details($key)['ec'];
    return "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
}

function ecPointToPem(string $point): string
{
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point), 64, "\n") . '-----END PUBLIC KEY-----';
}

/** Encrypts a message for one browser: content coding aes128gcm (RFC 8188) with the keys of RFC 8291 */
function pushEncrypt(string $message, string $theirPoint, string $secret): string
{
    $mine = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $myPoint = ecPublicPoint($mine);
    $shared = openssl_pkey_derive(ecPointToPem($theirPoint), $mine, 32);
    if ($shared === false) {
        throw new RuntimeException('That browser\'s key can\'t be used');
    }
    $salt = random_bytes(16);
    $material = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $theirPoint . $myPoint, $secret);
    $key = hash_hkdf('sha256', $material, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $material, 12, "Content-Encoding: nonce\0", $salt);
    $sealed = openssl_encrypt($message . "\x02", 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(strlen($myPoint)) . $myPoint . $sealed . $tag;
}

/** Proof that it's this portal sending: a token for one push service, good for 12 hours */
function pushToken(string $endpoint, array $keys): string
{
    $part = fn (array $data) => base64urlEncode(json_encode($data, JSON_UNESCAPED_SLASHES));
    $contact = (string) config('support_email');
    $signed = $part(['typ' => 'JWT', 'alg' => 'ES256']) . '.' . $part([
        'aud' => parse_url($endpoint, PHP_URL_SCHEME) . '://' . parse_url($endpoint, PHP_URL_HOST) . (parse_url($endpoint, PHP_URL_PORT) ? ':' . parse_url($endpoint, PHP_URL_PORT) : ''),
        'exp' => time() + 43200,
        'sub' => $contact !== '' ? 'mailto:' . $contact : passkeySite()['origin'],
    ]);
    openssl_sign($signed, $der, $keys['pem'], OPENSSL_ALGO_SHA256);
    // From OpenSSL's DER (30 len 02 len r 02 len s) to the plain r and s the token wants
    $rLen = ord($der[3]);
    $r = substr($der, 4, $rLen);
    $s = substr($der, 6 + $rLen, ord($der[5 + $rLen]));
    $fit = fn (string $n) => str_pad(ltrim($n, "\0"), 32, "\0", STR_PAD_LEFT);
    return $signed . '.' . base64urlEncode($fit($r) . $fit($s));
}

/** Is this an address we may post to? push_services in config.php allows more, as host or host:port. */
function pushEndpointAllowed(string $endpoint): bool
{
    $url = parse_url($endpoint);
    if (!$url || strlen($endpoint) > 1000 || preg_match('/[^\x21-\x7E]/', $endpoint) || ($url['scheme'] ?? '') !== 'https' || isset($url['user']) || empty($url['host'])) {
        return false;
    }
    $host = strtolower($url['host']) . (isset($url['port']) ? ':' . $url['port'] : '');
    foreach (PUSH_SERVICES as $service) {
        if ($host === $service || str_ends_with($host, '.' . $service)) {
            return true;
        }
    }
    return in_array($host, (array) config('push_services', []), true);
}

/** What's wrong with an address and keys a browser gave us, or null */
function pushDeviceProblem(string $endpoint, string $key, string $secret): ?string
{
    if (!pushEndpointAllowed($endpoint)) {
        return 'This browser uses a notification service the portal doesn\'t know.';
    }
    $point = (string) base64urlDecode($key);
    if (strlen($point) !== 65 || $point[0] !== "\x04" || strlen((string) base64urlDecode($secret)) !== 16 || !@openssl_pkey_get_public(ecPointToPem($point))) {
        return 'This browser gave a key that can\'t be used.';
    }
    return null;
}

/** Remembers the browser of whoever is signed in, and marks it with a cookie so signing out there can turn it off */
function addPushDevice(int $userId, string $endpoint, string $key, string $secret, string $name): void
{
    $hash = hash('sha256', $endpoint);
    q('DELETE FROM push_devices WHERE push_endpoint_hash = ?', [$hash]);
    q(
        'INSERT INTO push_devices (push_user_id, push_endpoint_hash, push_endpoint, push_key, push_secret, push_name, push_created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())',
        [$userId, $hash, $endpoint, $key, $secret, $name]
    );
    foreach (array_slice(array_column(all('SELECT push_id FROM push_devices WHERE push_user_id = ? ORDER BY push_id DESC', [$userId]), 'push_id'), PUSH_MAX_DEVICES) as $old) {
        q('DELETE FROM push_devices WHERE push_id = ?', [$old]);
    }
    markPushDevice($hash);
}

/** The browser changed its address by itself. Knowing the old one, which only it and its push service do, is the proof. */
function renewPushDevice(string $old, string $endpoint, string $key, string $secret): bool
{
    $device = one('SELECT push_id FROM push_devices WHERE push_endpoint_hash = ?', [hash('sha256', $old)]);
    if (!$device || pushDeviceProblem($endpoint, $key, $secret) !== null) {
        return false;
    }
    $hash = hash('sha256', $endpoint);
    q('DELETE FROM push_devices WHERE push_endpoint_hash = ? AND push_id <> ?', [$hash, $device['push_id']]);
    q(
        'UPDATE push_devices SET push_endpoint_hash = ?, push_endpoint = ?, push_key = ?, push_secret = ?, push_failures = 0 WHERE push_id = ?',
        [$hash, $endpoint, $key, $secret, $device['push_id']]
    );
    markPushDevice($hash);
    return true;
}

function markPushDevice(?string $hash): void
{
    setcookie(PUSH_DEVICE_COOKIE, $hash ?? '', [
        'expires' => $hash === null ? 1 : time() + 400 * 86400, // as long as browsers keep one
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** The browser this page is open in, when notifications are on for it */
function thisPushDevice(): ?array
{
    $hash = $_COOKIE[PUSH_DEVICE_COOKIE] ?? '';
    return is_string($hash) && preg_match('/^[a-f0-9]{64}$/', $hash) ? one('SELECT * FROM push_devices WHERE push_endpoint_hash = ?', [$hash]) : null;
}

/** Signing out turns them off in that browser. So does someone else signing in on it. */
function dropThisPushDevice(?int $unlessUser = null): void
{
    if (isset($_COOKIE[PUSH_DEVICE_COOKIE]) && schemaAtLeast(18)) {
        $device = thisPushDevice();
        if ($device && (int) $device['push_user_id'] === $unlessUser) {
            return;
        }
        q('DELETE FROM push_devices WHERE push_id = ?', [$device['push_id'] ?? 0]);
        markPushDevice(null);
    }
}

function pushDevicesOf(int $userId): array
{
    return all('SELECT * FROM push_devices WHERE push_user_id = ? ORDER BY push_id', [$userId]);
}

/** After a password change, like the computers that skip the code: a lost phone shouldn't keep showing who's faxing */
function forgetPushDevices(int $userId, bool $exceptThisOne = false): int
{
    if (!schemaAtLeast(18)) {
        return 0;
    }
    $keep = $exceptThisOne ? (int) (thisPushDevice()['push_id'] ?? 0) : 0;
    return q('DELETE FROM push_devices WHERE push_user_id = ? AND push_id <> ?', [$userId, $keep])->rowCount();
}

/**
 * Shows a notification on all of a person's devices. Returns how many took it. Never throws: the emails and the rest
 * of the every-minute check go on without it.
 * $message: title, body, url (a path in the portal), tag (a later one with the same tag replaces it)
 */
function pushTo(int $userId, array $message): int
{
    static $down = []; // push services that didn't answer during this run, so they don't hold up everyone else
    $sent = 0;
    try {
        if (!pushAvailable() || !($devices = pushDevicesOf($userId))) {
            return 0;
        }
        $keys = pushKeys();
        $text = json_encode([
            'title' => mb_substr($message['title'], 0, 120),
            'body' => mb_substr($message['body'], 0, 300),
            'url' => $message['url'],
            'tag' => $message['tag'],
            'unread' => pushUnread($userId),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        foreach ($devices as $d) {
            $service = (string) parse_url($d['push_endpoint'], PHP_URL_HOST);
            if (isset($down[$service])) {
                continue;
            }
            $status = pushSend($d, $text, $keys);
            if ($status === 0) {
                $down[$service] = true;
            } elseif ($status < 300) {
                q('UPDATE push_devices SET push_failures = 0, push_used_at = NOW() WHERE push_id = ?', [$d['push_id']]);
                $sent++;
            } elseif ($status === 404 || $status === 410 || (int) $d['push_failures'] + 1 >= PUSH_MAX_FAILURES) {
                q('DELETE FROM push_devices WHERE push_id = ?', [$d['push_id']]); // turned off in the browser, or it's gone
            } else {
                q('UPDATE push_devices SET push_failures = push_failures + 1 WHERE push_id = ?', [$d['push_id']]);
            }
        }
    } catch (Throwable $e) {
        error_log('Notifications: ' . $e->getMessage());
    }
    return $sent;
}

/** One message to one browser. Returns the push service's answer (an HTTP status), or 0 when it couldn't be reached. */
function pushSend(array $device, string $message, array $keys): int
{
    if (!pushEndpointAllowed($device['push_endpoint'])) {
        return 410;
    }
    $ch = curl_init($device['push_endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => pushEncrypt($message, (string) base64urlDecode($device['push_key']), (string) base64urlDecode($device['push_secret'])),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/octet-stream',
            'Content-Encoding: aes128gcm',
            'TTL: 86400', // a phone that's off for a day hears about it when it's back on
            'Urgency: high',
            'Authorization: vapid t=' . pushToken($device['push_endpoint'], $keys) . ', k=' . base64urlEncode($keys['public']),
        ],
    ]);
    $answer = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    if ($answer === false) {
        error_log('Notifications: couldn\'t reach ' . parse_url($device['push_endpoint'], PHP_URL_HOST) . ': ' . $error);
        return 0;
    }
    if ($status >= 300 && $status !== 404 && $status !== 410) {
        error_log('Notifications: ' . parse_url($device['push_endpoint'], PHP_URL_HOST) . ' refused one (HTTP ' . $status . '): ' . mb_substr(strip_tags((string) $answer), 0, 200));
    }
    return $status;
}

/** New faxes this person has, for the number on the app's icon */
function pushUnread(int $userId): int
{
    $user = signInUser('u.user_id = ?', $userId);
    if (!$user || isAdmin($user)) {
        return 0;
    }
    [$scope, $params] = faxScope($user);
    return (int) val("SELECT COUNT(*) FROM faxes f WHERE f.fax_direction = 'in' AND f.fax_status = 'received' AND f.fax_read_at IS NULL AND f.fax_deleted_at IS NULL AND f.fax_junk = 0 AND $scope", $params);
}

// ---------------------------------------------------------------- what people hear about

/*
 * Turning notifications on for a device is the choice, so these don't look at the email settings.
 * Everything here can show on a locked phone: who and how many pages, never what a fax says or its subject.
 */

/** A fax came in: everyone who can see faxes on its number */
function pushNewFax(array $fax): int
{
    $pages = (int) $fax['fax_pages'];
    $sent = 0;
    foreach (recipientsForNumber((int) $fax['fax_client_id'], $fax['fax_number_id'] ? (int) $fax['fax_number_id'] : null, null) as $user) {
        $sent += pushTo((int) $user['user_id'], [
            'title' => 'New fax' . ($pages ? ', ' . $pages . ' page' . ($pages === 1 ? '' : 's') : ''),
            'body' => implode("\n", array_filter([privateAlerts($fax['fax_client_id']) ? '' : 'From ' . phoneWithName((int) $fax['fax_client_id'], $fax['fax_from']), $fax['number_label'] ? 'To ' . $fax['number_label'] : '']))
                ?: 'Open it in the portal.',
            'url' => url('fax.php', ['id' => $fax['fax_id']]),
            'tag' => 'fax-' . $fax['fax_id'],
        ]);
    }
    return $sent;
}

/** A fax someone sent from the portal didn't go through: the person who sent it */
function pushFaxFailed(array $fax): int
{
    return pushTo((int) $fax['fax_sent_by_user_id'], [
        'title' => 'Your fax didn\'t go through',
        'body' => privateAlerts($fax['fax_client_id']) ? 'Open it to see why and send it again.' : 'To ' . phoneWithName((int) $fax['fax_client_id'], $fax['fax_to']),
        'url' => url('fax.php', ['id' => $fax['fax_id']]),
        'tag' => 'fax-' . $fax['fax_id'],
    ]);
}

/** The same, for one sent to several people */
function pushBatchFailed(array $fax, int $failed, int $total): int
{
    return pushTo((int) $fax['fax_sent_by_user_id'], [
        'title' => $failed . ' of ' . $total . ' faxes didn\'t go through',
        'body' => 'Open them to see why and send them again.',
        'url' => url('inbox.php', ['box' => 'sent', 'batch' => $fax['fax_batch']]),
        'tag' => 'batch-' . $fax['fax_batch'],
    ]);
}

/** What global admins also get an email about */
function pushAdmins(string $title, string $body, string $url, string $tag): int
{
    $sent = 0;
    foreach (all("SELECT user_id FROM users WHERE user_role = 'admin' AND user_disabled_at IS NULL AND user_password_hash IS NOT NULL") as $admin) {
        $sent += pushTo((int) $admin['user_id'], ['title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag]);
    }
    return $sent;
}
