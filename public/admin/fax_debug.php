<?php
/*
 * Admin: everything about one fax, for working out why it shows what it shows.
 * Skyetel's live record (fetched when the page opens), how the portal reads it, related faxes
 * (fax machine hand-off and delivery, sent again), every stored field, and a timeline with the audit log.
 * Opens hidden and deleted faxes too.
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

$admin = requireAdmin();
$id = (int) (get('id') ?: post('id'));
$fax = one(
    'SELECT f.*, n.number_label, n.number_digits, c.client_name, u.user_name AS sent_by_name, r.user_name AS read_by_name
     FROM faxes f
     LEFT JOIN fax_numbers n ON n.number_id = f.fax_number_id
     LEFT JOIN clients c ON c.client_id = f.fax_client_id
     LEFT JOIN users u ON u.user_id = f.fax_sent_by_user_id
     LEFT JOIN users r ON r.user_id = f.fax_read_by_user_id
     WHERE f.fax_id = ?',
    [$id]
);
if (!$fax) {
    http_response_code(404);
    pageHeader('Fax not found', 'admin');
    echo '<div class="alert alert-warning">There\'s no fax #' . $id . '.</div>';
    pageFooter();
    exit;
}
$self = '/admin/fax_debug.php?id=' . $id;
$api = new Skyetel();

if (isPost()) {
    csrfCheck();
    $action = post('action');

    if ($action === 'recheck' && $fax['fax_skyetel_id']) {
        try {
            $recs = array_values(array_filter($api->listFaxes(5, 0, null, ['id' => (int) $fax['fax_skyetel_id']]), fn ($r) => (int) ($r['id'] ?? 0) === (int) $fax['fax_skyetel_id']));
            if (!$recs) {
                flash('error', 'Skyetel has no fax ' . $fax['fax_skyetel_id'] . '.');
            } else {
                $result = syncSkyetelRecord($recs[0]);
                $merged = hideAtaHandoffs();
                $unsent = markUnsentHandoffs();
                audit('fax_debug_recheck', 'Checked fax ' . $fax['fax_skyetel_id'] . ' with Skyetel: ' . $result, $id, $fax['fax_client_id'] ? (int) $fax['fax_client_id'] : null);
                flash('success', 'Checked with Skyetel: ' . ($result === 'same' ? 'nothing changed' : 'updated')
                    . ($merged ? ', ' . $merged . ' fax machine hand-off merged' : '') . ($unsent ? ', ' . $unsent . ' marked not sent' : '') . '.');
            }
        } catch (Throwable $e) {
            flash('error', 'Skyetel didn\'t answer: ' . $e->getMessage());
        }
    }

    if ($action === 'download' && $fax['fax_skyetel_id'] && !$fax['fax_file'] && !$fax['fax_purged_at']) {
        $ok = fetchFaxFile($api, $fax);
        audit('fax_debug_download', ($ok ? 'Downloaded' : 'Download failed for') . ' fax ' . $fax['fax_skyetel_id'] . ' from Skyetel', $id, $fax['fax_client_id'] ? (int) $fax['fax_client_id'] : null);
        $ok ? flash('success', 'Downloaded the PDF from Skyetel.')
            : flash('error', 'The download failed: ' . val('SELECT fax_download_error FROM faxes WHERE fax_id = ?', [$id]));
    }

    redirect($self);
}

// ---- Skyetel's live record
$live = null;
$liveError = null;
if ($fax['fax_skyetel_id'] && $api->configured()) {
    try {
        foreach ($api->listFaxes(5, 0, null, ['id' => (int) $fax['fax_skyetel_id']]) as $r) {
            if ((int) ($r['id'] ?? 0) === (int) $fax['fax_skyetel_id']) {
                $live = $r;
            }
        }
        if (!$live) {
            $liveError = 'Skyetel has no fax ' . $fax['fax_skyetel_id'] . '.';
        }
    } catch (Throwable $e) {
        $liveError = $e->getMessage();
    }
}

// Stored fields next to what Skyetel says now
$diffs = [];
if ($live) {
    $compare = [
        'Our status' => [$fax['fax_status'], statusFromSkyetel($fax['fax_direction'], $live)],
        'fax_status' => [$fax['fax_skyetel_status'], $live['fax_status'] ?? null],
        'delivery_state' => [$fax['fax_skyetel_state'], $live['delivery_state'] ?? null],
        'fax_detail' => [$fax['fax_skyetel_detail'], $live['fax_detail'] ?? null],
        'fax_error' => [$fax['fax_skyetel_error'], $live['fax_error'] ?? null],
        'retries_left' => [$fax['fax_skyetel_retries_left'], $live['retries_left'] ?? null],
        'fax_pages' => [$fax['fax_pages'], $live['fax_pages'] ?? null],
    ];
    foreach ($compare as $label => [$ours, $theirs]) {
        if ((string) $ours !== (string) $theirs) {
            $diffs[$label] = [$ours, $theirs];
        }
    }
    // A Not sent hand-off is failed here on purpose while Skyetel keeps it SCHEDULED
    if (isset($diffs['Our status']) && faxNotSent($fax)) {
        $diffs['Our status'][] = 'Expected: marked Not sent here after ' . MACHINE_HANDOFF_TIMEOUT_MINUTES . ' minutes with no delivery.';
    }
}

// ---- Related faxes: hand-off and delivery (same rule as hideAtaHandoffs()), and sent again
$related = [];
if ($fax['fax_direction'] === 'out' && $fax['fax_skyetel_id'] && !$fax['fax_sent_by_user_id']) {
    $handoff = isMachineHandoff($fax);
    $partner = $handoff
        ? "(o.fax_skyetel_detail IS NULL OR o.fax_skyetel_detail NOT LIKE 'Submitted by%') AND o.fax_skyetel_id > ? AND o.fax_time BETWEEN ? AND ? + INTERVAL 30 MINUTE"
        : "o.fax_skyetel_detail LIKE 'Submitted by%' AND o.fax_skyetel_id < ? AND ? BETWEEN o.fax_time AND o.fax_time + INTERVAL 30 MINUTE";
    $partnerParams = $handoff ? [$fax['fax_skyetel_id'], $fax['fax_time'], $fax['fax_time']] : [$fax['fax_skyetel_id'], $fax['fax_time']];
    foreach (all(
        "SELECT o.fax_id, o.fax_skyetel_id, o.fax_status, o.fax_time, o.fax_deleted_at, o.fax_skyetel_detail FROM faxes o
         WHERE o.fax_id <> ? AND o.fax_direction = 'out' AND o.fax_sent_by_user_id IS NULL AND o.fax_from = ? AND o.fax_to = ?
           AND (o.fax_pages = ? OR o.fax_pages IS NULL OR ? IS NULL) AND $partner
         ORDER BY o.fax_time",
        array_merge([$id, $fax['fax_from'], $fax['fax_to'], $fax['fax_pages'], $fax['fax_pages']], $partnerParams)
    ) as $o) {
        $related[] = [$handoff ? 'Its delivery record' : 'The fax machine\'s hand-off', $o];
    }
}
if ($fax['fax_resent_fax_id']) {
    $o = one('SELECT fax_id, fax_skyetel_id, fax_status, fax_time, fax_deleted_at, fax_skyetel_detail FROM faxes WHERE fax_id = ?', [$fax['fax_resent_fax_id']]);
    if ($o) {
        $related[] = ['Sent again as', $o];
    }
}
foreach (all('SELECT fax_id, fax_skyetel_id, fax_status, fax_time, fax_deleted_at, fax_skyetel_detail FROM faxes WHERE fax_resent_fax_id = ?', [$id]) as $o) {
    $related[] = ['Sent again from', $o];
}

// ---- Why it's hidden, if it is
$hiddenWhy = null;
if ($fax['fax_deleted_at']) {
    $deletedBy = one("SELECT l.log_details, u.user_name FROM audit_log l LEFT JOIN users u ON u.user_id = l.log_user_id WHERE l.log_fax_id = ? AND l.log_action = 'fax_deleted' ORDER BY l.log_id DESC LIMIT 1", [$id]);
    $hiddenWhy = $deletedBy
        ? 'Deleted by ' . ($deletedBy['user_name'] ?? 'someone') . ' ' . whenText($fax['fax_deleted_at']) . '.'
        : (isMachineHandoff($fax) ? 'Hidden ' . whenText($fax['fax_deleted_at']) . ': a fax machine hand-off, shown through its delivery record (below).' : 'Hidden ' . whenText($fax['fax_deleted_at']) . '.');
}

// ---- How the portal reads it
[$label] = faxStatus($fax);
$help = faxHelp($fax);
$myNumberIds = array_map(fn ($n) => (int) $n['number_id'], userNumbers($admin));
$reading = [
    'Shown as' => $label . ($fax['fax_deleted_at'] ? ' (not shown: hidden)' : ''),
    'Direction' => $fax['fax_direction'] === 'in' ? 'Received' : 'Sent',
    'Client' => $fax['client_name'] ?? 'Unassigned (number not set up for a client)',
    'Our number' => ($fax['number_label'] ? $fax['number_label'] . ' ' : '') . ($fax['number_digits'] ? formatPhone($fax['number_digits']) : 'none'),
];
if ($fax['fax_direction'] === 'out') {
    $reading['Sent by'] = $fax['sent_by_name'] ? $fax['sent_by_name'] . ' (portal)' : faxSourceLabel($fax);
    if (isMachineHandoff($fax)) {
        $reading['Record type'] = 'Fax machine hand-off: the machine giving the fax to Skyetel, not the delivery';
    }
    $reading['Send again'] = $fax['fax_client_id'] ? (faxResendBlocker($fax, $myNumberIds) ?? 'Available') : 'No (unassigned)';
}
if (faxNotSent($fax)) {
    $reading['Cause'] = 'No delivery record from Skyetel within ' . MACHINE_HANDOFF_TIMEOUT_MINUTES . ' minutes of the hand-off';
} elseif ($fax['fax_status'] === 'failed' || !empty($fax['fax_skyetel_error'])) {
    $reading['Cause read from Skyetel'] = faxCause($fax) . ($fax['fax_skyetel_error'] ? ' (from "' . $fax['fax_skyetel_error'] . '")' : '');
}
$reading['Help shown'] = $help ? $help['title'] . ': ' . $help['short'] : 'None (nothing wrong)';
$recheck = in_array($fax['fax_status'], ['sending', 'receiving'], true) && $fax['fax_skyetel_id'] && !$fax['fax_deleted_at'];
$reading['Checked with Skyetel'] = $recheck
    ? 'Every minute while it\'s on the newest page, otherwise every 5 minutes until it finishes'
    : 'No longer (it\'s finished' . ($fax['fax_deleted_at'] ? ' or hidden' : '') . ')';
if ($fax['fax_file']) {
    $reading['Document'] = 'Stored' . (!empty($fax['fax_encrypted']) ? ' encrypted' : '') . ', ' . humanBytes((int) $fax['fax_file_size']) . (faxRemovalTime($fax) ? ', kept until ' . faxRemovalDateText($fax) : '');
} elseif ($fax['fax_purged_at']) {
    $reading['Document'] = 'Removed ' . whenText($fax['fax_purged_at']) . ' (retention)';
} elseif ($fax['fax_skyetel_id']) {
    $reading['Document'] = (int) $fax['fax_download_attempts'] >= 10
        ? 'Download gave up after 10 tries'
        : ((int) $fax['fax_download_attempts'] ? (int) $fax['fax_download_attempts'] . ' download tries so far' : 'Not downloaded')
          . ($fax['fax_direction'] === 'out' && $fax['fax_sent_by_user_id'] ? ' (portal sends keep their own copy)' : '');
} else {
    $reading['Document'] = 'None';
}
if ($fax['fax_download_error']) {
    $reading['Last download error'] = $fax['fax_download_error'];
}
$reading['Alerts'] = $fax['fax_notified_at'] ? 'Handled ' . whenText($fax['fax_notified_at']) : 'Not yet';

// ---- Timeline
$events = [];
$add = function (?string $at, string $what, string $who = '', string $where = '') use (&$events) {
    if ($at) {
        $events[] = ['at' => $at, 'what' => $what, 'who' => $who, 'where' => $where];
    }
};
$add($fax['fax_time'], $fax['fax_direction'] === 'in' ? 'Fax came in at Skyetel' : 'Fax started at Skyetel');
$add($fax['fax_created_at'], 'Added to the portal');
foreach (all(
    'SELECT l.*, u.user_name, ' . (schemaAtLeast(9) ? 'au.user_name' : 'NULL') . ' AS admin_name FROM audit_log l LEFT JOIN users u ON u.user_id = l.log_user_id '
        . (schemaAtLeast(9) ? 'LEFT JOIN users au ON au.user_id = l.log_admin_user_id ' : '') . 'WHERE l.log_fax_id = ? ORDER BY l.log_id',
    [$id]
) as $l) {
    $add($l['log_created_at'], $l['log_action'] . ($l['log_details'] ? ': ' . $l['log_details'] : ''), ($l['user_name'] ?? 'System') . ($l['admin_name'] !== null ? ' (really ' . $l['admin_name'] . ')' : ''), (string) $l['log_ip']);
}
$add($fax['fax_notified_at'], 'Alerts handled');
$add($fax['fax_read_at'], 'First opened', (string) ($fax['read_by_name'] ?? ''));
$add($fax['fax_purged_at'], 'Document removed (retention)');
$add($fax['fax_deleted_at'], $fax['fax_deleted_at'] && isMachineHandoff($fax) ? 'Hidden (merged into its delivery record)' : 'Deleted or hidden');
$add($fax['fax_updated_at'], 'Last changed');
usort($events, fn ($a, $b) => strcmp($a['at'], $b['at']));

$debugTime = fn (?string $dt) => $dt ? date('M j, Y g:i:s A', strtotime($dt)) : '';
$rowJson = json_encode(array_diff_key($fax, array_flip(['number_label', 'number_digits', 'client_name', 'sent_by_name', 'read_by_name'])), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$liveJson = $live ? json_encode($live, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';

pageHeader('Debug: fax #' . $id, 'admin');
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <?php if (!$fax['fax_deleted_at']): ?>
            <a class="small text-decoration-none" href="/fax.php?id=<?= $id ?>"><i class="bi bi-arrow-left"></i> Back to the fax</a>
        <?php endif; ?>
        <h1 class="h3 mb-0">Debug: fax #<?= $id ?></h1>
        <div class="text-body-secondary small">
            <?= e(($fax['fax_direction'] === 'in' ? 'From ' . formatPhone($fax['fax_from']) . ' to ' : 'To ' . formatPhone($fax['fax_to']) . ' from ') . formatPhone($fax['fax_direction'] === 'in' ? $fax['fax_to'] : $fax['fax_from'])) ?>
            · <?= e($debugTime($fax['fax_time'])) ?><?= $fax['fax_skyetel_id'] ? ' · Skyetel fax ' . e($fax['fax_skyetel_id']) : '' ?>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($fax['fax_skyetel_id']): ?>
            <form method="post" action="/admin/fax_debug.php">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="action" value="recheck">
                <button class="btn btn-outline-secondary" type="submit"><i class="bi bi-arrow-clockwise me-1"></i>Check with Skyetel now</button>
            </form>
        <?php endif; ?>
        <?php if ($fax['fax_skyetel_id'] && !$fax['fax_file'] && !$fax['fax_purged_at']): ?>
            <form method="post" action="/admin/fax_debug.php">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <input type="hidden" name="action" value="download">
                <button class="btn btn-outline-secondary" type="submit"><i class="bi bi-download me-1"></i>Download the PDF now</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($hiddenWhy): ?>
    <div class="alert alert-secondary"><i class="bi bi-eye-slash me-2"></i><?= e($hiddenWhy) ?> Clients don't see this fax.</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-header fw-semibold"><i class="bi bi-eye me-2"></i>How the portal reads it</div>
            <div class="card-body">
                <dl class="row mb-0 small debug-dl">
                    <?php foreach ($reading as $k => $v): ?>
                        <dt class="col-sm-4"><?= e($k) ?></dt><dd class="col-sm-8"><?= e($v) ?></dd>
                    <?php endforeach; ?>
                </dl>
            </div>
        </div>

        <?php if ($related): ?>
            <div class="card mb-3">
                <div class="card-header fw-semibold"><i class="bi bi-diagram-2 me-2"></i>Related faxes</div>
                <ul class="list-group list-group-flush small">
                    <?php foreach ($related as [$how, $o]): ?>
                        <li class="list-group-item d-flex justify-content-between gap-2">
                            <span><?= e($how) ?>: <a href="/admin/fax_debug.php?id=<?= (int) $o['fax_id'] ?>">fax #<?= (int) $o['fax_id'] ?></a>
                                <span class="text-body-secondary">(Skyetel <?= e($o['fax_skyetel_id'] ?? 'none') ?>, <?= e($o['fax_status']) ?><?= $o['fax_deleted_at'] ? ', hidden' : '' ?>)</span></span>
                            <span class="text-body-secondary text-nowrap"><?= e($debugTime($o['fax_time'])) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="card mb-3">
            <div class="card-header fw-semibold"><i class="bi bi-clock-history me-2"></i>Timeline</div>
            <ul class="list-group list-group-flush small">
                <?php foreach ($events as $ev): ?>
                    <li class="list-group-item">
                        <div class="d-flex justify-content-between gap-2">
                            <span><?= e($ev['what']) ?></span>
                            <span class="text-body-secondary text-nowrap"><?= e($debugTime($ev['at'])) ?></span>
                        </div>
                        <?php if ($ev['who'] !== '' || $ev['where'] !== ''): ?>
                            <div class="text-body-secondary"><?= e(trim($ev['who'] . ($ev['where'] !== '' ? ' · ' . $ev['where'] : ''), ' ·')) ?></div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="fw-semibold"><i class="bi bi-cloud me-2"></i>Skyetel's record, live</span>
                <?php if ($live): ?>
                    <button class="btn btn-sm btn-outline-secondary" type="button" data-copy="#liveJson"><i class="bi bi-clipboard me-1"></i>Copy</button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (!$fax['fax_skyetel_id']): ?>
                    <div class="text-body-secondary small">This fax has no Skyetel record yet<?= $fax['fax_direction'] === 'out' ? ' (Skyetel hasn\'t reported on it)' : '' ?>.</div>
                <?php elseif (!$api->configured()): ?>
                    <div class="text-body-secondary small">Skyetel API keys aren't set.</div>
                <?php elseif ($liveError): ?>
                    <div class="alert alert-warning small mb-0">Couldn't get it: <?= e($liveError) ?></div>
                <?php else: ?>
                    <?php if ($diffs): ?>
                        <div class="small fw-semibold mb-1">Different from what's stored here</div>
                        <table class="table table-sm small mb-3">
                            <thead><tr><th></th><th>Stored</th><th>Skyetel now</th></tr></thead>
                            <tbody>
                            <?php foreach ($diffs as $k => $d): ?>
                                <tr>
                                    <td><?= e($k) ?></td><td><?= e($d[0] ?? 'null') ?></td><td><?= e($d[1] ?? 'null') ?>
                                        <?php if (isset($d[2])): ?><div class="text-body-secondary"><?= e($d[2]) ?></div><?php endif; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <div class="small text-success mb-2"><i class="bi bi-check-circle me-1"></i>Matches what's stored here.</div>
                    <?php endif; ?>
                    <pre class="debug-json mb-0" id="liveJson"><?= e($liveJson) ?></pre>
                <?php endif; ?>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="fw-semibold"><i class="bi bi-database me-2"></i>Stored here</span>
                <button class="btn btn-sm btn-outline-secondary" type="button" data-copy="#rowJson"><i class="bi bi-clipboard me-1"></i>Copy</button>
            </div>
            <div class="card-body">
                <pre class="debug-json mb-0" id="rowJson"><?= e($rowJson) ?></pre>
            </div>
        </div>
    </div>
</div>
<?php
pageFooter();
