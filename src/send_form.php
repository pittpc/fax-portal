<?php
/*
 * Reads the Send a fax form (used by send.php and preview.php) and builds the PDF.
 */

class FaxFormException extends RuntimeException
{
}

/** True when the browser sent more than PHP's post_max_size and PHP threw the whole post away */
function postTooLarge(): bool
{
    return isPost() && empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
}

/** The recipients on the form, first one first: [['to' => digits, 'name' => string], ...]. Empty extra rows are skipped. */
function recipientsFromForm(array $number): array
{
    $rows = [[post('to'), post('to_name')]];
    $names = is_array($_POST['name_more'] ?? null) ? array_values($_POST['name_more']) : [];
    foreach (is_array($_POST['to_more'] ?? null) ? array_values($_POST['to_more']) : [] as $i => $to) {
        $row = [trim(is_string($to) ? $to : ''), trim(is_string($names[$i] ?? null) ? $names[$i] : '')];
        if ($row !== ['', '']) {
            $rows[] = $row;
        }
    }
    $several = count($rows) > 1;
    if (count($rows) > FAX_MAX_RECIPIENTS) {
        throw new FaxFormException('A fax can go to up to ' . FAX_MAX_RECIPIENTS . ' people at once. Send the rest separately.');
    }
    $recipients = [];
    foreach ($rows as [$typed, $name]) {
        $to = normalizeNumber($typed);
        if (!isNanp($to)) {
            throw new FaxFormException($several
                ? ($typed !== '' ? '"' . $typed . '" isn\'t a 10-digit fax number (US and Canada only).' : 'Enter a fax number for ' . ($name !== '' ? $name : 'every recipient') . ', or remove the empty one.')
                : 'Enter the 10-digit fax number you\'re sending to (US and Canada only).');
        }
        if ($to === $number['number_digits']) {
            throw new FaxFormException('That\'s the number you\'re sending from. Enter the recipient\'s fax number.');
        }
        if (isset($recipients[$to])) {
            throw new FaxFormException(formatPhone($to) . ' is on the list twice.');
        }
        $recipients[$to] = ['to' => $to, 'name' => mb_substr($name, 0, 200)];
    }
    return array_values($recipients);
}

/**
 * Returns ['number' => row, 'faxes' => [['to' => digits, 'name' => string, 'pdf' => path, 'pages' => int], ...], one for each
 * recipient, 'subject' => string, 'send_at' => null for now or 'Y-m-d H:i:s', 'work_dir' => dir].
 * $firstOnly: just the first recipient's, for the preview. The caller removes work_dir when finished.
 */
function buildFaxFromForm(array $user, bool $firstOnly = false): array
{
    $numbers = userNumbers($user);
    $numberId = (int) post('number_id');
    $number = null;
    foreach ($numbers as $n) {
        if ((int) $n['number_id'] === $numberId) {
            $number = $n;
        }
    }
    if (!$number) {
        throw new FaxFormException('Choose which of your fax numbers to send from.');
    }

    $recipients = recipientsFromForm($number);
    $sendAt = !$firstOnly && post('later') === '1' ? parseSendAt(post('send_at')) : null;
    $subject = mb_substr(post('subject'), 0, 200);
    $useCover = post('cover') === '1';

    $workDir = makeTempDir();
    try {
        $files = [];

        // Forwarding a fax already in the portal
        $forwardId = (int) post('forward_id');
        if ($forwardId) {
            $source = findFaxForUser($user, $forwardId);
            try {
                $path = $source ? openFaxPdf($source) : null;
            } catch (RuntimeException $e) {
                error_log('Forwarding fax ' . $forwardId . ': ' . $e->getMessage());
                throw new FaxFormException('The fax you\'re forwarding can\'t be opened. ' . (isAdmin($user) ? $e->getMessage() : 'Please ' . supportContact() . '.'));
            }
            if (!$path) {
                throw new FaxFormException('The fax you\'re forwarding isn\'t available any more.');
            }
            $copy = $workDir . '/forward.pdf';
            copy($path, $copy);
            $files[] = ['path' => $copy, 'name' => faxDownloadName($source)];
        }

        $maxBytes = (int) config('max_upload_mb', 20) * 1048576;
        $total = 0;
        $uploads = $_FILES['files'] ?? null;
        if ($uploads && is_array($uploads['name'])) {
            foreach ($uploads['name'] as $i => $name) {
                $err = $uploads['error'][$i];
                if ($err === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                    throw new FaxFormException('"' . $name . '" is too big to upload.');
                }
                if ($err !== UPLOAD_ERR_OK || !is_uploaded_file($uploads['tmp_name'][$i])) {
                    throw new FaxFormException('"' . $name . '" didn\'t upload. Try again.');
                }
                $total += (int) $uploads['size'][$i];
                if ($total > $maxBytes) {
                    throw new FaxFormException('The files add up to more than ' . config('max_upload_mb') . ' MB.');
                }
                $dest = $workDir . '/upload' . $i;
                move_uploaded_file($uploads['tmp_name'][$i], $dest);
                $files[] = ['path' => $dest, 'name' => basename((string) $name)];
            }
        }

        if (!$files && !$useCover) {
            throw new FaxFormException('Attach something to fax, or turn on the cover page.');
        }

        $cover = null;
        if ($useCover) {
            $client = one('SELECT client_name, client_cover_notice FROM clients WHERE client_id = ?', [$number['number_client_id']]);
            $cover = [
                'from_name' => mb_substr(post('from_name') ?: $user['user_name'], 0, 200),
                'from_company' => $client['client_name'] ?? '',
                'from_number' => $number['number_digits'],
                'subject' => $subject,
                'message' => mb_substr(post('message'), 0, 2000),
                'notice' => trim((string) ($client['client_cover_notice'] ?? '')) !== '' ? $client['client_cover_notice'] : config('cover_notice', ''),
            ];
        }

        // Documents are converted once; each recipient gets a cover page with their own name on it, and nobody else's
        $faxes = [];
        try {
            $documents = faxDocuments($files, $workDir);
            foreach ($firstOnly ? [$recipients[0]] : $recipients as $i => $r) {
                $built = !$cover && $faxes
                    ? ['path' => $workDir . '/fax' . $i . '.pdf', 'pages' => $faxes[0]['pages']]
                    : assembleFax($documents, $cover ? $cover + ['to_name' => $r['name'], 'to_number' => $r['to']] : null, $workDir, 'fax' . $i);
                if (!$cover && $faxes) {
                    copy($faxes[0]['pdf'], $built['path']); // the same for everyone
                }
                $faxes[] = $r + ['pdf' => $built['path'], 'pages' => $built['pages']];
            }
        } catch (FaxDocumentException $e) {
            throw new FaxFormException($e->getMessage());
        }

        return ['number' => $number, 'faxes' => $faxes, 'subject' => $subject, 'send_at' => $sendAt, 'work_dir' => $workDir];
    } catch (Throwable $e) {
        removeDir($workDir);
        throw $e;
    }
}
