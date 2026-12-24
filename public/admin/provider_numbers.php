<?php
/*
 * Admin AJAX: the numbers on a fax provider's account, for the Add number window. ?provider= picks which.
 */
require dirname(__DIR__, 2) . '/src/bootstrap.php';

requireAdmin();
header('Content-Type: application/json');

try {
    $added = array_flip(array_map(fn ($r) => $r['number_digits'], all('SELECT number_digits FROM fax_numbers')));
    $out = [];
    foreach (faxProvider(get('provider') ?: defaultFaxProvider())->numbers() as $n) {
        if ($n['digits'] !== '') {
            $out[] = $n + ['display' => formatPhone($n['digits']), 'added' => isset($added[$n['digits']])];
        }
    }
    usort($out, fn ($a, $b) => [$b['fax'], $a['digits']] <=> [$a['fax'], $b['digits']]);
    echo json_encode(['numbers' => $out]);
} catch (Throwable $e) {
    echo json_encode(['error' => $e->getMessage()]);
}
