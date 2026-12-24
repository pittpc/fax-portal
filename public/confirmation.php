<?php
/*
 * The confirmation page of a sent fax, as a PDF (src/confirmation.php). ?dl=1 downloads instead of showing it.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
$fax = findFaxForUser($user, (int) get('id'));
if (!$fax || !canConfirmFax($fax)) {
    http_response_code(404);
    exit('Not found');
}

$dir = makeTempDir();
try {
    confirmationPdf($fax, $dir . '/page.pdf');
    $page = (string) file_get_contents($dir . '/page.pdf');
} finally {
    removeDir($dir);
}
audit('fax_confirmation', '', (int) $fax['fax_id'], (int) $fax['fax_client_id']);
session_write_close();

header('Content-Type: application/pdf');
header('Content-Length: ' . strlen($page));
header('Content-Disposition: ' . (get('dl') === '1' ? 'attachment' : 'inline') . '; filename="' . confirmationName($fax) . '"');
header('Cache-Control: private, no-store');
echo $page;
