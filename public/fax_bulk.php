<?php
/*
 * Actions on several faxes picked on a list: open as one PDF to print, download as a ZIP, mark read, delete.
 */
require dirname(__DIR__) . '/src/bootstrap.php';

$user = requireLogin();
if (!isPost()) {
    redirect('/inbox.php');
}
csrfCheck();

$admin = isAdmin($user);
$back = safeNext(post('back'), '/inbox.php');
$action = post('action');
$faxes = pickedFaxes($user, $_POST['ids'] ?? null);
$count = fn (int $n): string => $n . ' fax' . ($n === 1 ? '' : 'es');

if (!$faxes) {
    flash('info', 'Tick some faxes first.');
    redirect($back);
}

if ($action === 'read' && !$admin) {
    $ids = array_map(fn ($f) => (int) $f['fax_id'], $faxes);
    $marked = q(
        "UPDATE faxes SET fax_read_at = NOW(), fax_read_by_user_id = ? WHERE fax_direction = 'in' AND fax_status = 'received' AND fax_read_at IS NULL AND fax_id IN (" . placeholders($ids) . ')',
        array_merge([(int) $user['user_id']], $ids)
    )->rowCount();
    if ($marked) {
        audit('faxes_marked_read', 'Marked ' . $count($marked) . ' as read', null, (int) $user['user_client_id']);
    }
    flash('success', $marked ? 'Marked ' . $count($marked) . ' as read.' : 'Those were already read.');
    redirect($back);
}

if ($action === 'delete') {
    foreach ($faxes as $f) {
        deleteFax($f);
    }
    flash('success', $count(count($faxes)) . ' deleted from the portal.');
    redirect($back);
}

if ($action === 'print' || $action === 'download') {
    $withFile = array_values(array_filter($faxes, fn ($f) => faxFilePath($f) !== null));
    if (!$withFile) {
        flash('info', 'None of those has a document to ' . ($action === 'print' ? 'print' : 'download') . '.');
        redirect($back);
    }

    $dir = makeTempDir();
    try {
        $stamp = date('Y-m-d-Hi');
        if ($action === 'print' || count($withFile) === 1) {
            $type = 'application/pdf';
            $name = count($withFile) === 1 ? faxDownloadName($withFile[0]) : 'faxes-' . $stamp . '.pdf';
            $out = $dir . '/out.pdf';
            count($withFile) === 1 ? copy(faxFilePath($withFile[0]), $out) : joinFaxPdfs(array_map('faxFilePath', $withFile), $out);
        } else {
            $type = 'application/zip';
            $name = 'faxes-' . $stamp . '.zip';
            $out = $dir . '/out.zip';
            zipFaxes($withFile, $out);
        }

        // Each fax gets its own line in the audit log, as if it was opened by itself
        $others = count($withFile) - 1;
        foreach ($withFile as $f) {
            audit(
                $action === 'print' ? 'fax_printed' : 'fax_downloaded',
                $others ? 'Together with ' . $others . ' other' . ($others === 1 ? '' : 's') : '',
                (int) $f['fax_id'],
                $f['fax_client_id'] ? (int) $f['fax_client_id'] : null
            );
        }
        session_write_close();
        header('Content-Type: ' . $type);
        header('Content-Length: ' . filesize($out));
        header('Content-Disposition: ' . ($action === 'print' ? 'inline' : 'attachment') . '; filename="' . $name . '"');
        header('Cache-Control: private, no-store');
        readfile($out);
        removeDir($dir); // exit skips "finally"
        exit;
    } catch (RuntimeException $e) {
        error_log('Several faxes at once: ' . $e->getMessage());
        flash('error', $admin ? $e->getMessage() : 'Those faxes couldn\'t be put together. Open them one at a time, or ' . supportContact() . '.');
        redirect($back);
    } finally {
        removeDir($dir);
    }
}

redirect($back);
