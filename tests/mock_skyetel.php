<?php
/*
 * A stand-in for the Skyetel API, for trying the portal without real faxes.
 *
 *   php -S 127.0.0.1:8090 tests/mock_skyetel.php
 *   then set skyetel.base_url to http://127.0.0.1:8090/v1 (any sid/secret)
 *
 * Test controls:
 *   POST /_test/inbound   fields: to, from, file (PDF), status, state, error, pages  -> a fax arrives
 *                         (state=FAILED with status=SUCCESS: it came in, but the fax machine didn't get it)
 *   POST /_test/advance   fields: id, result=delivered|failed|retry -> moves a sent fax along
 *   POST /_test/ata       fields: from, to, file, ago (minutes), deliver=now|later -> a fax machine sends
 *                         through the fax ATA: a hand-off record, plus the delivery record when deliver=now
 *   POST /_test/ata_deliver fields: id (hand-off), result=delivered|failed -> its delivery record appears
 *   GET  /_test/state     everything the mock holds
 *
 * Env: MOCK_DIR (state folder, default /tmp/skyetel_mock), MOCK_WRAP=1 wraps lists in {"data": [...]},
 *      MOCK_NOSORT=1 ignores sort=-id and lists oldest first
 */

$dir = getenv('MOCK_DIR') ?: '/tmp/skyetel_mock';
@mkdir($dir . '/files', 0777, true);
$stateFile = $dir . '/state.json';
$state = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : null;
$state ??= [
    'next_id' => 1001,
    'faxes' => [],
    'numbers' => [
        ['id' => 501, 'number' => '14125550101', 'note' => 'Smith Dental fax', 'vfax_enabled' => true, 'vfax_external_enabled' => false],
        ['id' => 502, 'number' => '14125550102', 'note' => 'Smith Dental 2nd line', 'vfax_enabled' => true, 'vfax_external_enabled' => false],
        ['id' => 503, 'number' => '14125550201', 'note' => 'Acme Law fax', 'vfax_enabled' => false, 'vfax_external_enabled' => false],
        ['id' => 504, 'number' => '14125550301', 'note' => 'Old mFax line', 'vfax_enabled' => false, 'vfax_external_enabled' => true],
        ['id' => 505, 'number' => '14125550999', 'note' => 'Unassigned line', 'vfax_enabled' => true, 'vfax_external_enabled' => false],
    ],
];

$save = function () use (&$state, $stateFile) {
    file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
};
$json = function ($data, int $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
};
$list = function (array $records) use ($json) {
    $json(getenv('MOCK_WRAP') ? ['data' => $records] : $records);
};
$digits = fn ($n) => substr(preg_replace('/\D/', '', (string) $n), -10);
$pages = function (string $path) {
    $out = shell_exec('qpdf --show-npages ' . escapeshellarg($path) . ' 2>/dev/null');
    return (int) trim((string) $out) ?: 1;
};

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

// Signed download links, no auth needed
if (preg_match('#^/files/(\d+)\.pdf$#', $path, $m)) {
    $f = $dir . '/files/' . $m[1] . '.pdf';
    if (!is_file($f) || ($_GET['sig'] ?? '') !== 'ok') {
        http_response_code(403);
        exit('forbidden');
    }
    header('Content-Type: application/pdf');
    readfile($f);
    exit;
}

if ($path === '/_test/state') {
    $json($state);
}

if ($path === '/_test/inbound' && $method === 'POST') {
    $id = $state['next_id']++;
    move_uploaded_file($_FILES['file']['tmp_name'], $dir . '/files/' . $id . '.pdf');
    $state['faxes'][] = [
        'id' => $id, 'fax_pages' => isset($_POST['pages']) ? (int) $_POST['pages'] : $pages($dir . '/files/' . $id . '.pdf'), 'fax_detail' => '', 'fax_error' => $_POST['error'] ?? '', 'retries_left' => 0,
        'fax_status' => $_POST['status'] ?? 'SUCCESS', 'delivery_state' => $_POST['state'] ?? 'COMPLETED',
        'start_time' => gmdate('Y-m-d H:i:s'), 'insert_time' => gmdate('Y-m-d H:i:s'), 'cost' => 0.0,
        'callid' => bin2hex(random_bytes(8)), 'file_name' => $id . '.pdf',
        'src_route' => '1' . $digits($_POST['from']), 'dst_route' => '1' . $digits($_POST['to']), 'size' => filesize($dir . '/files/' . $id . '.pdf'),
        'tenant' => ['id' => 1, 'tenant_code' => 'T1', 'name' => 'Example IT'], 'direction' => true,
    ];
    $save();
    $json(['id' => $id]);
}

// Fax ATA: Skyetel lists the machine's hand-off (stays SCHEDULED) and then a separate delivery record
$ataDelivery = function (array $handoff, string $result) use (&$state) {
    $ok = $result !== 'failed';
    $state['faxes'][] = array_merge($handoff, [
        'id' => $state['next_id']++, 'callid' => bin2hex(random_bytes(8)),
        'start_time' => gmdate('Y-m-d H:i:s', strtotime($handoff['start_time'] . ' UTC') + 10), 'insert_time' => gmdate('Y-m-d H:i:s'),
        'fax_detail' => $ok ? 'OK' : 'No answer', 'fax_error' => $ok ? 'HANGUP' : 'NO_ANSWER', 'fax_status' => $ok ? 'SUCCESS' : 'FAILED',
        'delivery_state' => $ok ? 'DELIVERED' : 'FAILED', 'retries_left' => $ok ? 2 : 0, 'cost' => '0.015000',
    ]);
};
if ($path === '/_test/ata' && $method === 'POST') {
    $id = $state['next_id']++;
    move_uploaded_file($_FILES['file']['tmp_name'], $dir . '/files/' . $id . '.pdf');
    $handoff = [
        'id' => $id, 'fax_pages' => $pages($dir . '/files/' . $id . '.pdf'), 'fax_detail' => 'Submitted by Faxback ATA', 'fax_error' => null,
        'retries_left' => 3, 'fax_status' => 'SUCCESS', 'delivery_state' => 'SCHEDULED',
        'start_time' => gmdate('Y-m-d H:i:s', time() - 60 * (int) ($_POST['ago'] ?? 0)), 'insert_time' => gmdate('Y-m-d H:i:s'), 'cost' => '0.000000',
        'callid' => bin2hex(random_bytes(8)), 'file_name' => $id . '.pdf',
        'src_route' => '+1' . $digits($_POST['from']), 'dst_route' => '+1' . $digits($_POST['to']), 'size' => filesize($dir . '/files/' . $id . '.pdf'),
        'tenant' => ['id' => 1, 'tenant_code' => 'T1', 'name' => 'Example IT'], 'direction' => 1,
    ];
    $state['faxes'][] = $handoff;
    if (($_POST['deliver'] ?? 'now') === 'now') {
        $ataDelivery($handoff, 'delivered');
    }
    $save();
    $json(['id' => $id]);
}
if ($path === '/_test/ata_deliver' && $method === 'POST') {
    foreach ($state['faxes'] as $f) {
        if ($f['id'] === (int) $_POST['id']) {
            $ataDelivery($f, $_POST['result'] ?? 'delivered');
        }
    }
    $save();
    $json(['ok' => true]);
}

if ($path === '/_test/advance' && $method === 'POST') {
    foreach ($state['faxes'] as &$f) {
        if ($f['id'] === (int) $_POST['id']) {
            if ($_POST['result'] === 'delivered') {
                $f['delivery_state'] = 'COMPLETED';
                $f['fax_status'] = 'SUCCESS';
                $f['fax_error'] = '';
                $f['cost'] = 0.07;
            } elseif ($_POST['result'] === 'retry') {
                $f['delivery_state'] = 'RETRY';
                $f['fax_status'] = 'FAILED_RETRYING';
                $f['fax_error'] = 'Busy';
                $f['retries_left'] = 2;
            } else {
                $f['delivery_state'] = 'FAILED';
                $f['fax_status'] = 'FAILED';
                $f['fax_error'] = 'No answer from the receiving fax machine';
                $f['retries_left'] = 0;
            }
        }
    }
    unset($f);
    $save();
    $json(['ok' => true]);
}

// Real API from here: check the keys
if (empty($_SERVER['HTTP_X_AUTH_SID']) || empty($_SERVER['HTTP_X_AUTH_SECRET'])) {
    $json(['message' => 'Unauthorized'], 401);
}

if ($path === '/v1/vfaxes' && $method === 'GET') {
    $faxes = $state['faxes'];
    if (!empty($_GET['filter']['id'])) {
        $faxes = array_values(array_filter($faxes, fn ($f) => $f['id'] === (int) $_GET['filter']['id']));
    }
    $desc = ($_GET['sort'] ?? '') === '-id' && !getenv('MOCK_NOSORT');
    usort($faxes, fn ($a, $b) => $desc ? $b['id'] <=> $a['id'] : $a['id'] <=> $b['id']);
    $limit = (int) ($_GET['page']['limit'] ?? 25);
    $offset = (int) ($_GET['page']['offset'] ?? 0);
    $list(array_slice($faxes, $offset, $limit));
}

if ($path === '/v1/vfaxes' && $method === 'POST') {
    $src = $digits($_POST['src_route'] ?? '');
    $inventory = array_map(fn ($n) => $digits($n['number']), $state['numbers']);
    if (!in_array($src, $inventory, true)) {
        $json(['message' => 'The From phone number should be in your Skyetel inventory'], 422);
    }
    if (($_FILES['file']['type'] ?? '') !== 'application/pdf') {
        $json(['message' => 'Only allows files with Content-Type: application/pdf'], 422);
    }
    $id = $state['next_id']++;
    move_uploaded_file($_FILES['file']['tmp_name'], $dir . '/files/' . $id . '.pdf');
    $fax = [
        'id' => $id, 'fax_pages' => $pages($dir . '/files/' . $id . '.pdf'), 'fax_detail' => 'Queued', 'fax_error' => '', 'retries_left' => 3,
        'fax_status' => 'SUCCESS', 'delivery_state' => 'SCHEDULED',
        'start_time' => gmdate('Y-m-d H:i:s'), 'insert_time' => gmdate('Y-m-d H:i:s'), 'cost' => 0,
        'callid' => bin2hex(random_bytes(8)), 'file_name' => 'fax.pdf',
        'src_route' => (string) $_POST['src_route'], 'dst_route' => (string) $_POST['dst_route'], 'size' => filesize($dir . '/files/' . $id . '.pdf'),
        'tenant' => ['id' => 1, 'tenant_code' => 'T1', 'name' => 'Example IT'], 'direction' => false,
    ];
    $state['faxes'][] = $fax;
    $save();
    $json([
        'callid' => $fax['callid'], 'start_time' => $fax['start_time'], 'src_route' => $fax['src_route'], 'dst_route' => $fax['dst_route'],
        'duration' => '0', 'fax_detail' => 'Queued', 'fax_pages' => (string) $fax['fax_pages'], 'fax_status' => 'SUCCESS',
        'pdf_size' => (string) $fax['size'], 'schedule_fax' => '', 'tenant_id' => '1',
    ]);
}

if (preg_match('#^/v1/vfaxes/(\d+)/download$#', $path, $m)) {
    $json(['download_url' => 'http://' . $_SERVER['HTTP_HOST'] . '/files/' . $m[1] . '.pdf?sig=ok']);
}

if ($path === '/v1/phonenumbers' && $method === 'GET') {
    $offset = (int) ($_GET['page']['offset'] ?? 0);
    $list(array_slice($state['numbers'], $offset, (int) ($_GET['page']['limit'] ?? 25)));
}

if (preg_match('#^/v1/phonenumbers/(\d+)$#', $path, $m) && $method === 'PATCH') {
    parse_str(file_get_contents('php://input'), $body);
    foreach ($state['numbers'] as &$n) {
        if ($n['id'] === (int) $m[1] && isset($body['vfax_enabled'])) {
            $n['vfax_enabled'] = (bool) $body['vfax_enabled'];
            $save();
            $json($n);
        }
    }
    $json(['message' => 'Not found'], 404);
}

$json(['message' => 'No route ' . $method . ' ' . $path], 404);
