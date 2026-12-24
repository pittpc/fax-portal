<?php
/*
 * Turns what a user uploads into the one PDF Skyetel will fax:
 * pictures become pages, Office files go through LibreOffice (when set up),
 * a cover page goes in front, and qpdf joins it all together.
 * Skyetel only accepts application/pdf.
 */

require_once APP_ROOT . '/lib/fpdf/fpdf.php';

const FAX_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
const FAX_OFFICE_EXTENSIONS = ['doc', 'docx', 'odt', 'rtf', 'txt', 'xls', 'xlsx', 'ods', 'tif', 'tiff'];

class FaxDocumentException extends RuntimeException
{
}

/*
 * Programs are found by running them, not with is_executable(): under Hestia's
 * open_basedir, is_executable('/usr/bin/...') is refused even when the program is there.
 * LibreOffice is slow to start, so it's trusted from config.php; System status runs it for a real check.
 */
function officeConversionEnabled(): bool
{
    return (string) config('soffice_path', '') !== '' && function_exists('proc_open');
}

function qpdfBinary(): ?string
{
    static $found = false;
    if ($found === false) {
        $bin = (string) config('qpdf_path', '/usr/bin/qpdf');
        $found = programVersion($bin) !== null ? $bin : null;
    }
    return $found;
}

/** Runs a program's --version. Returns the first line, or null if it won't run. */
function programVersion(string $bin): ?string
{
    if ($bin === '' || !function_exists('proc_open')) {
        return null;
    }
    [$code, $out] = runCommand([$bin, '--version'], 30, ['HOME' => storagePath('tmp'), 'PATH' => '/usr/local/bin:/usr/bin:/bin']);
    $line = trim(strtok($out, "\n") ?: '');
    return $code === 0 && $line !== '' ? $line : null;
}

/** For the file input's accept attribute */
function acceptedFileTypes(): string
{
    $ext = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp'];
    if (officeConversionEnabled()) {
        $ext = array_merge($ext, FAX_OFFICE_EXTENSIONS);
    }
    return implode(',', array_map(fn ($e) => '.' . $e, $ext));
}

function acceptedFileTypesText(): string
{
    return officeConversionEnabled() ? 'PDF, Word, Excel, text, TIFF or pictures' : 'PDF or pictures (JPG, PNG)';
}

/**
 * Turns what was attached into PDFs, in order.
 * @param array $files list of ['path' => file on disk, 'name' => name the user knows it by]
 * @return array ['docs' => PDF paths, 'pages' => page count of all together]
 */
function faxDocuments(array $files, string $workDir): array
{
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $docs = [];
    $pages = 0;

    foreach (array_values($files) as $i => $file) {
        $name = $file['name'];
        $mime = (string) $finfo->file($file['path']);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $out = $workDir . '/doc' . $i . '.pdf';

        if ($mime === 'application/pdf') {
            copy($file['path'], $out);
        } elseif (in_array($mime, FAX_IMAGE_TYPES, true)) {
            imageToPdf($file['path'], $mime, $out, $name);
        } elseif (in_array($ext, FAX_OFFICE_EXTENSIONS, true)) {
            if (!officeConversionEnabled()) {
                throw new FaxDocumentException('"' . $name . '" can\'t be faxed as it is. Save it as a PDF and attach that instead.');
            }
            officeToPdf($file['path'], $ext, $out, $name, $workDir . '/convert' . $i);
        } else {
            throw new FaxDocumentException('"' . $name . '" isn\'t a file type that can be faxed. Use ' . acceptedFileTypesText() . '.');
        }

        $n = pdfPageCount($out);
        if ($n < 1) {
            throw new FaxDocumentException('"' . $name . '" couldn\'t be opened. It may be damaged or password protected.');
        }
        $pages += $n;
        $docs[] = $out;
    }
    return ['docs' => $docs, 'pages' => $pages];
}

/**
 * Joins the documents, behind a cover page when there is one, into the fax for one recipient.
 * @param array $documents from faxDocuments()
 * @param array|null $cover keys: to_name, to_number, from_name, from_company, from_number, subject, message, notice
 * @param string $name of the files it makes in $workDir, so faxes to several people don't overwrite each other
 * @return array ['path' => finished PDF, 'pages' => page count]
 */
function assembleFax(array $documents, ?array $cover, string $workDir, string $name = 'fax'): array
{
    ['docs' => $docs, 'pages' => $pages] = $documents;
    if (!$docs && !$cover) {
        throw new FaxDocumentException('Add a document or turn on the cover page.');
    }

    $total = $pages + ($cover ? 1 : 0);
    $max = (int) config('max_pages', 100);
    if ($total > $max) {
        throw new FaxDocumentException('That\'s ' . $total . ' pages. A fax can be up to ' . $max . ' pages.');
    }

    if ($cover) {
        $coverPath = $workDir . '/' . $name . '-cover.pdf';
        coverPagePdf($cover, $total, $coverPath);
        array_unshift($docs, $coverPath);
    }

    $final = $workDir . '/' . $name . '.pdf';
    $qpdf = qpdfBinary();

    if ($qpdf) {
        // Always rewrite through qpdf: joins the parts and drops any owner-password protection
        [$code, , $err] = runCommand(array_merge([$qpdf, '--empty', '--pages'], $docs, ['--', $final]), 120);
        if (($code !== 0 && $code !== 3) || !is_file($final)) {
            throw new FaxDocumentException('The documents couldn\'t be combined into one fax (' . trim($err) . ').');
        }
    } elseif (count($docs) === 1) {
        copy($docs[0], $final);
    } else {
        throw new FaxDocumentException('qpdf isn\'t installed on the server, so a cover page and several documents can\'t be combined. Ask ' . config('company_name') . ' to install qpdf.');
    }

    $finalPages = pdfPageCount($final) ?: $total;
    return ['path' => $final, 'pages' => $finalPages];
}

function pdfPageCount(string $path): int
{
    $qpdf = qpdfBinary();
    if ($qpdf) {
        [$code, $out] = runCommand([$qpdf, '--show-npages', $path], 30);
        if (($code === 0 || $code === 3) && is_numeric(trim($out))) {
            return (int) trim($out);
        }
        return 0;
    }
    // Rough fallback without qpdf
    $data = (string) file_get_contents($path);
    if (!str_starts_with($data, '%PDF-')) {
        return 0;
    }
    return max(1, preg_match_all('#/Type\s*/Page[^s]#', $data));
}

/** One picture on one Letter page, flattened onto white and turned to portrait */
function imageToPdf(string $src, string $mime, string $dest, string $name): void
{
    $img = match ($mime) {
        'image/jpeg' => @imagecreatefromjpeg($src),
        'image/png' => @imagecreatefrompng($src),
        'image/gif' => @imagecreatefromgif($src),
        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false,
        default => false,
    };
    if (!$img) {
        throw new FaxDocumentException('"' . $name . '" couldn\'t be read as a picture.');
    }

    // Phone photos carry their rotation in EXIF
    if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
        $exif = @exif_read_data($src);
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle) {
            $img = imagerotate($img, $angle, 0);
        }
    }

    $w = imagesx($img);
    $h = imagesy($img);

    $flat = imagecreatetruecolor($w, $h);
    imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
    imagecopy($flat, $img, 0, 0, 0, 0, $w, $h);
    imagedestroy($img);

    if ($w > $h * 1.15) {
        $flat = imagerotate($flat, 90, 0);
        [$w, $h] = [$h, $w];
    }

    // 300 dpi on Letter is plenty for a fax
    $maxW = 2550;
    $maxH = 3300;
    if ($w > $maxW || $h > $maxH) {
        $scale = min($maxW / $w, $maxH / $h);
        $flat = imagescale($flat, (int) round($w * $scale), (int) round($h * $scale));
        $w = imagesx($flat);
        $h = imagesy($flat);
    }

    $jpg = $dest . '.jpg';
    imagejpeg($flat, $jpg, 85);
    imagedestroy($flat);

    $pdf = new FPDF('P', 'pt', 'Letter');
    $pdf->SetAutoPageBreak(false);
    $pdf->AddPage();
    $margin = 18;
    $boxW = 612 - 2 * $margin;
    $boxH = 792 - 2 * $margin;
    $scale = min($boxW / $w, $boxH / $h);
    $dw = $w * $scale;
    $dh = $h * $scale;
    $pdf->Image($jpg, (612 - $dw) / 2, (792 - $dh) / 2, $dw, $dh, 'JPG');
    $pdf->Output('F', $dest);
    unlink($jpg);
}

function officeToPdf(string $src, string $ext, string $dest, string $name, string $dir): void
{
    mkdir($dir, 0770, true);
    $input = $dir . '/input.' . $ext;
    copy($src, $input);

    [$code, , $err] = runCommand([
        (string) config('soffice_path'),
        '-env:UserInstallation=file://' . $dir . '/profile',
        '--headless', '--norestore', '--nologo', '--nodefault',
        '--convert-to', 'pdf', '--outdir', $dir, $input,
    ], 180, ['HOME' => $dir, 'PATH' => '/usr/local/bin:/usr/bin:/bin', 'LC_PAPER' => 'en_US.UTF-8', 'LANG' => 'en_US.UTF-8']);

    $out = $dir . '/input.pdf';
    if (!is_file($out)) {
        error_log('LibreOffice conversion failed for ' . $name . ': ' . $err);
        throw new FaxDocumentException('"' . $name . '" couldn\'t be converted to PDF. Save it as a PDF and attach that instead.');
    }
    rename($out, $dest);
}

function pdfText(?string $s): string
{
    $s = (string) $s;
    $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $s);
    return $converted === false ? preg_replace('/[^\x20-\x7E\n]/', '?', $s) : $converted;
}

function coverPagePdf(array $c, int $totalPages, string $dest): void
{
    $pdf = new FPDF('P', 'pt', 'Letter');
    $pdf->SetAutoPageBreak(false);
    $pdf->SetMargins(54, 54, 54);
    $pdf->AddPage();
    $left = 54;
    $width = 612 - 108;

    // Sender's company and date
    $pdf->SetFont('Helvetica', 'B', 16);
    $pdf->SetXY($left, 54);
    $pdf->Cell($width * 0.65, 20, pdfText($c['from_company'] ?? ''), 0, 0, 'L');
    $pdf->SetFont('Helvetica', '', 11);
    $pdf->Cell($width * 0.35, 20, pdfText(date('F j, Y')), 0, 1, 'R');

    // Title
    $pdf->SetFont('Helvetica', 'B', 54);
    $pdf->SetXY($left, 100);
    $pdf->Cell($width, 60, 'FAX', 0, 1, 'L');
    $pdf->SetLineWidth(2);
    $pdf->Line($left, 168, $left + $width, 168);

    // Details
    $rows = [
        ['To', $c['to_name'] ?? ''],
        ['Fax', formatPhone($c['to_number'] ?? '')],
        ['From', $c['from_name'] ?? ''],
        ['Fax', formatPhone($c['from_number'] ?? '')],
        ['Pages', $totalPages . ' including this cover page'],
        ['Subject', $c['subject'] ?? ''],
    ];
    $y = 186;
    foreach ($rows as [$label, $value]) {
        $pdf->SetXY($left, $y);
        $pdf->SetFont('Helvetica', 'B', 12);
        $pdf->Cell(80, 22, pdfText($label . ':'), 0, 0, 'L');
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->Cell($width - 80, 22, pdfText(mb_strimwidth((string) $value, 0, 80, '...')), 0, 1, 'L');
        $y += 24;
    }

    $pdf->SetLineWidth(0.75);
    $pdf->Line($left, $y + 8, $left + $width, $y + 8);

    // Notice at the bottom
    $notice = pdfText(trim((string) ($c['notice'] ?? '')));
    $noticeTop = 792 - 54;
    if ($notice !== '') {
        $pdf->SetFont('Helvetica', '', 8.5);
        $noticeTop = 792 - 54 - pdfLineCount($pdf, $notice, $width) * 11;
        $pdf->SetXY($left, $noticeTop);
        $pdf->MultiCell($width, 11, $notice, 0, 'L');
    }

    // Message, shrunk and then cut to fit between the details and the notice
    $message = pdfText(trim((string) ($c['message'] ?? '')));
    if ($message !== '') {
        $top = $y + 24;
        $room = $noticeTop - 16 - $top;
        foreach ([12, 11, 10, 9] as $size) {
            $pdf->SetFont('Helvetica', '', $size);
            $lineHeight = $size * 1.4;
            if (pdfLineCount($pdf, $message, $width) * $lineHeight <= $room) {
                break;
            }
        }
        $maxLines = max(1, (int) floor($room / $lineHeight));
        // Already converted to single-byte windows-1252, so plain strlen/substr
        while (pdfLineCount($pdf, $message, $width) > $maxLines && strlen($message) > 20) {
            $message = rtrim(substr($message, 0, (int) (strlen($message) * 0.9))) . '...';
        }
        $pdf->SetXY($left, $top);
        $pdf->MultiCell($width, $lineHeight, $message, 0, 'L');
    }

    $pdf->Output('F', $dest);
}

/** About how many lines MultiCell will use (errs on the high side) */
function pdfLineCount(FPDF $pdf, string $text, float $width): int
{
    $lines = 0;
    foreach (explode("\n", str_replace("\r", '', $text)) as $paragraph) {
        $lines += max(1, (int) ceil($pdf->GetStringWidth($paragraph) / ($width * 0.9)));
    }
    return $lines;
}
