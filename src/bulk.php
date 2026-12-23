<?php
/*
 * Several faxes at once, picked on the lists: one PDF to print, or a ZIP to download.
 */

const BULK_MAX = 100;

/** The picked faxes this user may see, in the order they were picked */
function pickedFaxes(array $user, mixed $ids): array
{
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', is_array($ids) ? $ids : [])))), 0, BULK_MAX);
    if (!$ids) {
        return [];
    }
    [$scope, $params] = faxScope($user);
    $rows = [];
    foreach (all(
        'SELECT f.* FROM faxes f WHERE f.fax_id IN (' . placeholders($ids) . ") AND f.fax_deleted_at IS NULL AND $scope",
        array_merge($ids, $params)
    ) as $f) {
        $rows[(int) $f['fax_id']] = $f;
    }
    return array_values(array_filter(array_map(fn ($id) => $rows[$id] ?? null, $ids)));
}

/** Joins faxes' PDFs into one, for printing. Throws when it can't. */
function joinFaxPdfs(array $paths, string $dest): void
{
    $qpdf = qpdfBinary();
    if (!$qpdf) {
        throw new RuntimeException('qpdf isn\'t installed on the server, so several faxes can\'t be printed at once.');
    }
    [$code, , $err] = runCommand(array_merge([$qpdf, '--empty', '--pages'], $paths, ['--', $dest]), 120);
    if (($code !== 0 && $code !== 3) || !is_file($dest)) {
        throw new RuntimeException('The faxes couldn\'t be joined: ' . trim($err));
    }
}

/** Puts faxes' PDFs in a ZIP, each named by date, time and number */
function zipFaxes(array $faxes, string $dest): void
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP\'s zip extension isn\'t installed on the server.');
    }
    $zip = new ZipArchive();
    if ($zip->open($dest, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('The ZIP file couldn\'t be made.');
    }
    $used = [];
    foreach ($faxes as $f) {
        $name = ($f['fax_direction'] === 'in' ? 'received-' : 'sent-') . substr(faxDownloadName($f), 4, -4);
        $n = $used[$name] = ($used[$name] ?? 0) + 1;
        $file = $name . ($n > 1 ? '-' . $n : '') . '.pdf';
        $zip->addFile(faxFilePath($f), $file);
        $zip->setCompressionName($file, ZipArchive::CM_STORE); // PDFs are compressed already
    }
    if (!$zip->close()) {
        throw new RuntimeException('The ZIP file couldn\'t be made.');
    }
}
