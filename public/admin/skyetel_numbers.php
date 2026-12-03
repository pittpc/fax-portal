<?php
/*
 * Admin AJAX: the numbers on the Skyetel account, for the Add number window.
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

requireAdmin();
header('Content-Type: application/json');

try {
    $added = array_flip(array_map(fn ($r) => $r['number_digits'], all('SELECT number_digits FROM fax_numbers')));
    $out = [];
    foreach ((new Skyetel())->listPhoneNumbers() as $n) {
        $digits = normalizeNumber((string) ($n['number'] ?? ''));
        if ($digits === '') {
            continue;
        }
        $out[] = [
            'id' => (int) ($n['id'] ?? 0),
            'digits' => $digits,
            'display' => formatPhone($digits),
            'note' => (string) ($n['note'] ?? ''),
            'fax' => !empty($n['vfax_enabled']) && $n['vfax_enabled'] !== '0',
            'mfax' => !empty($n['vfax_external_enabled']) && $n['vfax_external_enabled'] !== '0',
            'added' => isset($added[$digits]),
        ];
    }
    usort($out, fn ($a, $b) => [$b['fax'], $a['digits']] <=> [$a['fax'], $b['digits']]);
    echo json_encode(['numbers' => $out]);
} catch (Throwable $e) {
    echo json_encode(['error' => $e->getMessage()]);
}
