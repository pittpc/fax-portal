<?php
/*
 * Page frame. pageHeader('Title', 'nav-key') ... pageFooter()
 * Pass $bare = true for the signed-out pages.
 */

function pageHeader(string $title, string $active = '', bool $bare = false): void
{
    $user = currentUser();
    $app = config('app_name');

    $unread = 0;
    $unassigned = 0;
    if ($user && !$bare) {
        [$scope, $params] = faxScope($user);
        $unread = (int) val(
            "SELECT COUNT(*) FROM faxes f WHERE f.fax_direction = 'in' AND f.fax_status = 'received' AND f.fax_read_at IS NULL
               AND f.fax_deleted_at IS NULL AND f.fax_junk = 0 AND f.fax_client_id IS NOT NULL AND $scope",
            $params
        );
        if (isAdmin($user)) {
            $unassigned = (int) val('SELECT COUNT(*) FROM faxes WHERE fax_client_id IS NULL AND fax_deleted_at IS NULL AND fax_junk = 0');
        }
    }

    $nav = function (string $key, string $href, string $icon, string $label, int $badge = 0) use ($active) {
        $cls = $key === $active ? ' active' : '';
        $b = $badge ? ' <span class="badge theme-danger">' . $badge . '</span>' : '';
        return '<li class="nav-item"><a class="nav-link' . $cls . '" href="' . e($href) . '"><i class="bi ' . $icon . '"></i>' . e($label) . $b . '</a></li>';
    };
    ?>
<!DOCTYPE html>
<html lang="en" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive">
    <title><?= e($title) ?> - <?= e($app) ?></title>
    <meta name="theme-color" content="<?= whiteBar() ? '#ffffff' : e(brandColor()) ?>">
    <link rel="icon" type="image/png" href="<?= e(brandIconUrl('icon-48')) ?>">
    <link rel="apple-touch-icon" href="<?= e(brandIconUrl('apple-touch-icon')) ?>">
    <link rel="manifest" href="/manifest.php">
    <meta name="apple-mobile-web-app-title" content="<?= e($app) ?>">
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap-6.0.0-alpha.2/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('older-browsers.css')) ?>">
    <?= brandStyle() ?>
</head>
<body class="<?= $bare ? 'bare' : (!empty($user['user_compact_tables']) ? 'compact-tables' : '') ?>"<?= $user && !$bare && !isAdmin($user) && !impersonating() ? ' data-unread="' . $unread . '"' : '' ?><?= $user && !$bare ? ' data-idle="' . idleSeconds() . '"' : '' ?><?= in_array($active, ['dashboard', 'received', 'sent', 'all', 'unassigned'], true) ? ' data-keep-fresh' : '' ?>>
<?= !$bare && $user && impersonating() ? impersonationBar($user) : '' ?>
<?php if (!$bare && $user): ?>
<nav class="navbar lg:navbar-expand app-navbar<?= whiteBar() ? ' white-bar' : '' ?>" data-bs-theme="<?= darkBar() ? 'dark' : 'light' ?>">
    <div class="xl:container">
        <a class="navbar-brand fw-semibold" href="/"><?= brandMark() ?></a>
        <button class="btn-icon navbar-toggler" type="button" data-bs-toggle="drawer" data-bs-target="#mainNav" aria-controls="mainNav" aria-label="Menu">
            <span class="navbar-toggler-icon" aria-hidden="true"></span>
        </button>
        <dialog class="drawer drawer-end" id="mainNav" aria-label="Menu">
            <div class="drawer-header">
                <div class="fw-semibold"><?= brandMark() ?></div>
                <button type="button" class="btn-close" data-bs-dismiss="drawer" aria-label="Close"></button>
            </div>
            <div class="drawer-body">
            <ul class="nav navbar-nav me-auto">
                <?= $nav('dashboard', '/', 'bi-speedometer2', 'Dashboard') ?>
                <?= $nav('received', '/inbox.php', 'bi-inbox', 'Received', $unread) ?>
                <?= $nav('sent', '/inbox.php?box=sent', 'bi-send', 'Sent') ?>
                <?= $nav('all', '/inbox.php?box=all', 'bi-files', 'All') ?>
                <?php if (!isAdmin($user)): ?>
                    <?= $nav('contacts', '/contacts.php', 'bi-person-rolodex', 'Contacts') ?>
                    <?= isClientAdmin($user) ? $nav('users', '/users.php', 'bi-people', 'Users') : '' ?>
                <?php endif; ?>
                <?php if (isAdmin($user)): ?>
                    <?php if ($unassigned): ?>
                        <?= $nav('unassigned', '/inbox.php?box=unassigned', 'bi-question-circle', 'Unassigned', $unassigned) ?>
                    <?php endif; ?>
                    <li class="nav-item">
                        <a class="nav-link menu-caret<?= str_starts_with($active, 'admin') ? ' active' : '' ?>" href="#" data-bs-toggle="menu"><i class="bi bi-gear"></i>Admin</a>
                        <div class="menu" data-bs-theme="light">
                            <a class="menu-item" href="/admin/settings.php"><i class="bi bi-sliders"></i>Settings</a>
                            <hr class="menu-divider">
                            <a class="menu-item" href="/admin/clients.php"><i class="bi bi-building"></i>Clients</a>
                            <a class="menu-item" href="/admin/numbers.php"><i class="bi bi-telephone"></i>Fax numbers</a>
                            <a class="menu-item" href="/admin/users.php"><i class="bi bi-people"></i>Users</a>
                            <a class="menu-item" href="/contacts.php"><i class="bi bi-person-rolodex"></i>Contacts</a>
                            <a class="menu-item" href="/links.php"><i class="bi bi-link-45deg"></i>Secure links</a>
                            <a class="menu-item" href="/admin/usage.php"><i class="bi bi-bar-chart"></i>Usage</a>
                            <hr class="menu-divider">
                            <a class="menu-item" href="/admin/system.php"><i class="bi bi-activity"></i>System status</a>
                            <a class="menu-item" href="/admin/audit.php"><i class="bi bi-journal-text"></i>Audit log</a>
                        </div>
                    </li>
                <?php endif; ?>
            </ul>
            <a class="btn btn-solid theme-<?= whiteBar() ? 'primary' : 'inverse' ?> btn-sm lg:me-5 my-3 lg:my-0" href="/send.php"><i class="bi bi-plus-lg"></i>Send a fax</a>
            <ul class="nav navbar-nav">
                <li class="nav-item">
                    <a class="nav-link menu-caret" href="#" data-bs-toggle="menu" data-bs-placement="bottom-end">
                        <i class="bi bi-person-circle"></i><?= e($user['user_name']) ?>
                    </a>
                    <div class="menu" data-bs-theme="light">
                        <span class="menu-text small fg-secondary"><?= e($user['client_name'] ?: config('company_name') . ' global admin') ?></span>
                        <a class="menu-item" href="/account.php"><i class="bi bi-person"></i>My account</a>
                        <?php if (!isAdmin($user)): ?>
                            <?php if (linkRule($user) !== LINKS_OFF): ?>
                                <a class="menu-item" href="/links.php"><i class="bi bi-link-45deg"></i>Secure links</a>
                            <?php endif; ?>
                            <a class="menu-item" href="/activity.php"><i class="bi bi-journal-text"></i><?= isClientAdmin($user) ? 'Activity' : 'My activity' ?></a>
                        <?php endif; ?>
                        <?php if (isAdmin($user) || isClientAdmin($user)): ?>
                            <a class="menu-item" href="<?= isAdmin($user) ? '/admin/users.php' : '/users.php' ?>?invite=1"><i class="bi bi-person-plus"></i>Invite user</a>
                        <?php endif; ?>
                        <a class="menu-item" href="/help.php"><i class="bi bi-question-circle"></i>Help with faxes</a>
                        <form method="post" action="/logout.php">
                            <?= csrfField() ?>
                            <button class="menu-item" type="submit"><i class="bi bi-box-arrow-right"></i>Sign out</button>
                        </form>
                    </div>
                </li>
            </ul>
            </div>
        </dialog>
    </div>
</nav>
<?php endif; ?>
<main class="<?= $bare ? '' : 'xl:container py-7' ?>">
<?php
    if (!$bare) {
        renderFlashes();
    }
}

function renderFlashes(): void
{
    foreach (takeFlashes() as $f) {
        $type = $f['type'] === 'error' ? 'danger' : $f['type'];
        echo '<div class="alert theme-' . e($type) . ' d-flex justify-content-between" role="alert"><div>' . e($f['message']) . '</div>'
            . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>';
    }
}

/**
 * Six boxes for a 6-digit code. It's one real text box underneath, so pasting, password managers and phones that
 * offer the code from a message all work. The page arrives with the boxes already in place, so nothing jumps while it
 * loads; app.js puts the digits in them and sends the form once all six are in. Without JavaScript it's the plain box.
 * $wrong: the last one was refused, so they start out red.
 */
function codeBoxes(bool $autofocus = true, bool $wrong = false): string
{
    return '<div class="code-boxes on' . ($wrong ? ' wrong' : '') . '" data-code-boxes>'
        . '<input class="form-control two-step-code" type="text" inputmode="numeric" id="code" name="code" autocomplete="one-time-code" aria-label="6-digit code" required' . ($autofocus ? ' autofocus' : '') . '>'
        . '<div class="code-cells" aria-hidden="true"><span' . ($autofocus ? ' class="active"' : '') . '></span>' . str_repeat('<span></span>', 5) . '</div></div>'
        . '<noscript><style>.code-boxes.on .code-cells{display:none}.code-boxes.on input{position:static;height:auto;padding:.375rem .75rem;opacity:1}</style></noscript>';
}

/**
 * The eye button after a password box. $whenTyped: only shown once something is typed, for saved passwords,
 * which never leave the server, so there's nothing to show until a new one is entered.
 */
function showPasswordButton(string $target, bool $whenTyped = false): string
{
    return '<button class="btn btn-outline theme-secondary' . ($whenTyped ? ' d-none' : '') . '" type="button" data-show-password="' . e($target) . '"'
        . ($whenTyped ? ' data-when-typed' : '') . ' title="Show" aria-label="Show password"><i class="bi bi-eye"></i></button>';
}

function pageFooter(): void
{
    ?>
</main>
<script type="module" src="<?= e(asset('app.js')) ?>"></script>
</body>
</html>
<?php
}

/** Centered card for sign-in, reset and similar pages */
function authCardStart(string $title): void
{
    pageHeader($title, '', true);
    ?>
<div class="auth-wrap">
    <div class="auth-card card shadow-sm">
        <div class="card-body p-7">
            <div class="text-center mb-7">
                <?php if (brandLogoUrl() !== null): ?>
                    <h1 class="auth-mark<?= whiteBar() ? '' : ' in-color' ?>"><?= brandMark() ?></h1>
                <?php else: ?>
                    <div class="auth-logo"><i class="bi bi-printer"></i></div>
                    <h1 class="h4 mb-0"><?= e(config('app_name')) ?></h1>
                <?php endif; ?>
                <div class="fg-secondary small"><?= e($title) ?></div>
            </div>
<?php
    renderFlashes();
}

function authCardEnd(): void
{
    $support = array_filter([config('support_email'), config('support_phone')]);
    ?>
        </div>
    </div>
    <?php if ($support): ?>
        <div class="text-center small fg-secondary mt-5">Need help? <?= e(implode(' · ', $support)) ?></div>
    <?php endif; ?>
</div>
<?php
    pageFooter();
}
