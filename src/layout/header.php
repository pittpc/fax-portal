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
        $b = $badge ? ' <span class="badge rounded-pill text-bg-danger ms-1">' . $badge . '</span>' : '';
        return '<li class="nav-item"><a class="nav-link' . $cls . '" href="' . e($href) . '"><i class="bi ' . $icon . ' me-1"></i>' . e($label) . $b . '</a></li>';
    };
    ?>
<!DOCTYPE html>
<html lang="en">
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
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
    <?= brandStyle() ?>
</head>
<body class="<?= $bare ? 'bare' : (!empty($user['user_compact_tables']) ? 'compact-tables' : '') ?>"<?= $user && !$bare && !isAdmin($user) && !impersonating() ? ' data-unread="' . $unread . '"' : '' ?><?= $user && !$bare ? ' data-idle="' . idleSeconds() . '"' : '' ?><?= in_array($active, ['dashboard', 'received', 'sent', 'all', 'unassigned'], true) ? ' data-keep-fresh' : '' ?>>
<?= !$bare && $user && impersonating() ? impersonationBar($user) : '' ?>
<?php if (!$bare && $user): ?>
<nav class="navbar navbar-expand-lg app-navbar<?= darkBar() ? ' navbar-dark' : '' ?><?= whiteBar() ? ' white-bar' : '' ?>">
    <div class="container-xl">
        <a class="navbar-brand fw-semibold" href="/"><?= brandMark() ?></a>
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-label="Menu">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="mainNav">
            <ul class="navbar-nav me-auto">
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
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle<?= str_starts_with($active, 'admin') ? ' active' : '' ?>" href="#" data-bs-toggle="dropdown"><i class="bi bi-gear me-1"></i>Admin</a>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="/admin/settings.php"><i class="bi bi-sliders me-2"></i>Settings</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="/admin/clients.php"><i class="bi bi-building me-2"></i>Clients</a></li>
                            <li><a class="dropdown-item" href="/admin/numbers.php"><i class="bi bi-telephone me-2"></i>Fax numbers</a></li>
                            <li><a class="dropdown-item" href="/admin/users.php"><i class="bi bi-people me-2"></i>Users</a></li>
                            <li><a class="dropdown-item" href="/contacts.php"><i class="bi bi-person-rolodex me-2"></i>Contacts</a></li>
                            <li><a class="dropdown-item" href="/links.php"><i class="bi bi-link-45deg me-2"></i>Secure links</a></li>
                            <li><a class="dropdown-item" href="/admin/usage.php"><i class="bi bi-bar-chart me-2"></i>Usage</a></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="/admin/system.php"><i class="bi bi-activity me-2"></i>System status</a></li>
                            <li><a class="dropdown-item" href="/admin/audit.php"><i class="bi bi-journal-text me-2"></i>Audit log</a></li>
                        </ul>
                    </li>
                <?php endif; ?>
            </ul>
            <a class="btn btn-<?= darkBar() ? 'light' : (whiteBar() ? 'primary' : 'dark') ?> btn-sm me-lg-3 my-2 my-lg-0" href="/send.php"><i class="bi bi-plus-lg me-1"></i>Send a fax</a>
            <ul class="navbar-nav">
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle" href="#" data-bs-toggle="dropdown">
                        <i class="bi bi-person-circle me-1"></i><?= e($user['user_name']) ?>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><span class="dropdown-item-text small text-body-secondary"><?= e($user['client_name'] ?: config('company_name') . ' global admin') ?></span></li>
                        <li><a class="dropdown-item" href="/account.php"><i class="bi bi-person me-2"></i>My account</a></li>
                        <?php if (!isAdmin($user)): ?>
                            <?php if (linkRule($user) !== LINKS_OFF): ?>
                                <li><a class="dropdown-item" href="/links.php"><i class="bi bi-link-45deg me-2"></i>Secure links</a></li>
                            <?php endif; ?>
                            <li><a class="dropdown-item" href="/activity.php"><i class="bi bi-journal-text me-2"></i><?= isClientAdmin($user) ? 'Activity' : 'My activity' ?></a></li>
                        <?php endif; ?>
                        <?php if (isAdmin($user) || isClientAdmin($user)): ?>
                            <li><a class="dropdown-item" href="<?= isAdmin($user) ? '/admin/users.php' : '/users.php' ?>?invite=1"><i class="bi bi-person-plus me-2"></i>Invite user</a></li>
                        <?php endif; ?>
                        <li><a class="dropdown-item" href="/help.php"><i class="bi bi-question-circle me-2"></i>Help with faxes</a></li>
                        <li>
                            <form method="post" action="/logout.php">
                                <?= csrfField() ?>
                                <button class="dropdown-item" type="submit"><i class="bi bi-box-arrow-right me-2"></i>Sign out</button>
                            </form>
                        </li>
                    </ul>
                </li>
            </ul>
        </div>
    </div>
</nav>
<?php endif; ?>
<main class="<?= $bare ? '' : 'container-xl py-4' ?>">
<?php
    if (!$bare) {
        renderFlashes();
    }
}

function renderFlashes(): void
{
    foreach (takeFlashes() as $f) {
        $type = $f['type'] === 'error' ? 'danger' : $f['type'];
        echo '<div class="alert alert-' . e($type) . ' alert-dismissible fade show" role="alert">' . e($f['message'])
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
    return '<button class="btn btn-outline-secondary' . ($whenTyped ? ' d-none' : '') . '" type="button" data-show-password="' . e($target) . '"'
        . ($whenTyped ? ' data-when-typed' : '') . ' title="Show" aria-label="Show password"><i class="bi bi-eye"></i></button>';
}

function pageFooter(): void
{
    ?>
</main>
<script src="<?= e(asset('vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset('app.js')) ?>"></script>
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
        <div class="card-body p-4">
            <div class="text-center mb-4">
                <?php if (brandLogoUrl() !== null): ?>
                    <h1 class="auth-mark<?= whiteBar() ? '' : ' in-color' ?>"><?= brandMark() ?></h1>
                <?php else: ?>
                    <div class="auth-logo"><i class="bi bi-printer"></i></div>
                    <h1 class="h4 mb-0"><?= e(config('app_name')) ?></h1>
                <?php endif; ?>
                <div class="text-body-secondary small"><?= e($title) ?></div>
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
        <div class="text-center small text-body-secondary mt-3">Need help? <?= e(implode(' · ', $support)) ?></div>
    <?php endif; ?>
</div>
<?php
    pageFooter();
}
