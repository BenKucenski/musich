<?php
declare(strict_types=1);

namespace Musich;

use FilesystemIterator;
use QuickDRY\Utilities\DataFolder;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class MusicLibrary
{
    public static function catalog(string $email): string
    {
        return DataFolder::File('libraries/' . hash('sha256', $email) . '/catalog.json');
    }

    public static function scan(string $root): array
    {
        $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS);
        $tree = new RecursiveCallbackFilterIterator($directory, static function (SplFileInfo $entry): bool {
            if ($entry->isLink() || !$entry->getRealPath()) {
                return false;
            }
            $actual = str_replace('\\', '/', $entry->getRealPath());
            $expected = str_replace('\\', '/', $entry->getPathname());
            return PHP_OS_FAMILY === 'Windows' ? strcasecmp($actual, $expected) === 0 : $actual === $expected;
        });
        $paths = [];
        foreach (new RecursiveIteratorIterator($tree) as $entry) {
            if ($entry->isFile() && strcasecmp($entry->getExtension(), 'mp3') === 0) {
                $path = str_replace('\\', '/', $entry->getPathname());
                $paths[substr($path, strlen($root) + 1)] = $path;
            }
        }
        ksort($paths, SORT_STRING);
        return $paths;
    }

    public static function hashes(array $files): array
    {
        $hashes = [];
        foreach ($files as $relative => $source) {
            $size = filesize($source);
            if ($size !== false && $size > MusicPackage::MAX_MP3) {
                printf("Skipped %s (%s bytes exceeds 32 MB).\n", $relative, number_format($size));
                continue;
            }
            if ($size === false || !($hash = hash_file('sha256', $source))) {
                throw new RuntimeException('Cannot hash MP3: ' . $relative);
            }
            $hashes[$relative] = $hash;
        }
        return $hashes;
    }

    public static function import(string $catalog, string $root, array $files, array $paths, string $server, ImmichMusic $remote, string $recipient): void
    {
        $base = dirname($catalog);
        $lock = fopen($base . '/.import.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('An import is already running for this Musich account.');
        }
        try {
            $owner = $remote->owner();
            $album = $remote->album($owner);
            $scope = $base . '/' . hash('sha256', $server . '/' . $owner);
            if (!is_dir($scope) && !mkdir($scope, 0700) && !is_dir($scope)) {
                throw new RuntimeException('Could not create the import journal folder.');
            }
            $tracks = [];
            foreach ($paths as $relative => $hash) {
                if (isset($tracks[$hash])) {
                    continue;
                }
                try {
                    $tracks[$hash] = self::importTrack($remote, $album, $scope, $files[$relative], $hash, $recipient);
                } catch (\Throwable $e) {
                    throw new RuntimeException($relative . ': ' . $e->getMessage(), 0, $e);
                }
                echo 'Ready: ' . $relative . PHP_EOL;
            }
            try {
                self::describeAll($remote, $scope, $tracks, $paths);
            } catch (\Throwable $e) {
                // Only other players use these; the import itself is complete.
                fwrite(STDERR, 'Could not record folder paths in Immich (the API key needs asset.update): ' . $e->getMessage() . PHP_EOL);
            }
            $fresh = [
                'version' => 1,
                'source' => $root,
                'server' => $server,
                'owner' => $owner,
                'albumId' => $album,
                'tracks' => $tracks,
                'paths' => $paths,
            ];
            Settings::save($catalog, VirtualFolders::preserveEdits($fresh, Settings::read($catalog)));
        } finally {
            fclose($lock);
        }
    }

    /**
     * Writes each song's folder paths into its Immich asset, so other players (the Windows app) can rebuild the
     * folders from Immich alone. The import journal remembers what was written, so unchanged songs are skipped.
     *
     * @param array<string, array{assetId: string}> $tracks hash => track
     * @param array<string, string> $paths relative path => hash
     */
    public static function describeAll(ImmichMusic $remote, ?string $scope, array $tracks, array $paths): int
    {
        $byHash = [];
        foreach ($paths as $relative => $hash) {
            $byHash[$hash][] = (string) $relative;
        }
        $written = 0;
        foreach ($byHash as $hash => $list) {
            $asset = $tracks[$hash]['assetId'] ?? null;
            if (!is_string($asset)) {
                continue;
            }
            sort($list, SORT_STRING);
            $text = ImmichMusic::pathsText($list);
            $journal = $scope === null ? null : $scope . '/' . $hash . '.json';
            $record = $journal === null ? [] : Settings::read($journal);
            if ($journal !== null && ($record['describedPaths'] ?? null) === hash('sha256', $text)) {
                continue;
            }
            $remote->describe($asset, $list);
            $written++;
            if ($journal !== null && $record) {
                $record['describedPaths'] = hash('sha256', $text);
                Settings::save($journal, $record);
            }
        }
        return $written;
    }

    private static function importTrack(ImmichMusic $remote, string $album, string $scope, string $source, string $hash, string $recipient): array
    {
        $journal = $scope . '/' . $hash . '.json';
        $png = $scope . '/' . $hash . '.png';
        $record = Settings::read($journal);
        if (!$record) {
            // A PNG without a journal was never sent to Immich.
            if (is_file($png) && !unlink($png)) {
                throw new RuntimeException('Could not replace an incomplete local package.');
            }
            $manifest = MusicPackage::build($source, $hash, $recipient, $png);
            $record = [
                'metadata' => $manifest,
                'recipientFingerprint' => hash('sha256', $recipient),
                'pngSha256' => hash_file('sha256', $png),
            ];
            Settings::save($journal, $record);
        }

        if (!hash_equals($record['recipientFingerprint'], hash('sha256', $recipient))) {
            throw new RuntimeException('This hash was packaged for a different recipient. Restore that recipient to reuse the asset.');
        }
        if (empty($record['assetId'])) {
            if (!is_file($png) || !hash_equals($record['pngSha256'], (string) hash_file('sha256', $png))) {
                throw new RuntimeException('The pending PNG is missing or damaged. Recover it from backup before retrying.');
            }
            $record['assetId'] = $remote->upload($png, $hash);
            Settings::save($journal, $record);
        }
        if (empty($record['verified'])) {
            $remote->verify($record['assetId'], $record['pngSha256']);
            $record['verified'] = true;
            Settings::save($journal, $record);
        }
        if (($record['albumId'] ?? null) !== $album) {
            $remote->attach($album, $record['assetId']);
            $record['albumId'] = $album;
            Settings::save($journal, $record);
        }
        if (is_file($png) && !unlink($png)) {
            fwrite(STDERR, "Could not remove the completed local PNG for $hash.\n");
        }
        return ['assetId' => $record['assetId'], 'metadata' => $record['metadata']];
    }
}
