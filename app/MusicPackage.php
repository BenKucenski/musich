<?php
declare(strict_types=1);

namespace Musich;

use RuntimeException;

final class MusicPackage
{
    public const int MAX_MP3 = 32_000_000;
    public const int MAX_PNG = self::MAX_MP3 + 8 * 1024 * 1024;

    public static function build(string $input, string $hash, string $recipient, string $target): array
    {
        $temp = $target . '.' . bin2hex(random_bytes(8));
        try {
            self::run(['ffprobe', '-v', 'error', '-show_format', '-show_streams', '-of', 'json', $input], $temp . '.json');
            if (filesize($temp . '.json') > 1024 * 1024) {
                throw new RuntimeException('Track metadata is too large.');
            }
            $probe = Settings::read($temp . '.json');
            $streams = $probe['streams'] ?? [];
            $audio = null;
            $cover = null;
            foreach ($streams as $stream) {
                if ($audio === null && ($stream['codec_name'] ?? '') === 'mp3') {
                    $audio = $stream;
                }
                if ($cover === null && !empty($stream['disposition']['attached_pic'])) {
                    $cover = (int) $stream['index'];
                }
            }
            if ($audio === null) {
                throw new RuntimeException('The file does not contain MP3 audio.');
            }
            $tags = array_change_key_case($probe['format']['tags'] ?? [], CASE_LOWER);
            $manifest = [
                'format' => 'PMI',
                'version' => 1,
                'codec' => 'mp3',
                'sha256' => $hash,
                'audioBytes' => filesize($input),
                'title' => $tags['title'] ?? pathinfo($input, PATHINFO_FILENAME),
                'artist' => $tags['artist'] ?? null,
                'album' => $tags['album'] ?? null,
                'durationMs' => isset($audio['duration']) ? (int) round((float) $audio['duration'] * 1000) : null,
                'bitRate' => isset($audio['bit_rate']) ? (int) $audio['bit_rate'] : null,
                'sampleRate' => isset($audio['sample_rate']) ? (int) $audio['sample_rate'] : null,
                'tags' => $tags,
                'encryption' => ['scheme' => 'age'],
            ];

            $image = $temp . '.cover.png';
            $ffmpeg = ['ffmpeg', '-nostdin', '-v', 'error', '-y'];
            $frame = ['-frames:v', '1', '-c:v', 'png', '-threads:v', '1', '-f', 'image2', '-update', '1', $image];
            $scale = ['-vf', 'scale=640:640:force_original_aspect_ratio=decrease:force_divisible_by=2'];
            $source = $cover === null ? self::folderArt(dirname($input)) : $input;
            if ($source === null) {
                self::run([...$ffmpeg, '-f', 'lavfi', '-i', 'color=c=0x29213D:s=512x512', ...$frame]);
            } else {
                try {
                    $map = $cover === null ? ['-map', '0:v:0'] : ['-map', '0:' . $cover];
                    self::run([...$ffmpeg, '-i', $source, ...$map, ...$scale, ...$frame]);
                } catch (RuntimeException) {
                    self::run([...$ffmpeg, '-f', 'lavfi', '-i', 'color=c=0x29213D:s=512x512', ...$frame]);
                }
            }

            self::run([getenv('MUSICH_AGE_BINARY') ?: 'age', '--encrypt', '--recipient', $recipient], $temp . '.age', $input);
            clearstatcache(true, $input);
            if (hash_file('sha256', $input) !== $hash || filesize($temp . '.age') > self::MAX_MP3 + 1024 * 1024) {
                throw new RuntimeException('The source changed during packaging or exceeded the payload limit.');
            }
            $manifest['payloadSha256'] = hash_file('sha256', $temp . '.age');
            self::writePng($image, $temp . '.age', $manifest, $temp . '.png');
            if (!rename($temp . '.png', $target)) {
                throw new RuntimeException('Could not publish the PNG package.');
            }
            return $manifest;
        } finally {
            foreach (['.json', '.cover.png', '.age', '.png'] as $suffix) {
                if (is_file($temp . $suffix)) {
                    unlink($temp . $suffix);
                }
            }
        }
    }

    private static function folderArt(string $folder): ?string
    {
        foreach (['cover.jpg', 'cover.png', 'folder.jpg', 'folder.png', 'front.jpg', 'front.png'] as $name) {
            $file = $folder . '/' . $name;
            if (!is_link($file) && is_file($file) && filesize($file) <= 20 * 1024 * 1024) {
                return $file;
            }
        }
        return null;
    }

    private static function run(array $command, ?string $output = null, ?string $input = null): void
    {
        $process = @proc_open($command, [
            0 => $input === null ? STDIN : ['file', $input, 'rb'],
            1 => $output === null ? STDOUT : ['file', $output, 'wb'],
            2 => STDERR,
        ], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException('Media command failed: ' . basename($command[0]));
        }
    }

    private static function writePng(string $cover, string $audio, array $manifest, string $file): void
    {
        if (filesize($cover) > 4 * 1024 * 1024) {
            throw new RuntimeException('The cover PNG exceeds the size limit.');
        }
        $image = file_get_contents($cover);
        $end = "\x00\x00\x00\x00IEND\xae\x42\x60\x82";
        if (!str_starts_with($image, "\x89PNG\r\n\x1a\n") || !str_ends_with($image, $end)) {
            throw new RuntimeException('The artwork encoder returned an invalid PNG.');
        }
        $json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $out = fopen($file, 'xb');
        $payload = fopen($audio, 'rb');
        if (!$out || !$payload) {
            throw new RuntimeException('Could not open PNG output or encrypted input.');
        }
        try {
            $manifestChunk = 'pmMh' . $json;
            self::write($out, substr($image, 0, -12));
            self::write($out, pack('N', strlen($json)) . $manifestChunk . hash('crc32b', $manifestChunk, true));
            $size = filesize($audio);
            self::write($out, pack('N', $size) . 'pmAd');
            $crc = hash_init('crc32b');
            hash_update($crc, 'pmAd');
            $remaining = $size;
            while ($remaining > 0) {
                $bytes = fread($payload, min(1024 * 1024, $remaining));
                if ($bytes === '' || $bytes === false) {
                    throw new RuntimeException('Encrypted payload ended early.');
                }
                self::write($out, $bytes);
                hash_update($crc, $bytes);
                $remaining -= strlen($bytes);
            }
            self::write($out, hash_final($crc, true) . $end);
        } finally {
            fclose($payload);
            fclose($out);
        }
    }

    private static function write($file, string $bytes): void
    {
        if (fwrite($file, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not write the complete PNG package.');
        }
    }
}
