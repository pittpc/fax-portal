<?php
/*
 * Admin: usage by client and month, for billing. ?month=YYYY-MM, ?csv=1 downloads it.
 * Faxes deleted from the portal still count: they were sent or received, and the provider charged for them.
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

requireAdmin();

$first = (string) (val('SELECT MIN(fax_time) FROM faxes') ?? now());
$firstMonth = date('Y-m', strtotime($first));
$thisMonth = date('Y-m');
$month = get('month');
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $month > $thisMonth) {
    $month = $thisMonth;
}
$start = new DateTimeImmutable($month . '-01');
$end = $start->modify('+1 month');

// A fax from a fax machine is two records at Skyetel: the hidden hand-off isn't counted as a fax, but its cost is
$fax = "NOT (f.fax_direction = 'out' AND f.fax_deleted_at IS NOT NULL AND " . handoffSql('f') . ')';
$rows = all(
    "SELECT f.fax_client_id AS client_id, c.client_name, c.client_archived_at,
        COALESCE(SUM(f.fax_direction = 'in' AND f.fax_status = 'received'), 0) AS received,
        COALESCE(SUM(CASE WHEN f.fax_direction = 'in' AND f.fax_status = 'received' THEN f.fax_pages END), 0) AS pages_in,
        COALESCE(SUM($fax AND f.fax_direction = 'out' AND f.fax_status = 'delivered'), 0) AS sent,
        COALESCE(SUM(CASE WHEN $fax AND f.fax_direction = 'out' AND f.fax_status = 'delivered' THEN f.fax_pages END), 0) AS pages_out,
        COALESCE(SUM($fax AND f.fax_status = 'failed'), 0) AS failed,
        COALESCE(SUM(f.fax_remote_cost), 0) AS cost
     FROM faxes f LEFT JOIN clients c ON c.client_id = f.fax_client_id
     WHERE f.fax_time >= ? AND f.fax_time < ?
     GROUP BY f.fax_client_id, c.client_name, c.client_archived_at",
    [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')]
);

$cols = ['received' => 'Received', 'pages_in' => 'Pages in', 'sent' => 'Sent', 'pages_out' => 'Pages out', 'failed' => 'Failed', 'cost' => severalFaxProviders() ? 'Cost' : faxProviderNames() . ' cost'];
[$sortKey, $sortDir] = sortParams(['client' => ''] + array_fill_keys(array_keys($cols), ''), 'client', 'ASC');
usort($rows, function ($a, $b) use ($sortKey, $sortDir) {
    if (($a['client_id'] === null) !== ($b['client_id'] === null)) {
        return $a['client_id'] === null ? 1 : -1; // no client: always last
    }
    $by = $sortKey === 'client' ? 0 : ((float) $a[$sortKey] <=> (float) $b[$sortKey]);
    return ($by ?: strcasecmp((string) $a['client_name'], (string) $b['client_name'])) * ($sortDir === 'ASC' ? 1 : -1);
});
$quotas = [];
if ($month === $thisMonth) {
    foreach (all('SELECT * FROM clients WHERE client_quota IS NOT NULL') as $c) {
        $quotas[(int) $c['client_id']] = quotaOf($c);
    }
}
$totals = [];
foreach (array_keys($cols) as $k) {
    $totals[$k] = array_sum(array_column($rows, $k));
}

if (get('csv') === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="fax-usage-' . $month . '.csv"');
    header('Cache-Control: private, no-store');
    $out = fopen('php://output', 'w');
    // A name starting with = + - or @ would run as a formula in Excel
    $safe = fn (string $v): string => preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
    fputcsv($out, array_merge(['Month', 'Client'], array_values($cols)), ',', '"', '');
    foreach ($rows as $r) {
        fputcsv($out, [$month, $safe($r['client_name'] ?? 'No client (unassigned)'), $r['received'], $r['pages_in'], $r['sent'], $r['pages_out'], $r['failed'], number_format((float) $r['cost'], 4, '.', '')], ',', '"', '');
    }
    exit;
}

$cell = fn (string $k, mixed $v): string => $k === 'cost' ? '$' . number_format((float) $v, 2) : number_format((int) $v);
$listDates = ['date' => 'custom', 'from' => $start->format('Y-m-d'), 'to' => $end->modify('-1 day')->format('Y-m-d')];

pageHeader('Usage', 'admin');
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h1 class="h3 mb-0">Usage</h1>
    <div class="d-flex align-items-center gap-2">
        <div class="btn-group">
            <a class="btn btn-outline-secondary<?= $month <= $firstMonth ? ' disabled' : '' ?>" href="<?= e(queryWith(['month' => $start->modify('-1 month')->format('Y-m')])) ?>" aria-label="Month before"><i class="bi bi-chevron-left"></i></a>
            <span class="btn btn-outline-secondary usage-month"><?= e($start->format('F Y')) ?></span>
            <a class="btn btn-outline-secondary<?= $month >= $thisMonth ? ' disabled' : '' ?>" href="<?= e(queryWith(['month' => $end->format('Y-m')])) ?>" aria-label="Month after"><i class="bi bi-chevron-right"></i></a>
        </div>
        <a class="btn btn-outline-secondary<?= $rows ? '' : ' disabled' ?>" href="<?= e(queryWith(['csv' => 1])) ?>"><i class="bi bi-download me-1"></i>CSV</a>
    </div>
</div>

<div class="card">
    <?php if (!$rows): ?>
        <div class="card-body text-center text-body-secondary py-5">No faxes in <?= e($start->format('F Y')) ?>.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 usage-table">
                <thead class="table-light">
                <tr>
                    <th><?= sortLink('Client', 'client', $sortKey, $sortDir) ?></th>
                    <?php foreach ($cols as $k => $label): ?><th class="text-end"><?= sortLink($label, $k, $sortKey, $sortDir) ?></th><?php endforeach; ?>
                    <?php if ($quotas): ?><th>Quota</th><?php endif; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td class="fw-semibold">
                            <?php if ($r['client_id'] === null): ?>
                                <a class="text-reset text-decoration-none" href="<?= e(url('inbox.php', ['box' => 'unassigned'] + $listDates)) ?>">No client <span class="fw-normal text-body-secondary">(unassigned numbers)</span></a>
                            <?php else: ?>
                                <a class="text-reset text-decoration-none" href="<?= e(url('inbox.php', ['box' => 'all', 'client' => $r['client_id']] + $listDates)) ?>"><?= e($r['client_name']) ?></a><?= $r['client_archived_at'] ? ' <span class="badge text-bg-secondary">Archived</span>' : '' ?>
                            <?php endif; ?>
                        </td>
                        <?php foreach (array_keys($cols) as $k): ?><td class="text-end"><?= e($cell($k, $r[$k])) ?></td><?php endforeach; ?>
                        <?php if ($quotas): ?><td><?= isset($quotas[(int) $r['client_id']]) ? quotaBar($quotas[(int) $r['client_id']], true) : '' ?></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot class="table-light">
                <tr>
                    <th>Total</th>
                    <?php foreach (array_keys($cols) as $k): ?><th class="text-end"><?= e($cell($k, $totals[$k])) ?></th><?php endforeach; ?>
                    <?php if ($quotas): ?><th></th><?php endif; ?>
                </tr>
                </tfoot>
            </table>
        </div>
    <?php endif; ?>
</div>
<p class="small text-body-secondary mt-3 mb-0">
    Sent counts delivered faxes. Failed counts both directions. Faxes deleted from the portal are included.
    Cost is what <?= e(faxProviderNames('or')) ?> reports for each fax, so number rental and its other charges aren't in it.
    <?php if ($month <= $firstMonth): ?><strong>The portal's records start on <?= e(date('M j, Y', strtotime($first))) ?>,</strong> so this month may be missing earlier faxes.<?php endif; ?>
</p>
<?php
pageFooter();
