<?php
/*
 * Skyetel REST API client (https://api.docs.skyetel.com/).
 *
 * Fax endpoints:  GET /vfaxes, POST /vfaxes, GET /vfaxes/{id}/download
 * Numbers:        GET /phonenumbers, PATCH /phonenumbers/{id}
 * Auth headers:   X-AUTH-SID, X-AUTH-SECRET. Rate limit 120 requests a minute.
 */

class SkyetelException extends FaxProviderException
{
}

class Skyetel
{
    private string $base;
    private string $sid;
    private string $secret;

    public function __construct()
    {
        $this->base = rtrim((string) config('skyetel.base_url', 'https://api.skyetel.com/v1'), '/');
        $this->sid = (string) config('skyetel.sid');
        $this->secret = (string) config('skyetel.secret');
    }

    public function configured(): bool
    {
        return $this->sid !== '' && $this->secret !== '';
    }

    /** One page of faxes, newest first by default. Returns the records. */
    public function listFaxes(int $limit = 100, int $offset = 0, ?string $sort = '-id', array $filter = []): array
    {
        $query = ['page' => ['limit' => $limit, 'offset' => $offset]];
        if ($sort) {
            $query['sort'] = $sort;
        }
        if ($filter) {
            $query['filter'] = $filter;
        }
        return self::records($this->request('GET', '/vfaxes', $query));
    }

    /** Sends a PDF. Returns Skyetel's response (callid, fax_status, ...). */
    public function sendFax(string $fromDigits, string $toDigits, string $pdfPath): array
    {
        $resp = $this->request('POST', '/vfaxes', [], [
            'src_route' => skyetelNumber($fromDigits),
            'dst_route' => skyetelNumber($toDigits),
            'file' => new CURLFile($pdfPath, 'application/pdf', 'fax.pdf'),
        ], true);
        return self::unwrap($resp);
    }

    public function downloadUrl(int $skyetelFaxId): string
    {
        $resp = self::unwrap($this->request('GET', '/vfaxes/' . $skyetelFaxId . '/download'));
        $url = (string) ($resp['download_url'] ?? $resp['url'] ?? '');
        if ($url === '') {
            throw new SkyetelException('Skyetel returned no download link');
        }
        if (str_starts_with($url, '/')) {
            $parts = parse_url($this->base);
            $url = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $url;
        }
        return $url;
    }

    /** Saves a fax PDF to $dest */
    public function downloadFax(int $skyetelFaxId, string $dest): void
    {
        $url = $this->downloadUrl($skyetelFaxId);

        // Try the link as given (usually a signed link), then with our API headers
        foreach ([false, true] as $withAuth) {
            $fh = fopen($dest, 'wb');
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fh,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_HTTPHEADER => $withAuth ? $this->authHeaders() : [],
            ]);
            $ok = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            fclose($fh);

            if ($ok && $code === 200 && file_get_contents($dest, false, null, 0, 5) === '%PDF-') {
                return;
            }
            @unlink($dest);
            if ($code !== 401 && $code !== 403) {
                break;
            }
        }
        throw new SkyetelException('Download failed' . ($err ? ': ' . $err : ' (HTTP ' . $code . ')'));
    }

    /** Every number on the account */
    public function listPhoneNumbers(): array
    {
        $all = [];
        for ($page = 0; $page < 20; $page++) {
            $records = self::records($this->request('GET', '/phonenumbers', ['page' => ['limit' => 100, 'offset' => $page * 100]]));
            $all = array_merge($all, $records);
            if (count($records) < 100) {
                break;
            }
        }
        return $all;
    }

    /** Routes a number to Skyetel's fax server */
    public function enableFax(int $skyetelNumberId): array
    {
        return self::unwrap($this->request('PATCH', '/phonenumbers/' . $skyetelNumberId, [], ['vfax_enabled' => '1']));
    }

    // ------------------------------------------------------------ internals

    private function authHeaders(): array
    {
        return ['X-AUTH-SID: ' . $this->sid, 'X-AUTH-SECRET: ' . $this->secret];
    }

    private function request(string $method, string $path, array $query = [], ?array $body = null, bool $multipart = false): array
    {
        if (!$this->configured()) {
            throw new SkyetelException('Skyetel API keys aren\'t set (Admin > Settings > Skyetel)');
        }

        $url = $this->base . $path . ($query ? '?' . http_build_query($query) : '');
        $headers = array_merge($this->authHeaders(), ['Accept: application/json']);

        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 90,
        ];
        if ($body !== null) {
            if ($multipart) {
                $opts[CURLOPT_POSTFIELDS] = $body;
            } else {
                $opts[CURLOPT_POSTFIELDS] = http_build_query($body);
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            }
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($raw === false) {
            $never = in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_CONNECT, CURLE_SSL_CONNECT_ERROR], true);
            throw $never ? SkyetelException::notSent('Could not reach Skyetel: ' . $err) : new SkyetelException('Could not reach Skyetel: ' . $err);
        }

        $json = json_decode((string) $raw, true);

        if ($code === 429) {
            throw SkyetelException::notSent('Skyetel rate limit reached (120 requests a minute)', 429);
        }
        if ($code < 200 || $code >= 300) {
            throw new SkyetelException('Skyetel said: ' . self::errorText($json, (string) $raw, $code), $code);
        }
        if (!is_array($json)) {
            throw new SkyetelException('Skyetel sent back something that isn\'t JSON (HTTP ' . $code . ')');
        }
        return $json;
    }

    private static function errorText(mixed $json, string $raw, int $code): string
    {
        if (is_array($json)) {
            foreach (['message', 'error', 'detail', 'title'] as $k) {
                if (!empty($json[$k]) && is_string($json[$k])) {
                    return $json[$k];
                }
            }
            if (!empty($json['errors'])) {
                $parts = [];
                array_walk_recursive($json['errors'], function ($v) use (&$parts) {
                    if (is_string($v)) {
                        $parts[] = $v;
                    }
                });
                if ($parts) {
                    return implode('; ', $parts);
                }
            }
        }
        $raw = trim(strip_tags($raw));
        return $raw !== '' ? mb_substr($raw, 0, 300) : 'HTTP ' . $code;
    }

    /** List responses may be a bare array or wrapped in "data" */
    public static function records(array $resp): array
    {
        if (array_is_list($resp)) {
            return $resp;
        }
        if (isset($resp['data']) && is_array($resp['data'])) {
            return array_is_list($resp['data']) ? $resp['data'] : [$resp['data']];
        }
        return [];
    }

    /** Single-object responses may be bare, wrapped in "data", or a one-item list */
    public static function unwrap(array $resp): array
    {
        if (isset($resp['data']) && is_array($resp['data'])) {
            $resp = $resp['data'];
        }
        if (array_is_list($resp) && isset($resp[0]) && is_array($resp[0])) {
            return $resp[0];
        }
        return $resp;
    }
}
