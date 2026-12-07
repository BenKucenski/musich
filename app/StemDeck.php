<?php
declare(strict_types=1);

namespace Musich;

use CURLStringFile;
use QuickDRY\Utilities\DataFolder;
use RuntimeException;

/** Client for the StemDeck separation service (the same API BereanFruit uses). */
final class StemDeck
{
    /** Set as "stemdeck_url" in site.json. Only the administrator can point musich at a server. */
    public static function url(): string
    {
        $url = Settings::read(DataFolder::File('site.json'))['stemdeck_url'] ?? '';
        return is_string($url) && preg_match('~\Ahttps?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?(?:/[a-zA-Z0-9._\~-]+)*/?\z~D', $url)
            ? rtrim($url, '/') : '';
    }

    public static function start(string $audio, string $filename): string
    {
        $job = self::json('/api/jobs', ['file' => new CURLStringFile($audio, $filename, 'audio/mpeg')]);
        $id = $job['job_id'] ?? '';
        if (!is_string($id) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $id)) {
            throw new RuntimeException('StemDeck did not return a valid job ID.');
        }
        return $id;
    }

    public static function status(string $id): array
    {
        return self::json('/api/jobs/' . rawurlencode($id));
    }

    public static function download(string $id, string $name, string $extension, string $target): void
    {
        $partial = $target . '.part';
        $file = fopen($partial, 'wb');
        if (!$file) {
            throw new RuntimeException('Could not write to the stem cache.');
        }
        try {
            [, $type] = self::request('/api/jobs/' . rawurlencode($id) . '/stems/' . rawurlencode($name) . '.' . $extension, null, $file);
            fclose($file);
            $type = strtolower(trim(explode(';', $type)[0]));
            if (!in_array($type, ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave', 'audio/mpeg', 'audio/mp3'], true)
                || !filesize($partial) || !rename($partial, $target)) {
                throw new RuntimeException('StemDeck did not return audio for ' . $name . '.');
            }
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (is_file($partial)) {
                unlink($partial);
            }
        }
    }

    private static function json(string $path, ?array $fields = null): array
    {
        [$body] = self::request($path, $fields);
        $json = json_decode($body, true);
        if (!is_array($json)) {
            throw new RuntimeException('StemDeck did not return a valid job response.');
        }
        return $json;
    }

    private static function request(string $path, ?array $fields = null, $file = null): array
    {
        $url = self::url();
        if ($url === '') {
            throw new RuntimeException('Add "stemdeck_url" to site.json to connect to StemDeck.');
        }
        $curl = curl_init($url . $path);
        curl_setopt_array($curl, [
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_PROTOCOLS_STR => 'https,http',
            CURLOPT_FOLLOWLOCATION => false,
        ] + ($file ? [CURLOPT_FILE => $file] : [CURLOPT_RETURNTRANSFER => true]));
        if ($fields !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $fields);
        }
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($body === false) {
            throw new RuntimeException('Could not reach StemDeck: ' . curl_error($curl));
        }
        if ($status < 200 || $status >= 300) {
            $detail = is_string($body) ? (json_decode($body, true)['detail'] ?? null) : null;
            throw new RuntimeException('StemDeck returned HTTP ' . $status . '.' . (is_string($detail) ? ' ' . $detail : ''), $status);
        }
        return [is_string($body) ? $body : '', (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE)];
    }
}
