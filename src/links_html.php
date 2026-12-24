<?php
/*
 * The parts of the secure links' pages for the office: the window that makes one, the box with a new link or password,
 * and the list on a fax's page. public/links.php does what their buttons ask.
 */

/** The window on a fax's page that makes a link. $client has the client's columns. */
function linkModal(array $fax, array $client, bool $admin): string
{
    $always = linkRule($client) === LINKS_WITH_PASSWORD;
    $name = trim((string) $client['client_name']);
    ob_start();
    ?>
<dialog class="dialog dialog-lg dialog-scrollable" id="linkModal" aria-labelledby="linkModalTitle">
    <form method="post" action="/links.php">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="make">
        <input type="hidden" name="fax_id" value="<?= (int) $fax['fax_id'] ?>" data-keep>
        <div class="dialog-header">
            <h2 id="linkModalTitle" class="dialog-title h5">Share with a secure link</h2>
            <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="Close"></button>
        </div>
        <div class="dialog-body">
            <p class="small fg-secondary">For someone who doesn't use this portal. They open the document in their browser, without an account.</p>
            <div class="row g-5 mb-5">
                <div class="md:col-6">
                    <label class="form-label" for="linkFor">Who is it for?</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-person"></i></span>
                        <input class="form-control" id="linkFor" name="for" maxlength="200" placeholder="Valley Cardiology, medical records" required>
                    </div>
                    <div class="form-text">Only for you to see. It isn't in the email.</div>
                </div>
                <div class="md:col-6">
                    <label class="form-label" for="linkEmail">Email it to <span class="fg-secondary small">(optional)</span></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                        <input class="form-control" type="email" id="linkEmail" name="email" maxlength="254" placeholder="records@example.com" autocomplete="off">
                    </div>
                    <div class="form-text">Leave empty to get the link and send it yourself.</div>
                </div>
                <div class="md:col-6">
                    <label class="form-label" for="linkExpiry">Works for</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-clock"></i></span>
                        <select class="form-control" id="linkExpiry" name="expiry">
                            <?php foreach (LINK_EXPIRY as $k => $label): ?><option value="<?= e($k) ?>"<?= $k === '7 days' ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <input class="form-control mt-3 d-none" type="datetime-local" id="linkUntil" name="until" value="<?= date('Y-m-d\T17:00', strtotime('+7 days')) ?>"
                           min="<?= date('Y-m-d\TH:i') ?>" max="<?= date('Y-m-d\TH:i', strtotime('+' . LINK_MAX_DAYS . ' days')) ?>" aria-label="Stops working at">
                </div>
                <div class="md:col-6">
                    <label class="form-label" for="linkViews">Can be opened</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-eye"></i></span>
                        <input class="form-control" type="number" id="linkViews" name="views" min="1" max="<?= LINK_MAX_VIEWS ?>" value="3" required>
                        <span class="input-group-text">times</span>
                    </div>
                    <div class="form-text">Each time gives them <?= LINK_OPEN_MINUTES ?> minutes to read, print or download it.</div>
                </div>
            </div>
            <div class="fw-semibold mb-3 border-top pt-5">How do you make sure it's them?</div>
            <div class="form-field mb-3">
                <input class="radio" type="radio" name="access" value="password" id="linkWithPassword" checked>
                <label for="linkWithPassword">They call you for a password</label>
                <div class="form-text mt-0">The document stays locked until then. You check who's calling and read them the password, which is never in the email.</div>
                <div class="mt-3" id="linkPasswordWrap">
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-key"></i></span>
                        <input class="form-control" type="password" id="linkPassword" name="password" maxlength="60" autocomplete="new-password" aria-label="Password" data-password>
                        <?= showPasswordButton('#linkPassword') ?>
                        <button class="btn btn-outline theme-secondary" type="button" data-generate-password="#linkPassword" data-digits>Generate</button>
                    </div>
                    <div class="form-text">At least 8 letters or digits. You can look it up again on this page when they call.</div>
                </div>
            </div>
            <?php if ($always): ?>
                <div class="small fg-secondary mb-5"><i class="bi bi-lock me-1"></i>Links to <?= $admin ? e($name) . '\'s' : 'your' ?> faxes always need a password.</div>
            <?php else: ?>
                <div class="form-field mb-5">
                    <input class="radio" type="radio" name="access" value="open" id="linkOpen">
                    <label for="linkOpen">No password. They call to confirm they received it</label>
                    <div class="form-text mt-0">You find out afterwards whether the right person got it.</div>
                    <div class="alert theme-warning small py-3 px-5 mt-3 mb-0 d-none" id="linkOpenWarning"><i class="bi bi-exclamation-triangle me-1"></i>Anyone who gets the link can open the document. Use a password for anything private, such as medical records.</div>
                </div>
            <?php endif; ?>
            <div class="mb-5">
                <label class="form-label" for="linkPhone">Phone number they should call</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-telephone"></i></span>
                    <input class="form-control" type="tel" id="linkPhone" name="phone" maxlength="40" value="<?= e($client['client_phone'] ?? '') ?>" placeholder="(412) 555-0100 ext. 2" required>
                </div>
                <div class="form-text"><?= $admin ? e($name) . '\'s' : 'Your office\'s' ?>, not the fax number. It's also there for whoever gets the link by mistake.</div>
            </div>
            <div class="form-field">
                <div class="switch"><input type="checkbox" role="switch" switch name="notify" value="1" id="linkNotify" checked></div>
                <label for="linkNotify">Email me when it's first opened</label>
                <div class="form-text mt-0">You always get an email when someone says it isn't for them, or types a wrong password <?= LINK_PASSWORD_TRIES ?> times.</div>
            </div>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-outline theme-secondary" data-bs-dismiss="dialog">Cancel</button>
            <button type="submit" class="btn btn-solid theme-primary"><i class="bi bi-link-45deg"></i><span id="linkSubmit">Make link</span></button>
        </div>
    </form>
</dialog>
    <?php
    return (string) ob_get_clean();
}

/** The link that was just made, or the password that was just asked for. Shown once, on the page the person goes back to. */
function linkBoxes(): string
{
    $made = $_SESSION['link_made'] ?? null;
    $asked = $_SESSION['link_password'] ?? null;
    unset($_SESSION['link_made'], $_SESSION['link_password']);
    ob_start();
    if ($made): ?>
        <div class="alert theme-success" id="linkMade">
            <div class="fw-semibold mb-1"><?= $made['emailed'] ? 'Emailed to ' . e($made['email']) : 'Secure link for ' . e($made['for']) ?></div>
            <?php if ($made['emailed'] === false): ?>
                <div class="mb-3"><i class="bi bi-exclamation-triangle me-1"></i>The email to <?= e($made['email']) ?> couldn't be sent. The link works, so send it to them yourself.</div>
            <?php endif; ?>
            <div class="small mb-3">It works until <?= e(fmtDate($made['until'])) ?>. <?= $made['emailed'] ? 'If the email gets lost, you can also send them the link yourself. ' : 'Send it to them yourself. ' ?>It isn't shown again.</div>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-link-45deg"></i></span>
                <span class="form-control text-truncate font-monospace small" id="linkUrl"><?= e($made['url']) ?></span>
                <button class="btn btn-solid theme-success" type="button" data-copy="#linkUrl">Copy</button>
            </div>
            <?php if ($made['password'] !== null): ?>
                <div class="small mt-5 mb-1">When they call <?= e($made['phone']) ?>, check that it's them, then read them this password. Don't send it along with the link.</div>
                <div class="input-group link-password">
                    <span class="input-group-text"><i class="bi bi-key"></i></span>
                    <span class="form-control font-monospace" id="linkMadePassword"><?= e($made['password']) ?></span>
                    <button class="btn btn-outline theme-success" type="button" data-copy="#linkMadePassword">Copy</button>
                </div>
            <?php else: ?>
                <div class="small mt-3">It asks them to call <?= e($made['phone']) ?> to confirm they received it. When they do, press <strong>They called</strong> under Secure links.</div>
            <?php endif; ?>
        </div>
    <?php endif;
    if ($asked): ?>
        <div class="alert theme-info" id="linkPasswordBox">
            <div class="fw-semibold mb-3">Password for <?= e($asked['for']) ?></div>
            <div class="input-group link-password">
                <span class="input-group-text"><i class="bi bi-key"></i></span>
                <span class="form-control font-monospace fs-lg" id="linkAskedPassword"><?= e($asked['password']) ?></span>
                <button class="btn btn-outline theme-secondary" type="button" data-copy="#linkAskedPassword">Copy</button>
            </div>
            <div class="small mt-3">Spaces and dashes don't matter when they type it.</div>
        </div>
    <?php endif;
    return (string) ob_get_clean();
}

function linkBadge(array $link): string
{
    $state = linkState($link);
    $color = ['active' => 'success', 'not_me' => 'danger', 'locked' => 'danger', 'used' => 'secondary', 'expired' => 'secondary'][$state] ?? 'secondary';
    return '<span class="badge theme-' . $color . '">' . e(LINK_STATES[$state]) . '</span>';
}

/** "Opened 1 of 3, last Dec 24, 3:10 PM" */
function linkViewsText(array $link): string
{
    $views = (int) $link['link_views'];
    return $views ? 'Opened ' . $views . ' of ' . (int) $link['link_max_views'] . ($link['last_view'] ? ', last ' . fmtDateShort($link['last_view']) : '') : 'Not opened yet, ' . (int) $link['link_max_views'] . ' view' . ((int) $link['link_max_views'] === 1 ? '' : 's');
}

/** Whether they've called: for the password, or to confirm they received it */
function linkCallText(array $link): string
{
    if ($link['link_called_at']) {
        return 'Called ' . fmtDateShort($link['link_called_at']) . ', ' . $link['link_called_by'] . ' checked who it was';
    }
    if (linkState($link) === 'active') {
        return $link['link_password_hash'] !== null ? 'Hasn\'t called for the password yet' : 'Hasn\'t called to confirm yet';
    }
    return '';
}

/** What can be done with a link: the call, and turning it off. $back: the page to return to. */
function linkButtons(array $link, string $back, bool $menu = false): string
{
    $id = (int) $link['link_id'];
    $state = linkState($link);
    $hidden = csrfField() . '<input type="hidden" name="link_id" value="' . $id . '"><input type="hidden" name="back" value="' . e($back) . '">';
    $class = $menu ? 'menu-item' : 'btn btn-sm btn-outline theme-secondary';
    $icon = fn (string $name) => '<i class="bi bi-' . $name . '"></i>';
    $parts = [];
    $password = $link['link_password_hash'] !== null;
    if ($password ? $state === 'active' && $link['link_password'] !== null : !$link['link_called_at'] && in_array($state, ['active', 'used', 'expired'], true)) {
        $parts[] = '<button class="' . $class . '" type="button" data-bs-toggle="dialog" data-bs-target="#calledModal" data-title="' . ($password ? 'Password for ' : 'Call from ') . e($link['link_for']) . '" data-password-link="' . (int) $password . '"'
            . ' data-fill="' . e(json_encode(['link_id' => $id])) . '">' . $icon('telephone-inbound') . ($password && $link['link_called_at'] ? 'Show password' : 'They called') . '</button>';
    }
    if ($state === 'active') {
        $parts[] = '<form method="post" action="/links.php" class="' . ($menu ? '' : 'd-inline') . '" data-confirm="Turn off the link for ' . e($link['link_for']) . '? It stops working right away.">' . $hidden
            . '<input type="hidden" name="action" value="off"><button class="' . $class . ($menu ? ' fg-danger' : '') . '" type="submit">' . $icon('slash-circle') . 'Turn off</button></form>';
    }
    return implode($menu ? '' : ' ', $parts);
}

/** The window that comes before a password is shown, or a call is written down */
function calledModal(string $back): string
{
    return '<dialog class="dialog dialog-scrollable" id="calledModal" aria-labelledby="calledModalTitle"><form method="post" action="/links.php">'
        . csrfField()
        . '<input type="hidden" name="action" value="called"><input type="hidden" name="link_id" value=""><input type="hidden" name="back" value="' . e($back) . '" data-keep>'
        . '<div class="dialog-header"><h2 class="dialog-title h5" id="calledModalTitle">They called</h2><button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="Close"></button></div>'
        . '<div class="dialog-body"><p class="fw-semibold mb-3">First make sure it\'s really them:</p><ul class="mb-5">'
        . '<li class="mb-1">Ask who they are, and what document they\'re expecting.</li>'
        . '<li class="mb-1">Ask for something you can check, such as their office\'s address or the patient\'s date of birth. Let them say it, don\'t read it to them.</li>'
        . '<li>Not sure? Hang up and call them back on a number you already have, not one they give you.</li></ul>'
        . '<div class="form-field"><input class="check" type="checkbox" name="checked" value="1" id="calledChecked" required>'
        . '<label for="calledChecked">I checked, and it\'s the right person</label></div>'
        . '<div class="form-text">This goes in the activity log with your name.</div></div>'
        . '<div class="dialog-footer"><button type="button" class="btn btn-outline theme-secondary" data-bs-dismiss="dialog">Cancel</button>'
        . '<button type="submit" class="btn btn-solid theme-primary" id="calledSubmit">Show the password</button></div></form></dialog>';
}

/** The links of one fax, on its page */
function linkCard(array $fax): string
{
    $links = all(linkSql() . ' WHERE l.link_fax_id = ? ORDER BY l.link_id DESC LIMIT 6', [$fax['fax_id']]);
    if (!$links) {
        return '';
    }
    $back = '/fax.php?id=' . (int) $fax['fax_id'] . '#links';
    $html = '<div class="card mb-5" id="links"><div class="card-header fw-semibold small"><i class="bi bi-link-45deg me-1"></i>Secure links</div><ul class="list-group list-group-flush">';
    foreach (array_slice($links, 0, 5) as $link) {
        $active = linkState($link) === 'active';
        $lines = array_filter([
            $link['link_email'] ? 'To ' . $link['link_email'] : '',
            linkViewsText($link),
            linkCallText($link),
            $active ? 'Works until ' . fmtDate($link['link_expires_at']) : '',
        ]);
        $buttons = linkButtons($link, $back);
        $html .= '<li class="list-group-item"><div class="d-flex justify-content-between align-items-start gap-3"><span class="fw-semibold text-break">' . e($link['link_for']) . '</span>' . linkBadge($link) . '</div>'
            . '<div class="small fg-secondary">' . implode('', array_map(fn ($l) => '<div class="text-break">' . e($l) . '</div>', $lines)) . '</div>'
            . ($buttons !== '' ? '<div class="d-flex flex-wrap gap-3 mt-3">' . $buttons . '</div>' : '') . '</li>';
    }
    if (count($links) > 5) {
        $html .= '<li class="list-group-item small"><a href="/links.php?fax=' . (int) $fax['fax_id'] . '">All links to this fax</a></li>';
    }
    return $html . '</ul></div>' . calledModal($back);
}
