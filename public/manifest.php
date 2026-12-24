<?php
/*
 * Tells phones and computers how the portal looks as an app on the home screen: its name, colors and icons.
 */
define('NO_SESSION', true);
require dirname(__DIR__) . '/src/bootstrap.php';

header('Content-Type: application/manifest+json');
header('Cache-Control: public, max-age=3600');

$icon = fn (string $name, string $size, string $purpose) => ['src' => brandIconUrl($name), 'sizes' => $size, 'type' => 'image/png', 'purpose' => $purpose];
echo json_encode([
    'id' => '/',
    'name' => (string) config('app_name'),
    'short_name' => (string) config('app_name'),
    'start_url' => '/',
    'scope' => '/',
    'display' => 'standalone',
    'background_color' => '#f4f6f9',
    'theme_color' => whiteBar() ? '#ffffff' : brandColor(),
    'icons' => [
        $icon('icon-192', '192x192', 'any'),
        $icon('icon-512', '512x512', 'any'),
        $icon('maskable-512', '512x512', 'maskable'),
    ],
    'shortcuts' => [
        ['name' => 'Send a fax', 'url' => '/send.php'],
        ['name' => 'Received faxes', 'url' => '/inbox.php'],
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
