<?php
/*
 * One fax: the PDF, its details, who's handling it, a note, and actions (download, forward, secure link, send again, mark unread, delete).
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
$admin = isAdmin($user);
$fax = findFaxForUser($user, (int) (get('id') ?: post('id')));

if (!$fax) {
    http_response_code(404);
    pageHeader('Fax not found');
    echo '<div class="alert alert-warning">That fax doesn\'t exist, was deleted, or isn\'t one you can see. <a href="/inbox.php">Back to your faxes</a></div>';
    pageFooter();
    exit;
}

$box = $fax['fax_client_id'] === null ? 'unassigned' : ($fax['fax_direction'] === 'in' ? 'received' : 'sent');
$box = $fax['fax_junk'] ? 'junk' : $box;
$back = '/inbox.php' . ($box === 'received' ? '' : '?box=' . $box);
$path = faxFilePath($fax);
$myNumberIds = array_map(fn ($n) => (int) $n['number_id'], userNumbers($user));
$resendBlocker = $fax['fax_direction'] === 'out' ? faxResendBlocker($fax, $myNumberIds) : null;

if (isPost()) {
    csrfCheck();
    $action = post('action');

    if ($action === 'unread' && $fax['fax_direction'] === 'in') {
        q('UPDATE faxes SET fax_read_at = NULL, fax_read_by_user_id = NULL WHERE fax_id = ?', [$fax['fax_id']]);
        flash('success', 'Marked as unread.');
        redirect($back);
    }

    // Who's handling it: the office's own business, so not for global admins. First one to press it gets it.
    if ($action === 'handle' && !$admin && $fax['fax_direction'] === 'in') {
        $mine = q('UPDATE faxes SET fax_handled_by_user_id = ?, fax_handled_at = NOW() WHERE fax_id = ? AND fax_handled_at IS NULL', [$user['user_id'], $fax['fax_id']])->rowCount();
        if ($mine) {
            audit('fax_handled', '', (int) $fax['fax_id'], (int) $fax['fax_client_id']);
        } else {
            $who = val('SELECT u.user_name FROM faxes f LEFT JOIN users u ON u.user_id = f.fax_handled_by_user_id WHERE f.fax_id = ?', [$fax['fax_id']]);
            flash('info', ($who ?? 'Someone else') . ' is already handling this one.');
        }
    }

    if ($action === 'unhandle' && !$admin && $fax['fax_direction'] === 'in') {
        q('UPDATE faxes SET fax_handled_by_user_id = NULL, fax_handled_at = NULL WHERE fax_id = ?', [$fax['fax_id']]);
        audit('fax_handled_undone', '', (int) $fax['fax_id'], (int) $fax['fax_client_id']);
    }

    if ($action === 'note' && !$admin && $fax['fax_client_id']) {
        $note = mb_substr(post('note'), 0, 500);
        if ($note !== (string) ($fax['fax_note'] ?? '')) {
            q(
                'UPDATE faxes SET fax_note = ?, fax_note_by_user_id = ?, fax_note_at = ? WHERE fax_id = ?',
                $note !== '' ? [$note, $user['user_id'], now(), $fax['fax_id']] : [null, null, null, $fax['fax_id']]
            );
            audit($note !== '' ? 'fax_note_saved' : 'fax_note_removed', '', (int) $fax['fax_id'], (int) $fax['fax_client_id']);
            flash('success', $note !== '' ? 'Note saved.' : 'Note removed.');
        }
    }

    if (($action === 'junk' || ($action === 'junk_everywhere' && $admin)) && canBlockSender($fax)) {
        $everywhere = $action === 'junk_everywhere';
        $moved = blockSender($everywhere ? null : (int) $fax['fax_client_id'], $fax['fax_from'], (int) $user['user_id']);
        flash('success', formatPhone($fax['fax_from']) . ' is blocked' . ($everywhere ? ' for every client' : '') . '. ' . ($moved === 1 ? 'This fax is' : $moved . ' of its faxes are') . ' in Junk, and new ones go there too, without an email.');
        redirect($back);
    }

    if ($action === 'not_junk' && $fax['fax_junk']) {
        unblockSender($fax['fax_client_id'] ? (int) $fax['fax_client_id'] : null, $fax['fax_from'], (int) $user['user_id']);
        flash('success', formatPhone($fax['fax_from']) . ' isn\'t blocked any more, and its faxes are back in Received.');
        redirect($admin ? '/inbox.php' : '/fax.php?id=' . $fax['fax_id']);
    }

    // Still waiting to go out: now, at another time, or not at all
    if (in_array($action, ['send_now', 'send_when', 'cancel'], true) && $fax['fax_direction'] === 'out') {
        $gone = 'It\'s already on its way, so that can\'t be changed any more.';
        if ($fax['fax_status'] !== 'waiting') {
            flash('info', $gone);
        } elseif ($action === 'cancel') {
            if (cancelWaitingFax($fax)) {
                flash('success', 'Canceled. The fax to ' . formatPhone($fax['fax_to']) . ' won\'t be sent.');
                redirect($back);
            }
            flash('info', $gone);
        } elseif ($action === 'send_now') {
            $error = sendWaitingFax((int) $fax['fax_id']);
            flash($error ? 'error' : 'success', $error ? 'The fax couldn\'t be sent: ' . ($admin ? $error : carrierless($error)) : 'Your fax to ' . formatPhone($fax['fax_to']) . ' is on its way. You\'ll get an email when it\'s delivered.');
        } else {
            try {
                $when = parseSendAt(post('send_at')) ?? now();
                flash(...(moveWaitingFax($fax, $when) ? ['success', 'It goes out ' . sendAtText($when) . ' now.'] : ['info', $gone]));
            } catch (FaxFormException | FaxRefused $e) {
                flash('error', $e->getMessage());
            }
        }
        redirect('/fax.php?id=' . $fax['fax_id']);
    }

    if ($action === 'delete') {
        deleteFax($fax);
        flash('success', 'Fax deleted from the portal.');
        redirect($back);
    }

    if ($action === 'resend' && $fax['fax_direction'] === 'out') {
        if ($resendBlocker) {
            flash('error', $resendBlocker);
            redirect('/fax.php?id=' . $fax['fax_id']);
        }
        $number = one('SELECT * FROM fax_numbers WHERE number_id = ?', [$fax['fax_number_id']]);
        $dir = makeTempDir();
        try {
            copy(openFaxPdf($fax), $dir . '/fax.pdf');
            $result = sendFax($user, $number, $fax['fax_to'], $dir . '/fax.pdf', (int) ($fax['fax_pages'] ?: pdfPageCount($dir . '/fax.pdf')), [
                'recipient_name' => (string) $fax['fax_recipient_name'],
                'subject' => (string) $fax['fax_subject'],
            ]);
        } catch (RuntimeException $e) {
            removeDir($dir);
            if (!$e instanceof FaxRefused) {
                error_log('Sending fax ' . $fax['fax_id'] . ' again: ' . $e->getMessage());
            }
            flash('error', $e instanceof FaxRefused || $admin ? $e->getMessage() : 'This fax can\'t be opened right now. Please ' . supportContact() . '.');
            redirect('/fax.php?id=' . $fax['fax_id']);
        }
        removeDir($dir);
        if (!$result['error'] && $fax['fax_status'] === 'failed') {
            // The failed fax points to the one that replaced it (shows as Sent again, and leaves the dashboard warnings)
            q('UPDATE faxes SET fax_resent_fax_id = ? WHERE fax_id = ?', [$result['fax_id'], $fax['fax_id']]);
        }
        flash($result['error'] ? 'error' : 'success', $result['error'] ? 'The fax couldn\'t be sent: ' . ($admin ? $result['error'] : carrierless($result['error'])) : 'Sending it again. You\'ll get an email when it\'s delivered.');
        redirect('/fax.php?id=' . $result['fax_id']);
    }

    redirect('/fax.php?id=' . $fax['fax_id']);
}

// Opening a received fax marks it read for the client (a global admin looking at it doesn't, as themselves or as someone there)
if (!$admin && !impersonating() && !$fax['fax_junk'] && $fax['fax_direction'] === 'in' && $fax['fax_status'] === 'received' && !$fax['fax_read_at']) {
    q('UPDATE faxes SET fax_read_at = NOW(), fax_read_by_user_id = ? WHERE fax_id = ?', [$user['user_id'], $fax['fax_id']]);
    $fax['fax_read_at'] = now();
}

if (empty($_SESSION['viewed'][$fax['fax_id']])) {
    $_SESSION['viewed'][$fax['fax_id']] = true;
    audit('fax_viewed', '', (int) $fax['fax_id'], $fax['fax_client_id'] ? (int) $fax['fax_client_id'] : null);
}

$readBy = $fax['fax_read_by_user_id'] ? val('SELECT user_name FROM users WHERE user_id = ?', [$fax['fax_read_by_user_id']]) : null;
$line = ($fax['number_label'] ? $fax['number_label'] . ' ' : '');
$incoming = $fax['fax_direction'] === 'in';
$otherNumber = normalizeNumber($incoming ? $fax['fax_from'] : $fax['fax_to']);
$noteBy = !empty($fax['fax_note_by_user_id']) ? val('SELECT user_name FROM users WHERE user_id = ?', [$fax['fax_note_by_user_id']]) : null;
// Saving the other side as a contact, when it's a real number that isn't one yet
$canSaveContact = $fax['fax_client_id'] && empty($fax['contact_id']) && isNanp($otherNumber) && schemaAtLeast(7);
$saveContactLink = $canSaveContact
    ? '<div><button class="btn btn-link btn-sm p-0" type="button" data-bs-toggle="modal" data-bs-target="#contactModal" data-title="Save to contacts" data-fill="'
        . e(json_encode(['contact_fax' => formatPhone($otherNumber), 'contact_name' => $incoming ? '' : (string) $fax['fax_recipient_name'], 'client_id' => $fax['fax_client_id']]))
        . '"><i class="bi bi-person-plus me-1"></i>Save to contacts</button></div>'
    : '';
// Sharing it with a link: when there's a document, and the client allows it
$client = $fax['fax_client_id'] ? one('SELECT * FROM clients WHERE client_id = ?', [$fax['fax_client_id']]) : null;
$canShare = $client && $path && !$fax['fax_junk'] && linkRule($client) !== LINKS_OFF;
$title = $incoming ? 'Fax from ' . formatPhone($fax['fax_from']) : 'Fax to ' . formatPhone($fax['fax_to']);

pageHeader($title, $box === 'junk' ? 'received' : $box);
echo linkBoxes();
?>
<?php if ($fax['fax_junk']): ?>
    <div class="alert alert-secondary d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span><i class="bi bi-slash-circle me-2"></i>This is in Junk because <?= e(formatPhone($fax['fax_from'])) ?> is blocked.</span>
        <form method="post" action="/fax.php">
            <?= csrfField() ?>
            <input type="hidden" name="id" value="<?= (int) $fax['fax_id'] ?>">
            <input type="hidden" name="action" value="not_junk">
            <button class="btn btn-sm btn-secondary" type="submit">Not junk</button>
        </form>
    </div>
<?php endif; ?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <a class="small text-decoration-none" href="<?= e($back) ?>"><i class="bi bi-arrow-left"></i> Back</a>
        <h1 class="h3 mb-0"><?= e($title) ?></h1>
        <?php if (faxOtherName($fax)): ?><div class="text-body-secondary"><?= e(faxOtherName($fax)) ?></div><?php endif; ?>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($incoming && $fax['fax_client_id'] && isNanp(normalizeNumber($fax['fax_from']))): ?>
            <a class="btn btn-outline-secondary" href="<?= e(url('send.php', array_filter(['to' => $fax['fax_from'], 'to_name' => $fax['contact_name'], 'from' => (int) $fax['fax_number_id']]))) ?>"><i class="bi bi-reply me-1"></i>Reply</a>
        <?php endif; ?>
        <?php if ($path): ?>
            <a class="btn btn-outline-secondary" href="/file.php?id=<?= (int) $fax['fax_id'] ?>&dl=1"><i class="bi bi-download me-1"></i>Download</a>
            <a class="btn btn-outline-secondary" href="/file.php?id=<?= (int) $fax['fax_id'] ?>&amp;print=1" target="_blank"><i class="bi bi-printer me-1"></i>Open to print</a>
            <?php if ($fax['fax_client_id']): ?>
                <a class="btn btn-outline-secondary" href="/send.php?forward=<?= (int) $fax['fax_id'] ?>&amp;from=<?= (int) $fax['fax_number_id'] ?>"><i class="bi bi-forward me-1"></i>Forward</a>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($canShare): ?>
            <button class="btn btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="#linkModal" data-fill="{}"><i class="bi bi-link-45deg me-1"></i>Secure link</button>
        <?php endif; ?>
        <?php if (canConfirmFax($fax)): ?>
            <a class="btn btn-outline-secondary" href="/confirmation.php?id=<?= (int) $fax['fax_id'] ?>" target="_blank"><i class="bi bi-patch-<?= $fax['fax_status'] === 'delivered' ? 'check' : 'exclamation' ?> me-1"></i>Confirmation</a>
        <?php endif; ?>
        <?php if (!$incoming && $fax['fax_client_id'] && !$resendBlocker): ?>
            <form method="post" action="/fax.php" class="d-inline" data-confirm="Send this fax to <?= e(formatPhone($fax['fax_to'])) ?> again?">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= (int) $fax['fax_id'] ?>">
                <input type="hidden" name="action" value="resend">
                <button class="btn btn-<?= $fax['fax_status'] === 'failed' ? 'primary' : 'outline-secondary' ?>" type="submit"><i class="bi bi-arrow-repeat me-1"></i>Send again</button>
            </form>
        <?php elseif (!$incoming && $fax['fax_client_id']): ?>
<?php // Disabled buttons don't show tooltips, so the wrapper carries it ?>
            <span class="d-inline-block" tabindex="0" data-bs-toggle="tooltip" data-bs-title="<?= e($resendBlocker) ?>">
                <button class="btn btn-outline-secondary" type="button" disabled><i class="bi bi-arrow-repeat me-1"></i>Send again</button>
            </span>
        <?php endif; ?>
        <div class="dropdown">
            <button class="btn btn-outline-secondary" type="button" data-bs-toggle="dropdown" aria-label="More"><i class="bi bi-three-dots"></i></button>
            <ul class="dropdown-menu dropdown-menu-end">
                <?php if ($incoming && $fax['fax_read_at'] && !$admin): ?>
                    <li>
                        <form method="post" action="/fax.php">
                            <?= csrfField() ?>
                            <input type="hidden" name="id" value="<?= (int) $fax['fax_id'] ?>">
                            <input type="hidden" name="action" value="unread">
                            <button class="dropdown-item" type="submit"><i class="bi bi-envelope me-2"></i>Mark as unread</button>
                        </form>
                    </li>
                <?php endif; ?>
                <?php if ($admin || isClientAdmin($user)): ?>
                    <li><a class="dropdown-item" href="<?= $admin ? '/admin/audit.php' : '/activity.php' ?>?fax=<?= (int) $fax['fax_id'] ?>"><i class="bi bi-journal-text me-2"></i>Who opened it</a></li>
                <?php endif; ?>
                <?php if ($admin): ?>
                    <li><a class="dropdown-item" href="/admin/fax_debug.php?id=<?= (int) $fax['fax_id'] ?>"><i class="bi bi-bug me-2"></i>Debug view</a></li>
                <?php endif; ?>
                <?php if (canBlockSender($fax) && !$fax['fax_junk']): ?>
                    <li>
                        <form method="post" action="/fax.php" data-confirm="Block <?= e(formatPhone($fax['fax_from'])) ?><?= $fax['contact_name'] ? ' (' . e($fax['contact_name']) . ', one of your contacts)' : '' ?> for <?= $admin ? e($fax['client_name']) : 'your whole office' ?>? All of its faxes move to Junk, and new ones go there without an email. You can undo this.">
                            <?= csrfField() ?>
                            <input type="hidden" name="id" value="<?= (int) $fax['fax_id'] ?>">
                            <input type="hidden" name="action" value="junk">
                            <button class="dropdown-item" type="submit"><i class="bi bi-slash-circle me-2"></i>Block sender</button>
                        </form>
                    </li>
                    <?php if ($admin): ?>
                        <li>
                            <form method="post" action="/fax.php" data-confirm="Block <?= e(formatPhone($fax['fax_from'])) ?> for every client? Its faxes move to Junk everywhere. A client can still take it out of their own.">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= (int) $fax['fax_id'] ?>">
                                <input type="hidden" name="action" value="junk_everywhere">
                                <button class="dropdown-item" type="submit"><i class="bi bi-slash-circle-fill me-2"></i>Block for every client</button>
                            </form>
                        </li>
                    <?php endif; ?>
                <?php endif; ?>
                <li>
                    <form method="post" action="/fax.php" data-confirm="Delete this fax from the portal? This can't be undone.">
                        <?= csrfField() ?>
                        <input type="hidden" name="id" value="<?= (int) $fax['fax_id'] ?>">
                        <input type="hidden" name="action" value="delete">
                        <button class="dropdown-item text-danger" type="submit"><i class="bi bi-trash me-2"></i>Delete</button>
                    </form>
                </li>
            </ul>
        </div>
    </div>
</div>

<?php if ($fax['fax_status'] === 'waiting'): ?>
    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-3" id="waiting">
        <span><i class="bi bi-clock me-2"></i><?= strtotime($fax['fax_time']) > time() ? 'This fax goes out <strong>' . e(sendAtText($fax['fax_time'])) . '</strong>.' : 'This fax goes out within a minute or two.' ?></span>
        <div class="d-flex flex-wrap gap-2">
            <form method="post" action="/fax.php" class="d-flex gap-2">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= (int) $fax['fax_id'] ?>">
                <input type="hidden" name="action" value="send_when">
                <div class="input-group input-group-sm">
                    <span class="input-group-text"><i class="bi bi-clock"></i></span>
                    <input class="form-control" type="datetime-local" name="send_at" value="<?= e(date('Y-m-d\TH:i', max(time(), strtotime($fax['fax_time'])))) ?>" aria-label="Goes out at" required>
                    <button class="btn btn-outline-secondary" type="submit">Change time</button>
                </div>
            </form>
            <form method="post" action="/fax.php">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= (int) $fax['fax_id'] ?>">
                <button class="btn btn-sm btn-primary" type="submit" name="action" value="send_now"><i class="bi bi-send me-1"></i>Send now</button>
                <button class="btn btn-sm btn-outline-danger" type="submit" name="action" value="cancel">Cancel fax</button>
            </form>
        </div>
    </div>
<?php endif; ?>
<?php if ($help = faxHelp($fax, $resendBlocker)): ?>
    <?= faxHelpBox($help, $admin) ?>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-8 order-2 order-lg-1">
        <div class="card">
            <?php if ($path): ?>
                <iframe class="fax-viewer" src="/file.php?id=<?= (int) $fax['fax_id'] ?>#view=FitH" title="Fax"></iframe>
            <?php else: ?>
                <div class="card-body text-center text-body-secondary py-5">
                    <i class="bi bi-file-earmark-x display-6 d-block mb-2"></i>
                    <?php if ($fax['fax_purged_at']): ?>
                        The document was removed on <?= e(date('M j, Y', strtotime($fax['fax_purged_at']))) ?>.
                        <?php if ($keep = retentionDays($fax['fax_client_id'])): ?>
                            <div class="small mt-2">Faxes are kept here for <?= $keep ?> days. The details stay, but the document itself is removed.</div>
                        <?php endif; ?>
                    <?php elseif ($incoming && $fax['fax_status'] === 'received'): ?>
                        The fax is still downloading from the carrier. Check back in a minute.
                        <?php if ($admin && $fax['fax_download_error']): ?>
                            <div class="small mt-2">Last error: <?= e($fax['fax_download_error']) ?> (<?= (int) $fax['fax_download_attempts'] ?> tries)</div>
                        <?php endif; ?>
                    <?php elseif ($incoming && $fax['fax_status'] === 'failed'): ?>
                        Someone tried to send a fax but it didn't come through completely. Ask the sender to try again.
                    <?php elseif ($incoming): ?>
                        This fax is still coming in.
                    <?php elseif ($fax['fax_remote_id'] && (int) $fax['fax_download_attempts'] < 10 && in_array($fax['fax_status'], ['delivered', 'failed'], true)): ?>
                        Getting a copy of this fax from the fax service. Check back in a minute.
                    <?php elseif ($fax['fax_status'] === 'sending' && !$fax['fax_sent_by_user_id']): ?>
                        This fax is still being sent. A copy shows up here once it's delivered or fails.
                    <?php elseif (faxNotSent($fax) && (int) $fax['fax_download_attempts'] < 10): ?>
                        Getting a copy of this fax from the fax service so it can be sent again. Check back in a minute.
                    <?php else: ?>
                        No copy of this fax is stored here, so it can't be opened or sent again.
                        <?php if ($admin && $fax['fax_download_error']): ?>
                            <div class="small mt-2">Last error: <?= e($fax['fax_download_error']) ?> (<?= (int) $fax['fax_download_attempts'] ?> tries)</div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-lg-4 order-1 order-lg-2">
        <?php
        $handled = !empty($fax['fax_handled_at']);
        $showHandled = $incoming && $fax['fax_client_id'] && $fax['fax_status'] === 'received' && (!$admin || $handled);
        $showNote = $fax['fax_client_id'] && (!$admin || !empty($fax['fax_note']));
        ?>
        <?php if (($showHandled || $showNote) && schemaAtLeast(7)): ?>
            <div class="card mb-3" id="office">
                <?php if ($showHandled): ?>
                    <div class="card-body d-flex justify-content-between align-items-center gap-2">
                        <div>
                            <?php if ($handled): ?>
                                <i class="bi bi-person-check-fill text-success me-1"></i><strong><?= e($fax['handled_by_name'] ?? 'Someone') ?></strong> is handling this
                                <div class="small text-body-secondary">since <?= e(fmtDate($fax['fax_handled_at'])) ?></div>
                            <?php else: ?>
                                <span class="text-body-secondary">Nobody's handling this yet</span>
                            <?php endif; ?>
                        </div>
                        <?php if (!$admin): ?>
                            <form method="post" action="/fax.php">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= (int) $fax['fax_id'] ?>">
                                <input type="hidden" name="action" value="<?= $handled ? 'unhandle' : 'handle' ?>">
                                <button class="btn btn-sm btn-<?= $handled ? 'link' : 'outline-primary' ?> text-nowrap" type="submit"><?= $handled ? 'Undo' : 'I\'ll handle this' ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if ($showNote): ?>
                    <div class="card-body<?= $showHandled ? ' border-top' : '' ?>">
                        <?php if ($admin): ?>
                            <div class="small fw-semibold mb-1"><i class="bi bi-sticky me-1"></i>Note</div>
                            <div class="fax-note"><?= e($fax['fax_note']) ?></div>
                        <?php else: ?>
                            <form method="post" action="/fax.php">
                                <?= csrfField() ?>
                                <input type="hidden" name="id" value="<?= (int) $fax['fax_id'] ?>">
                                <input type="hidden" name="action" value="note">
                                <label class="form-label small fw-semibold" for="note"><i class="bi bi-sticky me-1"></i>Note for your office</label>
                                <textarea class="form-control form-control-sm" id="note" name="note" rows="2" maxlength="500" placeholder="Filed in the chart, waiting on Dr. Lee..."><?= e($fax['fax_note'] ?? '') ?></textarea>
                                <div class="d-flex justify-content-between align-items-center mt-2">
                                    <span class="small text-body-secondary"><?= $noteBy !== null || !empty($fax['fax_note_at']) ? e(($noteBy ?? 'Someone') . ', ' . fmtDateShort($fax['fax_note_at'])) : '' ?></span>
                                    <button class="btn btn-sm btn-outline-secondary" type="submit">Save note</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?= $client ? linkCard($fax) : '' ?>
        <div class="card">
            <div class="card-body">
                <dl class="fax-details mb-0">
                    <dt>Status</dt>
                    <dd><?= faxStatusBadge($fax) ?></dd>
                    <dt>From</dt>
                    <dd><?= e(formatPhone($fax['fax_from'])) ?><?= !$incoming && $fax['number_label'] ? ' <span class="text-body-secondary">(' . e($fax['number_label']) . ')</span>' : '' ?>
                        <?php if ($incoming && $fax['contact_name']): ?><div><?= e($fax['contact_name']) ?></div><?php endif; ?>
                        <?= $incoming ? $saveContactLink : '' ?></dd>
                    <dt>To</dt>
                    <dd>
                        <?= e(formatPhone($fax['fax_to'])) ?>
                        <?php if ($incoming && $fax['number_label']): ?><span class="text-body-secondary">(<?= e($fax['number_label']) ?>)</span><?php endif; ?>
                        <?php if (!$incoming && faxOtherName($fax)): ?><div><?= e(faxOtherName($fax)) ?></div><?php endif; ?>
                        <?= !$incoming ? $saveContactLink : '' ?>
                    </dd>
                    <?php if ($fax['fax_subject']): ?>
                        <dt>Subject</dt>
                        <dd><?= e($fax['fax_subject']) ?></dd>
                    <?php endif; ?>
                    <dt>Pages</dt>
                    <dd><?= $fax['fax_pages'] ? (int) $fax['fax_pages'] : 'Unknown' ?></dd>
                    <dt><?= $incoming ? 'Received' : ($fax['fax_status'] === 'waiting' ? 'Goes out' : 'Sent') ?></dt>
                    <dd><?= e(fmtDate($fax['fax_time'])) ?></dd>
                    <?php if ($fax['fax_batch'] && ($together = (int) val('SELECT COUNT(*) FROM faxes WHERE fax_batch = ? AND fax_deleted_at IS NULL', [$fax['fax_batch']])) > 1): ?>
                        <dt>Sent together</dt>
                        <dd><a href="/inbox.php?box=sent&amp;batch=<?= e($fax['fax_batch']) ?>">With <?= $together - 1 ?> other<?= $together === 2 ? '' : 's' ?></a></dd>
                    <?php endif; ?>
                    <?php if ($path && !empty($fax['fax_encrypted'])): ?>
                        <dt>Stored</dt>
                        <dd><i class="bi bi-lock-fill me-1"></i>Encrypted</dd>
                    <?php endif; ?>
                    <?php if (faxRemovalTime($fax) !== null): ?>
                        <dt>Kept until</dt>
                        <dd class="<?= faxRemovalSoon($fax) ? 'text-warning-emphasis' : '' ?>">
                            <?php if (faxRemovalSoon($fax)): ?><i class="bi bi-hourglass-split me-1"></i><?php endif; ?><?= e(ucfirst(faxRemovalDateText($fax))) ?>
                            <div class="small text-body-secondary">Then the document is removed. Download it to keep it longer.</div>
                        </dd>
                    <?php endif; ?>
                    <?php if (!$incoming): ?>
                        <dt>Sent by</dt>
                        <dd><?= e($fax['sent_by_name'] ?? faxSourceLabel($fax)) ?></dd>
                    <?php endif; ?>
                    <?php if ($incoming && $readBy): ?>
                        <dt>First opened</dt>
                        <dd><?= e($readBy) ?>, <?= e(fmtDate($fax['fax_read_at'])) ?></dd>
                    <?php endif; ?>
                    <?php if ($admin): ?>
                        <dt>Client</dt>
                        <dd><?= e($fax['client_name'] ?? 'Unassigned') ?></dd>
                    <?php endif; ?>
                </dl>
            </div>
        </div>
        <?php if ($admin): ?>
            <div class="card mt-3">
                <div class="card-header small d-flex justify-content-between align-items-center">
                    <span class="fw-semibold"><?= e(faxProviderName($fax['fax_provider'])) ?></span>
                    <a class="small" href="/admin/fax_debug.php?id=<?= (int) $fax['fax_id'] ?>"><i class="bi bi-bug me-1"></i>Debug view</a>
                </div>
                <div class="card-body small">
                    <dl class="fax-details mb-0">
                        <dt>Fax id</dt><dd><?= e($fax['fax_remote_id'] ?? 'none yet') ?></dd>
                        <dt>Call id</dt><dd class="text-break"><?= e($fax['fax_remote_callid'] ?? '') ?></dd>
                        <dt>Status</dt><dd><?= e(trim(($fax['fax_remote_status'] ?? '') . ' / ' . ($fax['fax_remote_state'] ?? ''), ' /')) ?></dd>
                        <?php if ($fax['fax_remote_detail']): ?><dt>Detail</dt><dd><?= e($fax['fax_remote_detail']) ?></dd><?php endif; ?>
                        <?php if ($fax['fax_remote_error']): ?><dt>Error</dt><dd><?= e($fax['fax_remote_error']) ?></dd><?php endif; ?>
                        <?php if ($fax['fax_remote_retries_left'] !== null): ?><dt>Retries left</dt><dd><?= (int) $fax['fax_remote_retries_left'] ?></dd><?php endif; ?>
                        <?php if ($fax['fax_remote_cost'] !== null): ?><dt>Cost</dt><dd>$<?= e(rtrim(rtrim($fax['fax_remote_cost'], '0'), '.') ?: '0') ?></dd><?php endif; ?>
                        <dt>File</dt><dd><?= $path ? e(humanBytes((int) $fax['fax_file_size'])) . (!empty($fax['fax_encrypted']) ? ', encrypted' : '') : 'none' ?></dd>
                    </dl>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
<?= $canShare ? linkModal($fax, $client, $admin) : '' ?>
<?= $canSaveContact ? contactModal([(int) $fax['fax_client_id'] => (string) $fax['client_name']], '/fax.php?id=' . (int) $fax['fax_id']) : '' ?>
<?php
pageFooter();
