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

    /** Every track, in album order within its folder: disc, track number, then filename. */
    public static function tracks(array $catalog): array
    {
        $tracks = [];
        foreach ($catalog['paths'] as $path => $hash) {
            $meta = $catalog['tracks'][$hash]['metadata'];
            $tracks[] = [
                'path' => (string) $path,
                'hash' => $hash,
                'title' => (string) ($meta['title'] ?? self::name((string) $path)),
                'artist' => (string) ($meta['artist'] ?? ''),
                'album' => (string) ($meta['album'] ?? ''),
                'seconds' => (int) round(($meta['durationMs'] ?? 0) / 1000),
                'disc' => max(1, (int) ($meta['tags']['disc'] ?? 1)),
                'number' => (int) ($meta['tags']['track'] ?? 0),
            ];
        }
        usort($tracks, static fn (array $a, array $b): int =>
            [$a['disc'], $a['number'] ?: PHP_INT_MAX] <=> [$b['disc'], $b['number'] ?: PHP_INT_MAX]
            ?: strnatcasecmp($a['path'], $b['path']));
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

    /** Every item in one request is applied, or none of them is. */
    public static function edit(string $email, string $action, array $items, string $destination, string $name): void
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
            Settings::save($file, self::apply($catalog, $action, $items, $destination, $name));
        } finally {
            fclose($lock);
        }
    }

    private static function apply(array $catalog, string $action, array $items, string $destination, string $name): array
    {
        $folders = self::folders($catalog);
        $paths = $catalog['paths'];
        $explicit = array_fill_keys($catalog['folders'] ?? [], true);
        if (!isset($folders[$destination])) {
            throw new InvalidArgumentException('Choose an existing destination folder.');
        }

        if ($action === 'create') {
            self::checkName($name);
            $target = self::join($destination, $name);
            if (isset($folders[$target]) || isset($paths[$target])) {
                throw new InvalidArgumentException('That name is already used in this folder.');
            }
            $folders[$target] = $explicit[$target] = true;
        } elseif (!in_array($action, ['copy', 'move', 'rename', 'delete'], true) || !$items) {
            throw new InvalidArgumentException('Choose a track or folder first.');
        } else {
            foreach ($items as $source) {
                if (!is_string($source) || $source === '' || (!isset($paths[$source]) && !isset($folders[$source]))) {
                    throw new InvalidArgumentException('An item is no longer in the library. Reload and try again.');
                }
                if ($action === 'delete') {
                    self::remove($source, $paths, $folders, $explicit);
                } elseif ($action === 'rename') {
                    self::checkName($name);
                    if (!isset($folders[$source]) || count($items) !== 1) {
                        throw new InvalidArgumentException('Choose one folder to rename.');
                    }
                    $target = self::join(self::parent($source), $name);
                    if ($target !== $source) {
                        if (isset($folders[$target]) || isset($paths[$target])) {
                            throw new InvalidArgumentException('That name is already used in this folder.');
                        }
                        self::transfer($source, $target, true, $paths, $folders, $explicit);
                    }
                } else {
                    $target = self::join($destination, self::name($source));
                    if ($target !== $source) {
                        self::transfer($source, $target, $action === 'move', $paths, $folders, $explicit);
                    }
                }
            }
        }

        // A folder stays until it is moved or removed, even after its last track leaves.
        $derived = self::folders(['paths' => $paths, 'folders' => array_keys($explicit)]);
        foreach (array_diff_key($folders, $derived) as $path => $_) {
            $explicit[$path] = true;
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
        return $catalog;
    }

    private static function transfer(string $source, string $target, bool $move, array &$paths, array &$folders, array &$explicit): void
    {
        $isFolder = isset($folders[$source]);
        if ($isFolder && str_starts_with($target, $source . '/')) {
            throw new InvalidArgumentException('A folder cannot be put inside itself.');
        }
        if (!$isFolder && isset($folders[$target])) {
            throw new InvalidArgumentException('A folder already uses the name ' . self::name($target) . '.');
        }
        [$moving, $movingFolders] = self::contents($source, $paths, $folders);
        foreach ($movingFolders as $path => $_) {
            $new = $target . substr((string) $path, strlen($source));
            if (isset($paths[$new])) {
                throw new InvalidArgumentException('A track already uses the destination folder name.');
            }
            $folders[$new] = $explicit[$new] = true;
        }
        foreach ($moving as $path => $hash) {
            $new = $target . substr((string) $path, strlen($source));
            if (isset($folders[$new]) || (isset($paths[$new]) && $paths[$new] !== $hash)) {
                throw new InvalidArgumentException('A different item is already named ' . self::name($new) . ' there.');
            }
            $paths[$new] = $hash;
        }
        if ($move) {
            $paths = array_diff_key($paths, $moving);
            $folders = array_diff_key($folders, $movingFolders);
            $explicit = array_diff_key($explicit, $movingFolders);
        }
    }

    /** Only extra copies can be removed, so a song never drops out of the library. */
    private static function remove(string $source, array &$paths, array &$folders, array &$explicit): void
    {
        [$removing, $removingFolders] = self::contents($source, $paths, $folders);
        $remaining = array_diff_key($paths, $removing);
        $only = array_diff($removing, $remaining);
        if ($only) {
            throw new InvalidArgumentException(isset($folders[$source])
                ? self::name($source) . ' holds songs that are nowhere else (' . count($only) . '). Move them out first.'
                : self::name($source) . ' is the only copy of that song. Move it instead.');
        }
        $paths = $remaining;
        $folders = array_diff_key($folders, $removingFolders);
        $explicit = array_diff_key($explicit, $removingFolders);
    }

    /** The tracks and folders that make up one item. */
    private static function contents(string $source, array $paths, array $folders): array
    {
        if (!isset($folders[$source])) {
            return [[$source => $paths[$source]], []];
        }
        $inside = static fn ($path): bool => str_starts_with((string) $path, $source . '/');
        return [
            array_filter($paths, $inside, ARRAY_FILTER_USE_KEY),
            array_filter($folders, static fn ($path): bool => (string) $path === $source || $inside($path), ARRAY_FILTER_USE_KEY),
        ];
    }

    private static function join(string $folder, string $name): string
    {
        return $folder === '' ? $name : $folder . '/' . $name;
    }

    private static function checkName(string $name): void
    {
        if ($name === '' || strlen($name) > 200 || preg_match('~[/\\\\\x00-\x1f]~', $name) || $name === '.' || $name === '..') {
            throw new InvalidArgumentException('Enter a valid folder name.');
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
