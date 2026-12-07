<?php
declare(strict_types=1);

namespace Musich;

use RuntimeException;

final class MusicPlayback
{
    public static function audio(ImmichMusic $immich, string $asset, string $hash, string $identity): string
    {
        $png = tmpfile();
        $payload = tmpfile();
        if (!$png || !$payload) {
            throw new RuntimeException('Could not allocate private playback storage.');
        }
        try {
            $immich->download($asset, $png);
            self::extract($png, $payload, $hash);
            fclose($png);
            rewind($payload);
            $process = @proc_open(
                [self::ageBinary(), '--decrypt', '--identity', $identity],
                [0 => $payload, 1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
                $pipes
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start age for playback.');
            }
            $audio = stream_get_contents($pipes[1], MusicPackage::MAX_MP3 + 1);
            fclose($pipes[1]);
            if (proc_close($process) !== 0 || $audio === false || strlen($audio) > MusicPackage::MAX_MP3
                || !hash_equals($hash, hash('sha256', $audio))) {
                throw new RuntimeException('The configured identity could not verify and decrypt this track.');
            }
            return $audio;
        } finally {
            if (is_resource($png)) {
                fclose($png);
            }
            fclose($payload);
        }
    }

    private static function ageBinary(): string
    {
        $configured = getenv('MUSICH_AGE_BINARY');
        if ($configured !== false && $configured !== '') {
            return $configured;
        }
        $binary = PHP_OS_FAMILY === 'Windows' ? 'age.exe' : 'age';
        $local = \QuickDRY\Utilities\DataFolder::Root() . '/bin/' . $binary;
        return is_file($local) && is_executable($local) ? $local : $binary;
    }

    private static function extract($png, $payload, string $expectedHash): void
    {
        if (self::read($png, 8) !== "\x89PNG\r\n\x1a\n") {
            throw new RuntimeException('The original asset is not a PNG.');
        }
        $manifest = null;
        $payloadHash = null;
        $payloadSize = null;
        while (true) {
            $chunk = unpack('Nsize/a4type', self::read($png, 8));
            $size = $chunk['size'];
            $type = $chunk['type'];
            if ($size > MusicPackage::MAX_PNG || ($type === 'IEND' && $size !== 0)
                || ($type === 'pmMh' && ($manifest !== null || $size > 1024 * 1024))
                || ($type === 'pmAd' && ($payloadHash !== null || $size > MusicPackage::MAX_MP3 + 1024 * 1024))) {
                throw new RuntimeException('The original contains an invalid PMI chunk.');
            }
            $crc = hash_init('crc32b');
            hash_update($crc, $type);
            if ($type === 'pmMh') {
                $json = self::read($png, $size);
                hash_update($crc, $json);
                $manifest = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($manifest)) {
                    throw new RuntimeException('Invalid PMI manifest.');
                }
            } else {
                $remaining = $size;
                while ($remaining > 0) {
                    $bytes = self::read($png, min($remaining, 1024 * 1024));
                    hash_update($crc, $bytes);
                    if ($type === 'pmAd' && fwrite($payload, $bytes) !== strlen($bytes)) {
                        throw new RuntimeException('Could not spool the encrypted audio.');
                    }
                    $remaining -= strlen($bytes);
                }
                if ($type === 'pmAd') {
                    $payloadSize = $size;
                    rewind($payload);
                    $digest = hash_init('sha256');
                    hash_update_stream($digest, $payload);
                    $payloadHash = hash_final($digest);
                }
            }
            if (!hash_equals(hash_final($crc, true), self::read($png, 4))) {
                throw new RuntimeException('The original PNG failed its checksum.');
            }
            if ($type === 'IEND') {
                break;
            }
        }
        if (($manifest['format'] ?? null) !== 'PMI' || ($manifest['version'] ?? null) !== 1
            || ($manifest['codec'] ?? null) !== 'mp3' || ($manifest['encryption']['scheme'] ?? null) !== 'age'
            || ($manifest['sha256'] ?? null) !== $expectedHash || !$payloadSize
            || !is_string($manifest['payloadSha256'] ?? null) || !hash_equals($manifest['payloadSha256'], $payloadHash)) {
            throw new RuntimeException('The original is not the expected encrypted Musich track.');
        }
    }

    private static function read($file, int $length): string
    {
        if ($length === 0) {
            return '';
        }
        $data = stream_get_contents($file, $length);
        if ($data === false || strlen($data) !== $length) {
            throw new RuntimeException('The original PNG ended unexpectedly.');
        }
        return $data;
    }
}
