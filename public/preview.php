<?php
/*
 * Builds the fax from the Send form and shows it, without sending anything.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();

if (!isPost()) {
    redirect('/send.php');
}

$error = null;
if (postTooLarge()) {
    $error = 'Those files are too big to upload together. The limit is ' . config('max_upload_mb') . ' MB.';
} else {
    csrfCheck();
    try {
        $fax = buildFaxFromForm($user, true);
        session_write_close();
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="fax-preview.pdf"');
        header('Cache-Control: private, no-store');
        header('Content-Length: ' . filesize($fax['faxes'][0]['pdf']));
        readfile($fax['faxes'][0]['pdf']);
        removeDir($fax['work_dir']);
        exit;
    } catch (FaxFormException $e) {
        $error = $e->getMessage();
    }
}

pageHeader('Preview');
?>
<div class="alert theme-danger"><?= e($error) ?></div>
<p>Close this tab and fix it on the Send a fax page.</p>
<?php
pageFooter();
