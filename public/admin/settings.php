<?php
/*
 * Admin: settings. One tab per area, each saved on its own; ?tab= keeps your place.
 * What's on each tab, and how it's checked and stored, is in src/settings.php.
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

$me = requireAdmin();
$schema = settingsSchema();
$tab = get('tab') ?: post('tab');
if (!isset($schema[$tab])) {
    $tab = 'general';
}
$errors = [];
$old = null;

if (isPost()) {
    csrfCheck();
    $action = post('action', 'save');

    if ($action === 'save') {
        try {
            [$errors, $changed] = saveSettingsTab($tab, $_POST, $_FILES);
        } catch (Throwable $e) {
            [$errors, $changed] = [['_' => 'Couldn\'t save: ' . $e->getMessage()], []];
        }
        if (!$errors) {
            if ($changed) {
                audit('settings_changed', $schema[$tab]['label'] . ': ' . implode(', ', $changed));
                flash('success', 'Saved ' . strtolower(implode(', ', $changed)) . '.');
            } else {
                flash('info', 'Nothing changed.');
            }
            redirect('/admin/settings.php?tab=' . $tab);
        }
        $old = $_POST; // show what they typed next to the errors
    }

    if ($action === 'test_provider' && isset(faxProviders()[post('tab')])) {
        $provider = faxProvider(post('tab'));
        try {
            flash('success', $provider->name() . ' answered. ' . $provider->test());
        } catch (Throwable $e) {
            flash('error', $provider->name() . ' test failed: ' . $e->getMessage());
        }
        redirect('/admin/settings.php?tab=' . post('tab'));
    }

    if ($action === 'test_email') {
        sendMail($me['user_email'], config('app_name') . ' test email', emailLayout('Test', '<p>Email from ' . e(config('app_name')) . ' is working.</p>'))
            ? flash('success', 'Test email sent to ' . $me['user_email'] . '.')
            : flash('error', 'The test email failed: ' . setting('mail_last_error', 'unknown error'));
        redirect('/admin/settings.php?tab=email');
    }
}

$unreadable = $GLOBALS['SETTINGS_UNREADABLE'] ?? [];

/** One field, with its icon, help text and any error */
function settingField(string $key, array $f, ?array $old, array $errors, array $unreadable): string
{
    $name = str_replace('.', '__', $key);
    $id = 'f_' . $name;
    $value = $old !== null ? ($old[$name] ?? '') : config($key);
    $invalid = isset($errors[$key]) ? ' is-invalid' : '';
    $help = !empty($f['help']) ? '<div class="form-text">' . e($f['help']) . '</div>' : '';
    $error = isset($errors[$key]) ? '<div class="invalid-feedback d-block">' . e($errors[$key]) . '</div>' : '';
    $icon = !empty($f['icon']) ? '<span class="input-group-text"><i class="bi ' . e($f['icon']) . '"></i></span>' : '';
    $label = '<label class="form-label" for="' . $id . '">' . e($f['label']) . (empty($f['required']) && in_array($f['type'], ['text', 'email', 'url'], true) ? ' <span class="text-body-secondary small">(optional)</span>' : '') . '</label>';

    switch ($f['type']) {
        case 'bool':
            $checked = $old !== null ? (($old[$name] ?? '') === '1') : (bool) $value;
            return '<div class="mb-3"><div class="form-check form-switch">'
                . '<input type="hidden" name="' . $name . '" value="0">'
                . '<input class="form-check-input" type="checkbox" role="switch" id="' . $id . '" name="' . $name . '" value="1"' . ($checked ? ' checked' : '') . '>'
                . '<label class="form-check-label" for="' . $id . '">' . e($f['label']) . '</label></div>' . $help . $error . '</div>';

        case 'select':
            $opts = '';
            foreach ($f['options'] as $v => $text) {
                $opts .= '<option value="' . e($v) . '"' . ((string) $value === (string) $v ? ' selected' : '') . '>' . e($text) . '</option>';
            }
            return '<div class="mb-3">' . $label . '<div class="input-group">' . $icon . '<select class="form-select' . $invalid . '" id="' . $id . '" name="' . $name . '">' . $opts . '</select></div>' . $help . $error . '</div>';

        case 'int':
            $suffix = !empty($f['suffix']) ? '<span class="input-group-text">' . e($f['suffix']) . '</span>' : '';
            return '<div class="mb-3">' . $label . '<div class="input-group settings-int">' . $icon
                . '<input class="form-control' . $invalid . '" type="number" id="' . $id . '" name="' . $name . '" value="' . e($value) . '" min="' . (int) $f['min'] . '" max="' . (int) $f['max'] . '" required>'
                . $suffix . '</div>' . $help . $error . '</div>';

        case 'secret':
            $has = (string) config($key) !== '';
            $note = in_array($key, $unreadable, true)
                ? '<div class="form-text text-danger">The saved value can\'t be read (secret.key was lost or replaced). Enter it again.</div>'
                : '<div class="form-text">' . ($has ? 'Saved. Leave blank to keep it.' : 'Not set.') . ' It\'s stored encrypted and never shown again.</div>';
            return '<div class="mb-3">' . $label . '<div class="input-group">' . $icon
                . '<input class="form-control' . $invalid . '" type="password" id="' . $id . '" name="' . $name . '" autocomplete="new-password" placeholder="' . ($has ? '••••••••' : '') . '" data-password>'
                . showPasswordButton('#' . $id, true)
                . '</div>' . $note . $error . '</div>';

        case 'textarea':
            return '<div class="mb-3">' . $label . '<textarea class="form-control' . $invalid . '" id="' . $id . '" name="' . $name . '" rows="4" maxlength="' . (int) ($f['max'] ?? 1000) . '">' . e($value) . '</textarea>' . $help . $error . '</div>';

        case 'color':
            $hex = preg_match('/^#[0-9a-f]{6}$/i', (string) $value) ? $value : brandColor();
            return '<div class="mb-3">' . $label . '<div class="input-group brand-color">'
                . '<input class="form-control form-control-color" type="color" value="' . e($hex) . '" aria-label="Pick a color" data-color-pick="#' . $id . '">'
                . '<input class="form-control font-monospace' . $invalid . '" type="text" id="' . $id . '" name="' . $name . '" value="' . e($value) . '" maxlength="7" required>'
                . '</div>' . $help . $error . '</div>';

        case 'image':
            $src = $key === 'brand_logo' ? brandLogoUrl() : (config($key) !== '' ? brandIconUrl('icon-192') : null);
            $now = $src === null ? '' : '<div class="d-flex align-items-center gap-3 mb-2"><span class="brand-sample' . ($key === 'brand_logo' && !whiteBar() ? ' in-color' : '') . '"><img src="' . e($src) . '" alt="' . e($f['label']) . ' now"></span>'
                . '<div class="form-check"><input class="form-check-input" type="checkbox" id="' . $id . '_remove" name="' . $name . '_remove" value="1"><label class="form-check-label" for="' . $id . '_remove">Remove it</label></div></div>';
            return '<div class="mb-3">' . $label . $now . '<input class="form-control' . $invalid . '" type="file" id="' . $id . '" name="' . $name . '" accept="image/png,image/jpeg">' . $help . $error . '</div>';

        case 'iplist':
            $text = is_array($value) ? implode("\n", $value) : (string) $value;
            return '<div class="mb-3">' . $label . '<textarea class="form-control font-monospace' . $invalid . '" id="' . $id . '" name="' . $name . '" rows="3" placeholder="192.0.2.50&#10;10.0.0.0/8">' . e($text) . '</textarea>' . $help . $error . '</div>';

        default: // text, email, url
            $type = $f['type'] === 'email' ? 'email' : ($f['type'] === 'url' ? 'url' : 'text');
            return '<div class="mb-3">' . $label . '<div class="input-group">' . $icon
                . '<input class="form-control' . $invalid . '" type="' . $type . '" id="' . $id . '" name="' . $name . '" value="' . e($value) . '"' . (!empty($f['max']) ? ' maxlength="' . (int) $f['max'] . '"' : '') . (!empty($f['required']) ? ' required' : '') . '>'
                . '</div>' . $help . $error . '</div>';
    }
}

pageHeader('Settings', 'admin');
?>
<h1 class="h3 mb-1">Settings</h1>
<p class="small text-body-secondary mb-3">Changes take effect right away and take priority over config.php.</p>

<div class="row g-3">
    <div class="col-lg-3">
        <div class="list-group mb-3">
            <?php foreach ($schema as $key => $t): ?>
                <a class="list-group-item list-group-item-action<?= $key === $tab ? ' active' : '' ?>" href="/admin/settings.php?tab=<?= e($key) ?>">
                    <i class="bi <?= e($t['icon']) ?> me-2"></i><?= e($t['label']) ?>
                </a>
            <?php endforeach; ?>
        </div>
        <div class="card">
            <div class="card-header small fw-semibold">Set in config.php</div>
            <ul class="list-group list-group-flush small">
                <?php foreach (settingsFromFileOnly() as $label => $value): ?>
                    <li class="list-group-item">
                        <div class="text-body-secondary"><?= e($label) ?></div>
                        <div class="text-break font-monospace"><?= e($value) ?></div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="card-footer small text-body-secondary">These need server access to change, on purpose.</div>
        </div>
    </div>

    <div class="col-lg-9">
        <?php if (isset($errors['_'])): ?>
            <div class="alert alert-danger"><?= e($errors['_']) ?></div>
        <?php elseif ($errors): ?>
            <div class="alert alert-danger">Nothing was saved. Fix the highlighted <?= count($errors) === 1 ? 'field' : 'fields' ?> and save again.</div>
        <?php endif; ?>

        <form class="card" method="post" action="/admin/settings.php?tab=<?= e($tab) ?>" enctype="multipart/form-data" novalidate>
            <?= csrfField() ?>
            <input type="hidden" name="tab" value="<?= e($tab) ?>">
            <input type="hidden" name="action" value="save">
            <div class="card-header fw-semibold"><i class="bi <?= e($schema[$tab]['icon']) ?> me-2"></i><?= e($schema[$tab]['label']) ?></div>
            <div class="card-body">
                <?php foreach ($schema[$tab]['fields'] as $key => $f): ?>
                    <?= settingField($key, $f, $old, $errors, $unreadable) ?>
                <?php endforeach; ?>
            </div>
            <div class="card-footer text-end">
                <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg me-1"></i>Save</button>
            </div>
        </form>

        <?php $provider = faxProviders()[$tab] ?? null; ?>
        <?php if ($provider || $tab === 'email'): ?>
            <form class="card mt-3" method="post" action="/admin/settings.php">
                <?= csrfField() ?>
                <input type="hidden" name="tab" value="<?= e($tab) ?>">
                <input type="hidden" name="action" value="<?= $provider ? 'test_provider' : 'test_email' ?>">
                <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-2">
                    <span class="small text-body-secondary"><?= $provider ? 'Check the saved settings against ' . e($provider->name()) . '.' : 'Send a test email to ' . e($me['user_email']) . ' with the saved settings.' ?></span>
                    <button class="btn btn-outline-secondary" type="submit"><i class="bi bi-<?= $provider ? 'plug' : 'envelope' ?> me-1"></i><?= $provider ? 'Test ' . e($provider->name()) : 'Send a test email' ?></button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
<?php if ($tab === 'look'): ?>
<script>
    // The color picker and the box next to it follow each other
    document.querySelectorAll('[data-color-pick]').forEach(function (pick) {
        var box = document.querySelector(pick.getAttribute('data-color-pick'));
        pick.addEventListener('input', function () { box.value = pick.value; });
        box.addEventListener('input', function () {
            var hex = '#' + box.value.trim().replace(/^#/, '');
            if (/^#[0-9a-f]{6}$/i.test(hex)) {
                pick.value = hex.toLowerCase();
            }
        });
    });
</script>
<?php endif; ?>
<?php
pageFooter();
