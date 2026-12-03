<?php
/*
 * Send a fax: pick a number, a recipient, attach documents, optional cover page.
 * ?forward=ID attaches a fax already in the portal; ?to= and ?to_name= prefill the recipient.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
$admin = isAdmin($user);
$numbers = userNumbers($user);

$old = [
    'number_id' => (string) ($numbers[0]['number_id'] ?? ''),
    'to' => get('to') !== '' ? formatPhone(normalizeNumber(get('to'))) : '',
    'to_name' => get('to_name'),
    'subject' => '',
    'cover' => '1',
    'from_name' => $user['user_name'],
    'message' => '',
];

// ?from= picks the sending number (Reply uses the number the fax came in on)
foreach ($numbers as $n) {
    if ((int) get('from') === (int) $n['number_id']) {
        $old['number_id'] = (string) $n['number_id'];
    }
}

$forward = null;
$forwardId = (int) (get('forward') ?: post('forward_id'));
if ($forwardId) {
    $forward = findFaxForUser($user, $forwardId);
    if (!$forward || !faxFilePath($forward)) {
        $forward = null;
    }
}

if (postTooLarge()) {
    flash('error', 'Those files are too big to upload together. The limit is ' . config('max_upload_mb') . ' MB.');
} elseif (isPost()) {
    csrfCheck();
    foreach (array_keys($old) as $k) {
        $old[$k] = post($k);
    }

    try {
        $fax = buildFaxFromForm($user);
        try {
            $result = sendFax($user, $fax['number'], $fax['to'], $fax['pdf'], $fax['pages'], $fax['meta']);
        } finally {
            removeDir($fax['work_dir']);
        }
        if ($result['error']) {
            flash('error', 'The fax couldn\'t be sent: ' . (isAdmin($user) ? $result['error'] : carrierless($result['error'])));
        } else {
            flash('success', 'Your fax to ' . formatPhone($fax['to']) . ' is on its way (' . $fax['pages'] . ' page' . ($fax['pages'] === 1 ? '' : 's') . '). You\'ll get an email when it\'s delivered.');
        }
        redirect('/fax.php?id=' . $result['fax_id']);
    } catch (FaxFormException $e) {
        flash('error', $e->getMessage() . (!empty($_FILES['files']['name'][0]) ? ' (Attach your files again.)' : ''));
    }
}

// Recent recipients for the To box
[$scope, $scopeParams] = faxScope($user);
$recent = all(
    "SELECT f.fax_to, MAX(f.fax_recipient_name) AS name FROM faxes f
     WHERE f.fax_direction = 'out' AND f.fax_deleted_at IS NULL AND f.fax_client_id IS NOT NULL AND $scope
     GROUP BY f.fax_to ORDER BY MAX(f.fax_time) DESC LIMIT 25",
    $scopeParams
);

pageHeader('Send a fax', 'send');
?>
<h1 class="h3 mb-3">Send a fax</h1>

<?php if (!$numbers): ?>
    <div class="alert alert-warning">Your account doesn't have a fax number to send from yet. Contact <?= e(config('company_name')) ?>.</div>
<?php else: ?>
<form method="post" action="/send.php" enctype="multipart/form-data" id="sendForm">
    <?= csrfField() ?>
    <?php if ($forward): ?><input type="hidden" name="forward_id" value="<?= (int) $forward['fax_id'] ?>"><?php endif; ?>
    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="to">Fax number to send to</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="bi bi-telephone"></i></span>
                                <input class="form-control" type="tel" id="to" name="to" value="<?= e($old['to']) ?>" list="recentList" placeholder="(412) 555-1234" autocomplete="off" required autofocus>
                            </div>
                            <datalist id="recentList">
                                <?php foreach ($recent as $r): ?>
                                    <option value="<?= e(formatPhone($r['fax_to'])) ?>"><?= e($r['name'] ?? '') ?></option>
                                <?php endforeach; ?>
                            </datalist>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="to_name">Recipient name <span class="text-body-secondary small">(optional)</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="bi bi-person"></i></span>
                                <input class="form-control" type="text" id="to_name" name="to_name" value="<?= e($old['to_name']) ?>" maxlength="200" placeholder="Dr. Smith's office">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="number_id">Send from</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="bi bi-printer"></i></span>
                                <select class="form-select" id="number_id" name="number_id" required>
                                    <?php
                                    $group = null;
                                    foreach ($numbers as $n):
                                        if ($admin && $group !== $n['client_name']):
                                            echo $group !== null ? '</optgroup>' : '';
                                            $group = $n['client_name'];
                                            echo '<optgroup label="' . e($group) . '">';
                                        endif;
                                        ?>
                                        <option value="<?= (int) $n['number_id'] ?>" <?= $old['number_id'] === (string) $n['number_id'] ? 'selected' : '' ?>>
                                            <?= e(formatPhone($n['number_digits']) . ($n['number_label'] ? ' - ' . $n['number_label'] : '')) ?>
                                        </option>
                                    <?php endforeach;
                                    echo $admin && $group !== null ? '</optgroup>' : ''; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="subject">Subject <span class="text-body-secondary small">(optional)</span></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="bi bi-chat-left-text"></i></span>
                                <input class="form-control" type="text" id="subject" name="subject" value="<?= e($old['subject']) ?>" maxlength="200">
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label" for="files">Documents</label>
                            <?php if ($forward): ?>
                                <div class="alert alert-secondary d-flex justify-content-between align-items-center py-2 mb-2">
                                    <span><i class="bi bi-file-earmark-pdf me-2"></i>Forwarding the fax <?= $forward['fax_direction'] === 'in' ? 'from ' . e(formatPhone($forward['fax_from'])) : 'to ' . e(formatPhone($forward['fax_to'])) ?>
                                        (<?= e(fmtDate($forward['fax_time'])) ?><?= $forward['fax_pages'] ? ', ' . (int) $forward['fax_pages'] . ' pages' : '' ?>)</span>
                                    <a class="small" href="/send.php">Remove</a>
                                </div>
                            <?php endif; ?>
                            <input class="form-control" type="file" id="files" name="files[]" multiple accept="<?= e(acceptedFileTypes()) ?>">
                            <div class="form-text"><?= e(acceptedFileTypesText()) ?>, up to <?= (int) config('max_upload_mb') ?> MB in all. They're faxed in the order listed below, after the cover page.</div>
                            <ul class="list-unstyled small mt-2 mb-0" id="fileList"></ul>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mt-3">
                <div class="card-body">
                    <div class="form-check form-switch mb-0">
                        <input type="hidden" name="cover" value="0">
                        <input class="form-check-input" type="checkbox" role="switch" id="cover" name="cover" value="1" <?= $old['cover'] === '1' ? 'checked' : '' ?> data-toggle-target="#coverFields">
                        <label class="form-check-label fw-semibold" for="cover">Cover page</label>
                    </div>
                    <div id="coverFields" class="mt-3<?= $old['cover'] === '1' ? '' : ' d-none' ?>">
                        <div class="mb-3">
                            <label class="form-label" for="from_name">From</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="bi bi-person-badge"></i></span>
                                <input class="form-control" type="text" id="from_name" name="from_name" value="<?= e($old['from_name']) ?>" maxlength="200">
                            </div>
                        </div>
                        <div>
                            <label class="form-label" for="message">Message</label>
                            <textarea class="form-control" id="message" name="message" rows="5" maxlength="2000"><?= e($old['message']) ?></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <div class="d-flex gap-2 justify-content-end mt-3">
                <button class="btn btn-outline-secondary" type="submit" formaction="/preview.php" formtarget="_blank"><i class="bi bi-eye me-1"></i>Preview</button>
                <button class="btn btn-primary" type="submit" id="sendButton"><i class="bi bi-send me-1"></i>Send fax</button>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card">
                <div class="card-body small text-body-secondary">
                    <h2 class="h6 text-body">Good to know</h2>
                    <ul class="ps-3 mb-0">
                        <li class="mb-2">Use <strong>Preview</strong> to see exactly what the other side will get, cover page included.</li>
                        <li class="mb-2">Faxes go to US and Canada numbers, up to <?= (int) config('max_pages') ?> pages.</li>
                        <li class="mb-2">Dark photos and colour fax poorly. A scan or a PDF gives the clearest result.</li>
                        <li<?= retentionDays() ? ' class="mb-2"' : '' ?>>You'll get an email when it's delivered, or if it doesn't go through.</li>
                        <?php if (retentionDays()): ?>
                            <li>Sent faxes are kept here for <?= retentionDays() ?> days, then the document is removed.</li>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</form>
<?php endif; ?>
<?php
pageFooter();
