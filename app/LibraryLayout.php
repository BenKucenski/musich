<?php
declare(strict_types=1);

namespace Musich;

/**
 * The default folders songs are filed into: "By Artist and Album" (Artist/Album/NN Title.mp3) and "Imported"
 * (the folders the songs were in on disk when they were imported). Folder names match without regard to case,
 * and the spelling seen first is kept: when "Gaga" is already there, a song tagged "GaGa" goes into "Gaga".
 * The Windows app files songs the same way.
 */
final class LibraryLayout
{
    public const string BY_ARTIST = 'By Artist and Album';
    public const string IMPORTED = 'Imported';

    /** @var array<string, string> lowercase folder path => folder path as spelled */
    private array $folders = [];
    /** @var array<string, string> lowercase song path => hash */
    private array $songs = [];

    /** @param array<string, string> $paths path => hash */
    private function __construct(private array $paths, private array $explicit)
    {
        foreach (VirtualFolders::folders(['paths' => $paths, 'folders' => array_keys($explicit)]) as $folder => $_) {
            $this->folders[mb_strtolower((string) $folder)] ??= (string) $folder;
        }
        foreach ($paths as $path => $hash) {
            $this->songs[mb_strtolower((string) $path)] ??= $hash;
        }
    }

    /**
     * Files songs that are in no folder yet into the default folders, in the order given, so that order decides
     * which spelling of a name wins. Songs already somewhere in the library are left where they are.
     *
     * @param array<string, string> $paths the library: path => hash
     * @param list<string> $folders folders kept even when empty
     * @param array<string, array> $tracks hash => catalog track (with metadata)
     * @param array<string, list<string>> $sources hash => the song's paths on disk when imported
     * @param bool $byArtistOnly file only into By Artist and Album (used when older folders move into Imported)
     * @return array{0: array<string, string>, 1: list<string>} the new paths and folders
     */
    public static function fill(array $paths, array $folders, array $tracks, array $sources, bool $byArtistOnly = false): array
    {
        $layout = new self($paths, array_fill_keys($folders, true));
        $filed = $byArtistOnly ? [] : array_flip(array_values($paths));
        $layout->folder(self::BY_ARTIST);
        $layout->folder(self::IMPORTED);
        foreach ($tracks as $hash => $track) {
            $hash = (string) $hash;
            if (isset($filed[$hash])) {
                continue;
            }
            $layout->add(self::byArtistPath($hash, $track['metadata'] ?? []), $hash);
            if (!$byArtistOnly) {
                foreach ($sources[$hash] ?? [] as $source) {
                    $layout->add(self::IMPORTED . '/' . $source, $hash);
                }
            }
        }
        return [$layout->paths, array_map('strval', array_keys($layout->explicit))];
    }

    /** Moves a whole library (from before the default folders) into Imported, keeping every edit made to it. */
    public static function intoImported(array $paths, array $folders): array
    {
        $moved = [];
        foreach ($paths as $path => $hash) {
            $moved[self::IMPORTED . '/' . $path] = $hash;
        }
        return [$moved, array_map(static fn ($folder) => self::IMPORTED . '/' . $folder, $folders)];
    }

    /** @param array<string, list<string>> ...$lists hash => paths; the spelling seen first is kept */
    public static function mergeSources(array ...$lists): array
    {
        $merged = [];
        foreach ($lists as $list) {
            foreach ($list as $hash => $paths) {
                foreach ($paths as $path) {
                    $path = self::cleanPath((string) $path);
                    if ($path === null) {
                        continue;
                    }
                    $known = array_map('mb_strtolower', $merged[$hash] ?? []);
                    if (!in_array(mb_strtolower($path), $known, true)) {
                        $merged[(string) $hash][] = $path;
                    }
                }
            }
        }
        return $merged;
    }

    /** @param array<string, string> $paths path => hash */
    public static function sourcesOf(array $paths): array
    {
        $sources = [];
        foreach ($paths as $path => $hash) {
            $sources[$hash][] = (string) $path;
        }
        return $sources;
    }

    /** The paths in an Immich asset description written by the importer; empty if there are none. */
    public static function parseDescription(?string $description): array
    {
        $lines = explode("\n", str_replace("\r", '', (string) $description));
        if (trim($lines[0]) !== ImmichMusic::PATHS_MARKER) {
            return [];
        }
        return array_values(array_filter(array_map(self::cleanPath(...), array_slice($lines, 1))));
    }

    public static function byArtistPath(string $hash, array $meta): string
    {
        $number = (int) ($meta['tags']['track'] ?? 0);
        $title = self::safe((string) ($meta['title'] ?? ''), substr($hash, 0, 8));
        return implode('/', [
            self::BY_ARTIST,
            self::safe((string) ($meta['artist'] ?? ''), 'Unknown artist'),
            self::safe((string) ($meta['album'] ?? ''), 'Unknown album'),
            ($number > 0 ? sprintf('%02d ', $number) : '') . $title . '.mp3',
        ]);
    }

    /** A name that is fine as one folder or file name. */
    public static function safe(string $text, string $fallback): string
    {
        $cleaned = trim(rtrim(trim((string) preg_replace('~[/\\\\:*?"<>|\x00-\x1f]~u', '_', $text)), '.'));
        if (mb_strlen($cleaned) > 120) {
            $cleaned = trim(mb_substr($cleaned, 0, 120));
        }
        return $cleaned === '' ? $fallback : $cleaned;
    }

    /** The default folders go first at the top of the library; everything else follows by name. */
    public static function rank(string $path): int
    {
        return match ($path) {
            self::BY_ARTIST => 0,
            self::IMPORTED => 1,
            default => 2,
        };
    }

    private static function cleanPath(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            $part = trim($part);
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return null;
            }
            $parts[] = self::safe($part, '_');
        }
        return $parts ? implode('/', $parts) : null;
    }

    /** The folder with this path, spelled as it was first seen; made if it is new. */
    private function folder(string $path): string
    {
        $key = mb_strtolower($path);
        if (isset($this->folders[$key])) {
            return $this->folders[$key];
        }
        $parent = VirtualFolders::parent($path);
        $name = VirtualFolders::name($path);
        $base = $parent === '' ? '' : $this->folder($parent) . '/';
        $actual = $base . $name;
        // A song already using this name means the folder needs another one.
        for ($n = 2; isset($this->songs[mb_strtolower($actual)]); $n++) {
            $actual = $base . "$name ($n)";
        }
        $this->folders[$key] = $actual;
        $this->folders[mb_strtolower($actual)] ??= $actual;
        $this->explicit[$actual] = true;
        return $actual;
    }

    private function add(string $path, string $hash): void
    {
        $folder = $this->folder(VirtualFolders::parent($path));
        $name = VirtualFolders::name($path);
        $dot = strrpos($name, '.');
        [$stem, $extension] = $dot > 0 ? [substr($name, 0, $dot), substr($name, $dot)] : [$name, ''];
        $target = $folder . '/' . $name;
        for ($n = 2; ; $n++) {
            $key = mb_strtolower($target);
            if (($this->songs[$key] ?? null) === $hash) {
                return;   // already here
            }
            if (!isset($this->songs[$key]) && !isset($this->folders[$key])) {
                break;
            }
            $target = $folder . '/' . "$stem ($n)$extension";
        }
        $this->songs[mb_strtolower($target)] = $hash;
        $this->paths[$target] = $hash;
    }
}
