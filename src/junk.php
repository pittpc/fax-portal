<?php
/*
 * Junk faxes. Someone at a client blocks a sender from one of its faxes, and that sender's faxes, earlier ones too, go
 * to the client's Junk folder: not counted as new, no email. Nothing is refused or deleted, so a mistake is easily undone.
 *
 * A global admin can block a sender for every client. A client that does want those faxes gets a row of its own with
 * block_allow = 1, which wins. faxes.fax_junk is worked out from these rows whenever one changes (sortJunk()).
 *
 * A fax machine on the number still prints them: the fax service hands faxes to it before the portal hears of them.
 */

/** Can this fax's sender be blocked? Not when the number was withheld. */
function canBlockSender(array $fax): bool
{
    return $fax['fax_direction'] === 'in' && $fax['fax_client_id'] && strlen((string) preg_replace('/\D+/', '', $fax['fax_from'])) >= 7;
}

/** SQL to join the rules that apply to faxes aliased $f, and the expression that says whether one is junk */
const JUNK_JOINS = 'LEFT JOIN blocked_senders own ON own.block_client_id = f.fax_client_id AND own.block_digits = f.fax_from
    LEFT JOIN blocked_senders every ON every.block_client_id IS NULL AND every.block_digits = f.fax_from';
const JUNK_IF = 'IF(own.block_id IS NOT NULL, own.block_allow = 0, every.block_id IS NOT NULL)';

/** Puts received faxes where the rules say: all of one sender's, or (with a condition on f) those just given to a client */
function sortJunk(string $where, array $params): int
{
    return q('UPDATE faxes f ' . JUNK_JOINS . ' SET f.fax_junk = ' . JUNK_IF . " WHERE f.fax_direction = 'in' AND f.fax_junk <> " . JUNK_IF . " AND ($where)", $params)->rowCount();
}

/** Blocks a sender for one client, or for every client with null. Returns how many earlier faxes moved. */
function blockSender(?int $clientId, string $digits, int $userId): int
{
    q('DELETE FROM blocked_senders WHERE block_digits = ? AND block_client_id <=> ?', [$digits, $clientId]);
    $everyone = $clientId !== null && val('SELECT 1 FROM blocked_senders WHERE block_digits = ? AND block_client_id IS NULL', [$digits]);
    if (!$everyone) { // blocked for everyone already: taking away this client's exception was enough
        q('INSERT INTO blocked_senders (block_client_id, block_digits, block_user_id, block_created_at) VALUES (?, ?, ?, NOW())', [$clientId, $digits, $userId]);
    }
    $moved = sortJunk('f.fax_from = ?', [$digits]);
    audit('sender_blocked', formatPhone($digits) . ($clientId === null ? ' for every client' : ''), null, $clientId);
    return $moved;
}

/** Undoes it for one client (also when the sender is blocked for everyone), or for every client with null */
function unblockSender(?int $clientId, string $digits, int $userId): int
{
    q('DELETE FROM blocked_senders WHERE block_digits = ? AND block_client_id <=> ?', [$digits, $clientId]);
    if ($clientId !== null && val('SELECT 1 FROM blocked_senders WHERE block_digits = ? AND block_client_id IS NULL', [$digits])) {
        q('INSERT INTO blocked_senders (block_client_id, block_digits, block_allow, block_user_id, block_created_at) VALUES (?, ?, 1, ?, NOW())', [$clientId, $digits, $userId]);
    }
    $moved = sortJunk('f.fax_from = ?', [$digits]);
    audit('sender_unblocked', formatPhone($digits) . ($clientId === null ? ' for every client' : ''), null, $clientId);
    return $moved;
}

/** Is a fax that's just coming in junk? */
function isJunk(?int $clientId, string $from): bool
{
    return $from !== '' && (bool) val(
        'SELECT ' . JUNK_IF . ' FROM (SELECT ? AS fax_client_id, ? AS fax_from) f ' . JUNK_JOINS . ' LIMIT 1',
        [$clientId, $from]
    );
}

/** Blocked senders to list on the Junk page: a client's own, and the ones blocked for everyone (admins) */
function blockedSenders(array $user, int $clientId = 0): array
{
    $admin = isAdmin($user);
    $where = $admin ? ($clientId ? 'b.block_client_id = ?' : '1 = 1') : 'b.block_client_id = ?';
    return all(
        'SELECT b.*, u.user_name, c.client_name, ct.contact_name,
            (SELECT COUNT(*) FROM faxes f WHERE f.fax_from = b.block_digits AND f.fax_junk = 1 AND f.fax_deleted_at IS NULL AND (b.block_client_id IS NULL OR f.fax_client_id = b.block_client_id)) AS faxes
         FROM blocked_senders b LEFT JOIN users u ON u.user_id = b.block_user_id LEFT JOIN clients c ON c.client_id = b.block_client_id
         LEFT JOIN contacts ct ON ct.contact_client_id = b.block_client_id AND ct.contact_fax = b.block_digits
         WHERE b.block_allow = 0 AND ' . $where . ' ORDER BY b.block_client_id IS NOT NULL, c.client_name, b.block_created_at DESC',
        $admin && !$clientId ? [] : [$admin ? $clientId : (int) $user['user_client_id']]
    );
}
