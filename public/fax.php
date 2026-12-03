<?php
/*
 * One fax: the PDF, its details, and actions (download, forward, send again, mark unread, delete).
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
        copy($path, $dir . '/fax.pdf');
        $result = sendFax($user, $number, $fax['fax_to'], $dir . '/fax.pdf', (int) ($fax['fax_pages'] ?: pdfPageCount($dir . '/fax.pdf')), [
            'recipient_name' => (string) $fax['fax_recipient_name'],
            'subject' => (string) $fax['fax_subject'],
        ]);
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

// Opening a received fax marks it read for the client (PittPC staff looking at it doesn't)
if (!$admin && $fax['fax_direction'] === 'in' && $fax['fax_status'] === 'received' && !$fax['fax_read_at']) {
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
$title = $incoming ? 'Fax from ' . formatPhone($fax['fax_from']) : 'Fax to ' . formatPhone($fax['fax_to']);

pageHeader($title, $box);
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <a class="small text-decoration-none" href="<?= e($back) ?>"><i class="bi bi-arrow-left"></i> Back</a>
        <h1 class="h3 mb-0"><?= e($title) ?></h1>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($incoming && $fax['fax_client_id'] && isNanp(normalizeNumber($fax['fax_from']))): ?>
            <a class="btn btn-outline-secondary" href="/send.php?to=<?= e($fax['fax_from']) ?>&amp;from=<?= (int) $fax['fax_number_id'] ?>"><i class="bi bi-reply me-1"></i>Reply</a>
        <?php endif; ?>
        <?php if ($path): ?>
            <a class="btn btn-outline-secondary" href="/file.php?id=<?= (int) $fax['fax_id'] ?>&dl=1"><i class="bi bi-download me-1"></i>Download</a>
            <a class="btn btn-outline-secondary" href="/file.php?id=<?= (int) $fax['fax_id'] ?>" target="_blank"><i class="bi bi-printer me-1"></i>Open to print</a>
            <?php if ($fax['fax_client_id']): ?>
                <a class="btn btn-outline-secondary" href="/send.php?forward=<?= (int) $fax['fax_id'] ?>&amp;from=<?= (int) $fax['fax_number_id'] ?>"><i class="bi bi-forward me-1"></i>Forward</a>
            <?php endif; ?>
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
                <?php if ($admin): ?>
                    <li><a class="dropdown-item" href="/admin/fax_debug.php?id=<?= (int) $fax['fax_id'] ?>"><i class="bi bi-bug me-2"></i>Debug view</a></li>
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
                        <?php if (retentionDays()): ?>
                            <div class="small mt-2">Faxes are kept here for <?= retentionDays() ?> days. The details stay, but the document itself is removed.</div>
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
                    <?php elseif ($fax['fax_skyetel_id'] && (int) $fax['fax_download_attempts'] < 10 && in_array($fax['fax_status'], ['delivered', 'failed'], true)): ?>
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
        <div class="card">
            <div class="card-body">
                <dl class="fax-details mb-0">
                    <dt>Status</dt>
                    <dd><?= faxStatusBadge($fax) ?></dd>
                    <dt>From</dt>
                    <dd><?= e(formatPhone($fax['fax_from'])) ?><?= !$incoming && $fax['number_label'] ? ' <span class="text-body-secondary">(' . e($fax['number_label']) . ')</span>' : '' ?></dd>
                    <dt>To</dt>
                    <dd>
                        <?= e(formatPhone($fax['fax_to'])) ?>
                        <?php if ($incoming && $fax['number_label']): ?><span class="text-body-secondary">(<?= e($fax['number_label']) ?>)</span><?php endif; ?>
                        <?php if (!$incoming && $fax['fax_recipient_name']): ?><div><?= e($fax['fax_recipient_name']) ?></div><?php endif; ?>
                    </dd>
                    <?php if ($fax['fax_subject']): ?>
                        <dt>Subject</dt>
                        <dd><?= e($fax['fax_subject']) ?></dd>
                    <?php endif; ?>
                    <dt>Pages</dt>
                    <dd><?= $fax['fax_pages'] ? (int) $fax['fax_pages'] : 'Unknown' ?></dd>
                    <dt><?= $incoming ? 'Received' : 'Sent' ?></dt>
                    <dd><?= e(fmtDate($fax['fax_time'])) ?></dd>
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
                    <span class="fw-semibold">Skyetel</span>
                    <a class="small" href="/admin/fax_debug.php?id=<?= (int) $fax['fax_id'] ?>"><i class="bi bi-bug me-1"></i>Debug view</a>
                </div>
                <div class="card-body small">
                    <dl class="fax-details mb-0">
                        <dt>Fax id</dt><dd><?= e($fax['fax_skyetel_id'] ?? 'none yet') ?></dd>
                        <dt>Call id</dt><dd class="text-break"><?= e($fax['fax_skyetel_callid'] ?? '') ?></dd>
                        <dt>Status</dt><dd><?= e(trim(($fax['fax_skyetel_status'] ?? '') . ' / ' . ($fax['fax_skyetel_state'] ?? ''), ' /')) ?></dd>
                        <?php if ($fax['fax_skyetel_detail']): ?><dt>Detail</dt><dd><?= e($fax['fax_skyetel_detail']) ?></dd><?php endif; ?>
                        <?php if ($fax['fax_skyetel_error']): ?><dt>Error</dt><dd><?= e($fax['fax_skyetel_error']) ?></dd><?php endif; ?>
                        <?php if ($fax['fax_skyetel_retries_left'] !== null): ?><dt>Retries left</dt><dd><?= (int) $fax['fax_skyetel_retries_left'] ?></dd><?php endif; ?>
                        <?php if ($fax['fax_skyetel_cost'] !== null): ?><dt>Cost</dt><dd>$<?= e(rtrim(rtrim($fax['fax_skyetel_cost'], '0'), '.') ?: '0') ?></dd><?php endif; ?>
                        <dt>File</dt><dd><?= $path ? e(humanBytes((int) $fax['fax_file_size'])) : 'none' ?></dd>
                    </dl>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php
pageFooter();
