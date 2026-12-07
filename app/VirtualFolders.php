<?php
declare(strict_types=1);

namespace Musich;

use InvalidArgumentException;
use RuntimeException;

final class VirtualFolders
{
    public static function catalog(string $email): array
    {
        $catalog = Settings::read(MusicLibrary::catalog($email));
        $settings = Settings::read(Settings::forUser($email));
        return $catalog && $catalog['server'] === ($settings['immich']['server'] ?? null) ? $catalog : [];
    }

    public static function folders(array $catalog): array
    {
        $folders = ['' => true];
        foreach ([...array_keys($catalog['paths']), ...array_map(static fn ($folder) => $folder . '/.', $catalog['folders'] ?? [])] as $path) {
            while (($slash = strrpos($path, '/')) !== false) {
                $path = substr($path, 0, $slash);
                if (isset($folders[$path])) {
                    break;
                }
                $folders[$path] = true;
            }
        }
        uksort($folders, 'strnatcasecmp');
        return $folders;
    }

    public static function tracks(array $catalog, string $folder): array
    {
        $tracks = [];
        foreach ($catalog['paths'] as $path => $hash) {
            if (self::parent($path) === $folder) {
                $tracks[$path] = ['hash' => $hash, ...$catalog['tracks'][$hash]['metadata']];
            }
        }
        uksort($tracks, 'strnatcasecmp');
        return $tracks;
    }

    public static function parent(string $path): string
    {
        $slash = strrpos($path, '/');
        return $slash === false ? '' : substr($path, 0, $slash);
    }

    public static function name(string $path): string
    {
        return substr($path, strlen(self::parent($path)) + (str_contains($path, '/') ? 1 : 0));
    }

    public static function edit(string $email, string $action, string $source, string $destination, string $name): void
    {
        $file = MusicLibrary::catalog($email);
        $lock = fopen(dirname($file) . '/.import.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new InvalidArgumentException('The library is busy importing. Try again when the import finishes.');
        }
        try {
            $catalog = self::catalog($email);
            if (!$catalog) {
                throw new InvalidArgumentException('Import music before organizing folders.');
            }
            $folders = self::folders($catalog);
            if (!isset($folders[$destination])) {
                throw new InvalidArgumentException('Choose an existing destination folder.');
            }
            $paths = $catalog['paths'];
            $explicit = array_fill_keys($catalog['folders'] ?? [], true);
            $prefix = $destination === '' ? '' : $destination . '/';

            if ($action === 'create') {
                if ($name === '' || strlen($name) > 200 || preg_match('~[/\\\\\x00-\x1f]~', $name) || $name === '.' || $name === '..') {
                    throw new InvalidArgumentException('Enter a valid folder name.');
                }
                $target = $prefix . $name;
                if (isset($folders[$target]) || isset($paths[$target])) {
                    throw new InvalidArgumentException('That name is already used in this folder.');
                }
                $explicit[$target] = true;
            } else {
                if (!in_array($action, ['copy', 'move'], true) || $source === '' || (!isset($paths[$source]) && !isset($folders[$source]))) {
                    throw new InvalidArgumentException('Choose a track or folder to copy or move.');
                }
                $target = $prefix . self::name($source);
                if ($target === $source) {
                    return;
                }
                $isFolder = isset($folders[$source]);
                if ($isFolder && ($destination === $source || str_starts_with($destination, $source . '/'))) {
                    throw new InvalidArgumentException('A folder cannot be dropped inside itself.');
                }

                $moving = $isFolder
                    ? array_filter($paths, static fn ($path) => str_starts_with($path, $source . '/'), ARRAY_FILTER_USE_KEY)
                    : [$source => $paths[$source]];
                $movingFolders = $isFolder
                    ? array_filter($folders, static fn ($path) => (string) $path === $source || str_starts_with((string) $path, $source . '/'), ARRAY_FILTER_USE_KEY)
                    : [];
                foreach ($movingFolders as $path => $_) {
                    $new = $target . substr((string) $path, strlen($source));
                    if (isset($paths[$new])) {
                        throw new InvalidArgumentException('A track already uses the destination folder name.');
                    }
                    $explicit[$new] = true;
                }
                foreach ($moving as $path => $hash) {
                    $new = $target . substr($path, strlen($source));
                    if (isset($folders[$new]) || (isset($paths[$new]) && $paths[$new] !== $hash)) {
                        throw new InvalidArgumentException('A different item already uses the destination name.');
                    }
                    $paths[$new] = $hash;
                }
                if ($action === 'move') {
                    foreach ($moving as $path => $_) {
                        unset($paths[$path]);
                    }
                    foreach ($movingFolders as $path => $_) {
                        unset($explicit[$path]);
                    }
                }
            }

            $sourcePaths = $catalog['sourcePaths'] ?? $catalog['paths'];
            $edits = array_diff_assoc($paths, $sourcePaths);
            foreach (array_diff_key($sourcePaths, $paths) as $path => $_) {
                $edits[$path] = null;
            }
            $catalog['sourcePaths'] = $sourcePaths;
            $catalog['paths'] = $paths;
            $catalog['edits'] = $edits;
            $catalog['folders'] = array_map('strval', array_keys($explicit));
            Settings::save($file, $catalog);
        } finally {
            fclose($lock);
        }
    }

    public static function preserveEdits(array $fresh, array $previous): array
    {
        if (!$previous || $fresh['source'] !== $previous['source'] ||
            $fresh['server'] !== $previous['server'] || $fresh['owner'] !== $previous['owner']) {
            return $fresh;
        }
        $fresh['sourcePaths'] = $fresh['paths'];
        $fresh['edits'] = $previous['edits'] ?? [];
        $fresh['folders'] = $previous['folders'] ?? [];
        foreach ($fresh['edits'] as $path => $hash) {
            if ($hash === null) {
                unset($fresh['paths'][$path]);
                continue;
            }
            if (!isset($fresh['tracks'][$hash]) && isset($previous['tracks'][$hash])) {
                $fresh['tracks'][$hash] = $previous['tracks'][$hash];
            }
            if (isset($fresh['tracks'][$hash])) {
                $fresh['paths'][$path] = $hash;
            }
        }
        return $fresh;
    }
}
