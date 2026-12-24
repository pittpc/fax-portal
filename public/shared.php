<?php
/*
 * A secure link (src/links.php), for someone without an account here.
 *
 * GET shows an empty page. assets/shared.js takes the link's code from after the # of the address and posts it back, or
 * the person pastes it. Nothing is counted as a view until they press the button, so mail filters that open links to
 * check them don't use any up. ?doc= streams the document to a browser that was let in.
 */
define('NO_SESSION', true);
require dirname(__DIR__) . '/src/bootstrap.php';
waitForDatabaseUpdate();

header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');

if (get('doc') !== '') {
    $link = one(linkSql() . ' WHERE l.link_id = ?', [(int) get('doc')]);
    $stream = null;
    if ($link && linkOpenUntil($link)) {
        try {
            $stream = openFaxStream($link);
        } catch (RuntimeException $e) {
            error_log('Link ' . $link['link_id'] . ' can\'t be opened: ' . $e->getMessage());
        }
    }
    if (!$stream) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit('This document isn\'t open any more. Go back to your link to open it again.');
    }
    if ($download = get('dl') === '1') {
        auditLink($link, 'link_downloaded');
    }
    streamFax($link, $stream, $download);
    exit;
}

header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'self'");

$token = preg_match('/[a-f0-9]{40}/', post('token'), $m) ? $m[0] : '';
$link = isPost() ? linkByToken($token) : null;
$screen = isPost() ? 'unknown' : 'start';
$error = null;
$until = null;

if ($link) {
    $state = linkState($link);
    $until = linkOpenUntil($link);
    $screen = $until ? 'open' : ($state === 'active' ? 'ask' : 'over');

    if (post('step') === 'not_me' && in_array($state, ['active', 'used', 'expired'], true)) {
        if (endFaxLink((int) $link['link_id'], 'not_me')) {
            auditLink($link, 'link_not_me', $link['link_views'] ? 'It had been opened ' . ($link['link_views'] == 1 ? 'once' : $link['link_views'] . ' times') : 'It was never opened');
        }
        $screen = 'thanks';
    } elseif (post('step') === 'open' && $screen === 'ask') {
        $answer = post('mine') !== '1' ? 'mine' : ($link['link_password_hash'] === null ? 'right' : (post('password') === '' ? 'empty' : tryLinkPassword($link, post('password'))));
        $error = ['mine' => 'Tick the box to say it\'s meant for you.', 'empty' => 'Type the password.', 'wrong' => 'That password isn\'t right. Check it with ' . $link['client_name'] . '.'][$answer] ?? null;
        if ($answer === 'locked') {
            $screen = 'over';
        } elseif ($answer === 'right') {
            try {
                openFaxStream($link); // before a view is used up on a document that can't be shown
                $screen = openFaxLink($link) ? 'open' : 'over';
            } catch (RuntimeException $e) {
                error_log('Link ' . $link['link_id'] . ' can\'t be opened: ' . $e->getMessage());
                $screen = 'broken';
            }
        }
        $link = linkByToken($token);
        $until = $screen === 'open' ? linkOpenUntil($link) : null;
    }
}

$office = $link ? e($link['client_name']) : '';
$call = $link ? $office . ' at ' . phoneLink($link['link_phone']) : '';
$step = fn (string $name) => '<input type="hidden" name="token" value="' . e($token) . '"><input type="hidden" name="step" value="' . $name . '">';
$notMine = fn (string $class) => '<form method="post" action="/shared.php" data-confirm="Turn off this link and tell ' . e($link['client_name'] ?? '') . ' it reached the wrong person?">' . $step('not_me')
    . '<button class="btn btn-link ' . $class . '" type="submit">This isn\'t for me</button></form>';

// Just the changed part for shared.js, or a whole page
$part = ($_SERVER['HTTP_X_PART'] ?? '') === '1';
if (!$part) {
    pageHeader('Secure link', '', true);
    echo '<div class="share-wrap" id="shared" aria-live="polite">';
}
?>
<div class="card shadow-sm share-card<?= $screen === 'open' ? ' is-open' : '' ?>" data-screen="<?= $screen ?>"<?= $until ? ' data-close-in="' . max(1, $until - time()) . '"' : '' ?>>
    <div class="card-body p-4">
    <?php if ($screen === 'start' || $screen === 'unknown'): ?>
        <h1 class="h4 mb-3"><i class="bi bi-link-45deg me-2"></i>Open a secure link</h1>
        <?php if ($screen === 'unknown'): ?>
            <div class="alert alert-warning">This link isn't complete, or it was never right. Open it from the email again, or paste the whole link here. If that doesn't help, call the office that sent it to you.</div>
        <?php endif; ?>
        <form method="post" action="/shared.php">
            <label class="form-label" for="shareCode">Paste the link, or the code from the email</label>
            <div class="input-group mb-3">
                <span class="input-group-text"><i class="bi bi-link-45deg"></i></span>
                <input class="form-control" id="shareCode" name="token" autocomplete="off" required>
            </div>
            <button class="btn btn-primary w-100" type="submit">Continue</button>
        </form>
    <?php elseif ($screen === 'ask'): ?>
        <h1 class="h4 mb-1"><?= $office ?> sent you a document</h1>
        <p class="text-body-secondary mb-3">You can open it until <?= e(linkTime($link['link_expires_at'])) ?>. <?= ($left = $link['link_max_views'] - $link['link_views']) == 1 ? 'It opens once more, so do this when you\'re ready to read it.' : $left . ' views left.' ?></p>
        <?php if ($error): ?><div class="alert alert-danger py-2" role="alert"><?= e($error) ?></div><?php endif; ?>
        <form method="post" action="/shared.php">
            <?= $step('open') ?>
            <?php if ($link['link_password_hash'] !== null): ?>
                <label class="form-label" for="sharePassword">Password</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-key"></i></span>
                    <input class="form-control" type="password" id="sharePassword" name="password" maxlength="100" autocomplete="off" autocapitalize="off" spellcheck="false" required>
                    <?= showPasswordButton('#sharePassword') ?>
                </div>
                <div class="form-text mb-3">Don't have it? Call <?= $call ?>. They'll check who you are, then read it to you.</div>
            <?php endif; ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="mine" value="1" id="shareMine" required<?= post('mine') === '1' ? ' checked' : '' ?>>
                <label class="form-check-label" for="shareMine">This document is meant for me or my office</label>
            </div>
            <button class="btn btn-primary w-100" type="submit"><i class="bi bi-file-earmark-lock me-1"></i>Open the document</button>
        </form>
        <div class="border-top mt-4 pt-3 small">
            <strong>Got this by mistake?</strong> Please don't open it. Call <?= $call ?>, or let them know here:
            <?= $notMine('btn-sm px-0') ?>
        </div>
    <?php elseif ($screen === 'open'): ?>
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
            <div>
                <h1 class="h4 mb-1">Document from <?= $office ?></h1>
                <div class="small text-body-secondary">Open here until <?= e(date('g:i A T', $until)) ?>. <?= ($left = $link['link_max_views'] - $link['link_views']) > 0 ? 'After that you can open it ' . ($left == 1 ? 'once more.' : $left . ' more times.') : 'That was the last view, so save it if you need it later.' ?></div>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <a class="btn btn-primary" href="/shared.php?doc=<?= (int) $link['link_id'] ?>&amp;dl=1"><i class="bi bi-download me-1"></i>Download</a>
                <a class="btn btn-outline-secondary" href="/shared.php?doc=<?= (int) $link['link_id'] ?>" target="_blank"><i class="bi bi-box-arrow-up-right me-1"></i>Open to print</a>
            </div>
        </div>
        <?php if ($link['link_password_hash'] === null && !$link['link_called_at']): ?>
            <div class="alert alert-info mt-3 mb-0"><i class="bi bi-telephone me-2"></i>Please call <?= $call ?> to confirm you received it.</div>
        <?php endif; ?>
        <iframe class="fax-viewer mt-3 d-none d-md-block border" src="/shared.php?doc=<?= (int) $link['link_id'] ?>#view=FitH" title="Document" loading="lazy"></iframe>
        <div class="small mt-3 d-flex flex-wrap align-items-center gap-2">
            <span><strong>Not meant for you?</strong> Please delete any copy you saved, and call <?= $call ?> or let them know here:</span> <?= $notMine('btn-sm p-0') ?>
        </div>
    <?php elseif ($screen === 'thanks'): ?>
        <h1 class="h4 mb-2"><i class="bi bi-check-circle me-2 text-success"></i>Thank you for telling us</h1>
        <p class="mb-0">The link is turned off, and <?= $office ?> will hear about it. Please delete the email, and anything you saved or printed.</p>
    <?php elseif ($screen === 'broken'): ?>
        <h1 class="h4 mb-2">The document can't be opened right now</h1>
        <p class="mb-0">Please try again later, or call <?= $call ?>. This didn't use up a view.</p>
    <?php else: ?>
        <h1 class="h4 mb-2">This link doesn't work any more</h1>
        <p class="mb-0"><?= ['expired' => 'It worked until ' . e(linkTime($link['link_expires_at'])) . '.', 'used' => 'It was opened as many times as it allows.',
            'locked' => 'It was locked after too many wrong passwords.'][linkState($link)] ?? 'It was turned off, or the document was removed.' ?>
            If you still need the document, call <?= $call ?>.</p>
    <?php endif; ?>
    </div>
</div>
<?php
if ($part) {
    exit;
}
?>
<noscript><div class="text-center small mt-3 share-note">Copy the code from the email and paste it above.</div></noscript>
<div class="text-center small mt-3 share-note"><?= e(config('app_name')) ?> by <?= e(config('company_name')) ?></div>
</div>
<script src="<?= e(asset('shared.js')) ?>"></script>
<?php
pageFooter();
