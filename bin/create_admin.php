<?php
/*
 * Creates a PittPC global admin account (or resets an existing one's password).
 *   php bin/create_admin.php you@pittpc.com "Your Name"
 * On an existing account it also turns two-step sign-in off and removes passkeys, for an admin who lost them.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

$email = mb_strtolower(trim($argv[1] ?? ''));
$name = trim($argv[2] ?? '');

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '') {
    fwrite(STDERR, "Usage: php bin/create_admin.php email \"Full Name\"\n");
    exit(1);
}

echo 'Password (at least 10 characters): ';
system('stty -echo 2>/dev/null');
$password = trim((string) fgets(STDIN));
system('stty echo 2>/dev/null');
echo "\n";

if (mb_strlen($password) < 10) {
    fwrite(STDERR, "Password too short.\n");
    exit(1);
}

$hash = password_hash($password, PASSWORD_DEFAULT);
$existing = one('SELECT user_id FROM users WHERE user_email = ?', [$email]);

if ($existing) {
    q("UPDATE users SET user_role = 'admin', user_client_id = NULL, user_name = ?, user_password_hash = ?, user_disabled_at = NULL WHERE user_id = ?", [$name, $hash, $existing['user_id']]);
    if (schemaAtLeast(6)) {
        turnOffTwoStep((int) $existing['user_id']);
    }
    $passkeys = count(removePasskeys((int) $existing['user_id']));
    echo "Updated $email as a global admin. Two-step sign-in is off for it" . ($passkeys ? ', and its passkeys are removed' : '') . ".\n";
} else {
    q("INSERT INTO users (user_role, user_name, user_email, user_password_hash, user_created_at) VALUES ('admin', ?, ?, ?, NOW())", [$name, $email, $hash]);
    echo "Created global admin $email.\n";
}
