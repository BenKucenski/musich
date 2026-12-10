<?php
declare(strict_types=1);

namespace Musich;

use CURLFile;
use RuntimeException;

final readonly class ImmichMusic
{
    public function __construct(private string $server, #[\SensitiveParameter] private string $key)
    {
        if (!in_array($server, Settings::serverOptions(), true) || !preg_match('/\A[!-~]{1,512}\z/', $key)) {
            throw new RuntimeException('The saved Immich connection is missing or no longer approved.');
        }
    }

    public function owner(): string
    {
        return self::id($this->request('GET', '/users/me')['id'] ?? null);
    }

    public function album(string $owner): string
    {
        $matches = array_values(array_filter($this->request('GET', '/albums'), static function (array $album) use ($owner): bool {
            $first = $album['albumUsers'][0] ?? [];
            $ownerId = $album['ownerId'] ?? (($first['role'] ?? null) === 'owner' ? ($first['user']['id'] ?? null) : null);
            return ($album['albumName'] ?? '') === 'Music' && $ownerId === $owner;
        }));
        if (count($matches) > 1) {
            throw new RuntimeException('More than one owned Immich album is named Music. Keep one before importing.');
        }
        return self::id(($matches[0] ?? $this->request('POST', '/albums', ['albumName' => 'Music']))['id'] ?? null);
    }

    public function upload(string $png, string $hash): string
    {
        $date = gmdate('Y-m-d\TH:i:s\Z', filemtime($png));
        $fields = [
            'assetData' => new CURLFile($png, 'image/png', $hash . '.png'),
            'deviceAssetId' => $hash,
            'deviceId' => 'musich',
            'fileCreatedAt' => $date,
            'fileModifiedAt' => $date,
        ];
        return self::id($this->request('POST', '/assets', $fields, true, [
            'x-immich-checksum: ' . sha1_file($png),
        ])['id'] ?? null);
    }

    public function verify(string $asset, string $expectedSha256): void
    {
        $file = tmpfile();
        if (!$file) {
            throw new RuntimeException('Could not allocate verification storage.');
        }
        try {
            $this->download($asset, $file);
            $hash = hash_init('sha256');
            hash_update_stream($hash, $file);
            if (!hash_equals($expectedSha256, hash_final($hash))) {
                throw new RuntimeException('Immich returned a different original PNG. The local package was retained.');
            }
        } finally {
            fclose($file);
        }
    }

    public function download(string $asset, $file): void
    {
        $this->transfer('GET', '/assets/' . self::id($asset) . '/original', null, [], static function () use ($file): callable {
            if (!ftruncate($file, 0) || !rewind($file)) {
                throw new RuntimeException('Could not reset the original PNG download.');
            }
            $size = 0;
            return static function ($curl, string $chunk) use ($file, &$size): int {
                $size += strlen($chunk);
                if ($size > MusicPackage::MAX_PNG) {
                    return 0;
                }
                return (int) fwrite($file, $chunk);
            };
        }, retryNotFound: true);
        rewind($file);
    }

    public function attach(string $album, string $asset): void
    {
        $result = $this->request('PUT', '/albums/' . self::id($album) . '/assets', ['ids' => [self::id($asset)]]);
        foreach ($result as $item) {
            if (($item['id'] ?? null) === $asset && (!empty($item['success']) || ($item['error'] ?? null) === 'duplicate')) {
                return;
            }
        }
        throw new RuntimeException('Immich did not confirm that the asset was added to Music.');
    }

    /** Marks the first line of an asset description that lists a song's paths. The Windows app reads it. */
    public const PATHS_MARKER = 'musich-paths';

    /**
     * Records where a song sat in the imported folder, as the asset's description:
     * "musich-paths" and then one relative path per line (a song can be in several places).
     */
    public function describe(string $asset, array $paths): void
    {
        $paths = array_values(array_unique(array_map('strval', $paths)));
        sort($paths, SORT_STRING);
        $this->request('PUT', '/assets/' . self::id($asset), ['description' => self::pathsText($paths)]);
    }

    /**
     * Every asset in an album with its description, a page at a time: asset id => description (null if none).
     *
     * @return array<string, ?string>
     */
    public function albumAssets(string $album): array
    {
        $assets = [];
        for ($page = 1; $page !== null && $page <= 1000;) {
            $result = $this->request('POST', '/search/metadata', [
                'albumIds' => [self::id($album)], 'withExif' => true, 'page' => $page, 'size' => 500,
            ]);
            foreach ($result['assets']['items'] ?? [] as $item) {
                if (is_string($item['id'] ?? null)) {
                    $text = $item['exifInfo']['description'] ?? $item['description'] ?? null;
                    $assets[$item['id']] = is_string($text) ? $text : null;
                }
            }
            $next = $result['assets']['nextPage'] ?? null;
            $page = is_numeric($next) ? (int) $next : null;
        }
        return $assets;
    }

    public static function pathsText(array $paths): string
    {
        return implode("\n", [self::PATHS_MARKER, ...$paths]);
    }

    private function request(string $method, string $path, ?array $body = null, bool $multipart = false, array $headers = []): array
    {
        $response = '';
        if (!$multipart && $body !== null) {
            $body = json_encode($body, JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        }
        $headers[] = 'Accept: application/json';
        $this->transfer($method, $path, $body, $headers, static function () use (&$response): callable {
            $response = '';
            return static function ($curl, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > 8 * 1024 * 1024) {
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            };
        });
        $data = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('Immich returned an unexpected response.');
        }
        return $data;
    }

    private function transfer(
        string $method,
        string $path,
        array|string|null $body,
        array $headers,
        callable $newWriter,
        bool $retryNotFound = false,
    ): void {
        // Replaying an upload is safe because Immich checks the same PNG checksum.
        // Album creation has no equivalent protection if the response is lost.
        $maxRetries = $method === 'POST' && $path !== '/assets' ? 0 : 3;
        for ($attempt = 0; ; $attempt++) {
            $curl = curl_init($this->server . '/api' . $path);
            curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS_STR => 'HTTP,HTTPS',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY => '',
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 600,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => ['x-api-key: ' . $this->key, ...$headers],
                CURLOPT_WRITEFUNCTION => $newWriter(),
            ]);
            if ($body !== null) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
            }
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($ok !== false && $status >= 200 && $status < 300) {
                return;
            }

            $curlError = curl_errno($curl);
            $temporary = in_array($status, [408, 429, 500, 502, 503, 504], true)
                || ($retryNotFound && $status === 404)
                || (($status === 0 || ($status >= 200 && $status < 300)) && in_array($curlError, [
                    CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_PARTIAL_FILE,
                    CURLE_OPERATION_TIMEDOUT, CURLE_GOT_NOTHING, CURLE_SEND_ERROR, CURLE_RECV_ERROR,
                ], true));
            $retryAfter = curl_getinfo($curl, CURLINFO_RETRY_AFTER);
            if ($attempt >= $maxRetries || !$temporary || $retryAfter > 30) {
                $detail = $status === 401 || $status === 403 ? ' Check the API key permissions.' : '';
                throw new RuntimeException("Immich $method $path failed (HTTP $status).$detail");
            }

            $delay = max(2 ** $attempt, $retryAfter);
            $reason = $status === 0 ? "connection error $curlError" : "HTTP $status";
            fprintf(STDERR, "Immich %s %s returned %s. Retry %d of %d in %d s.\n",
                $method, $path, $reason, $attempt + 1, $maxRetries, $delay);
            sleep($delay);
        }
    }

    private static function id(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $id)) {
            throw new RuntimeException('Immich did not return a valid ID.');
        }
        return $id;
    }
}
