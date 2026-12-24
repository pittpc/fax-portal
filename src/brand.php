<?php
/*
 * The MSP's own look: a color, a logo for the top bar and the sign-in page, and a square icon for browser tabs and
 * home screens (Admin > Settings > Logo and color).
 *
 * Uploaded pictures are redrawn before they're kept, in storage/branding/, so nothing hidden in a file is ever served.
 * The icons are made when the settings are saved. public/brand.php serves them, and the standard ones when there are none.
 */

const BRAND_COLOR = '#1e3a5f';
const BRAND_ICONS = ['icon-48', 'icon-192', 'icon-512', 'maskable-512', 'apple-touch-icon'];
const BRAND_MAX_BYTES = 2 * 1048576;
const BRAND_MAX_SIDE = 3000;

// ---------------------------------------------------------------- colors

function brandColor(): string
{
    $color = strtolower((string) config('brand_color'));
    return preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : BRAND_COLOR;
}

/** @return array{int, int, int} */
function hexToRgb(string $hex): array
{
    return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
}

/** $hex with some of another color in it: 0 is $hex, 1 is the other one */
function mixColors(string $hex, string $with, float $share): string
{
    $a = hexToRgb($hex);
    $b = hexToRgb($with);
    return '#' . implode('', array_map(fn ($i) => sprintf('%02x', (int) round($a[$i] + ($b[$i] - $a[$i]) * $share)), [0, 1, 2]));
}

/** How well two colors can be told apart, from 1 to 21 (WCAG). Text needs 4.5. */
function colorContrast(string $a, string $b): float
{
    $light = function (string $hex): float {
        [$r, $g, $b] = array_map(fn ($c) => ($c /= 255) <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4, hexToRgb($hex));
        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    };
    $x = $light($a);
    $y = $light($b);
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}

/** Text on the brand color: white, unless dark is easier to read */
function onBrand(): string
{
    $color = brandColor();
    return colorContrast($color, '#ffffff') >= min(4.5, colorContrast($color, '#111827')) ? '#ffffff' : '#111827';
}

/** The brand color for text and lines on white, darkened when it's too light to see there */
function brandInk(): string
{
    $ink = brandColor();
    while (colorContrast($ink, '#ffffff') < 4.5) {
        $ink = mixColors($ink, '#000000', 0.08);
    }
    return $ink;
}

/** A white bar shows a colored logo as it is */
function whiteBar(): bool
{
    return config('brand_bar') === 'white';
}

/** Is the top bar dark, with light text on it? */
function darkBar(): bool
{
    return !whiteBar() && onBrand() === '#ffffff';
}

/** For the page head. app.css has the standard color, so there's nothing to add for that one. */
function brandStyle(): string
{
    $color = brandColor();
    if ($color === BRAND_COLOR) {
        return '';
    }
    $dark = onBrand() === '#ffffff' ? '#000000' : '#ffffff';
    return '<style>:root{'
        . '--app-brand:' . $color
        . ';--app-brand-rgb:' . implode(',', hexToRgb($color))
        . ';--app-brand-hover:' . mixColors($color, $dark, .15)
        . ';--app-brand-active:' . mixColors($color, $dark, .25)
        . ';--app-brand-end:' . mixColors($color, '#ffffff', .12)
        . ';--app-on-brand:' . onBrand()
        . ';--app-brand-ink:' . brandInk()
        . ';--app-nav-fade:.82' // the other links in the bar, easier to read on colors that aren't as dark
        . "}</style>\n";
}

// ---------------------------------------------------------------- pictures

function brandPath(string $name): string
{
    return storagePath('branding/' . $name . '.png');
}

/** The logo's address, or null when there's none (or its file is gone) */
function brandLogoUrl(): ?string
{
    $version = (string) config('brand_logo');
    return $version !== '' && is_file(brandPath('logo')) ? url('brand.php', ['f' => 'logo', 'v' => $version]) : null;
}

function brandIconUrl(string $name): string
{
    $version = (string) config('brand_icons');
    return $version !== '' && is_file(brandPath($name)) ? url('brand.php', ['f' => $name, 'v' => $version]) : asset('icons/' . $name . '.png');
}

/** What stands for the portal in the top bar: the logo, or its name */
function brandMark(): string
{
    $logo = brandLogoUrl();
    return $logo !== null
        ? '<img class="brand-logo" src="' . e($logo) . '" alt="' . e(config('app_name')) . '">'
        : '<i class="bi bi-printer me-3"></i>' . e(config('app_name'));
}

/** Opens an uploaded picture. Throws with what's wrong with it. */
function openBrandUpload(array $file): GdImage
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > BRAND_MAX_BYTES) {
        throw new RuntimeException('That picture is too big. It can be up to ' . humanBytes(BRAND_MAX_BYTES) . '.');
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('The picture didn\'t arrive. Try again.');
    }
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
        throw new RuntimeException('Use a PNG or JPEG picture.');
    }
    if ($info[0] > BRAND_MAX_SIDE || $info[1] > BRAND_MAX_SIDE) {
        throw new RuntimeException('That picture is ' . $info[0] . ' by ' . $info[1] . ' pixels. It can be up to ' . BRAND_MAX_SIDE . ' on a side.');
    }
    $img = $info[2] === IMAGETYPE_PNG ? @imagecreatefrompng($file['tmp_name']) : @imagecreatefromjpeg($file['tmp_name']);
    if (!$img) {
        throw new RuntimeException('That picture can\'t be read. Save it again as a PNG and try that.');
    }
    return $img;
}

/** An empty, see-through picture */
function brandCanvas(int $width, int $height): GdImage
{
    $img = imagecreatetruecolor($width, $height);
    imagealphablending($img, false);
    imagefill($img, 0, 0, imagecolorallocatealpha($img, 255, 255, 255, 127));
    imagesavealpha($img, true);
    return $img;
}

/** The logo keeps its shape and gets no bigger than it's ever shown (on sharp screens) */
function saveBrandLogo(GdImage $img): string
{
    $scale = min(1, 640 / imagesx($img), 160 / imagesy($img));
    $w = max(1, (int) round(imagesx($img) * $scale));
    $h = max(1, (int) round(imagesy($img) * $scale));
    $out = brandCanvas($w, $h);
    imagecopyresampled($out, $img, 0, 0, 0, 0, $w, $h, imagesx($img), imagesy($img));
    return writeBrandPicture('logo', $out);
}

/** The square icon, in the middle of a see-through square when it isn't one */
function saveBrandIcon(GdImage $img): string
{
    $out = brandCanvas(512, 512);
    placeInSquare($out, $img, 512, 512);
    return writeBrandPicture('icon', $out);
}

/** Draws $img in the middle of the square $on, no more than $fit pixels on a side */
function placeInSquare(GdImage $on, GdImage $img, int $size, int $fit): void
{
    $scale = min($fit / imagesx($img), $fit / imagesy($img));
    $w = (int) round(imagesx($img) * $scale);
    $h = (int) round(imagesy($img) * $scale);
    imagecopyresampled($on, $img, intdiv($size - $w, 2), intdiv($size - $h, 2), 0, 0, $w, $h, imagesx($img), imagesy($img));
}

/** Returns a short fingerprint of what was written, for its address */
function writeBrandPicture(string $name, GdImage $img): string
{
    $path = brandPath($name);
    if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0770, true)) {
        throw new RuntimeException(dirname($path) . ' couldn\'t be made. PHP has to be able to write there.');
    }
    // Written next to it and then swapped, so nobody gets half a picture
    $tmp = $path . '.new';
    if (!@imagepng($img, $tmp, 9) || !@rename($tmp, $path)) {
        throw new RuntimeException($path . ' couldn\'t be written.');
    }
    @chmod($path, 0640);
    return substr((string) hash_file('sha256', $path), 0, 12);
}

function removeBrandPicture(string $name): void
{
    @unlink(brandPath($name));
}

/**
 * Makes the tab and home screen icons: from the square icon, or the standard printer on the brand color. Nothing to make
 * when neither was changed. Call after saving either one.
 */
function makeBrandIcons(): void
{
    $own = config('brand_icon') !== '' && is_file(brandPath('icon')) ? imagecreatefrompng(brandPath('icon')) : null;
    if (!$own && brandColor() === BRAND_COLOR) {
        array_map('removeBrandPicture', BRAND_ICONS);
        setBrandVersion('');
        return;
    }
    $versions = '';
    foreach (BRAND_ICONS as $name) {
        $size = $name === 'apple-touch-icon' ? 180 : (int) substr($name, strrpos($name, '-') + 1);
        // Phones cut these two to their own shape, so they fill the square and keep the picture away from the edges
        $full = in_array($name, ['maskable-512', 'apple-touch-icon'], true);
        $versions .= writeBrandPicture($name, $own ? brandIconFromPicture($own, $size, $full) : brandIconFromColor($size, $full));
    }
    setBrandVersion(substr(sha1($versions), 0, 12));
}

function setBrandVersion(string $version): void
{
    setSetting('cfg.brand_icons', json_encode($version));
    configSet('brand_icons', $version);
}

function brandIconFromPicture(GdImage $own, int $size, bool $full): GdImage
{
    $out = brandCanvas($size, $size);
    if ($full) {
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
    }
    imagealphablending($out, true);
    placeInSquare($out, $own, $size, $full ? (int) round($size * .72) : $size);
    imagesavealpha($out, true);
    return $out;
}

function brandIconFromColor(int $size, bool $full): GdImage
{
    // Drawn four times as big and then made smaller, so the corners come out smooth
    $big = $size * 4;
    $shape = brandCanvas($big, $big);
    $fill = imagecolorallocate($shape, ...hexToRgb(brandColor()));
    if ($full) {
        imagefill($shape, 0, 0, $fill);
    } else {
        $r = (int) round($big * .2);
        imagefilledrectangle($shape, $r, 0, $big - $r - 1, $big - 1, $fill);
        imagefilledrectangle($shape, 0, $r, $big - 1, $big - $r - 1, $fill);
        foreach ([[$r, $r], [$big - $r - 1, $r], [$r, $big - $r - 1], [$big - $r - 1, $big - $r - 1]] as [$x, $y]) {
            imagefilledellipse($shape, $x, $y, $r * 2, $r * 2, $fill);
        }
    }
    $out = brandCanvas($size, $size);
    imagecopyresampled($out, $shape, 0, 0, 0, 0, $size, $size, $big, $big);

    $printer = imagecreatefrompng(APP_ROOT . '/public/assets/icons/printer.png'); // white, on nothing
    if (onBrand() !== '#ffffff') {
        [$r, $g, $b] = hexToRgb(onBrand());
        imagefilter($printer, IMG_FILTER_COLORIZE, $r - 255, $g - 255, $b - 255);
    }
    imagealphablending($out, true);
    placeInSquare($out, $printer, $size, (int) round($size * ($full ? .46 : .57)));
    imagesavealpha($out, true);
    return $out;
}
