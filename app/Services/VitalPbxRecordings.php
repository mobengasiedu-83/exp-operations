<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;

class VitalPbxRecordings
{
    /**
     * @param  list<string>  $callIds
     * @param  list<int>  $startedAt
     */
    public function open(array $callIds, array $startedAt, ?string $range): ?StreamedResponse
    {
        $origin = parse_url(rtrim((string) config('services.exp_pbx.recordings_api_url'), '/'));
        $key = (string) config('services.exp_pbx.recordings_api_key');
        if (($origin['scheme'] ?? null) !== 'https' || empty($origin['host'])
            || isset($origin['user']) || isset($origin['pass']) || isset($origin['path'])
            || isset($origin['query']) || isset($origin['fragment']) || $key === ''
            || $callIds === [] || $startedAt === []) {
            return null;
        }

        $baseUrl = 'https://'.$origin['host'].(isset($origin['port']) ? ':'.$origin['port'] : '');
        $client = Http::baseUrl($baseUrl)->connectTimeout(3)->withoutRedirecting()
            ->withHeaders(['app-key' => $key]);
        $tenant = config('services.exp_pbx.recordings_api_tenant');
        if (filled($tenant)) {
            $client->withHeader('tenant', $tenant);
        }

        try {
            $path = $this->recordingPath(clone $client, $origin, $callIds, $startedAt);
            if ($path === null) {
                return null;
            }

            return $this->streamAudio($client, $path, $range);
        } catch (ConnectionException) {
            return null;
        }
    }

    /**
     * @param  array{host: string, port?: int}  $origin
     * @param  list<string>  $callIds
     * @param  list<int>  $startedAt
     */
    private function recordingPath(PendingRequest $client, array $origin, array $callIds, array $startedAt): ?string
    {
        $priority = array_flip($callIds);
        $best = null;
        $bestRank = PHP_INT_MAX;
        $client->acceptJson()->timeout(5);

        for ($page = 1; $page <= 6; $page++) {
            $response = $client->get('/api/v2/cdr', [
                'start_date' => min($startedAt) - 90,
                'end_date' => max($startedAt) + 90,
                'order_by' => 'calldate',
                'order_type' => 'asc',
                'limit' => 100,
                'page' => $page,
            ]);
            $rows = $response->json('data.result');
            if (! $response->ok() || $response->json('status') !== 'success' || ! is_array($rows)) {
                break;
            }

            foreach ($rows as $row) {
                $uniqueId = $row['uniqueid'] ?? null;
                $linkedId = $row['linkedid'] ?? null;
                $rank = is_string($uniqueId) ? ($priority[$uniqueId] ?? PHP_INT_MAX) : PHP_INT_MAX;
                if ($rank === PHP_INT_MAX && is_string($linkedId) && isset($priority[$linkedId])) {
                    $rank = count($priority) + $priority[$linkedId];
                }

                $url = $row['recording_url'] ?? null;
                if ($rank >= $bestRank || ! is_string($url)) {
                    continue;
                }

                $path = $this->safeMediaPath($url, $origin);
                if ($path !== null) {
                    if ($rank === 0) {
                        return $path;
                    }

                    $best = $path;
                    $bestRank = $rank;
                }
            }

            if ($response->json('data.meta.has_next') !== true) {
                break;
            }
        }

        return $best;
    }

    /** @param array{host: string, port?: int} $origin */
    private function safeMediaPath(string $url, array $origin): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }

        if (isset($parts['scheme']) || isset($parts['host'])) {
            if (($parts['scheme'] ?? null) !== 'https'
                || strcasecmp($parts['host'] ?? '', $origin['host']) !== 0
                || ($parts['port'] ?? 443) !== ($origin['port'] ?? 443)) {
                return null;
            }
        }

        $path = $parts['path'] ?? '';
        if (! preg_match('~^/(?:vrecordings|monitor)/\d{4}/\d{2}/\d{2}/[a-z0-9_.+%-]+\.(?:wav|mp3|ogg)$~iD', $path)
            || preg_match('~[/\\\\\x00-\x1f\x7f]~', rawurldecode(basename($path)))) {
            return null;
        }

        return $path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function streamAudio(PendingRequest $client, string $path, ?string $range): ?StreamedResponse
    {
        $client->withHeader('Accept-Encoding', 'identity')->timeout(15)
            ->withOptions(['stream' => true, 'read_timeout' => 15]);
        if ($range !== null && preg_match('/^bytes=(?:\d+-\d*|-\d+)$/D', $range)) {
            $client->withHeader('Range', $range);
        }

        $upstream = $client->get($path);
        $body = $upstream->toPsrResponse()->getBody();
        $type = strtolower(trim(explode(';', $upstream->header('Content-Type'), 2)[0]));
        $audioTypes = [
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
        ];
        if (! in_array($upstream->status(), [200, 206, 416], true)
            || ($upstream->status() !== 416 && ! str_starts_with($type, 'audio/') && ! in_array($type, ['application/octet-stream', 'application/ogg'], true))) {
            $body->close();

            return null;
        }

        $headers = [
            'Content-Type' => $audioTypes[strtolower(pathinfo(parse_url($path, PHP_URL_PATH), PATHINFO_EXTENSION))],
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        foreach (['Accept-Ranges', 'Content-Range', 'Content-Length'] as $header) {
            if ($upstream->header($header) !== '') {
                $headers[$header] = $upstream->header($header);
            }
        }

        return response()->stream(function () use ($body): void {
            try {
                while (! $body->eof()) {
                    $chunk = $body->read(65536);
                    if ($chunk === '') {
                        break;
                    }

                    echo $chunk;
                }
            } finally {
                $body->close();
            }
        }, $upstream->status(), $headers);
    }
}
