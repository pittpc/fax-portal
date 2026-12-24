<?php
/*
 * Help with faxes: plain-language troubleshooting for clients' staff (and the admins helping them).
 * The fax page links here from its "What to do" box. Offices without a fax machine don't see the parts about one.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
$numbers = userNumbers($user);
$fromEmail = (string) config('mail.from_email', '');
$hasMachine = isAdmin($user) || array_filter($numbers, fn ($n) => !empty($n['number_has_machine']));

$sections = [
    'not-sent' => [
        'bi-printer', 'A fax from the fax machine says Not sent',
        '<p>Your fax machine sends through a small fax box (an adapter the machine\'s phone cord plugs into). The fax box hands each fax to our fax service, which sends it on to the recipient. <strong>Not sent</strong> means the fax service took the fax but never sent it on.</p>'
        . '<p>The fax machine can\'t see this. It prints its confirmation as soon as the fax service takes the fax, so a confirmation page doesn\'t mean the fax was delivered. This portal shows the real result.</p>',
        [
            'Open the fax and press **Send again**. It sends the copy your machine handed over, so there\'s no need to go back to the machine. The fax page then shows whether it\'s delivered.',
            'The problem happened after the fax left your office, so restarting the fax machine or the fax box won\'t fix this one.',
            'If it happens more than once, ' . supportContact() . ' so we can look into it.',
        ],
    ],
    'not-printed' => [
        'bi-printer', 'A fax says it wasn\'t printed on your fax machine',
        '<p>Every fax that comes in arrives here first, and is then passed on to your fax machine to print. If the fax machine or its fax box is off or disconnected, that last step fails: the fax isn\'t printed, but it\'s still here, marked <strong>New</strong>, and the fax page says it wasn\'t printed.</p>',
        [
            'Check <a href="/inbox.php?status=new">your new faxes</a> for any that came in while the machine was off.',
            'Restart the fax box: unplug its power for 30 seconds, plug it back in, and wait about 2 minutes for its lights to settle. Then restart the fax machine.',
            'Faxes that come in after that should print again. Your dashboard shows a warning while the machine isn\'t printing.',
            'If it keeps happening, ' . supportContact() . '.',
        ],
    ],
    'failed' => [
        'bi-x-octagon', 'A fax says Failed',
        '<p>Open the fax: the box at the top says what happened and what to do. The most common reasons:</p>'
        . '<div class="table-responsive"><table class="table table-sm mb-3"><tbody>'
        . '<tr><th class="text-nowrap">The line was busy</th><td>Wait a few minutes and send it again.</td></tr>'
        . '<tr><th class="text-nowrap">No fax machine answered</th><td>The number may be their phone line, not their fax. Call it from a phone: a fax line answers with high-pitched tones.</td></tr>'
        . '<tr><th class="text-nowrap">Not in service</th><td>Check the fax number with the recipient, then use <strong>Forward</strong> to send the same pages to the right number.</td></tr>'
        . '<tr><th class="text-nowrap">Refused the call</th><td>Some offices block numbers they don\'t know. Call them and ask them to accept faxes from your number.</td></tr>'
        . '<tr><th class="text-nowrap">Pages didn\'t get through, or the call dropped</th><td>Send it again. If it fails again, their machine may be out of paper or need attention, so give them a call.</td></tr>'
        . '</tbody></table></div>'
        . ($hasMachine ? '<p class="mb-0">Faxes from your fax machine that fail show up here too, with a <strong>Send again</strong> button, even though the machine itself printed a confirmation.</p>' : ''),
        [],
    ],
    'machine' => [
        'bi-tools', 'The fax machine shows an error, or its fax doesn\'t show up here',
        '<p>Faxes sent from the machine normally appear under <a href="/inbox.php?box=sent">Sent</a> within a minute or two, marked <strong>Fax machine</strong>. If one doesn\'t, the machine didn\'t manage to hand it over. Work through these in order, trying a short test fax after each:</p>',
        [
            'Look at the machine\'s screen, or the report it printed. "Busy" or "No answer" there means the call itself didn\'t connect: just send it again.',
            'Check the fax box has power and its lights are on. It\'s the small box the fax machine\'s phone cord plugs into, usually near the machine or the network jack.',
            'Restart the fax box: unplug its power for 30 seconds, plug it back in, and wait about 2 minutes for its lights to settle.',
            'Restart the fax machine or copier.',
            'Check the phone cord between the fax machine and the fax box is pushed in firmly at both ends, and isn\'t running through a splitter.',
            'Check the machine\'s fax sending speed is set to **14,400** (sometimes called V.17) or lower. Faster speeds don\'t work through the fax box. On copiers this is usually under the fax or transmission settings.',
            'Still not working? Scan the document to PDF and send it from **Send a fax** here, then ' . supportContact() . '.',
        ],
    ],
    'not-arrived' => [
        'bi-inbox', 'You\'re waiting for a fax that hasn\'t arrived',
        '',
        [
            'Check <a href="/inbox.php">Received</a>. If you\'re searching, set the date to <strong>Any time</strong>.',
            $numbers
                ? 'Make sure the sender is using your fax number: ' . implode(', ', array_map(fn ($n) => formatPhone($n['number_digits']) . ($n['number_label'] ? ' (' . $n['number_label'] . ')' : ''), $numbers)) . '.'
                : 'Make sure the sender has the right fax number.',
            'A fax marked **Not received** means someone tried but it didn\'t come through. Ask them to send it again.',
            'See if it\'s in <a href="/inbox.php?box=junk">Junk</a>, in case someone at your office blocked the sender.',
            'Ask the sender to check their machine\'s confirmation report. If it says the fax went through, ' . supportContact() . ' with their number and the time they sent it.',
        ],
    ],
    'link' => [
        'bi-link-45deg', 'Sharing a fax with someone who doesn\'t use this portal',
        '<p>Open the fax and press <strong>Secure link</strong>. They open the document in their browser, without an account, until the link expires or its views are used up.</p>',
        [
            'Say who it\'s for, and fill in their email address if the portal should send it. Otherwise copy the link and send it yourself.',
            'Keep the password on for anything private. They call you for it. Never send it along with the link.',
            'When they call, open the fax and press **They called**. Check who it is first: the window that opens says what to ask. Then read them the password.',
            'Sent to the wrong address? Press **Turn off** next to the link right away. The fax page shows whether it was opened.',
            'They\'ve lost the link, or it\'s expired? Make a new one.',
        ],
    ],
    'junk' => [
        'bi-slash-circle', 'You keep getting junk faxes',
        '<p>Block the sender. Their faxes go to a Junk folder, and nobody gets an email about them.</p>',
        [
            'Open one of the junk faxes and choose **Block sender** in the menu with three dots.',
            'It works for your whole office, and moves that sender\'s earlier faxes to Junk too.',
            'To check on them, or undo it, use the **Junk** button on the Received page.',
            'If you have a fax machine on your number, it still prints them. The portal only sorts what it shows you.',
        ],
    ],
    'email' => [
        'bi-envelope', 'You\'re not getting emails about faxes',
        '',
        [
            'Check your alert settings under <a href="/account.php">My account</a>.',
            $fromEmail !== '' ? 'Look in your spam or junk folder, and add ' . $fromEmail . ' to your contacts so the emails go to your inbox.' : 'Look in your spam or junk folder.',
            'Faxes always show up here even when an email doesn\'t arrive.',
        ],
    ],
];

if (passkeysAvailable()) {
    $sections['passkeys'] = [
        'bi-fingerprint', 'Signing in with a passkey',
        '<p>A passkey signs you in with your fingerprint, face or PIN instead of your password. It\'s kept on your device or in your password manager.</p>',
        [
            'To add one, open <a href="/account.php#passkeys">My account</a> and press **Add a passkey**. Then press **Sign in with a passkey** the next time you sign in.',
            'Your browser doesn\'t find it? It\'s on the device or in the password manager you used when you added it. Sign in with your password, then add another one here.',
            'Lost the device? Sign in another way and remove its passkey under <a href="/account.php#passkeys">My account</a>.',
            'Can\'t get in at all? ' . ucfirst(supportContact()) . '.',
        ],
    ];
}
if (pushAvailable()) {
    $sections['phone'] = [
        'bi-phone', 'The portal on your phone, with notifications',
        '<p>Put the portal on your phone\'s home screen and it opens like an app. It can also show a notification when a fax comes in, even when it isn\'t open.</p>',
        [
            'On an iPhone or iPad, open the portal in Safari, press the Share button, then **Add to Home Screen**.',
            'On Android, open it in Chrome, open the menu with the three dots, then press **Add to Home screen** or **Install app**.',
            'Open it from the home screen and sign in. Under <a href="/account.php#notifications">My account</a>, press **Turn on for this device**, then **Allow**. This works in a browser on your computer, too.',
            'Notifications stopped? Turn them off and on again there. They also stop when you sign out on the device or change your password.',
            'Lost the phone? Change your password. That turns off notifications and signs out everything but the computer you do it on.',
        ],
    ];
}
$sections['two-step'] = [
    'bi-shield-check', 'You can\'t get past two-step sign-in',
    '',
    [
        'Use the code the app shows right now. Codes change every 30 seconds and each works once.',
        'Codes never work? Check that your phone sets its time automatically. A clock that\'s off by a minute gives wrong codes.',
        'No phone with you? Press **Lost your phone?** on the sign-in page and type one of your recovery codes.',
        'New phone? Sign in, then set two-step sign-in up again under <a href="/account.php#two-step">My account</a>.',
        'No phone and no recovery codes? ' . ucfirst(supportContact()) . ' to have it reset.',
    ],
];

if (!isAdmin($user) && linkRule($user) === LINKS_OFF) {
    unset($sections['link']);
}
if (!$hasMachine) {
    unset($sections['not-sent'], $sections['not-printed'], $sections['machine']);
}

pageHeader('Help with faxes', 'help');
?>
<h1 class="h3 mb-1">Help with faxes</h1>
<p class="text-body-secondary mb-4">What to do when a fax doesn't go as planned.</p>

<div class="row g-4">
    <div class="col-lg-3">
        <nav class="list-group help-nav">
            <?php foreach ($sections as $id => [$icon, $title]): ?>
                <a class="list-group-item list-group-item-action" href="#<?= e($id) ?>"><i class="bi <?= e($icon) ?> me-2"></i><?= e($title) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
    <div class="col-lg-9">
        <?php foreach ($sections as $id => [$icon, $title, $intro, $steps]): ?>
            <section class="card mb-3 help-section" id="<?= e($id) ?>">
                <div class="card-header fw-semibold"><i class="bi <?= e($icon) ?> me-2"></i><?= e($title) ?></div>
                <div class="card-body">
                    <?= $intro ?>
                    <?php if ($steps): ?>
                        <ol class="mb-0 ps-3">
                            <?php foreach ($steps as $s): ?>
                                <li class="mb-2"><?= str_contains($s, '<a ') ? preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s) : helpText($s) ?></li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
        <div class="card">
            <div class="card-body d-flex gap-3 align-items-start">
                <i class="bi bi-life-preserver fs-4 lh-1 text-body-secondary"></i>
                <div>
                    <div class="fw-semibold">Still stuck?</div>
                    <?= e(ucfirst(supportContact())) ?>. Have the fax number and the time of the fax handy.
                </div>
            </div>
        </div>
        <?php if (config('source_url')): ?>
            <p class="small text-body-secondary mt-3 mb-0">This portal is open source software. <a href="<?= e(config('source_url')) ?>" target="_blank" rel="noopener noreferrer">Get its source code</a>.</p>
        <?php endif; ?>
    </div>
</div>
<?php
pageFooter();
