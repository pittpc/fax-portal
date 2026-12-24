<?php
/*
 * Admin: fax numbers. Each belongs to one client, and to the fax provider that carries its faxes.
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

$admin = requireAdmin();
$clients = all('SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL ORDER BY client_name');

if (isPost()) {
    csrfCheck();
    $action = post('action');
    $id = (int) post('number_id');

    if ($action === 'save') {
        $digits = normalizeNumber(post('digits'));
        $clientId = (int) post('client_id');
        $label = mb_substr(post('number_label'), 0, 100);
        $remoteId = mb_substr(post('remote_id'), 0, 100) ?: null;
        // Only asked when several providers are set up
        $provider = isset(activeFaxProviders()[post('provider')]) ? post('provider') : null;
        $hasMachine = post('number_has_machine') === '1' ? 1 : 0;
        $client = one('SELECT * FROM clients WHERE client_id = ?', [$clientId]);

        if (!$client) {
            flash('error', 'Choose the client this number belongs to.');
        } elseif ($id) {
            $number = one('SELECT * FROM fax_numbers WHERE number_id = ?', [$id]);
            if ($number) {
                q('UPDATE fax_numbers SET number_client_id = ?, number_label = ?, number_has_machine = ? WHERE number_id = ?', [$clientId, $label !== '' ? $label : null, $hasMachine, $id]);
                $moves = $provider && $provider !== $number['number_provider'];
                if ($moves) {
                    q('UPDATE fax_numbers SET number_provider = ?, number_remote_id = NULL WHERE number_id = ?', [$provider, $id]);
                }
                if ((int) $number['number_client_id'] !== $clientId) {
                    // Their user restrictions pointed at a number they no longer have
                    q('DELETE un FROM user_numbers un JOIN users u ON u.user_id = un.user_id WHERE un.number_id = ? AND u.user_client_id <> ?', [$id, $clientId]);
                }
                audit('number_updated', formatPhone($number['number_digits']) . ' for ' . $client['client_name']
                    . ((int) $number['number_has_machine'] !== $hasMachine ? ', fax machine ' . ($hasMachine ? 'on' : 'off') : '')
                    . ($moves ? ', moved from ' . faxProviderName($number['number_provider']) . ' to ' . faxProviderName($provider) : ''), null, $clientId);
                flash('success', 'Saved ' . formatPhone($number['number_digits']) . '.');
            }
        } elseif (!isNanp($digits)) {
            flash('error', 'Pick a number from ' . faxProviderName($provider ?? defaultFaxProvider()) . ' or enter a 10-digit number.');
        } elseif (one('SELECT 1 FROM fax_numbers WHERE number_digits = ?', [$digits])) {
            flash('error', formatPhone($digits) . ' is already set up.');
        } else {
            $provider ??= defaultFaxProvider();
            q(
                'INSERT INTO fax_numbers (number_client_id, number_digits, number_label, number_has_machine, number_provider, number_remote_id, number_created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())',
                [$clientId, $digits, $label !== '' ? $label : null, $hasMachine, $provider, $remoteId]
            );
            $number = one('SELECT * FROM fax_numbers WHERE number_id = ?', [lastId()]);
            $moved = assignUnassignedFaxes($number);
            audit('number_added', formatPhone($digits) . ' for ' . $client['client_name'], null, $clientId);
            $msg = 'Added ' . formatPhone($digits) . ' for ' . $client['client_name'] . '.';
            if ($moved) {
                $msg .= ' ' . $moved . ' earlier fax' . ($moved === 1 ? '' : 'es') . ' moved to them.';
            }

            if (post('enable_fax') === '1' && $remoteId) {
                $name = faxProviderName($provider);
                try {
                    faxProvider($provider)->turnOnFax($remoteId);
                    audit('number_fax_enabled', formatPhone($digits) . ' routed to ' . $name . ' fax', null, $clientId);
                    $msg .= ' ' . $name . ' fax is turned on for it.';
                } catch (Throwable $e) {
                    flash('warning', 'The number was added, but ' . $name . ' fax couldn\'t be turned on: ' . $e->getMessage() . '. Turn it on in the ' . $name . ' portal.');
                }
            }
            flash('success', $msg);
        }
    }

    if ($action === 'delete') {
        $number = one('SELECT n.*, c.client_name FROM fax_numbers n JOIN clients c ON c.client_id = n.number_client_id WHERE n.number_id = ?', [$id]);
        if ($number) {
            q('DELETE FROM fax_numbers WHERE number_id = ?', [$id]);
            audit('number_removed', formatPhone($number['number_digits']) . ' from ' . $number['client_name'], null, (int) $number['number_client_id']);
            flash('success', 'Removed ' . formatPhone($number['number_digits']) . '. Its past faxes stay with ' . $number['client_name'] . '. New ones will show as Unassigned.');
        }
    }

    redirect(queryWith([]));
}

$clientFilter = (int) get('client');
$search = get('q');
$where = ['1 = 1'];
$params = [];
if ($clientFilter) {
    $where[] = 'n.number_client_id = ?';
    $params[] = $clientFilter;
}
if ($search !== '') {
    $digits = preg_replace('/\D+/', '', $search);
    $cond = 'n.number_label LIKE ? OR c.client_name LIKE ?';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
    if ($digits !== '') {
        $cond .= ' OR n.number_digits LIKE ?';
        $params[] = '%' . normalizeNumber($digits) . '%';
    }
    $where[] = "($cond)";
}
$whereSql = implode(' AND ', $where);

[$sortKey, $sortDir, $sortSql] = sortParams([
    'number' => 'n.number_digits',
    'label' => 'n.number_label',
    'client' => 'c.client_name',
    'machine' => 'n.number_has_machine',
    'faxes' => 'faxes_30',
    'last' => 'last_fax',
], 'client', 'ASC');

$perPage = perPage();
$page = currentPage();
$total = (int) val("SELECT COUNT(*) FROM fax_numbers n JOIN clients c ON c.client_id = n.number_client_id WHERE $whereSql", $params);
$offset = ($page - 1) * $perPage;
$numbers = all(
    "SELECT n.*, c.client_name, c.client_archived_at,
        (SELECT COUNT(*) FROM faxes f WHERE f.fax_number_id = n.number_id AND f.fax_junk = 0 AND f.fax_status <> 'waiting' AND f.fax_time > NOW() - INTERVAL 30 DAY) AS faxes_30,
        (SELECT MAX(f.fax_time) FROM faxes f WHERE f.fax_number_id = n.number_id AND f.fax_junk = 0 AND f.fax_status <> 'waiting') AS last_fax
     FROM fax_numbers n JOIN clients c ON c.client_id = n.number_client_id
     WHERE $whereSql ORDER BY $sortSql $sortDir, n.number_digits LIMIT $perPage OFFSET $offset",
    $params
);

$notPrinting = faxMachinesNotPrinting();

pageHeader('Fax numbers', 'admin');
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h1 class="h3 mb-0">Fax numbers</h1>
    <button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#addNumberModal" <?= $clients ? '' : 'disabled' ?>>
        <i class="bi bi-plus-lg me-1"></i>Add a number
    </button>
</div>

<?php if (!$clients): ?>
    <div class="alert alert-info">Add a <a href="/admin/clients.php">client</a> first, then give them a number.</div>
<?php endif; ?>

<form class="card card-body mb-3 py-3" method="get">
    <div class="row g-2 align-items-center">
        <div class="col-12 col-lg">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input class="form-control" type="search" name="q" value="<?= e($search) ?>" placeholder="Search by number, label or client">
            </div>
        </div>
        <div class="col-auto">
            <select class="form-select" name="client" onchange="this.form.submit()">
                <option value="">All clients</option>
                <?php foreach ($clients as $c): ?>
                    <option value="<?= (int) $c['client_id'] ?>" <?= $clientFilter === (int) $c['client_id'] ? 'selected' : '' ?>><?= e($c['client_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-auto"><button class="btn btn-outline-secondary" type="submit">Search</button></div>
    </div>
</form>

<div class="card">
    <?php if (!$numbers): ?>
        <div class="card-body text-center text-body-secondary py-5"><?= ($search !== '' || $clientFilter) ? 'No numbers match.' : 'No fax numbers yet.' ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                <tr>
                    <th><?= sortLink('Number', 'number', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Label', 'label', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Client', 'client', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Fax machine', 'machine', $sortKey, $sortDir) ?></th>
                    <th class="text-end"><?= sortLink('Faxes (30 days)', 'faxes', $sortKey, $sortDir) ?></th>
                    <th><?= sortLink('Last fax', 'last', $sortKey, $sortDir) ?></th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($numbers as $n): $down = isset($notPrinting[(int) $n['number_id']]); ?>
                    <tr>
                        <td class="text-nowrap"><span class="fw-semibold"><?= e(formatPhone($n['number_digits'])) ?></span><?php if (severalFaxProviders() || $n['number_provider'] !== defaultFaxProvider()): ?><div class="small text-body-secondary"><?= e(faxProviderName($n['number_provider'])) ?></div><?php endif; ?></td>
                        <td><?= e($n['number_label'] ?? '') ?></td>
                        <td><?= e($n['client_name']) ?><?= $n['client_archived_at'] ? ' <span class="badge text-bg-secondary">Archived</span>' : '' ?></td>
                        <td class="text-nowrap small">
                            <?php if ($down): ?>
                                <span class="badge text-bg-warning"><i class="bi bi-printer me-1"></i>Not printing</span>
                            <?php elseif ($n['number_has_machine']): ?>
                                <i class="bi bi-printer me-1"></i>Yes
                            <?php else: ?>
                                <span class="text-body-secondary">Portal only</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end"><?= (int) $n['faxes_30'] ?></td>
                        <td class="text-nowrap"><?= $n['last_fax'] ? e(fmtDateShort($n['last_fax'])) : '<span class="text-body-secondary">None</span>' ?></td>
                        <td class="text-end">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="dropdown" aria-label="Actions"><i class="bi bi-three-dots"></i></button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#editNumberModal" data-title="Edit <?= e(formatPhone($n['number_digits'])) ?>"
                                                data-fill="<?= e(json_encode(['number_id' => $n['number_id'], 'client_id' => $n['number_client_id'], 'number_label' => $n['number_label'] ?? '', 'number_has_machine' => (bool) $n['number_has_machine'], 'provider' => $n['number_provider']])) ?>"><i class="bi bi-pencil me-2"></i>Edit</button></li>
                                    <li><a class="dropdown-item" href="/inbox.php?number=<?= (int) $n['number_id'] ?>"><i class="bi bi-inbox me-2"></i>Faxes</a></li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li>
                                        <form method="post" data-confirm="Remove <?= e(formatPhone($n['number_digits'])) ?> from <?= e($n['client_name']) ?>? Past faxes stay with them. This doesn't change anything at <?= e(faxProviderName($n['number_provider'])) ?>.">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="number_id" value="<?= (int) $n['number_id'] ?>">
                                            <button class="dropdown-item text-danger" type="submit"><i class="bi bi-trash me-2"></i>Remove</button>
                                        </form>
                                    </li>
                                </ul>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?= paginationNav($total, $perPage, $page) ?>

<?php
$clientOptions = function () use ($clients, $clientFilter) {
    $html = '<option value="">Choose a client</option>';
    foreach ($clients as $c) {
        $html .= '<option value="' . (int) $c['client_id'] . '"' . ($clientFilter === (int) $c['client_id'] ? ' selected' : '') . '>' . e($c['client_name']) . '</option>';
    }
    return $html;
};
$providerName = faxProviderName(defaultFaxProvider());
$providerOptions = fn (): string => implode('', array_map(
    fn ($key) => '<option value="' . e($key) . '">' . e(faxProviderName($key)) . '</option>',
    array_keys(activeFaxProviders())
));
?>
<div class="modal fade" id="addNumberModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <form class="modal-content" method="post" id="addNumberForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="remote_id" value="">
            <div class="modal-header">
                <h2 class="modal-title h5">Add a fax number</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php if (severalFaxProviders()): ?>
                    <div class="mb-3">
                        <label class="form-label" for="numberProvider">Fax provider</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-cloud"></i></span>
                            <select class="form-select" name="provider" id="numberProvider"><?= $providerOptions() ?></select>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="mb-3">
                    <label class="form-label"><span data-provider-name><?= e($providerName) ?></span> number</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-telephone"></i></span>
                        <select class="form-select" id="providerNumber">
                            <option value="">Loading numbers from <?= e($providerName) ?>...</option>
                        </select>
                    </div>
                    <div class="form-text" id="providerNumberHelp">Numbers already routed to <span data-provider-name><?= e($providerName) ?></span> fax are listed first.</div>
                </div>
                <div class="mb-3 d-none" id="manualNumberWrap">
                    <label class="form-label">Or type the number</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-123"></i></span>
                        <input class="form-control" type="tel" name="digits" placeholder="(412) 555-1234">
                    </div>
                </div>
                <div class="alert alert-warning small d-none" id="enableFaxWrap">
                    <div class="form-check mb-1">
                        <input class="form-check-input" type="checkbox" name="enable_fax" value="1" id="enable_fax" checked>
                        <label class="form-check-label fw-semibold" for="enable_fax">Turn on <span data-provider-name><?= e($providerName) ?></span> fax for this number</label>
                    </div>
                    This number isn't routed to <span data-provider-name><?= e($providerName) ?></span>'s fax server yet, so faxes to it won't show up here. Turning it on sends <strong>all</strong> calls on it to the fax server, so only do this for a dedicated fax line.
                </div>
                <div class="alert alert-danger small d-none" id="elsewhereWarning">
                    This number is routed to <span id="elsewhereName"></span>. Faxes to it go there, not here, until it's switched to <span data-provider-name><?= e($providerName) ?></span> fax in the <span data-provider-name><?= e($providerName) ?></span> portal.
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Client</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-building"></i></span>
                            <select class="form-select" name="client_id" required><?= $clientOptions() ?></select>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Label <span class="text-body-secondary small">(optional)</span></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-tag"></i></span>
                            <input class="form-control" name="number_label" maxlength="100" placeholder="Front office">
                        </div>
                    </div>
                </div>
                <div class="form-check form-switch mt-3">
                    <input class="form-check-input" type="checkbox" role="switch" name="number_has_machine" value="1" id="addHasMachine">
                    <label class="form-check-label" for="addHasMachine">A fax machine is connected to this number</label>
                    <div class="form-text mt-0">Through a fax ATA. On: you and the office are told when it stops printing, and they see fax machine help.
                        Off: they only use the portal.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Add number</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="editNumberModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="number_id" value="">
            <div class="modal-header">
                <h2 class="modal-title h5">Edit number</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Client</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-building"></i></span>
                        <select class="form-select" name="client_id" required><?= $clientOptions() ?></select>
                    </div>
                    <div class="form-text">Moving a number to another client doesn't move its past faxes.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Label <span class="text-body-secondary small">(optional)</span></label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="bi bi-tag"></i></span>
                        <input class="form-control" name="number_label" maxlength="100">
                    </div>
                </div>
                <?php if (severalFaxProviders()): ?>
                    <div class="mb-3">
                        <label class="form-label" for="editProvider">Fax provider</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-cloud"></i></span>
                            <select class="form-select" name="provider" id="editProvider"><?= $providerOptions() ?></select>
                        </div>
                        <div class="form-text">Change it once the number has moved there. New faxes are sent through it; past ones stay as they are.</div>
                    </div>
                <?php endif; ?>
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" name="number_has_machine" value="1" id="editHasMachine">
                    <label class="form-check-label" for="editHasMachine">A fax machine is connected to this number</label>
                    <div class="form-text mt-0">Through a fax ATA. On: you and the office are told when it stops printing, and they see fax machine help.
                        Off: they only use the portal.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<?php // Admin only, so it lives here rather than in the shared app.js that anyone can load ?>
<script>
(function () {
    'use strict';

    // Admin numbers: pick from the numbers on the provider's account
    var addNumberModal = document.getElementById('addNumberModal');
    if (addNumberModal) {
        var select = document.getElementById('providerNumber');
        var help = document.getElementById('providerNumberHelp');
        var form = document.getElementById('addNumberForm');
        var manualWrap = document.getElementById('manualNumberWrap');
        var enableWrap = document.getElementById('enableFaxWrap');
        var elsewhereWarning = document.getElementById('elsewhereWarning');
        var provider = document.getElementById('numberProvider'); // only when there are several
        var defaultName = <?= json_encode($providerName, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
        var helpHtml = help.innerHTML;
        var loaded = null;
        var byValue = {};

        var showManual = function (on) {
            manualWrap.classList.toggle('d-none', !on);
        };

        select.addEventListener('change', function () {
            var n = byValue[select.value];
            form.elements.remote_id.value = n ? n.id : '';
            form.elements.digits.value = n ? n.digits : '';
            enableWrap.classList.toggle('d-none', !n || n.fax || !!n.elsewhere);
            elsewhereWarning.classList.toggle('d-none', !n || !n.elsewhere);
            document.getElementById('elsewhereName').textContent = n ? n.elsewhere : '';
            showManual(select.value === 'manual');
            if (n && !form.elements.number_label.value && n.note) {
                form.elements.number_label.value = n.note.substring(0, 100);
            }
        });

        var load = function () {
            var key = provider ? provider.value : '';
            var name = provider ? provider.options[provider.selectedIndex].textContent : defaultName;
            if (loaded === key) {
                return;
            }
            loaded = key;
            byValue = {};
            help.innerHTML = helpHtml;
            help.classList.remove('text-danger');
            form.querySelectorAll('[data-provider-name]').forEach(function (el) {
                el.textContent = name;
            });
            select.innerHTML = '<option value=""></option>';
            select.options[0].textContent = 'Loading numbers from ' + name + '...';
            select.dispatchEvent(new Event('change'));
            fetch('/admin/provider_numbers.php?provider=' + encodeURIComponent(key), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (loaded !== key) {
                        return; // another provider was picked meanwhile
                    }
                    select.innerHTML = '';
                    if (data.error) {
                        throw new Error(data.error);
                    }
                    var first = document.createElement('option');
                    first.value = '';
                    first.textContent = 'Choose a number';
                    select.appendChild(first);
                    data.numbers.forEach(function (n, i) {
                        var o = document.createElement('option');
                        o.value = 'n' + i;
                        o.textContent = n.display + (n.note ? ' - ' + n.note : '') + (n.added ? ' (already set up)' : (n.fax ? ' (' + name + ' fax on)' : (n.elsewhere ? ' (' + n.elsewhere.split(' ')[0] + ')' : ' (voice)')));
                        o.disabled = n.added;
                        byValue[o.value] = n;
                        select.appendChild(o);
                    });
                    var manual = document.createElement('option');
                    manual.value = 'manual';
                    manual.textContent = 'Type a number instead';
                    select.appendChild(manual);
                })
                .catch(function (err) {
                    if (loaded !== key) {
                        return;
                    }
                    select.innerHTML = '<option value="manual"></option>';
                    select.options[0].textContent = 'Couldn\'t load numbers from ' + name;
                    help.textContent = err.message + ' You can still type the number.';
                    help.classList.add('text-danger');
                    showManual(true);
                });
        };
        addNumberModal.addEventListener('show.bs.modal', load);
        if (provider) {
            provider.addEventListener('change', load);
        }
    }
})();
</script>
<?php
pageFooter();
