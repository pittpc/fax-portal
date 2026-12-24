<?php
/*
 * Encrypted fax documents, for clients who have it turned on (clients.client_encrypt_faxes).
 *
 * The PDF is encrypted in storage with libsodium's secretstream (XChaCha20-Poly1305), in 64 KB pieces, under a key
 * made from secret.key. Each piece is tied to the fax it belongs to, so a changed, cut short or swapped file is refused
 * instead of opened. Only the document is encrypted: numbers, names, dates and notes are in the database as they are.
 *
 * What it's for: a copied storage folder, backup or disk doesn't give anyone the faxes without the key. Someone who
 * gets into the running server can still read what the portal can.
 *
 * settings.fax_key_check holds a fingerprint of the key from when encryption was first turned on. If secret.key goes
 * missing or is a different one, nothing new is encrypted (or sent, or downloaded, for those clients) until it's back.
 */

const FAX_CRYPT_MAGIC = "PFX1";
const FAX_CRYPT_PIECE = 65536;

/** Key for fax documents, made from secret.key so neither can be worked out from the other's use */
function faxKey(): string
{
    return sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, 1, 'faxfiles', secretKey());
}

function faxKeyFingerprint(): string
{
    // This text can't change: installs that already encrypt faxes compare with it
    return substr(sodium_bin2hex(sodium_crypto_generichash('pittpc fax key check', faxKey())), 0, 32);
}

/** Why encrypted faxes can't be opened or stored right now, or null when they can. For admins. */
function faxKeyProblem(): ?string
{
    if (!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
        return 'PHP\'s sodium extension isn\'t installed for this site.';
    }
    try {
        $fingerprint = faxKeyFingerprint();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    $check = (string) setting('fax_key_check', '');
    return $check !== '' && !hash_equals($check, $fingerprint)
        ? secretKeyPath() . ' isn\'t the key the stored faxes were encrypted with. Put the right one back from a backup.'
        : null;
}

/** Is encryption in use anywhere? Then the key must not be replaced. */
function faxEncryptionInUse(): bool
{
    return schemaAtLeast(11) && ((bool) val('SELECT 1 FROM faxes WHERE fax_encrypted = 1 AND fax_file IS NOT NULL LIMIT 1')
        || (bool) val('SELECT 1 FROM clients WHERE client_encrypt_faxes = 1 LIMIT 1'));
}

/** Before turning it on for a client: makes the key if there's none yet and remembers its fingerprint. Throws when it can't. */
function prepareFaxEncryption(): void
{
    if (!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
        throw new RuntimeException('PHP\'s sodium extension isn\'t installed for this site.');
    }
    if (!faxEncryptionInUse()) {
        setSetting('fax_key_check', null); // nothing depends on an earlier key
        secretKey(true);
        setSetting('fax_key_check', faxKeyFingerprint());
    }
    if ($problem = faxKeyProblem()) {
        throw new RuntimeException($problem);
    }
}

/** Throws when a client's faxes are encrypted but the key isn't usable, so a new one couldn't be stored */
function checkFaxKey(int $clientId): void
{
    if (schemaAtLeast(11) && val('SELECT client_encrypt_faxes FROM clients WHERE client_id = ?', [$clientId]) && ($problem = faxKeyProblem())) {
        error_log('Fax not sent, encryption key: ' . $problem);
        throw new FaxRefused(isAdmin()
            ? 'This client\'s faxes are encrypted and the key can\'t be used: ' . $problem
            : 'Faxes can\'t be sent right now because of a problem on our side. Please ' . supportContact() . '.');
    }
}

/** Does this fax's client want its documents encrypted? */
function faxWantsEncryption(int $faxId): bool
{
    return schemaAtLeast(11)
        && (bool) val('SELECT c.client_encrypt_faxes FROM faxes f JOIN clients c ON c.client_id = f.fax_client_id WHERE f.fax_id = ?', [$faxId]);
}

// ---------------------------------------------------------------- files

function encryptFaxFile(string $from, string $to, int $faxId): void
{
    if ($problem = faxKeyProblem()) {
        throw new RuntimeException($problem);
    }
    $in = fopen($from, 'rb');
    $out = fopen($to, 'xb');
    try {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push(faxKey());
        $ok = $in && $out && fwrite($out, FAX_CRYPT_MAGIC . $header) !== false;
        $left = filesize($from);
        do {
            $piece = (string) stream_get_contents($in, min(FAX_CRYPT_PIECE, max(1, $left)));
            $left -= strlen($piece);
            $last = $left <= 0 || $piece === '';
            $sealed = sodium_crypto_secretstream_xchacha20poly1305_push(
                $state,
                $piece,
                'fax ' . $faxId,
                $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE
            );
            $ok = $ok && fwrite($out, $sealed) === strlen($sealed);
        } while (!$last && $ok);
        if (!$ok || $left !== 0 || !fflush($out)) {
            throw new RuntimeException('The encrypted fax couldn\'t be written. Is the disk full?');
        }
    } catch (Throwable $e) {
        @unlink($to);
        throw $e;
    } finally {
        $in && fclose($in);
        $out && fclose($out);
    }
}

function isEncryptedFile(string $path): bool
{
    return @file_get_contents($path, false, null, 0, strlen(FAX_CRYPT_MAGIC)) === FAX_CRYPT_MAGIC;
}

/** The PDF, piece by piece, decrypted when it's encrypted. Throws when it can't be opened. */
function faxPieces(string $path, int $faxId): Generator
{
    $in = @fopen($path, 'rb');
    if (!$in) {
        throw new RuntimeException('The stored document couldn\'t be read.');
    }
    try {
        if (!isEncryptedFile($path)) {
            while (!feof($in)) {
                yield (string) fread($in, FAX_CRYPT_PIECE);
            }
            return;
        }
        if ($problem = faxKeyProblem()) {
            throw new RuntimeException($problem);
        }
        $header = (string) stream_get_contents($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES, strlen(FAX_CRYPT_MAGIC));
        $damaged = 'The stored document is damaged and can\'t be decrypted.';
        if (strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw new RuntimeException($damaged);
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, faxKey());
        do {
            $sealed = (string) stream_get_contents($in, FAX_CRYPT_PIECE + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
            $opened = strlen($sealed) >= SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES
                ? sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed, 'fax ' . $faxId)
                : false;
            if (!$opened) {
                throw new RuntimeException($damaged);
            }
            yield $opened[0];
        } while ($opened[1] !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        if (fread($in, 1) !== '') {
            throw new RuntimeException($damaged);
        }
    } finally {
        fclose($in);
    }
}

/** Size of the PDF inside a stored file */
function faxPlainSize(string $path): int
{
    $size = (int) filesize($path);
    if (!isEncryptedFile($path)) {
        return $size;
    }
    $sealed = $size - strlen(FAX_CRYPT_MAGIC) - SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES;
    $extra = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
    return max(0, $sealed - (int) ceil($sealed / (FAX_CRYPT_PIECE + $extra)) * $extra);
}

/** Ready to stream a stored fax: [size, pieces], checked before anything is sent, so an error page is still possible. Throws when it can't be opened. */
function openFaxStream(array $fax): array
{
    $path = faxFilePath($fax);
    if (!$path) {
        throw new RuntimeException('The stored document is missing.');
    }
    $pieces = faxPieces($path, (int) $fax['fax_id']);
    $pieces->current(); // opens it and checks the first piece
    return [faxPlainSize($path), $pieces];
}

/** Sends what openFaxStream() opened */
function streamFax(array $fax, array $stream, bool $download): void
{
    [$size, $pieces] = $stream;
    header('Content-Type: application/pdf');
    header('Content-Length: ' . $size);
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . faxDownloadName($fax) . '"');
    header('Cache-Control: private, no-store');
    for (; $pieces->valid(); $pieces->next()) {
        echo $pieces->current();
    }
}

function decryptFaxFile(string $from, string $to, int $faxId): void
{
    $out = fopen($to, 'xb');
    try {
        foreach (faxPieces($from, $faxId) as $piece) {
            if (!$out || fwrite($out, $piece) !== strlen($piece)) {
                throw new RuntimeException('The fax couldn\'t be written. Is the disk full?');
            }
        }
    } catch (Throwable $e) {
        @unlink($to);
        throw $e;
    } finally {
        $out && fclose($out);
    }
}

/**
 * A path other programs can read the PDF from (to send, join or zip it), or null when there's no document.
 * An encrypted one is decrypted into a work folder that's removed when the request ends. Throws when it can't be opened.
 */
function openFaxPdf(array $fax): ?string
{
    static $dir = null;
    $path = faxFilePath($fax);
    if (!$path || !isEncryptedFile($path)) {
        return $path;
    }
    if (!$dir || !is_dir($dir)) {
        $made = $dir = makeTempDir(OPENED_FAXES);
        register_shutdown_function(fn () => removeDir($made));
    }
    $to = $dir . '/' . (int) $fax['fax_id'] . '.pdf';
    if (!is_file($to)) {
        decryptFaxFile($path, $to, (int) $fax['fax_id']);
    }
    return $to;
}

/** Work folders with decrypted faxes start with this, so ones left by a crash can be cleared within minutes */
const OPENED_FAXES = 'open-';

// ---------------------------------------------------------------- turning it on or off for stored faxes

/** Documents that aren't yet the way their client wants them, by client id (0: no client) */
function faxesToConvert(): array
{
    if (!schemaAtLeast(11)) {
        return [];
    }
    $waiting = [];
    foreach (all(
        'SELECT COALESCE(f.fax_client_id, 0) AS client_id, COUNT(*) AS n FROM faxes f LEFT JOIN clients c ON c.client_id = f.fax_client_id
         WHERE f.fax_file IS NOT NULL AND f.fax_encrypted <> COALESCE(c.client_encrypt_faxes, 0) GROUP BY 1'
    ) as $row) {
        $waiting[(int) $row['client_id']] = (int) $row['n'];
    }
    return $waiting;
}

/**
 * Poller step: encrypts (or decrypts) stored faxes after a client's setting changes, or when a number is given to a
 * client who has it on. About 20 seconds' worth a minute, so new faxes and emails don't wait. Returns what to log.
 */
function convertStoredFaxes(int $seconds = 20): string
{
    // Decrypted copies a crash left behind
    foreach (glob(storagePath('tmp') . '/' . OPENED_FAXES . '*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (filemtime($dir) < time() - 900) {
            removeDir($dir);
        }
    }

    $before = faxesToConvert();
    if (!$before) {
        setSetting('fax_convert_failed', null);
        return '';
    }
    if ($problem = faxKeyProblem()) {
        throw new RuntimeException('Stored faxes can\'t be encrypted or decrypted: ' . $problem);
    }

    $until = time() + $seconds;
    $done = 0;
    $failed = [];
    $beforeId = PHP_INT_MAX;
    while (time() < $until && ($rows = all(
        'SELECT f.*, COALESCE(c.client_encrypt_faxes, 0) AS want FROM faxes f LEFT JOIN clients c ON c.client_id = f.fax_client_id
         WHERE f.fax_file IS NOT NULL AND f.fax_encrypted <> COALESCE(c.client_encrypt_faxes, 0) AND f.fax_id < ? ORDER BY f.fax_id DESC LIMIT 100',
        [$beforeId]
    ))) {
        foreach ($rows as $fax) {
            $beforeId = (int) $fax['fax_id'];
            try {
                convertStoredFax($fax, (bool) $fax['want']);
                $done++;
            } catch (Throwable $e) {
                $failed[] = 'Fax ' . $fax['fax_id'] . ': ' . $e->getMessage();
            }
            if (time() >= $until) {
                break;
            }
        }
    }
    setSetting('fax_convert_failed', $failed ? count($failed) . ' ' . mb_substr($failed[0], 0, 300) : null);

    $after = faxesToConvert();
    foreach (array_diff_key($before, $after) as $clientId => $n) {
        if ($clientId) {
            $client = one('SELECT client_name, client_encrypt_faxes FROM clients WHERE client_id = ?', [$clientId]);
            audit('faxes_converted', ($client['client_encrypt_faxes'] ? 'All stored faxes are now encrypted for ' : 'Stored faxes are no longer encrypted for ') . $client['client_name'], null, $clientId);
        }
    }
    $left = array_sum($after);
    return $done . ' stored fax' . ($done === 1 ? '' : 'es') . ' converted' . ($left ? ', ' . $left . ' left' : '');
}

/** The new copy is written and read back before the old one goes, so stopping halfway never loses a fax */
function convertStoredFax(array $fax, bool $encrypt): void
{
    $id = (int) $fax['fax_id'];
    $old = faxFilePath($fax);
    if (!$old) {
        throw new RuntimeException('its file is missing from storage');
    }
    $rel = faxFileName($id, $encrypt, dirname($fax['fax_file']));
    $new = storagePath($rel);
    try {
        if (isEncryptedFile($old) === $encrypt) {
            copy($old, $new); // already right on disk; only the record was off
        } elseif ($encrypt) {
            encryptFaxFile($old, $new, $id);
        } else {
            decryptFaxFile($old, $new, $id);
        }
        @chmod($new, 0640);
        if (faxFileHash($old, $id) !== faxFileHash($new, $id)) {
            throw new RuntimeException('the new copy doesn\'t match the original');
        }
        $moved = q(
            'UPDATE faxes SET fax_file = ?, fax_encrypted = ? WHERE fax_id = ? AND fax_file = ?',
            [$rel, $encrypt ? 1 : 0, $id, $fax['fax_file']]
        )->rowCount();
    } catch (Throwable $e) {
        @unlink($new);
        throw $e;
    }
    @unlink($moved ? $old : $new); // not moved: the fax was deleted meanwhile
}

function faxFileHash(string $path, int $faxId): string
{
    $hash = hash_init('sha256');
    foreach (faxPieces($path, $faxId) as $piece) {
        hash_update($hash, $piece);
    }
    return hash_final($hash);
}
