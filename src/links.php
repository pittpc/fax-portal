<?php
/*
 * Secure links: one fax, for someone without an account here (public/shared.php shows it to them).
 *
 * The link's secret is only stored hashed, and travels after the # of the address, which browsers don't send along: so it
 * stays out of server logs, and mail filters that open links to check them can't use up a view. Neither the email nor
 * the page says anything about the fax itself, only which office it's from and the number to call. The document can be
 * seen after the password, and for LINK_OPEN_MINUTES in that browser. Each time it's opened counts as a view.
 */

const LINK_EXPIRY = ['1 hour' => '1 hour', '1 day' => '1 day', '3 days' => '3 days', '7 days' => '7 days', '14 days' => '14 days', '30 days' => '30 days', 'pick' => 'Until a date I pick'];
const LINK_MAX_DAYS = 30;
const LINK_MAX_VIEWS = 100;
const LINK_OPEN_MINUTES = 30;
const LINK_PASSWORD_TRIES = 5;

/** What a client's people may do. $client has the client's columns. */
const LINKS_OFF = 0;
const LINKS_ON = 1;
const LINKS_WITH_PASSWORD = 2;

function linkRule(array $client): int
{
    $rule = (int) $client['client_links'];
    return $rule === LINKS_ON && $client['client_encrypt_faxes'] ? LINKS_WITH_PASSWORD : $rule;
}

/** Why a link doesn't work any more, or 'active' */
const LINK_STATES = [
    'active' => 'Works',
    'off' => 'Turned off',
    'not_me' => 'Not for them',
    'locked' => 'Locked',
    'gone' => 'Document gone',
    'rule' => 'Not allowed any more',
    'expired' => 'Expired',
    'used' => 'All views used',
];

/** Works for rows from linkSql() */
function linkState(array $link): string
{
    return match (true) {
        $link['link_ended_at'] !== null => $link['link_ended_why'] ?? 'off',
        $link['fax_deleted_at'] !== null || $link['fax_file'] === null => 'gone',
        $link['client_archived_at'] !== null || linkRule($link) === LINKS_OFF || (linkRule($link) === LINKS_WITH_PASSWORD && $link['link_password_hash'] === null) => 'rule',
        strtotime($link['link_expires_at']) <= time() => 'expired',
        (int) $link['link_views'] >= (int) $link['link_max_views'] => 'used',
        default => 'active',
    };
}

/** The same as linkState() === 'active', in SQL: l the link, f its fax, c the client */
function linkActiveSql(): string
{
    return 'l.link_ended_at IS NULL AND f.fax_deleted_at IS NULL AND f.fax_file IS NOT NULL AND c.client_archived_at IS NULL
        AND l.link_expires_at > NOW() AND l.link_views < l.link_max_views AND c.client_links <> ' . LINKS_OFF . '
        AND (l.link_password_hash IS NOT NULL OR (c.client_links = ' . LINKS_ON . ' AND c.client_encrypt_faxes = 0))';
}

const LINK_TABLES = 'fax_links l JOIN faxes f ON f.fax_id = l.link_fax_id JOIN clients c ON c.client_id = f.fax_client_id';

function linkSql(): string
{
    return 'SELECT l.*, f.*, c.client_name, c.client_phone, c.client_archived_at, c.client_links, c.client_encrypt_faxes, n.number_label, n.number_digits, '
        . faxPeopleColumns() . ', (SELECT MAX(view_at) FROM fax_link_views WHERE view_link_id = l.link_id) AS last_view
        FROM ' . LINK_TABLES . ' LEFT JOIN fax_numbers n ON n.number_id = f.fax_number_id' . faxPeopleJoins();
}

/** A link on a fax this user may see, or null */
function findLinkForUser(array $user, int $linkId): ?array
{
    [$scope, $params] = faxScope($user);
    return one(linkSql() . " WHERE l.link_id = ? AND f.fax_deleted_at IS NULL AND $scope", array_merge([$linkId], $params));
}

// ---------------------------------------------------------------- making one

/** A phone number for people to read and call, or null when it isn't one. Extensions are fine. */
function officePhone(string $text): ?string
{
    $text = trim(preg_replace('/\s+/', ' ', $text));
    $digits = preg_replace('/\D+/', '', $text);
    if (mb_strlen($text) > 40 || strlen($digits) < 10 || !preg_match('/^[0-9+().\-\/ ]+(?:,? ?(?:x|ext\.?|extension|#) ?\d+)?$/i', $text)) {
        return null;
    }
    return preg_match('/[a-z#]/i', $text) || !isNanp(normalizeNumber($digits)) ? $text : formatPhone(normalizeNumber($digits));
}

/** The number as a link that phones can dial */
function phoneLink(string $phone): string
{
    $digits = preg_replace('/\D+/', '', preg_split('/x|ext|#/i', $phone)[0]);
    return '<a class="text-nowrap" href="tel:' . e((strlen($digits) === 10 ? '+1' : '+') . $digits) . '">' . e($phone) . '</a>';
}

/** Passwords are read out over the phone, so spaces and dashes don't matter */
function linkPassword(string $typed): string
{
    return preg_replace('/[\s\-]+/', '', $typed);
}

/**
 * Makes a link from the window on the fax page, and emails it when there's an address.
 * Returns id, url, password and emailed (null: not asked to). Throws FaxFormException when something has to be filled in differently.
 */
function makeFaxLink(array $user, array $fax, array $client, array $form): array
{
    $rule = linkRule($client);
    if ($rule === LINKS_OFF) {
        throw new FaxFormException('Secure links are turned off' . (isAdmin($user) ? ' for this client.' : '. Please ' . supportContact() . ' if you need them.'));
    }
    if (!faxFilePath($fax)) {
        throw new FaxFormException('There\'s no document to share with this fax.');
    }
    $for = mb_substr(trim($form['for']), 0, 200);
    if ($for === '') {
        throw new FaxFormException('Say who the link is for.');
    }
    $email = trim($form['email']);
    if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254)) {
        throw new FaxFormException('That email address doesn\'t look right.');
    }
    $phone = officePhone($form['phone']);
    if ($phone === null) {
        throw new FaxFormException('Enter the phone number they should call, with its area code.');
    }
    $views = (int) $form['views'];
    if ($views < 1 || $views > LINK_MAX_VIEWS) {
        throw new FaxFormException('It can be opened 1 to ' . LINK_MAX_VIEWS . ' times.');
    }
    $password = null;
    if ($form['access'] !== 'open') {
        $password = trim($form['password']);
        if (strlen(linkPassword($password)) < 8 || strlen($password) > 60) {
            throw new FaxFormException('Use a password of at least 8 letters or digits.');
        }
    } elseif ($rule === LINKS_WITH_PASSWORD) {
        throw new FaxFormException('Links to your faxes always need a password.');
    }
    $until = linkExpiry($form['expiry'], $form['until']);
    // It can't outlive the document
    $removed = faxRemovalTime($fax);
    if ($removed !== null) {
        $until = min($until, max($removed, strtotime('tomorrow')));
    }

    $token = bin2hex(random_bytes(20));
    q(
        'INSERT INTO fax_links (link_token_hash, link_fax_id, link_user_id, link_user_name, link_for, link_email, link_phone, link_password_hash, link_password,
             link_max_views, link_expires_at, link_notify, link_created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
        [
            hash('sha256', $token), $fax['fax_id'], $user['user_id'], $user['user_name'], $for, $email !== '' ? $email : null, $phone,
            $password !== null ? password_hash(linkPassword($password), PASSWORD_DEFAULT) : null, $password !== null ? encryptSecret($password) : null,
            $views, date('Y-m-d H:i:s', $until), $form['notify'] ? 1 : 0,
        ]
    );
    $id = lastId();
    if (!$client['client_phone']) {
        q('UPDATE clients SET client_phone = ? WHERE client_id = ?', [$phone, $client['client_id']]); // filled in next time
    }
    $link = one(linkSql() . ' WHERE l.link_id = ?', [$id]);
    $sent = $email !== '' ? emailFaxLink($link, $token) : null;
    audit(
        'link_made',
        'For ' . $for . ($email !== '' ? ', ' . ($sent ? 'emailed to ' : 'but the email couldn\'t be sent to ') . $email : '') . ': ' . ($password !== null ? 'with a password' : 'without a password')
            . ', ' . $views . ' view' . ($views === 1 ? '' : 's') . ', until ' . fmtDate($link['link_expires_at']),
        (int) $fax['fax_id'],
        (int) $fax['fax_client_id']
    );
    return ['id' => $id, 'url' => linkUrl($token), 'password' => $password, 'emailed' => $sent];
}

/** When it stops working: "7 days" and so on, or the picked date and time */
function linkExpiry(string $choice, string $picked): int
{
    if ($choice !== 'pick') {
        return strtotime('+' . (isset(LINK_EXPIRY[$choice]) ? $choice : '7 days'));
    }
    $when = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', substr($picked, 0, 16));
    if (!$when || $when->format('Y-m-d\TH:i') !== substr($picked, 0, 16)) {
        throw new FaxFormException('Pick the date and time the link stops working.');
    }
    if ($when->getTimestamp() < time() + 300) {
        throw new FaxFormException('Pick a later time for the link to stop working.');
    }
    if ($when->getTimestamp() > strtotime('+' . LINK_MAX_DAYS . ' days')) {
        throw new FaxFormException('A link can work for up to ' . LINK_MAX_DAYS . ' days.');
    }
    return $when->getTimestamp();
}

function linkUrl(string $token): string
{
    return absUrl('shared.php') . '#' . $token;
}

/** "Thursday, December 31, 2026 at 3:00 PM EST": for someone who may be in another time zone */
function linkTime(string $when): string
{
    return date('l, F j, Y \a\t g:i A T', strtotime($when));
}

/** Nothing in it says what the fax is about, who sent it, or who it's for: the address may be wrong */
function emailFaxLink(array $link, string $token): bool
{
    $office = e($link['client_name']);
    $phone = '<strong>' . e($link['link_phone']) . '</strong>';
    $views = (int) $link['link_max_views'];
    $html = '<p>' . $office . ' has sent you a document through a secure link.</p>'
        . emailButton(linkUrl($token), 'Open the document')
        . '<p><strong>' . ($link['link_password_hash'] !== null
            ? 'You\'ll need a password.</strong> Call ' . $office . ' at ' . $phone . ' to get it. They\'ll check who you are first.'
            : 'Please call to confirm you received it.</strong> ' . $office . ' is at ' . $phone . '.') . '</p>'
        . '<p>The link works until ' . e(linkTime($link['link_expires_at'])) . ' and can be opened ' . ($views === 1 ? 'once' : $views . ' times') . '.</p>'
        . '<p><strong>Not expecting this?</strong> It may have been sent to you by mistake. Please don\'t open the document or forward this email. Call ' . $office . ' at ' . $phone
        . ', or open the link and choose <em>This isn\'t for me</em>. Then delete this email.</p>'
        . '<p style="color:#666;font-size:13px">If the button doesn\'t work, go to ' . e(absUrl('shared.php')) . ' and enter this code:<br><span style="font-family:monospace;word-break:break-all">' . e($token) . '</span></p>';
    return sendMail($link['link_email'], $link['client_name'] . ' sent you a document', emailLayout('Secure link', $html, 'Sent for ' . $link['client_name'] . ' by ' . config('company_name')));
}

// ---------------------------------------------------------------- opening one, without an account

function linkByToken(string $token): ?array
{
    return preg_match('/^[a-f0-9]{40}$/', $token) ? one(linkSql() . ' WHERE l.link_token_hash = ?', [hash('sha256', $token)]) : null;
}

/** Who the log says did it: nobody signed in, so it's the link that's named */
function linkWho(array $link): string
{
    return 'Link for ' . $link['link_for'];
}

function auditLink(array $link, string $action, string $details = ''): void
{
    audit($action, $details, (int) $link['link_fax_id'], (int) $link['fax_client_id'], 0, linkWho($link));
}

/** Counts the try before checking it, so many at once can't get past the limit. 'right', 'wrong' or 'locked'. */
function tryLinkPassword(array $link, string $typed): string
{
    $counted = q(
        'UPDATE fax_links SET link_wrong_tries = link_wrong_tries + 1 WHERE link_id = ? AND link_wrong_tries < ? AND link_ended_at IS NULL',
        [$link['link_id'], LINK_PASSWORD_TRIES]
    )->rowCount();
    if (!$counted) {
        return 'locked';
    }
    if (password_verify(linkPassword($typed), (string) $link['link_password_hash'])) {
        q('UPDATE fax_links SET link_wrong_tries = 0 WHERE link_id = ?', [$link['link_id']]);
        return 'right';
    }
    $tries = (int) val('SELECT link_wrong_tries FROM fax_links WHERE link_id = ?', [$link['link_id']]);
    auditLink($link, 'link_wrong_password', 'Try ' . $tries . ' of ' . LINK_PASSWORD_TRIES);
    if ($tries < LINK_PASSWORD_TRIES) {
        return 'wrong';
    }
    if (endFaxLink((int) $link['link_id'], 'locked')) {
        auditLink($link, 'link_locked', 'After ' . LINK_PASSWORD_TRIES . ' wrong passwords');
    }
    return 'locked';
}

/** Takes one view and lets this browser see the document for a while. False when there isn't one left after all. */
function openFaxLink(array $link): bool
{
    $taken = q('UPDATE ' . LINK_TABLES . ' SET l.link_views = l.link_views + 1 WHERE l.link_id = ? AND ' . linkActiveSql(), [$link['link_id']])->rowCount();
    if (!$taken) {
        return false;
    }
    $key = bin2hex(random_bytes(32));
    $until = min(time() + LINK_OPEN_MINUTES * 60, strtotime($link['link_expires_at']));
    q(
        'INSERT INTO fax_link_views (view_link_id, view_key_hash, view_at, view_until) VALUES (?, ?, NOW(), ?)',
        [$link['link_id'], hash('sha256', $key), date('Y-m-d H:i:s', $until)]
    );
    setcookie(linkCookie((int) $link['link_id']), $key, [
        'expires' => $until,
        'path' => '/shared.php',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    $_COOKIE[linkCookie((int) $link['link_id'])] = $key;
    auditLink($link, 'link_opened', 'View ' . (int) val('SELECT link_views FROM fax_links WHERE link_id = ?', [$link['link_id']]) . ' of ' . (int) $link['link_max_views']);
    return true;
}

function linkCookie(int $linkId): string
{
    return 'fax_link_' . $linkId;
}

/** Until when this browser may see the document (timestamp), or null. Turning the link off ends it right away. */
function linkOpenUntil(array $link): ?int
{
    $key = $_COOKIE[linkCookie((int) $link['link_id'])] ?? '';
    if (!is_string($key) || $key === '' || !in_array(linkState($link), ['active', 'used'], true)) {
        return null;
    }
    $until = val('SELECT view_until FROM fax_link_views WHERE view_link_id = ? AND view_key_hash = ? AND view_until > NOW()', [$link['link_id'], hash('sha256', $key)]);
    return $until ? strtotime($until) : null;
}

/** False when it had already ended */
function endFaxLink(int $linkId, string $why): bool
{
    return q('UPDATE fax_links SET link_ended_at = NOW(), link_ended_why = ?, link_password = NULL WHERE link_id = ? AND link_ended_at IS NULL', [$why, $linkId])->rowCount() > 0;
}

// ---------------------------------------------------------------- telling the office (every-minute job)

/** Emails whoever made a link when it's first opened, and always when it got locked or reached the wrong person */
function tellAboutLinks(): string
{
    $sent = 0;
    foreach (all(linkSql() . " WHERE (l.link_notify = 1 AND l.link_views > 0 AND l.link_told_opened = 0) OR (l.link_ended_why IN ('not_me', 'locked') AND l.link_told_ended = 0) LIMIT 50") as $link) {
        $private = privateAlerts($link['fax_client_id']);
        $for = $private ? '' : ' for <strong>' . e($link['link_for']) . '</strong>';
        $name = $private ? '' : ' for ' . $link['link_for'];
        $button = emailButton(absUrl('fax.php', ['id' => $link['link_fax_id']]) . '#links', 'See the fax and its links');
        if ($link['link_notify'] && $link['link_views'] > 0 && !$link['link_told_opened']) {
            q('UPDATE fax_links SET link_told_opened = 1 WHERE link_id = ?', [$link['link_id']]);
            $html = '<p>The secure link you made' . $for . ' was opened.</p>'
                . emailDetails(['First opened' => fmtDate((string) val('SELECT MIN(view_at) FROM fax_link_views WHERE view_link_id = ?', [$link['link_id']])),
                    'Views' => (int) $link['link_views'] . ' of ' . (int) $link['link_max_views'], 'Works until' => fmtDate($link['link_expires_at'])])
                . '<p>Wasn\'t that them? Turn the link off on the fax\'s page.</p>' . $button
                . emailSmallPrint('You only get this the first time it\'s opened. The fax\'s page shows the rest.');
            $sent += emailLinkMaker($link, 'Your link' . $name . ' was opened', $html);
        }
        if (in_array($link['link_ended_why'], ['not_me', 'locked'], true) && !$link['link_told_ended']) {
            q('UPDATE fax_links SET link_told_ended = 1 WHERE link_id = ?', [$link['link_id']]);
            $views = (int) $link['link_views'];
            $email = $link['link_email'] && !$private ? ' It was emailed to ' . e($link['link_email']) . '.' : '';
            if ($link['link_ended_why'] === 'not_me') {
                $html = '<p>Whoever got the secure link you made' . $for . ' says it isn\'t for them, so it\'s turned off.' . $email . '</p>'
                    . '<p>' . ($views ? '<strong>The document had been opened ' . ($views === 1 ? 'once' : $views . ' times') . ' before that.</strong>' : 'The document was never opened.') . '</p>'
                    . emailSteps(array_filter([
                        'Check the address or number you sent it to, then make a new link for the right person.',
                        $views ? 'If it had private information in it, tell whoever looks after privacy at your office. It may have to be written down or reported.' : '',
                    ]));
                $subject = 'Your link' . $name . ' reached the wrong person';
            } else {
                $html = '<p>Someone typed a wrong password ' . LINK_PASSWORD_TRIES . ' times on the secure link you made' . $for . ', so it\'s locked.' . $email . '</p>'
                    . '<p>' . ($views ? 'It had been opened with the right password ' . ($views === 1 ? 'once' : $views . ' times') . ' before that.' : 'The document was never opened.') . '</p>'
                    . emailSteps(['Call them on a number you already have and ask whether it was them.', 'If it was, make a new link and read them its new password.']);
                $subject = 'Your link' . $name . ' is locked';
            }
            $sent += emailLinkMaker($link, $subject, $html . $button);
        }
    }
    return $sent ? $sent . ' emails' : '';
}

/** To whoever made it, or the office's client admins when that person has left */
function emailLinkMaker(array $link, string $subject, string $html): int
{
    $to = array_column(all(
        "SELECT user_email FROM users WHERE user_id = ? AND user_disabled_at IS NULL AND (user_role = 'admin' OR user_client_id = ?)",
        [$link['link_user_id'], $link['fax_client_id']]
    ) ?: all(
        "SELECT user_email FROM users WHERE user_client_id = ? AND user_role = 'client_admin' AND user_disabled_at IS NULL AND user_password_hash IS NOT NULL",
        [$link['fax_client_id']]
    ), 'user_email');
    $sent = 0;
    foreach ($to as $address) {
        $sent += (int) sendMail($address, $subject, emailLayout('Secure link', $html));
    }
    return $sent;
}

/** Once a day: the readable copy of a password goes once its link is over. The link itself stays as a record. */
function forgetLinkPasswords(): void
{
    q('UPDATE ' . LINK_TABLES . ' SET l.link_password = NULL
       WHERE l.link_password IS NOT NULL AND (l.link_expires_at < NOW() OR l.link_views >= l.link_max_views OR f.fax_file IS NULL OR f.fax_deleted_at IS NOT NULL)');
}
