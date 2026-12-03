<?php
/*
 * Streams a fax PDF to someone allowed to see it. ?dl=1 downloads instead of showing it.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
$fax = findFaxForUser($user, (int) get('id'));
$path = $fax ? faxFilePath($fax) : null;

if (!$path) {
    http_response_code(404);
    exit('Not found');
}

$download = get('dl') === '1';
if ($download) {
    audit('fax_downloaded', '', (int) $fax['fax_id'], $fax['fax_client_id'] ? (int) $fax['fax_client_id'] : null);
}

session_write_close();

header('Content-Type: application/pdf');
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . faxDownloadName($fax) . '"');
header('Cache-Control: private, no-store');
readfile($path);
