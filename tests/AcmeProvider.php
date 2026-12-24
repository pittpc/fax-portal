<?php
/* A made-up provider for the tests. Its "API" is a file, acme/acme.json, in the tests' work folder. */
class AcmeProvider extends FaxProvider
{
    public function name(): string { return 'Acme Fax'; }
    public function configured(): bool { return (string) config('acme.token') !== ''; }

    public function settings(): array
    {
        return ['icon' => 'bi-telephone-outbound', 'fields' => [
            'acme.token' => ['label' => 'API token', 'type' => 'secret', 'icon' => 'bi-shield-lock'],
            'acme.region' => ['label' => 'Region', 'type' => 'select', 'options' => ['us' => 'United States', 'ca' => 'Canada'], 'icon' => 'bi-globe'],
        ]];
    }

    private function data(): array
    {
        $d = json_decode((string) @file_get_contents(dirname(APP_ROOT) . '/acme/acme.json'), true) ?: [];
        if (!empty($d['down'])) {
            throw new FaxProviderException('Could not reach Acme Fax: timed out');
        }
        if (config('acme.token') !== 'tok_right') {
            throw new FaxProviderException('Acme Fax said: bad token');
        }
        return $d + ['faxes' => [], 'numbers' => [], 'sent' => []];
    }

    public function test(): string { return count($this->data()['numbers']) . ' numbers.'; }

    public function send(string $fromDigits, string $toDigits, string $pdfPath): array
    {
        $d = $this->data();
        if (str_ends_with($toDigits, '9999')) {
            throw new FaxProviderException('Acme Fax said: number blocked by Acme Fax');
        }
        $id = 'fx_' . bin2hex(random_bytes(5));
        copy($pdfPath, dirname(APP_ROOT) . '/acme/acme_' . $id . '.pdf');
        $d['sent'][] = $id;
        $d['faxes'][] = ['uuid' => $id, 'way' => 'outbound', 'src' => $fromDigits, 'dst' => $toDigits, 'state' => 'queued', 'pages' => null, 'at' => date('c')];
        file_put_contents(dirname(APP_ROOT) . '/acme/acme.json', json_encode($d));
        return ['id' => $id, 'status' => 'queued'];
    }

    public function poll(): array
    {
        $counts = ['new' => 0, 'updated' => 0];
        foreach ($this->data()['faxes'] as $rec) {
            $result = saveFaxRecord('acme', $this->read($rec));
            if (isset($counts[$result])) {
                $counts[$result]++;
            }
        }
        return $counts;
    }

    public function read(array $rec): array
    {
        $in = $rec['way'] === 'inbound';
        return [
            'id' => $rec['uuid'], 'from' => $rec['src'], 'to' => $rec['dst'], 'direction' => $in ? 'in' : 'out',
            'status' => ['queued' => 'sending', 'done' => $in ? 'received' : 'delivered', 'error' => 'failed'][$rec['state']],
            'pages' => $rec['pages'], 'time' => date('Y-m-d H:i:s', strtotime($rec['at'])), 'cost' => $rec['price'] ?? null,
            'remote_status' => $rec['state'], 'error' => $rec['reason'] ?? null, 'detail' => $rec['info'] ?? null,
        ];
    }

    public function download(string $remoteId, string $dest): void
    {
        $this->data();
        if (!@copy(dirname(APP_ROOT) . '/acme/acme_' . $remoteId . '.pdf', $dest)) {
            throw new FaxProviderException('Acme Fax has no document for ' . $remoteId);
        }
    }

    public function find(string $remoteId): ?array
    {
        return array_column($this->data()['faxes'], null, 'uuid')[$remoteId] ?? null;
    }

    public function numbers(): array
    {
        return array_map(fn ($n) => $n + ['note' => '', 'elsewhere' => ''], $this->data()['numbers']);
    }

    public function turnOnFax(string $numberId): void
    {
        $d = $this->data();
        foreach ($d['numbers'] as &$n) {
            $n['fax'] = $n['fax'] || $n['id'] === $numberId;
        }
        file_put_contents(dirname(APP_ROOT) . '/acme/acme.json', json_encode($d));
    }

    public function facts(): array { return ['Acme Fax region' => (string) config('acme.region', 'us')]; }
}
