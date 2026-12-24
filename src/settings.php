<?php
/*
 * Admin > Settings.
 *
 * config.php holds what the portal needs before it can reach the database (db), and what only the
 * server owner should change (storage_path, qpdf_path, soffice_path: program paths can't be edited
 * from a web page, so a stolen admin login can't point them at another program).
 * Everything else can be changed on the Settings page. Saved values live in the settings table as
 * "cfg.<key>" and take priority over config.php, which stays as the default.
 * Secrets (Skyetel secret, SMTP password) are encrypted with a key kept in storage/secret.key.
 */

/** Tabs and fields. Keys are config() keys. */
function settingsSchema(): array
{
    $zones = array_combine(timezone_identifiers_list(), timezone_identifiers_list());

    $providers = [];
    foreach (faxProviders() as $key => $provider) {
        $providers[$key] = ['label' => $provider->name()] + $provider->settings();
    }

    return [
        'general' => ['label' => 'General', 'icon' => 'bi-building', 'fields' => [
            'app_name' => ['label' => 'Portal name', 'type' => 'text', 'required' => true, 'max' => 100, 'icon' => 'bi-printer',
                'help' => 'Shown in the top bar, browser tabs and emails.'],
            'company_name' => ['label' => 'Company name', 'type' => 'text', 'required' => true, 'max' => 100, 'icon' => 'bi-building',
                'help' => 'Your company, as clients know it.'],
            'base_url' => ['label' => 'Portal address', 'type' => 'url', 'required' => true, 'icon' => 'bi-link-45deg',
                'help' => 'The https:// address people use, without a trailing slash. Used in email links. Passkeys only work at this address: change its name and everyone adds theirs again.'],
            'support_email' => ['label' => 'Support email', 'type' => 'email', 'icon' => 'bi-envelope',
                'help' => 'Shown on the sign-in page and in emails.'],
            'support_phone' => ['label' => 'Support phone', 'type' => 'text', 'max' => 50, 'icon' => 'bi-telephone'],
            'timezone' => ['label' => 'Time zone', 'type' => 'select', 'options' => $zones, 'required' => true, 'icon' => 'bi-clock'],
            'source_url' => ['label' => 'Link to your version\'s source code', 'type' => 'url', 'icon' => 'bi-code-slash',
                'help' => 'Only if you\'ve changed the portal\'s code. Its license (AGPL v3) says the people who use your version can get it, so the Help page links here. Leave empty otherwise.'],
        ]],
        'look' => ['label' => 'Logo and color', 'icon' => 'bi-palette', 'fields' => [
            'brand_color' => ['label' => 'Color', 'type' => 'color', 'required' => true,
                'help' => 'For the top bar, buttons, emails and the icon. Text on it turns dark by itself when the color is light.'],
            'brand_bar' => ['label' => 'Top bar', 'type' => 'select', 'icon' => 'bi-window', 'options' => ['color' => 'In your color', 'white' => 'White'],
                'help' => 'White suits a colored logo made for white paper.'],
            'brand_logo' => ['label' => 'Logo', 'type' => 'image',
                'help' => 'Takes the place of the portal\'s name in the top bar and on the sign-in page. PNG or JPEG, wide rather than tall, and see-through around the edges looks best.'],
            'brand_icon' => ['label' => 'Square icon', 'type' => 'image',
                'help' => 'For browser tabs and phones\' home screens. PNG or JPEG, at least 512 by 512 pixels. Without one, it\'s a printer on your color.'],
        ]],
        ...$providers,
        'email' => ['label' => 'Email', 'icon' => 'bi-envelope', 'fields' => [
            'mail.from_email' => ['label' => 'Send from address', 'type' => 'email', 'required' => true, 'icon' => 'bi-envelope'],
            'mail.from_name' => ['label' => 'Send from name', 'type' => 'text', 'max' => 100, 'icon' => 'bi-person'],
            'alerts_email' => ['label' => 'Also send problem alerts to', 'type' => 'email', 'icon' => 'bi-life-preserver',
                'help' => 'A shared inbox or your helpdesk\'s address, so a client\'s fax machine going down opens a ticket. Admins get these too, unless they turn them off under My account.'],
            'mail.smtp_host' => ['label' => 'SMTP server', 'type' => 'text', 'max' => 200, 'icon' => 'bi-hdd-network',
                'help' => 'Leave empty to send through this server\'s own mail (Exim on Hestia).'],
            'mail.smtp_port' => ['label' => 'SMTP port', 'type' => 'int', 'min' => 1, 'max' => 65535, 'icon' => 'bi-plug'],
            'mail.smtp_secure' => ['label' => 'Encryption', 'type' => 'select', 'icon' => 'bi-lock',
                'options' => ['tls' => 'STARTTLS (usually port 587)', 'ssl' => 'SSL/TLS (usually port 465)', '' => 'None']],
            'mail.smtp_user' => ['label' => 'SMTP username', 'type' => 'text', 'max' => 200, 'icon' => 'bi-person-badge',
                'help' => 'Leave empty if the server doesn\'t need a sign-in.'],
            'mail.smtp_pass' => ['label' => 'SMTP password', 'type' => 'secret', 'icon' => 'bi-shield-lock'],
        ]],
        'faxes' => ['label' => 'Faxes', 'icon' => 'bi-files', 'fields' => [
            'max_upload_mb' => ['label' => 'Largest upload', 'type' => 'int', 'min' => 1, 'max' => 100, 'suffix' => 'MB in all', 'icon' => 'bi-upload',
                'help' => 'PHP\'s own upload limits must allow this too (System status checks them).'],
            'max_pages' => ['label' => 'Most pages per fax', 'type' => 'int', 'min' => 1, 'max' => 500, 'suffix' => 'pages', 'icon' => 'bi-files'],
            'retention_days' => ['label' => 'Keep fax documents for', 'type' => 'int', 'min' => 0, 'max' => 3650, 'suffix' => 'days', 'icon' => 'bi-clock-history',
                'help' => '0 keeps them forever. After this many days the document is removed; the fax stays listed. Users are told on every list. A client can have its own period under Clients.'],
            'junk_counts' => ['label' => 'Count junk faxes toward quotas', 'type' => 'bool',
                'help' => 'Faxes from senders a client has blocked. They cost you the same as any other, but clients can\'t help getting them. Usage always counts them.'],
            'allow_pdf_attachments' => ['label' => 'Let users get received faxes attached to the alert email', 'type' => 'bool',
                'help' => 'When off, alert emails always carry a link instead of the PDF. You can also turn it off for one client under Clients.'],
            'cover_notice' => ['label' => 'Standard cover page notice', 'type' => 'textarea', 'max' => 1000,
                'help' => 'Printed small at the bottom of cover pages. Each client can have its own under Clients.'],
        ]],
        'security' => ['label' => 'Security', 'icon' => 'bi-shield-check', 'fields' => [
            'session_idle_minutes' => ['label' => 'Sign people out after', 'type' => 'int', 'min' => 5, 'max' => 1440, 'suffix' => 'idle minutes', 'icon' => 'bi-hourglass'],
            'two_step_admins' => ['label' => 'Two-step sign-in is required for global admins', 'type' => 'bool',
                'help' => 'Global admins without it, you included, set it up on the next page they open. A passkey counts. To require it for a client\'s staff, edit the client.'],
            'two_step_remember_days' => ['label' => 'Skip the code on trusted computers for', 'type' => 'int', 'min' => 0, 'max' => 90, 'suffix' => 'days', 'icon' => 'bi-pc-display',
                'help' => 'People can tick "Don\'t ask on this computer" when they sign in. 0 asks every time.'],
            'trust_this_server' => ['label' => 'Trust a proxy on this server for visitor IP addresses', 'type' => 'bool',
                'help' => 'On for Hestia\'s nginx in front of Apache. Only turn off if other people can run programs on this server.'],
            'trusted_proxies' => ['label' => 'Proxies on other machines', 'type' => 'iplist',
                'help' => 'One address or range (like 10.0.0.0/8) per line. Only list proxies you run. System status tells you if one is needed.'],
        ]],
    ];
}

/** Settings that stay in config.php, shown read-only */
function settingsFromFileOnly(): array
{
    $db = config('db', []);
    return [
        'Database' => ($db['user'] ?? '') . '@' . ($db['host'] ?? '') . ' / ' . ($db['name'] ?? ''),
        'Storage folder' => (string) config('storage_path'),
        'Encryption key' => secretKeyPath(),
        'qpdf' => (string) config('qpdf_path'),
        'LibreOffice' => (string) config('soffice_path') ?: '(not set: Word, Excel and TIFF uploads are off)',
    ];
}

// ---------------------------------------------------------------- reading saved settings

/** For settings an older config.php doesn't have, so the Settings page shows what's really in effect */
const SETTING_DEFAULTS = [
    'alerts_email' => '',
    'source_url' => '',
    'brand_color' => BRAND_COLOR,
    'brand_bar' => 'color',
    'brand_logo' => '',
    'brand_icon' => '',
    'brand_icons' => '', // which set of icons public/brand.php has, not a field
    'junk_counts' => false,
    'trust_this_server' => true,
    'trusted_proxies' => [],
    'session_idle_minutes' => 120,
    'two_step_admins' => false,
    'two_step_remember_days' => 30,
];

/** Puts saved settings over config.php. Called once from bootstrap, after the database is reachable. */
function applySavedSettings(): void
{
    foreach (SETTING_DEFAULTS as $key => $value) {
        if (config($key) === null) {
            configSet($key, $value);
        }
    }
    try {
        $rows = all("SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'cfg.%'");
    } catch (Throwable) {
        return; // no database or no tables yet (fresh install): config.php only
    }
    foreach ($rows as $row) {
        $key = substr($row['setting_key'], 4);
        $value = json_decode((string) $row['setting_value'], true);
        if (is_string($value) && str_starts_with($value, 'enc:')) {
            $value = decryptSecret($value);
            if ($value === null) {
                $GLOBALS['SETTINGS_UNREADABLE'][] = $key;
                continue;
            }
        }
        configSet($key, $value);
    }
}

function configSet(string $key, mixed $value): void
{
    $ref = &$GLOBALS['APP_CONFIG'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($ref)) {
            $ref = [];
        }
        $ref = &$ref[$part];
    }
    $ref = $value;
}

// ---------------------------------------------------------------- secrets

/** secret.key: in the storage folder unless config.php says otherwise (secret_key_path) */
function secretKeyPath(): string
{
    return (string) config('secret_key_path') ?: storagePath('secret.key');
}

/** $create: make the key file the first time a secret is saved (never when reading) */
function secretKey(bool $create = false): string
{
    $file = secretKeyPath();
    if (!@is_file($file)) {
        if (config('secret_key_path') && is_file(storagePath('secret.key'))) {
            throw new RuntimeException('secret_key_path is set in config.php, but the key is still at ' . storagePath('secret.key') . '. Move it to ' . $file . '.');
        }
        if (!$create) {
            throw new RuntimeException($file . ' is missing, or PHP can\'t read it.');
        }
        // A new key can't open what the old one locked, and would hide that it's gone
        if ((string) setting('fax_key_check', '') !== '' && faxEncryptionInUse()) {
            throw new RuntimeException($file . ' is missing, and stored faxes are encrypted with it. Put it back from a backup.');
        }
        if (!function_exists('sodium_crypto_secretbox')) {
            throw new RuntimeException('PHP\'s sodium extension is needed to store passwords.');
        }
        if (!@file_put_contents($file, sodium_bin2hex(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)), LOCK_EX)) {
            throw new RuntimeException($file . ' couldn\'t be made. PHP must be able to write there the first time.');
        }
        @chmod($file, 0600);
    }
    $text = trim((string) file_get_contents($file));
    $key = ctype_xdigit($text) && strlen($text) % 2 === 0 ? sodium_hex2bin($text) : '';
    if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException($file . ' is damaged. Put it back from a backup.');
    }
    return $key;
}

function encryptSecret(string $plain): string
{
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'enc:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, secretKey(true)));
}

/** Null when it can't be decrypted (the key file was lost or replaced) */
function decryptSecret(string $stored): ?string
{
    try {
        $raw = base64_decode(substr($stored, 4), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            secretKey()
        );
        return $plain === false ? null : $plain;
    } catch (Throwable) {
        return null;
    }
}

// ---------------------------------------------------------------- saving a tab

/**
 * Checks and saves the posted fields of one tab, and its uploaded pictures ($files).
 * Returns [errors by key, changed keys]. Nothing is saved when there are errors.
 */
function saveSettingsTab(string $tab, array $post, array $files = []): array
{
    $fields = settingsSchema()[$tab]['fields'] ?? [];
    $errors = [];
    $values = [];
    $pictures = []; // new ones, written once everything else is fine too

    foreach ($fields as $key => $f) {
        $name = str_replace('.', '__', $key);
        $raw = $post[$name] ?? null;
        $raw = is_string($raw) ? trim($raw) : $raw;
        $label = $f['label'];

        switch ($f['type']) {
            case 'secret':
                if ($raw === null || $raw === '') {
                    continue 2; // blank keeps what's saved
                }
                $values[$key] = (string) $raw;
                break;
            case 'bool':
                $values[$key] = ($raw ?? '') === '1';
                break;
            case 'int':
                if ($raw === '' || $raw === null || !preg_match('/^\d+$/', (string) $raw) || (int) $raw < $f['min'] || (int) $raw > $f['max']) {
                    $errors[$key] = $label . ' must be a whole number from ' . $f['min'] . ' to ' . $f['max'] . '.';
                    continue 2;
                }
                $values[$key] = (int) $raw;
                break;
            case 'select':
                if (!array_key_exists((string) $raw, $f['options'])) {
                    $errors[$key] = 'Choose a ' . strtolower($label) . '.';
                    continue 2;
                }
                $values[$key] = (string) $raw;
                break;
            case 'email':
                if ((string) $raw !== '' && !filter_var($raw, FILTER_VALIDATE_EMAIL)) {
                    $errors[$key] = $label . ' isn\'t a valid email address.';
                    continue 2;
                }
                $values[$key] = (string) $raw;
                break;
            case 'url':
                $raw = rtrim((string) $raw, '/');
                if ($raw !== '' && (!filter_var($raw, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $raw))) {
                    $errors[$key] = $label . ' must start with https:// (or http://).';
                    continue 2;
                }
                $values[$key] = $raw;
                break;
            case 'color':
                $raw = '#' . ltrim(strtolower((string) $raw), '#');
                if (!preg_match('/^#[0-9a-f]{6}$/', $raw)) {
                    $errors[$key] = $label . ' must be six digits or letters from a to f, like ' . BRAND_COLOR . '.';
                    continue 2;
                }
                $values[$key] = $raw;
                break;
            case 'image':
                if (($files[$name]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    try {
                        $pictures[$key] = openBrandUpload($files[$name]);
                    } catch (RuntimeException $e) {
                        $errors[$key] = $e->getMessage();
                    }
                } elseif (($post[$name . '_remove'] ?? '') === '1') {
                    $values[$key] = '';
                }
                continue 2;
            case 'iplist':
                $list = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $raw))));
                foreach ($list as $entry) {
                    [$ip, $bits] = str_contains($entry, '/') ? explode('/', $entry, 2) : [$entry, null];
                    $max = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : 32;
                    if (!filter_var($ip, FILTER_VALIDATE_IP) || ($bits !== null && (!ctype_digit($bits) || (int) $bits > $max))) {
                        $errors[$key] = '"' . $entry . '" isn\'t an IP address or range.';
                        continue 3;
                    }
                }
                $values[$key] = $list;
                break;
            default: // text, textarea
                $values[$key] = mb_substr((string) $raw, 0, $f['max'] ?? 1000);
        }

        if (!empty($f['required']) && ($values[$key] === '' || $values[$key] === null)) {
            $errors[$key] = $label . ' is required.';
        }
    }

    if ($errors) {
        return [$errors, []];
    }

    foreach ($pictures as $key => $img) {
        try {
            $values[$key] = $key === 'brand_logo' ? saveBrandLogo($img) : saveBrandIcon($img);
        } catch (RuntimeException $e) {
            return [[$key => $fields[$key]['label'] . ' couldn\'t be saved: ' . $e->getMessage()], []];
        }
    }

    // Only what actually changed is saved, so untouched fields keep following config.php
    $changed = [];
    foreach ($values as $key => $value) {
        if (config($key) === $value) {
            continue;
        }
        try {
            $stored = $fields[$key]['type'] === 'secret' ? encryptSecret($value) : $value;
        } catch (RuntimeException $e) {
            return [[$key => $fields[$key]['label'] . ' couldn\'t be saved: ' . $e->getMessage()], $changed];
        }
        setSetting('cfg.' . $key, json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        configSet($key, $value);
        $changed[] = $fields[$key]['label'];
    }
    if ($tab === 'look' && $changed) {
        foreach (['logo', 'icon'] as $picture) {
            if (($values['brand_' . $picture] ?? null) === '') {
                removeBrandPicture($picture);
            }
        }
        makeBrandIcons();
    }
    return [[], $changed];
}
