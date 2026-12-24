<?php
/*
 * Contacts: names for fax numbers, shared by everyone at a client. Used on the Send page, and to show who a fax
 * is from or to in lists, on the fax page and in alert emails.
 */

const CONTACT_IMPORT_MAX_ROWS = 2000;

/** Joins that add a fax's contact and who's handling it, on faxes aliased f. Pairs with faxPeopleColumns(). */
function faxPeopleJoins(): string
{
    return schemaAtLeast(7)
        ? " LEFT JOIN contacts ct ON ct.contact_client_id = f.fax_client_id AND ct.contact_fax = CASE WHEN f.fax_direction = 'in' THEN f.fax_from ELSE f.fax_to END
            LEFT JOIN users hu ON hu.user_id = f.fax_handled_by_user_id"
        : '';
}

function faxPeopleColumns(): string
{
    return schemaAtLeast(7) ? 'ct.contact_id, ct.contact_name, hu.user_name AS handled_by_name' : 'NULL AS contact_id, NULL AS contact_name, NULL AS handled_by_name';
}

/** The name saved for a fax number at a client, or null */
function contactName(int $clientId, string $digits): ?string
{
    if ($digits === '' || !schemaAtLeast(7)) {
        return null;
    }
    $name = val('SELECT contact_name FROM contacts WHERE contact_client_id = ? AND contact_fax = ?', [$clientId, $digits]);
    return $name !== null ? (string) $name : null;
}

/** "(412) 555-1234 (Dr. Smith's office)" for emails */
function phoneWithName(int $clientId, string $digits): string
{
    $name = contactName($clientId, $digits);
    return formatPhone($digits) . ($name !== null ? ' (' . $name . ')' : '');
}

/** The other side's name for a fax: what was typed when sending, or the contact */
function faxOtherName(array $fax): ?string
{
    return ($fax['fax_direction'] === 'out' && !empty($fax['fax_recipient_name'])) ? $fax['fax_recipient_name'] : ($fax['contact_name'] ?? null);
}

/** Clients whose contacts this user works with: [client_id => name] */
function contactClients(array $user): array
{
    return isAdmin($user)
        ? array_column(all('SELECT client_id, client_name FROM clients WHERE client_archived_at IS NULL ORDER BY client_name'), 'client_name', 'client_id')
        : [(int) $user['user_client_id'] => $user['client_name']];
}

function findContactForUser(array $user, int $id): ?array
{
    $contact = one('SELECT * FROM contacts WHERE contact_id = ?', [$id]);
    return $contact && isset(contactClients($user)[(int) $contact['contact_client_id']]) ? $contact : null;
}

/** Adds or changes a contact. Returns null when saved, or what's wrong. */
function saveContact(int $clientId, string $name, string $fax, string $note = '', int $id = 0, bool $log = true): ?string
{
    $name = mb_substr(trim(preg_replace('/\s+/', ' ', $name)), 0, 200);
    $digits = normalizeNumber($fax);
    $note = mb_substr(trim(preg_replace('/\s+/', ' ', $note)), 0, 200);
    if ($name === '') {
        return 'Enter a name.';
    }
    if (!isNanp($digits)) {
        return 'Enter a 10-digit US or Canada fax number.';
    }
    $clash = one('SELECT contact_id, contact_name FROM contacts WHERE contact_client_id = ? AND contact_fax = ? AND contact_id <> ?', [$clientId, $digits, $id]);
    if ($clash) {
        return formatPhone($digits) . ' is already saved as ' . $clash['contact_name'] . '.';
    }
    if ($id) {
        q('UPDATE contacts SET contact_name = ?, contact_fax = ?, contact_note = ?, contact_updated_at = NOW() WHERE contact_id = ?', [$name, $digits, $note !== '' ? $note : null, $id]);
        audit('contact_updated', $name . ', ' . formatPhone($digits), null, $clientId);
    } else {
        try {
            q(
                'INSERT INTO contacts (contact_client_id, contact_name, contact_fax, contact_note, contact_created_at, contact_updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
                [$clientId, $name, $digits, $note !== '' ? $note : null]
            );
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') { // someone else just added it
                return formatPhone($digits) . ' is already saved.';
            }
            throw $e;
        }
        if ($log) {
            audit('contact_added', $name . ', ' . formatPhone($digits), null, $clientId);
        }
    }
    return null;
}

/**
 * Reads contacts from a CSV file: a name and a fax number per line, with or without a heading row. With headings,
 * the columns can be in any order, and exports from Outlook work (First Name, Last Name, Company, Business Fax).
 * Numbers already saved are left as they are. Returns ['added' => n, 'kept' => n, 'problems' => [line => why]].
 */
function importContacts(int $clientId, string $path): array
{
    $text = (string) file_get_contents($path);
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252'); // Excel's plain "CSV"
    }
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    $fp = fopen('php://temp', 'r+');
    fwrite($fp, $text);
    rewind($fp);

    $cols = null;
    $line = 0;
    $result = ['added' => 0, 'kept' => 0, 'problems' => []];
    while (($row = fgetcsv($fp, null, ',', '"', '')) !== false) {
        $line++;
        $row = array_map(fn ($v) => trim((string) $v), $row);
        if (implode('', $row) === '') {
            continue;
        }
        if ($cols === null) {
            $cols = contactColumns($row);
            if ($cols['heading']) {
                continue;
            }
        }
        if ($line > CONTACT_IMPORT_MAX_ROWS) {
            $result['problems'][$line] = 'Only the first ' . number_format(CONTACT_IMPORT_MAX_ROWS) . ' lines were read';
            break;
        }

        $name = $cols['name'] !== null ? ($row[$cols['name']] ?? '') : '';
        if ($name === '') {
            $person = trim(($cols['first'] !== null ? ($row[$cols['first']] ?? '') : '') . ' ' . ($cols['last'] !== null ? ($row[$cols['last']] ?? '') : ''));
            $company = $cols['company'] !== null ? ($row[$cols['company']] ?? '') : '';
            $name = $person !== '' && $company !== '' ? $person . ', ' . $company : $person . $company;
        }
        $fax = $row[$cols['fax']] ?? '';
        $note = $cols['note'] !== null ? ($row[$cols['note']] ?? '') : '';

        if ($fax === '' && $cols['heading']) {
            continue; // someone in the address book without a fax number
        }
        if (isNanp(normalizeNumber($fax)) && contactName($clientId, normalizeNumber($fax)) !== null) {
            $result['kept']++;
            continue;
        }
        $problem = saveContact($clientId, $name, $fax, $note, 0, false);
        $problem === null ? $result['added']++ : $result['problems'][$line] = $problem;
    }
    fclose($fp);
    if ($result['added']) {
        audit('contacts_imported', $result['added'] . ' added', null, $clientId);
    }
    return $result;
}

/** Works out which column is which from the first row */
function contactColumns(array $row): array
{
    $cols = ['heading' => false, 'name' => null, 'fax' => null, 'note' => null, 'first' => null, 'last' => null, 'company' => null];
    foreach ($row as $i => $cell) {
        $h = strtolower($cell);
        if ($cols['fax'] === null && str_contains($h, 'fax') && !preg_match('/\d{3}/', $h)) {
            $cols['fax'] = $i;
        } elseif ($cols['first'] === null && preg_match('/^(first|given)\b/', $h)) {
            $cols['first'] = $i;
        } elseif ($cols['last'] === null && preg_match('/^(last|family|sur)/', $h) && str_contains($h, 'name')) {
            $cols['last'] = $i;
        } elseif ($cols['name'] === null && in_array($h, ['name', 'full name', 'contact', 'contact name', 'display name', 'recipient'], true)) {
            $cols['name'] = $i;
        } elseif ($cols['company'] === null && in_array($h, ['company', 'organization', 'organisation', 'practice', 'office', 'business'], true)) {
            $cols['company'] = $i;
        } elseif ($cols['note'] === null && in_array($h, ['note', 'notes'], true)) {
            $cols['note'] = $i;
        }
    }
    if ($cols['fax'] === null) {
        foreach ($row as $i => $cell) {
            if (preg_match('/^(number|phone|phone number)$/i', $cell)) {
                $cols['fax'] = $i;
            }
        }
    }
    if ($cols['fax'] !== null) {
        $cols['heading'] = true;
        return $cols;
    }
    // No headings: name first, then the number, then a note. Or the other way round.
    $numberFirst = isNanp(normalizeNumber($row[0] ?? '')) && !isNanp(normalizeNumber($row[1] ?? ''));
    return ['name' => $numberFirst ? 1 : 0, 'fax' => $numberFirst ? 0 : 1, 'note' => 2] + $cols;
}

/** The add/edit window, for the Contacts page and the fax page. $back: where to go after saving. */
function contactModal(array $clients, string $back): string
{
    $clientField = '<input type="hidden" name="client_id" value="' . (int) array_key_first($clients) . '" data-keep>';
    if (count($clients) > 1) {
        $options = '<option value="">Choose a client</option>';
        foreach ($clients as $id => $name) {
            $options .= '<option value="' . (int) $id . '">' . e($name) . '</option>';
        }
        $clientField = '<div class="mb-5 new-only"><label class="form-label" for="contactClient">Client</label><div class="input-group">'
            . '<span class="input-group-text"><i class="bi bi-building"></i></span><select class="form-control" id="contactClient" name="client_id">' . $options . '</select></div></div>';
    }
    return '<dialog class="dialog dialog-scrollable" id="contactModal" aria-labelledby="contactModalTitle"><form method="post" action="/contacts.php">'
        . csrfField()
        . '<input type="hidden" name="action" value="save"><input type="hidden" name="contact_id" value=""><input type="hidden" name="back" value="' . e($back) . '" data-keep>'
        . '<div class="dialog-header"><h2 class="dialog-title h5" id="contactModalTitle">Contact</h2><button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="Close"></button></div>'
        . '<div class="dialog-body">' . $clientField
        . '<div class="mb-5"><label class="form-label" for="contactName">Name</label><div class="input-group"><span class="input-group-text"><i class="bi bi-person"></i></span>'
        . '<input class="form-control" id="contactName" name="contact_name" maxlength="200" placeholder="Dr. Smith\'s office" required></div></div>'
        . '<div class="mb-5"><label class="form-label" for="contactFax">Fax number</label><div class="input-group"><span class="input-group-text"><i class="bi bi-telephone"></i></span>'
        . '<input class="form-control" type="tel" id="contactFax" name="contact_fax" placeholder="(412) 555-1234" required></div></div>'
        . '<div><label class="form-label" for="contactNote">Note <span class="fg-secondary small">(optional)</span></label><div class="input-group"><span class="input-group-text"><i class="bi bi-sticky"></i></span>'
        . '<input class="form-control" id="contactNote" name="contact_note" maxlength="200" placeholder="Attn: medical records"></div></div>'
        . '</div><div class="dialog-footer"><button type="button" class="btn btn-outline theme-secondary" data-bs-dismiss="dialog">Cancel</button><button type="submit" class="btn btn-solid theme-primary">Save</button></div>'
        . '</form></dialog>';
}
