<?php
/*
 * The MSP's logo and icons, for anyone: they're on the sign-in page. The standard icon when there's none of their own.
 */
define('NO_SESSION', true);
require dirname(__DIR__) . '/src/bootstrap.php';

$name = get('f');
if ($name !== 'logo' && !in_array($name, BRAND_ICONS, true)) {
    http_response_code(404);
    exit;
}
$path = config($name === 'logo' ? 'brand_logo' : 'brand_icons') ? brandPath($name) : '';
if (!is_file($path)) {
    $path = __DIR__ . '/assets/icons/' . $name . '.png';
    if (!is_file($path)) {
        http_response_code(404);
        exit;
    }
}
header('Content-Type: image/png');
header('Content-Length: ' . filesize($path));
// With ?v= the address changes along with the picture, so browsers can keep it
header('Cache-Control: public, max-age=' . (get('v') !== '' ? 31536000 . ', immutable' : 3600));
readfile($path);
