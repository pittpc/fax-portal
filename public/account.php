<?php
/*
 * My account: name, email alerts, password.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();

if (isPost()) {
    csrfCheck();
    $action = post('action');

    if ($action === 'profile') {
        $name = mb_substr(post('name'), 0, 200);
        if ($name === '') {
            flash('error', 'Enter your name.');
        } else {
            q(
                'UPDATE users SET user_name = ?, user_notify_received = ?, user_notify_sent = ?, user_notify_problems = ?, user_attach_pdf = ? WHERE user_id = ?',
                [$name, post('notify_received') === '1' ? 1 : 0, post('notify_sent') === '1' ? 1 : 0, post('notify_problems') === '1' ? 1 : 0, post('attach_pdf') === '1' ? 1 : 0, $user['user_id']]
            );
            flash('success', 'Saved.');
        }
    }

    if ($action === 'display') {
        $rows = (int) post('rows_per_page');
        try {
            q(
                'UPDATE users SET user_rows_per_page = ?, user_compact_tables = ? WHERE user_id = ?',
                [in_array($rows, ROWS_PER_PAGE_OPTIONS, true) ? $rows : ROWS_PER_PAGE_DEFAULT, post('compact_tables') === '1' ? 1 : 0, $user['user_id']]
            );
            flash('success', 'Display settings saved.');
        } catch (PDOException) {
            flash('error', 'Display settings couldn\'t be saved yet. ' . config('company_name') . ' needs to finish updating the portal.');
        }
    }

    if ($action === 'password') {
        $current = (string) ($_POST['current'] ?? '');
        $new = (string) ($_POST['password'] ?? '');
        $problem = password_verify($current, (string) $user['user_password_hash']) ? passwordProblem($new, (string) ($_POST['password_confirm'] ?? '')) : 'Your current password isn\'t right.';
        if ($problem) {
            flash('error', $problem);
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            q('UPDATE users SET user_password_hash = ? WHERE user_id = ?', [$hash, $user['user_id']]);
            session_regenerate_id(true);
            // Keeps this session signed in; sessions on other devices sign out
            $_SESSION['pw_sig'] = passwordSignature($hash);
            audit('password_changed', '', null, $user['user_client_id'] ? (int) $user['user_client_id'] : null);
            flash('success', 'Your password is changed. Any other devices signed in as you are signed out.');
        }
    }

    redirect('/account.php');
}

$numbers = userNumbers($user);
pageHeader('My account', 'account');
?>
<h1 class="h3 mb-3">My account</h1>
<div class="row g-3">
    <div class="col-lg-6">
        <form class="card" method="post" action="/account.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="profile">
            <div class="card-header fw-semibold">Details and email alerts</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="name">Name</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-person"></i></span>
                        <input class="form-control" id="name" name="name" value="<?= e($user['user_name']) ?>" maxlength="200" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Email</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                        <input class="form-control" value="<?= e($user['user_email']) ?>" disabled>
                    </div>
                    <div class="form-text">To change your email, contact <?= e(config('company_name')) ?>.</div>
                </div>
                <?php if (!isAdmin($user)): ?>
                    <div class="form-check form-switch mb-2">
                        <input type="hidden" name="notify_received" value="0">
                        <input class="form-check-input" type="checkbox" role="switch" id="notify_received" name="notify_received" value="1" <?= $user['user_notify_received'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="notify_received">Email me when a fax comes in</label>
                    </div>
                    <?php if (config('allow_pdf_attachments')): ?>
                        <div class="form-check form-switch mb-2 ms-4">
                            <input type="hidden" name="attach_pdf" value="0">
                            <input class="form-check-input" type="checkbox" role="switch" id="attach_pdf" name="attach_pdf" value="1" <?= $user['user_attach_pdf'] ? 'checked' : '' ?>>
                            <label class="form-check-label" for="attach_pdf">Attach the fax to the email</label>
                            <div class="form-text">Leave off if faxes may hold medical or other private information. You'll get a link instead.</div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
                <div class="form-check form-switch mb-2">
                    <input type="hidden" name="notify_sent" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="notify_sent" name="notify_sent" value="1" <?= $user['user_notify_sent'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="notify_sent">Email me when a fax I sent is delivered or fails</label>
                </div>
                <div class="form-check form-switch">
                    <input type="hidden" name="notify_problems" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="notify_problems" name="notify_problems" value="1" <?= ($user['user_notify_problems'] ?? 1) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="notify_problems">Email me when something goes wrong</label>
                    <div class="form-text"><?= e(isAdmin($user)
                        ? 'A client\'s fax machine stopped printing, or it\'s printing again.'
                        : (array_filter($numbers, fn ($n) => !empty($n['number_has_machine']))
                            ? 'A fax to you didn\'t come through, a fax from your fax machine failed, or your fax machine stopped printing.'
                            : 'A fax to you didn\'t come through.')) ?></div>
                </div>
            </div>
            <div class="card-footer text-end"><button class="btn btn-primary" type="submit">Save</button></div>
        </form>

        <?php if ($numbers && !isAdmin($user)): ?>
            <div class="card mt-3">
                <div class="card-header fw-semibold">Your fax numbers</div>
                <ul class="list-group list-group-flush">
                    <?php foreach ($numbers as $n): ?>
                        <li class="list-group-item d-flex justify-content-between">
                            <span><?= e(formatPhone($n['number_digits'])) ?></span>
                            <span class="text-body-secondary"><?= e($n['number_label'] ?? '') ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </div>
    <div class="col-lg-6">
        <form class="card mb-3" method="post" action="/account.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="display">
            <div class="card-header fw-semibold">Display</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="rows_per_page">Rows per page in lists</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-list-ol"></i></span>
                        <select class="form-select" id="rows_per_page" name="rows_per_page">
                            <?php foreach (ROWS_PER_PAGE_OPTIONS as $n): ?>
                                <option value="<?= $n ?>" <?= perPageSaved($user) === $n ? 'selected' : '' ?>><?= $n ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-text">You can also change this at the bottom of any list.</div>
                </div>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" id="compact_tables" name="compact_tables" value="1" <?= !empty($user['user_compact_tables']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="compact_tables">Compact tables</label>
                    <div class="form-text mt-0">Smaller text and tighter rows, so more fits on the screen.</div>
                </div>
            </div>
            <div class="card-footer text-end"><button class="btn btn-primary" type="submit">Save</button></div>
        </form>

        <form class="card" method="post" action="/account.php">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="password">
            <div class="card-header fw-semibold">Change password</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="current">Current password</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-lock"></i></span>
                        <input class="form-control" type="password" id="current" name="current" autocomplete="current-password" required>
                        <?= showPasswordButton('#current') ?>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="password">New password</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-key"></i></span>
                        <input class="form-control" type="password" id="password" name="password" minlength="10" autocomplete="new-password" required>
                        <?= showPasswordButton('#password') ?>
                    </div>
                    <div class="form-text">At least 10 characters.</div>
                </div>
                <div>
                    <label class="form-label" for="password_confirm">Type it again</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-key"></i></span>
                        <input class="form-control" type="password" id="password_confirm" name="password_confirm" minlength="10" autocomplete="new-password" required>
                        <?= showPasswordButton('#password_confirm') ?>
                    </div>
                </div>
            </div>
            <div class="card-footer text-end"><button class="btn btn-primary" type="submit">Change password</button></div>
        </form>
    </div>
</div>
<?php
pageFooter();
