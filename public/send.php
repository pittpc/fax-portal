<?php
/*
 * Send a fax: pick a number, a recipient, attach documents, optional cover page.
 * The fax can go to several people, and be planned for later (src/outbox.php).
 * ?forward=ID attaches a fax already in the portal; ?to= and ?to_name= prefill the recipient (Contacts, Reply).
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
    'later' => '0',
    'send_at' => '',
];
$oldMore = []; // the other recipients: [number, name]

// ?from= picks the sending number (Reply uses the number the fax came in on), ?client= one of that client's (admins, from Contacts)
foreach (array_reverse($numbers) as $n) {
    if ((int) get('from') === (int) $n['number_id'] || (get('from') === '' && (int) get('client') === (int) $n['number_client_id'])) {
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
    foreach (is_array($_POST['to_more'] ?? null) ? array_slice(array_values($_POST['to_more']), 0, 100) : [] as $i => $more) {
        $moreName = $_POST['name_more'][$i] ?? '';
        $oldMore[] = [is_string($more) ? $more : '', is_string($moreName) ? $moreName : ''];
    }

    try {
        $fax = buildFaxFromForm($user);
        $count = count($fax['faxes']);
        $first = $fax['faxes'][0];
        // "Save to contacts" was ticked, and nobody else saved the number meanwhile
        $saveFirst = function () use ($fax, $first, $count): void {
            if ($count === 1 && post('save_contact') === '1' && $first['name'] !== '' && contactName((int) $fax['number']['number_client_id'], $first['to']) === null) {
                saveContact((int) $fax['number']['number_client_id'], $first['name'], $first['to']);
            }
        };
        try {
            if ($count > 1 || $fax['send_at'] !== null) {
                $ids = queueFaxes($user, $fax['number'], $fax['faxes'], $fax['subject'], $fax['send_at']);
                $saveFirst();
                if ($count === 1) {
                    flash('success', 'Your fax to ' . formatPhone($first['to']) . ' goes out ' . sendAtText($fax['send_at']) . '. Until then you can change the time or cancel it here.');
                    removeDir($fax['work_dir']);
                    redirect('/fax.php?id=' . $ids[0]);
                }
                flash('success', $count . ' faxes ' . ($fax['send_at'] !== null ? 'go out ' . sendAtText($fax['send_at']) . '.' : 'are on their way. They go out over the next few minutes.') . ' You\'ll get one email when they\'re all done.');
                removeDir($fax['work_dir']);
                redirect('/inbox.php?box=sent&batch=' . val('SELECT fax_batch FROM faxes WHERE fax_id = ?', [$ids[0]]));
            }
            $result = sendFax($user, $fax['number'], $first['to'], $first['pdf'], $first['pages'], ['recipient_name' => $first['name'], 'subject' => $fax['subject']]);
        } finally {
            removeDir($fax['work_dir']);
        }
        if ($result['error']) {
            flash('error', 'The fax couldn\'t be sent: ' . (isAdmin($user) ? $result['error'] : carrierless($result['error'])));
        } else {
            flash('success', 'Your fax to ' . formatPhone($first['to']) . ' is on its way (' . $first['pages'] . ' page' . ($first['pages'] === 1 ? '' : 's') . '). You\'ll get an email when it\'s delivered.');
        }
        $saveFirst();
        redirect('/fax.php?id=' . $result['fax_id']);
    } catch (FaxFormException | FaxRefused $e) {
        flash('error', $e->getMessage() . (!empty($_FILES['files']['name'][0]) ? ' (Attach your files again.)' : ''));
    }
}

// This month's quota, for client users (an admin's depends on whose number they pick)
$quota = $admin ? null : quotaOf($user);
$quotaFull = $quota && $quota['stops'] && $quota['left'] === 0;

// Contacts of the clients whose numbers this user can send from. The page shows the ones for the number picked.
$clientIds = array_values(array_unique(array_map(fn ($n) => (int) $n['number_client_id'], $numbers)));
$contacts = $clientIds && schemaAtLeast(7) ? array_map(
    fn ($c) => ['c' => (int) $c['contact_client_id'], 'name' => $c['contact_name'], 'fax' => $c['contact_fax'], 'show' => formatPhone($c['contact_fax']), 'note' => (string) $c['contact_note']],
    all('SELECT * FROM contacts WHERE contact_client_id IN (' . placeholders($clientIds) . ') ORDER BY contact_name', $clientIds)
) : [];

// Recent recipients for the To box
[$scope, $scopeParams] = faxScope($user);
$recent = all(
    "SELECT f.fax_to, MAX(f.fax_recipient_name) AS name FROM faxes f
     WHERE f.fax_direction = 'out' AND f.fax_deleted_at IS NULL AND f.fax_client_id IS NOT NULL AND $scope
     GROUP BY f.fax_to ORDER BY MAX(f.fax_created_at) DESC LIMIT 25",
    $scopeParams
);

pageHeader('Send a fax', 'send');
?>
<h1 class="h3 mb-3">Send a fax</h1>

<?php if (!$numbers): ?>
    <div class="alert alert-warning">Your account doesn't have a fax number to send from yet. Contact <?= e(config('company_name')) ?>.</div>
<?php else: ?>
<?php if ($quotaFull): ?>
    <div class="alert alert-warning"><strong><?= e($user['client_name']) ?> has used all <?= e(quotaAmount($quota, $quota['limit'])) ?> of its faxing for this month.</strong>
        You can send again on <?= e(quotaResets()) ?>. To send sooner, <?= e(supportContact()) ?>.</div>
<?php endif; ?>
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
                                <button class="btn btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="#pickContact"><i class="bi bi-person-rolodex me-1"></i>Contacts</button>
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
                            <div class="form-check mt-2 d-none" id="saveContactWrap">
                                <input class="form-check-input" type="checkbox" id="save_contact" name="save_contact" value="1">
                                <label class="form-check-label small" for="save_contact">Save to contacts</label>
                            </div>
                        </div>
                        <?php $moreRow = function (string $number = '', string $name = ''): string {
                            return '<div class="row g-2 align-items-center more-recipient mb-2"><div class="col-md-6"><div class="input-group"><span class="input-group-text"><i class="bi bi-telephone"></i></span>'
                                . '<input class="form-control" type="tel" name="to_more[]" value="' . e($number) . '" list="recentList" placeholder="(412) 555-1234" autocomplete="off" aria-label="Another fax number"></div></div>'
                                . '<div class="col-md-6"><div class="input-group"><span class="input-group-text"><i class="bi bi-person"></i></span>'
                                . '<input class="form-control" type="text" name="name_more[]" value="' . e($name) . '" maxlength="200" placeholder="Name (optional)" aria-label="Their name">'
                                . '<button class="btn btn-outline-secondary" type="button" data-remove-recipient title="Remove" aria-label="Remove this recipient"><i class="bi bi-x-lg"></i></button></div></div></div>';
                        }; ?>
                        <div class="col-12 mt-2">
                            <div id="moreRecipients" data-max="<?= FAX_MAX_RECIPIENTS ?>"><?php foreach ($oldMore as [$moreNumber, $moreName]): ?><?= $moreRow($moreNumber, $moreName) ?><?php endforeach; ?></div>
                            <template id="recipientRow"><?= $moreRow() ?></template>
                            <button class="btn btn-link btn-sm p-0" type="button" id="addRecipient"><i class="bi bi-plus-lg me-1"></i>Add another recipient</button>
                            <span class="small text-body-secondary ms-2 d-none" id="moreNote">Each gets their own fax, and doesn't see who else got it.</span>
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
                                        <option value="<?= (int) $n['number_id'] ?>" data-client="<?= (int) $n['number_client_id'] ?>" <?= $old['number_id'] === (string) $n['number_id'] ? 'selected' : '' ?>>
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

            <div class="card mt-3">
                <div class="card-body">
                    <div class="form-check form-switch mb-0">
                        <input type="hidden" name="later" value="0">
                        <input class="form-check-input" type="checkbox" role="switch" id="later" name="later" value="1" <?= $old['later'] === '1' ? 'checked' : '' ?> data-toggle-target="#laterFields">
                        <label class="form-check-label fw-semibold" for="later">Send later</label>
                    </div>
                    <div id="laterFields" class="mt-3<?= $old['later'] === '1' ? '' : ' d-none' ?>">
                        <label class="form-label" for="send_at">Goes out at</label>
                        <div class="input-group send-at">
                            <span class="input-group-text"><i class="bi bi-clock"></i></span>
                            <input class="form-control" type="datetime-local" id="send_at" name="send_at" value="<?= e($old['send_at'] ?: date('Y-m-d\T08:00', strtotime('tomorrow'))) ?>" max="<?= date('Y-m-d\TH:i', strtotime('+1 year')) ?>">
                            <span class="input-group-text"><?= e(date('T')) ?></span>
                        </div>
                        <div class="form-text">You can change the time or cancel it until then.</div>
                    </div>
                </div>
            </div>

            <div class="d-flex gap-2 justify-content-end mt-3">
                <button class="btn btn-outline-secondary" type="submit" formaction="/preview.php" formtarget="_blank"><i class="bi bi-eye me-1"></i>Preview</button>
                <button class="btn btn-primary" type="submit" id="sendButton"<?= $quotaFull ? ' disabled' : '' ?>><i class="bi bi-send me-1"></i><span>Send fax</span></button>
            </div>
        </div>

        <div class="col-lg-4">
            <?php if ($quota): ?>
                <div class="card mb-3"><div class="card-body">
                    <h2 class="h6">Your office's faxing this month</h2>
                    <?= quotaBar($quota) ?>
                    <div class="small text-body-secondary mt-2"><?= $quota['sent_only'] ? 'Counts what you send.' : 'Counts what you send and receive.' ?> Starts over on <?= e(quotaResets()) ?>.</div>
                </div></div>
            <?php endif; ?>
            <div class="card">
                <div class="card-body small text-body-secondary">
                    <h2 class="h6 text-body">Good to know</h2>
                    <ul class="ps-3 mb-0">
                        <li class="mb-2">Use <strong>Preview</strong> to see exactly what the other side will get, cover page included.</li>
                        <li class="mb-2">Faxes go to US and Canada numbers, up to <?= (int) config('max_pages') ?> pages.</li>
                        <li class="mb-2">Dark photos and colour fax poorly. A scan or a PDF gives the clearest result.</li>
                        <?php $keep = $admin ? 0 : retentionDays($user['user_client_id']); ?>
                        <li<?= $keep ? ' class="mb-2"' : '' ?>>You'll get an email when it's delivered, or if it doesn't go through.</li>
                        <?php if ($keep): ?>
                            <li>Sent faxes are kept here for <?= $keep ?> days, then the document is removed.</li>
                        <?php endif; ?>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</form>

<div class="modal" id="pickContact" tabindex="-1" aria-labelledby="pickContactTitle">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="pickContactTitle">Contacts</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="input-group mb-3">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input class="form-control" type="search" id="contactSearch" placeholder="Search by name or number" aria-label="Search contacts" autocomplete="off">
                </div>
                <div class="list-group" id="contactList"></div>
                <div class="text-center text-body-secondary py-3 d-none" id="contactNone"></div>
            </div>
            <div class="modal-footer justify-content-start"><a class="small" href="/contacts.php">Add or change contacts</a></div>
        </div>
    </div>
</div>
<script>window.CONTACTS = <?= json_encode($contacts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>;</script>
<?php endif; ?>
<?php
pageFooter();
