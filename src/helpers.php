<?php
/*
 * Small shared helpers: config, escaping, links, flash messages, CSRF,
 * phone numbers, dates, settings, audit log, lists.
 */

function config(string $key, mixed $default = null): mixed
{
    $value = $GLOBALS['APP_CONFIG'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Link inside the app (the public/ folder is the web root) */
function url(string $path = '', array $query = []): string
{
    $u = '/' . ltrim($path, '/');
    if ($query) {
        $u .= '?' . http_build_query($query);
    }
    return $u;
}

/**
 * Link to a file in public/assets with its last-changed time attached (?v=...).
 * Hestia's nginx tells browsers to keep CSS and JS for years ("expires max"), so without this an
 * updated app.js would never reach anyone. A changed file gets a new address and is fetched again.
 */
function asset(string $path): string
{
    $path = ltrim($path, '/');
    $file = APP_ROOT . '/public/assets/' . $path;
    return '/assets/' . $path . '?v=' . (is_file($file) ? filemtime($file) : '0');
}

/** Full link for emails */
function absUrl(string $path = '', array $query = []): string
{
    return rtrim((string) config('base_url'), '/') . url($path, $query);
}

function redirect(string $location): never
{
    header('Location: ' . $location);
    exit;
}

/** Only allow redirects back into this app */
function safeNext(?string $next, string $fallback = '/'): string
{
    if ($next && str_starts_with($next, '/') && !str_starts_with($next, '//') && !str_contains($next, '\\')) {
        return $next;
    }
    return $fallback;
}

function sendSecurityHeaders(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: frame-ancestors 'self'");
    header('Referrer-Policy: same-origin');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000'); // browsers that have been here only come back over https
    }
    // Keep every page (and fax PDF) out of search engines
    header('X-Robots-Tag: noindex, nofollow, noarchive');
}

function startSession(): void
{
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('pittpcfax'); // an old name; changing it would sign everyone out
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    if (isset($_SESSION['user_id'], $_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > idleSeconds()) {
        try {
            audit('sign_out', 'After being idle for ' . (int) (idleSeconds() / 60) . ' minutes', null, $_SESSION['client_id'] ?? null);
        } catch (PDOException) {
            // Between updating the code and running bin/update_db.php
        }
        $_SESSION = [];
        session_regenerate_id(true);
        flash('info', 'You were signed out after being idle. Please sign in again.');
    }
    if (!defined('IDLE_CHECK')) { // public/idle.php only asks how long is left
        $_SESSION['last_activity'] = time();
    }
}

/** How long someone may do nothing before they're signed out: the setting for everyone, or their client's when that's shorter */
function idleSeconds(): int
{
    $own = (int) ($_SESSION['idle_minutes'] ?? 0);
    $all = max(5, (int) config('session_idle_minutes', 120));
    return ($own ? min($own, $all) : $all) * 60;
}

// ---------------------------------------------------------------- flash

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function takeFlashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

// ---------------------------------------------------------------- CSRF

function csrfToken(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrfToken()) . '">';
}

function csrfCheck(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrfToken(), $sent)) {
        http_response_code(400);
        exit('Your session expired. Go back, reload the page and try again.');
    }
}

function isPost(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

function post(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function get(string $key, string $default = ''): string
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

/**
 * Proxies whose X-Forwarded-For / X-Real-IP headers are believed.
 *
 * This server itself is trusted automatically: a request arriving from the server's own address
 * (SERVER_ADDR) or from loopback was made by something running on this machine, which with Hestia is
 * the nginx in front of Apache. Nothing outside can connect from those addresses. Proxies on other
 * machines go in config trusted_proxies. Set trust_this_server to false only if other people can run
 * programs on this server.
 */
function trustedProxies(): array
{
    $trusted = array_values(array_filter((array) config('trusted_proxies', [])));
    if (config('trust_this_server', true)) {
        $trusted[] = '127.0.0.0/8';
        $trusted[] = '::1';
        $self = (string) ($_SERVER['SERVER_ADDR'] ?? '');
        if (filter_var($self, FILTER_VALIDATE_IP)) {
            $trusted[] = $self;
        }
    }
    return $trusted;
}

/**
 * The visitor's IP address.
 *
 * Behind a reverse proxy (Hestia's nginx in front of Apache), REMOTE_ADDR is the proxy. When the request
 * comes from a trusted proxy (see trustedProxies()), the visitor's address is read from X-Forwarded-For
 * (walking from the right past our own proxies, so anything a visitor puts in the header themselves is
 * ignored), then X-Real-IP. Requests from anywhere else use REMOTE_ADDR as is, so the headers can't be
 * used to fake an address.
 */
function clientIp(): string
{
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $trusted = trustedProxies();

    if ($remote === '' || !ipInList($remote, $trusted)) {
        return $remote;
    }

    $forwarded = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($forwarded !== '') {
        foreach (array_reverse(array_map('trim', explode(',', $forwarded))) as $hop) {
            if (!filter_var($hop, FILTER_VALIDATE_IP)) {
                break;
            }
            if (!ipInList($hop, $trusted)) {
                return $hop;
            }
        }
    }

    $real = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
    if (filter_var($real, FILTER_VALIDATE_IP) && !ipInList($real, $trusted)) {
        return $real;
    }

    return $remote;
}

/** True when $ip matches an entry: an exact address or a CIDR range, IPv4 or IPv6 */
function ipInList(string $ip, array $list): bool
{
    $packed = @inet_pton($ip);
    if ($packed === false) {
        return false;
    }
    foreach ($list as $entry) {
        $entry = trim((string) $entry);
        [$net, $bits] = str_contains($entry, '/') ? explode('/', $entry, 2) : [$entry, null];
        $netPacked = @inet_pton($net);
        if ($netPacked === false || strlen($netPacked) !== strlen($packed)) {
            continue;
        }
        $bits = $bits === null ? strlen($packed) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if (substr($packed, 0, $bytes) !== substr($netPacked, 0, $bytes)) {
            continue;
        }
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        if ((ord($packed[$bytes]) & $mask) === (ord($netPacked[$bytes]) & $mask)) {
            return true;
        }
    }
    return false;
}

// ---------------------------------------------------------------- phone numbers

/**
 * US/Canada numbers come back as 10 digits. Anything else comes back as its digits
 * (or '' when there are none), so it can still be shown.
 */
function normalizeNumber(?string $raw): string
{
    $digits = preg_replace('/\D+/', '', (string) $raw);
    if (strlen($digits) === 11 && $digits[0] === '1') {
        return substr($digits, 1);
    }
    return $digits;
}

function isNanp(string $digits): bool
{
    return (bool) preg_match('/^[2-9]\d{2}[2-9]\d{6}$/', $digits);
}

function formatPhone(?string $digits): string
{
    $d = normalizeNumber($digits);
    if (strlen($d) === 10) {
        return '(' . substr($d, 0, 3) . ') ' . substr($d, 3, 3) . '-' . substr($d, 6);
    }
    if ($d === '') {
        return 'Unknown';
    }
    return '+' . $d;
}

/** A 10-digit number in the format Skyetel takes */
function skyetelNumber(string $digits): string
{
    return match ((string) config('skyetel.number_format', '11')) {
        '10' => $digits,
        'e164' => '+1' . $digits,
        default => '1' . $digits,
    };
}

// ---------------------------------------------------------------- dates

function fmtDate(?string $dt): string
{
    if (!$dt) {
        return '';
    }
    return date('M j, Y g:i A', strtotime($dt));
}

function fmtDateShort(?string $dt): string
{
    if (!$dt) {
        return '';
    }
    $ts = strtotime($dt);
    if (date('Y-m-d', $ts) === date('Y-m-d')) {
        return date('g:i A', $ts);
    }
    if (date('Y', $ts) === date('Y')) {
        return date('M j, g:i A', $ts);
    }
    return date('M j, Y', $ts);
}

function timeAgo(?string $dt): string
{
    if (!$dt) {
        return 'never';
    }
    $s = time() - strtotime($dt);
    if ($s < 60) {
        return 'just now';
    }
    if ($s < 3600) {
        return floor($s / 60) . ' min ago';
    }
    if ($s < 86400) {
        return floor($s / 3600) . ' hr ago';
    }
    return floor($s / 86400) . ' days ago';
}

function humanBytes(?int $bytes): string
{
    if (!$bytes) {
        return '';
    }
    if ($bytes < 1048576) {
        return round($bytes / 1024) . ' KB';
    }
    return round($bytes / 1048576, 1) . ' MB';
}

// ---------------------------------------------------------------- settings and audit log

function setting(string $key, ?string $default = null): ?string
{
    $v = val('SELECT setting_value FROM settings WHERE setting_key = ?', [$key]);
    return $v === null ? $default : (string) $v;
}

function setSetting(string $key, ?string $value): void
{
    q('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)', [$key, $value]);
}

/** Writes to the audit log. $userId: who did it, when it isn't whoever is signed in; 0 is nobody known, and $who can then say more. */
function audit(string $action, string $details = '', ?int $faxId = null, ?int $clientId = null, ?int $userId = null, ?string $who = null): void
{
    if ($userId === null && PHP_SAPI !== 'cli') {
        $userId = $_SESSION['user_id'] ?? null;
    }
    $row = [
        'log_user_id' => $userId ?: null,
        'log_user_name' => $userId ? val('SELECT user_name FROM users WHERE user_id = ?', [$userId]) : ($who !== null ? mb_substr($who, 0, 200) : null), // still there after the account is deleted
        'log_client_id' => $clientId,
        'log_fax_id' => $faxId,
        'log_action' => $action,
        'log_details' => mb_substr($details, 0, 500),
        'log_ip' => PHP_SAPI === 'cli' ? null : clientIp(),
        'log_created_at' => now(),
    ];
    // An admin using the portal as someone else: who it really was
    if (!empty($_SESSION['impersonator']) && schemaAtLeast(9)) {
        $row['log_admin_user_id'] = $_SESSION['impersonator']['user_id'];
    }
    q('INSERT INTO audit_log (' . implode(', ', array_keys($row)) . ') VALUES (' . placeholders($row) . ')', array_values($row));
}

// ---------------------------------------------------------------- lists: paging and sorting

/** Starts a CSV download. Returns where to write the rows (csvRow()). */
function csvDownload(string $name): mixed
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '.csv"');
    header('Cache-Control: private, no-store');
    return fopen('php://output', 'w');
}

/** One row. Text starting with = + - or @ would run as a formula in Excel, so it gets a ' in front. */
function csvRow(mixed $out, array $cells): void
{
    fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $cells), ',', '"', '');
}

function currentPage(): int
{
    return max(1, (int) get('page', '1'));
}

/** Current URL with some query values changed (null removes a value) */
function queryWith(array $changes): string
{
    $q = array_merge($_GET, $changes);
    $q = array_filter($q, fn ($v) => $v !== null && $v !== '');
    return strtok($_SERVER['REQUEST_URI'] ?? '/', '?') . ($q ? '?' . http_build_query($q) : '');
}

const LIST_DATE_RANGES = [
    'today' => 'Today',
    'yesterday' => 'Yesterday',
    '7d' => 'Last 7 days',
    '30d' => 'Last 30 days',
    'this_month' => 'This month',
    'last_month' => 'Last month',
    'this_year' => 'This year',
    'custom' => 'Pick dates',
];

/**
 * A list date filter as [start, end) in 'Y-m-d H:i:s' (either end may be null for open-ended),
 * or null when it doesn't filter. $from / $to are YYYY-MM-DD from date inputs, used by 'custom'.
 */
function listDateRange(string $preset, string $from = '', string $to = ''): ?array
{
    $fmt = 'Y-m-d H:i:s';
    $today = new DateTimeImmutable('today');
    $day = function (string $s): ?DateTimeImmutable {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
        return $d && $d->format('Y-m-d') === $s ? $d : null;
    };

    switch ($preset) {
        case 'today':
            return [$today->format($fmt), $today->modify('+1 day')->format($fmt)];
        case 'yesterday':
            return [$today->modify('-1 day')->format($fmt), $today->format($fmt)];
        case '7d':
            return [$today->modify('-6 days')->format($fmt), $today->modify('+1 day')->format($fmt)];
        case '30d':
            return [$today->modify('-29 days')->format($fmt), $today->modify('+1 day')->format($fmt)];
        case 'this_month':
            $first = $today->modify('first day of this month');
            return [$first->format($fmt), $first->modify('+1 month')->format($fmt)];
        case 'last_month':
            $first = $today->modify('first day of last month');
            return [$first->format($fmt), $first->modify('+1 month')->format($fmt)];
        case 'this_year':
            $first = $today->setDate((int) $today->format('Y'), 1, 1);
            return [$first->format($fmt), $first->modify('+1 year')->format($fmt)];
        case 'custom':
            $start = $day($from);
            $end = $day($to);
            if (!$start && !$end) {
                return null;
            }
            if ($start && $end && $end < $start) {
                [$start, $end] = [$end, $start];
            }
            return [$start?->format($fmt), $end?->modify('+1 day')->format($fmt)];
    }
    return null;
}

const ROWS_PER_PAGE_OPTIONS = [10, 25, 50, 100];
const ROWS_PER_PAGE_DEFAULT = 10;

/**
 * Rows per page for every list: the user's saved choice (10 until they pick another).
 * ?per_page= saves a new choice to their account and reloads the list from page 1.
 * Call before any output.
 */
function perPage(): int
{
    $user = currentUser();
    $chosen = (int) get('per_page');

    if ($user && in_array($chosen, ROWS_PER_PAGE_OPTIONS, true)) {
        if ((int) ($user['user_rows_per_page'] ?? 0) !== $chosen) {
            try {
                q('UPDATE users SET user_rows_per_page = ? WHERE user_id = ?', [$chosen, $user['user_id']]);
            } catch (PDOException) {
                // Column missing until bin/update_db.php has run; the choice just isn't kept
            }
        }
        redirect(queryWith(['per_page' => null, 'page' => null]));
    }

    return perPageSaved($user);
}

/** A user's saved rows per page, or the default */
function perPageSaved(?array $user): int
{
    $saved = (int) ($user['user_rows_per_page'] ?? ROWS_PER_PAGE_DEFAULT);
    return in_array($saved, ROWS_PER_PAGE_OPTIONS, true) ? $saved : ROWS_PER_PAGE_DEFAULT;
}

/** Bar under a list: rows-per-page picker, "1-10 of 34", and page links */
function paginationNav(int $total, int $perPage, int $page): string
{
    if ($total <= min(ROWS_PER_PAGE_OPTIONS)) {
        return '';
    }
    $pages = (int) ceil($total / $perPage);
    $from = min($total, ($page - 1) * $perPage + 1);
    $to = min($total, $page * $perPage);

    $select = '<select class="form-select form-select-sm w-auto" aria-label="Rows per page" onchange="window.location = this.value">';
    foreach (ROWS_PER_PAGE_OPTIONS as $n) {
        $select .= '<option value="' . e(queryWith(['per_page' => $n, 'page' => null])) . '"' . ($n === $perPage ? ' selected' : '') . '>' . $n . '</option>';
    }
    $select .= '</select>';

    $html = '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 small text-body-secondary">';
    $html .= '<div class="d-flex align-items-center gap-2"><span>Rows per page</span>' . $select . '<span class="ms-2">' . $from . '-' . $to . ' of ' . $total . '</span></div>';

    if ($pages > 1) {
        $html .= '<ul class="pagination pagination-sm mb-0">';
        $html .= '<li class="page-item' . ($page <= 1 ? ' disabled' : '') . '"><a class="page-link" href="' . e(queryWith(['page' => $page - 1])) . '">&laquo;</a></li>';
        $start = max(1, $page - 3);
        $end = min($pages, $page + 3);
        for ($i = $start; $i <= $end; $i++) {
            $html .= '<li class="page-item' . ($i === $page ? ' active' : '') . '"><a class="page-link" href="' . e(queryWith(['page' => $i])) . '">' . $i . '</a></li>';
        }
        $html .= '<li class="page-item' . ($page >= $pages ? ' disabled' : '') . '"><a class="page-link" href="' . e(queryWith(['page' => $page + 1])) . '">&raquo;</a></li>';
        $html .= '</ul>';
    }
    return $html . '</div>';
}

/**
 * Reads ?sort= and ?dir= against a whitelist of sort keys => SQL expressions.
 * Returns [key, 'ASC'|'DESC', sql expression].
 */
function sortParams(array $allowed, string $defaultKey, string $defaultDir = 'DESC'): array
{
    $key = get('sort', $defaultKey);
    if (!isset($allowed[$key])) {
        $key = $defaultKey;
    }
    $dir = strtoupper(get('dir', $defaultDir)) === 'ASC' ? 'ASC' : 'DESC';
    return [$key, $dir, $allowed[$key]];
}

function sortLink(string $label, string $key, string $currentKey, string $currentDir): string
{
    $dir = ($key === $currentKey && $currentDir === 'ASC') ? 'desc' : 'asc';
    $icon = '';
    if ($key === $currentKey) {
        $icon = ' <i class="bi bi-caret-' . ($currentDir === 'ASC' ? 'up' : 'down') . '-fill small"></i>';
    }
    return '<a class="text-reset text-decoration-none" href="' . e(queryWith(['sort' => $key, 'dir' => $dir, 'page' => null])) . '">' . e($label) . $icon . '</a>';
}

// ---------------------------------------------------------------- misc

/** Runs a program without a shell. Returns [exit code, stdout, stderr]. */
function runCommand(array $cmd, int $timeout = 60, ?array $env = null): array
{
    $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) {
        return [-1, '', 'Could not start ' . $cmd[0]];
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $start = time();
    while (true) {
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            return [$status['exitcode'], $out, $err];
        }
        if (time() - $start > $timeout) {
            proc_terminate($proc, 9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            return [-1, $out, 'Timed out after ' . $timeout . ' seconds'];
        }
        usleep(50000);
    }
}

function makeTempDir(string $prefix = ''): string
{
    $base = rtrim((string) config('storage_path'), '/') . '/tmp';
    if (!is_dir($base)) {
        mkdir($base, 0770, true);
    }
    $dir = $base . '/' . $prefix . bin2hex(random_bytes(8));
    mkdir($dir, 0770);
    return $dir;
}

function removeDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}
