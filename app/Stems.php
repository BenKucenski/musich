<?php
declare(strict_types=1);

namespace Musich;

use QuickDRY\Utilities\DataFolder;
use RuntimeException;

/**
 * Each account's separated stems, kept under stems/<account>/<track hash>/ in the data folder.
 * state.json's modified time is when the track's stems were last used.
 */
final class Stems
{
    public static function state(string $email, string $hash): array
    {
        $state = Settings::read(self::folder($email, $hash) . '/state.json');
        return $state + ['state' => 'idle', 'message' => '', 'job' => '', 'files' => [], 'saved' => []];
    }

    /** What the browser needs: no job IDs or file types. */
    public static function summary(array $state): array
    {
        return [
            'state' => $state['state'],
            'message' => $state['message'],
            'stems' => $state['state'] === 'done' ? $state['saved'] : [],
        ];
    }

    public static function file(string $email, string $hash, string $name): ?array
    {
        $state = self::state($email, $hash);
        if ($state['state'] !== 'done' || !in_array($name, $state['saved'], true)) {
            return null;
        }
        $extension = $state['files'][$name];
        $path = self::folder($email, $hash) . "/$name.$extension";
        if (!is_file($path)) {
            return null;
        }
        touch(self::folder($email, $hash) . '/state.json');
        return [$path, $extension === 'mp3' ? 'audio/mpeg' : 'audio/wav'];
    }

    /**
     * Moves a separation one step along: submit it, check on it, or save one finished stem.
     * $audio is only called when the song has to be uploaded.
     */
    public static function advance(string $email, string $hash, bool $start, callable $audio): array
    {
        $folder = self::folder($email, $hash);
        if (!$start && !is_dir($folder)) {
            return self::state($email, $hash);
        }
        if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new RuntimeException('Could not create the stem cache.');
        }
        $lock = fopen($folder . '/.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return self::state($email, $hash);
        }
        try {
            $state = self::state($email, $hash);
            if ($start && in_array($state['state'], ['idle', 'failed'], true)) {
                self::clearFiles($folder);
                $job = StemDeck::start($audio(), $hash . '.mp3');
                $state = ['state' => 'working', 'message' => 'Queued in StemDeck', 'job' => $job, 'files' => [], 'saved' => []];
            } elseif ($state['state'] === 'working') {
                $state = self::step($folder, $state);
            } else {
                return $state;
            }
            Settings::save($folder . '/state.json', $state);
            return $state;
        } finally {
            fclose($lock);
        }
    }

    private static function step(string $folder, array $state): array
    {
        $fail = static fn (string $message): array => ['state' => 'failed', 'message' => mb_substr($message, 0, 255)] + $state;
        try {
            $remote = StemDeck::status($state['job']);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
            return $fail('StemDeck no longer has this job.');
        }
        $status = $remote['status'] ?? '';
        if (in_array($status, ['error', 'failed', 'cancelled', 'stopped', 'unavailable'], true)) {
            return $fail('StemDeck: ' . (($remote['error'] ?? '') ?: $status));
        }
        if ($status !== 'done') {
            return ['message' => mb_substr((string) ($remote['stage'] ?? 'Waiting for StemDeck'), 0, 255)] + $state;
        }

        $files = [];
        $prefix = '/api/jobs/' . $state['job'] . '/stems/';
        foreach ($remote['stems'] ?? [] as $stem) {
            $url = $stem['url'] ?? '';
            if (!is_string($url) || !str_starts_with($url, $prefix)
                || !preg_match('/\A([a-z][a-z0-9_-]{0,31})\.(wav|mp3)\z/', substr($url, strlen($prefix)), $parts)) {
                return $fail('StemDeck returned an unrecognized stem file URL.');
            }
            $files[$parts[1]] = $parts[2];
        }
        if (!$files) {
            return $fail('StemDeck finished without any stem files.');
        }

        $remaining = array_diff(array_keys($files), $state['saved']);
        if ($remaining) {
            $name = array_shift($remaining);
            StemDeck::download($state['job'], $name, $files[$name], "$folder/$name.{$files[$name]}");
            $state['saved'][] = $name;
        }
        $state['files'] = $files;
        $state['state'] = $remaining ? 'working' : 'done';
        $state['message'] = $remaining ? 'Saving stems…' : '';
        return $state;
    }

    /** Removes stems not used for the chosen number of days; null removes them all. */
    public static function prune(string $email, ?int $days): void
    {
        foreach (glob(self::account($email) . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $state = $folder . '/state.json';
            $used = is_file($state) ? filemtime($state) : filemtime($folder);
            if ($days === null || $used < time() - $days * 86400) {
                self::clearFiles($folder);
                @unlink($state);
                @unlink($folder . '/.lock');
                @rmdir($folder);
            }
        }
    }

    public static function bytes(string $email): int
    {
        return array_sum(array_map('filesize', glob(self::account($email) . '/*/*.{wav,mp3}', GLOB_BRACE) ?: []));
    }

    private static function clearFiles(string $folder): void
    {
        foreach (glob($folder . '/*.{wav,mp3,part}', GLOB_BRACE) ?: [] as $file) {
            @unlink($file);
        }
    }

    private static function account(string $email): string
    {
        return rtrim(DataFolder::Folder('stems'), '/\\') . '/' . hash('sha256', $email);
    }

    private static function folder(string $email, string $hash): string
    {
        return self::account($email) . '/' . $hash;
    }
}
