<?php
/*
 * The confirmation page of a sent fax: a one-page PDF for the file, saying where it went, when, how many pages and
 * whether it was delivered, with a picture of its first page. The carrier isn't named on it.
 */

require_once APP_ROOT . '/lib/fpdi/src/autoload.php';

/** Is there something to confirm? Only once a sent fax was delivered or failed. */
function canConfirmFax(array $fax): bool
{
    return $fax['fax_direction'] === 'out' && $fax['fax_client_id'] && in_array($fax['fax_status'], ['delivered', 'failed'], true);
}

function confirmationName(array $fax): string
{
    return 'confirmation-' . substr(faxDownloadName($fax), 4);
}

/** Writes the page to $dest. $fax needs client_name, number_label, sent_by_name and contact_name with it (findFaxForUser()). */
function confirmationPdf(array $fax, string $dest): void
{
    $delivered = $fax['fax_status'] === 'delivered';
    $pdf = new \setasign\Fpdi\Fpdi('P', 'pt', 'Letter');
    $pdf->SetAutoPageBreak(false);
    $pdf->SetMargins(54, 54, 54);
    $pdf->SetTitle('Fax confirmation');
    $pdf->AddPage();
    $left = 54;
    $width = 612 - 108;

    $pdf->SetFont('Helvetica', 'B', 15);
    $pdf->SetXY($left, 50);
    $pdf->Cell($width * 0.62, 20, pdfText(mb_strimwidth((string) $fax['client_name'], 0, 48, '...')));
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->Cell($width * 0.38, 20, pdfText('Made ' . date('F j, Y g:i A')), 0, 1, 'R');
    $pdf->SetLineWidth(1.5);
    $pdf->Line($left, 78, $left + $width, 78);

    $pdf->SetFont('Helvetica', 'B', 24);
    $pdf->SetXY($left, 92);
    $pdf->Cell($width * 0.7, 30, 'Fax confirmation');
    // The result, readable without colour: a filled box when it was delivered, an outlined one when it wasn't
    $pdf->SetFont('Helvetica', 'B', 13);
    $pdf->SetXY($left + $width - 132, 94);
    $delivered ? $pdf->SetFillColor(25, 100, 60) : $pdf->SetFillColor(255, 255, 255);
    $delivered ? $pdf->SetTextColor(255, 255, 255) : $pdf->SetTextColor(150, 25, 35);
    $delivered ? $pdf->SetDrawColor(25, 100, 60) : $pdf->SetDrawColor(150, 25, 35);
    $pdf->Cell(132, 26, $delivered ? 'DELIVERED' : 'NOT DELIVERED', 1, 0, 'C', true);
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetDrawColor(0, 0, 0);

    $zone = ' ' . date('T', strtotime($fax['fax_time']));
    $name = faxOtherName($fax);
    $rows = array_filter([
        'To' => formatPhone($fax['fax_to']) . ($name ? ', ' . $name : ''),
        'From' => formatPhone($fax['fax_from']) . ($fax['number_label'] ? ', ' . $fax['number_label'] : ''),
        'Sent' => date('l, F j, Y g:i A', strtotime($fax['fax_time'])) . $zone,
        ($delivered ? 'Delivered' : 'Failed') => !empty($fax['fax_finished_at'])
            ? date('l, F j, Y g:i A', strtotime($fax['fax_finished_at'])) . ' ' . date('T', strtotime($fax['fax_finished_at'])) : null,
        'Pages' => $fax['fax_pages'] ? (string) (int) $fax['fax_pages'] : null,
        'Subject' => $fax['fax_subject'],
        'Sent by' => $fax['sent_by_name'] ?? faxSourceLabel($fax),
        'Reason' => $delivered ? null : carrierless((string) faxProblem($fax)),
        'Reference' => 'Fax ' . (int) $fax['fax_id'],
    ], fn ($v) => $v !== null && $v !== '');
    $y = 140;
    foreach ($rows as $label => $value) {
        $pdf->SetXY($left, $y);
        $pdf->SetFont('Helvetica', 'B', 10.5);
        $pdf->Cell(76, 17, $label);
        $pdf->SetFont('Helvetica', '', 10.5);
        $pdf->Cell($width - 76, 17, pdfText(mb_strimwidth((string) $value, 0, 84, '...')));
        $y += 17;
    }

    // The first page, as large as what's left allows
    $y += 14;
    $top = $y + 16;
    $room = 792 - 74 - $top;
    $pdf->SetFont('Helvetica', '', 9);
    $pdf->SetTextColor(90, 90, 90);
    $pdf->SetXY($left, $y);
    $picture = firstPagePicture($pdf, $fax, $left, $top, $width, $room);
    $pdf->SetXY($left, $y);
    $pdf->Cell($width, 12, $picture ?? 'First page of the fax');

    $pdf->SetXY($left, 792 - 56);
    $pdf->MultiCell($width, 11, pdfText(($delivered
        ? 'Delivered means the receiving fax machine or service accepted the pages, as reported by the fax service that sent it.'
        : 'The fax service that sent this fax reported that it did not get through.') . ' Made by ' . config('app_name') . '.'));
    $pdf->Output('F', $dest);
}

/** Draws the fax's first page in a frame, centred. Returns null, or what to print when there's nothing to draw. */
function firstPagePicture(\setasign\Fpdi\Fpdi $pdf, array $fax, float $x, float $y, float $maxWidth, float $maxHeight): ?string
{
    if (!faxFilePath($fax)) {
        return $fax['fax_purged_at'] ? 'The document itself was removed on ' . date('F j, Y', strtotime($fax['fax_purged_at'])) . ', so there is no picture of it.'
            : 'No copy of the document is stored, so there is no picture of it.';
    }
    $dir = makeTempDir(OPENED_FAXES);
    try {
        // Rewritten by qpdf first: the importer reads plain, older-style PDFs only
        $page = $dir . '/first.pdf';
        [$code] = runCommand([(string) qpdfBinary(), openFaxPdf($fax), '--pages', '.', '1', '--', '--object-streams=disable', '--decrypt', $page], 60);
        if (($code !== 0 && $code !== 3) || !is_file($page)) {
            throw new RuntimeException('qpdf couldn\'t take out the first page');
        }
        $pdf->setSourceFile($page);
        $template = $pdf->importPage(1);
        $size = $pdf->getTemplateSize($template);
        $scale = min($maxWidth / $size['width'], $maxHeight / $size['height']);
        $w = $size['width'] * $scale;
        $h = $size['height'] * $scale;
        $x += ($maxWidth - $w) / 2;
        $pdf->useTemplate($template, $x, $y, $w, $h);
        $pdf->SetLineWidth(0.75);
        $pdf->Rect($x, $y, $w, $h);
        return null;
    } catch (Throwable $e) {
        error_log('Confirmation page of fax ' . $fax['fax_id'] . ', first page: ' . $e->getMessage());
        return 'A picture of the first page couldn\'t be made.';
    } finally {
        removeDir($dir);
    }
}
