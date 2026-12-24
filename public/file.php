<?php
/*
 * Streams a fax PDF to someone allowed to see it, decrypting it on the way when it's stored encrypted.
 * ?dl=1 downloads instead of showing it, ?print=1 is the button that opens it to print.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
$fax = findFaxForUser($user, (int) get('id'));
$path = $fax ? faxFilePath($fax) : null;
if ($fax && !$path && $fax['fax_file']) {
    // It may have just been encrypted or decrypted, which gives it a new name: look once more
    $fax = findFaxForUser($user, (int) get('id'));
    $path = $fax ? faxFilePath($fax) : null;
}

if (!$path) {
    http_response_code(404);
    exit('Not found');
}

try {
    $size = faxPlainSize($path);
    $pieces = faxPieces($path, (int) $fax['fax_id']);
    $pieces->current(); // opens it and checks the first piece, while an error page can still be shown
} catch (RuntimeException $e) {
    error_log('Fax ' . $fax['fax_id'] . ' can\'t be opened: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit('This fax can\'t be opened right now. ' . (isAdmin($user) ? $e->getMessage() : 'Please ' . supportContact() . '.'));
}

$download = get('dl') === '1';
if ($download || get('print') === '1') {
    audit($download ? 'fax_downloaded' : 'fax_opened_to_print', '', (int) $fax['fax_id'], $fax['fax_client_id'] ? (int) $fax['fax_client_id'] : null);
}

session_write_close();

header('Content-Type: application/pdf');
header('Content-Length: ' . $size);
header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . faxDownloadName($fax) . '"');
header('Cache-Control: private, no-store');
for (; $pieces->valid(); $pieces->next()) {
    echo $pieces->current();
}
