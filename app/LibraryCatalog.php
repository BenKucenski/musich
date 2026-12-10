<?php
declare(strict_types=1);

namespace Musich;

use InvalidArgumentException;
use QuickDRY\Utilities\DataFolder;
use RuntimeException;

/**
 * Keeps an account's catalog (catalog.json) up to date: the songs, where each was on disk when imported
 * ("sources"), and the folders the library shows. New songs are filed into the default folders
 * (LibraryLayout); folders made, moved or renamed by hand are never touched, except by a reset.
 */
final class LibraryCatalog
{
    /** Catalogs from before the default folders kept the imported folders at the top of the library. */
    public const int LAYOUT = 2;

    /**
     * The catalog after adding songs.
     *
     * @param array $previous the catalog as it is (empty if there is none)
     * @param array{source?: string, server: string, owner: string, albumId: string} $base
     * @param array<string, array> $tracks hash => track to add or refresh
     * @param array<string, list<string>> $sources hash => paths on disk
     * @param bool $reset start the folders again from the default folders; playlists are forgotten
     * @param array<string, true>|null $keep when set, only these songs stay in the library (the rest left Immich)
     */
    public static function update(array $previous, array $base, array $tracks, array $sources, bool $reset = false, ?array $keep = null): array
    {
        if (($previous['server'] ?? null) !== $base['server'] || ($previous['owner'] ?? null) !== $base['owner']) {
            $previous = [];
        }
        $allTracks = array_replace($previous['tracks'] ?? [], $tracks);
        if ($keep !== null) {
            $allTracks = array_intersect_key($allTracks, $keep);
        }
        $oldLayout = $previous && ($previous['layout'] ?? 1) < self::LAYOUT;
        $sources = LibraryLayout::mergeSources(
            $previous['sources'] ?? ($oldLayout ? LibraryLayout::sourcesOf($previous['sourcePaths'] ?? $previous['paths'] ?? []) : []),
            $sources,
        );

        $paths = $reset ? [] : array_filter($previous['paths'] ?? [], static fn ($hash) => isset($allTracks[$hash]));
        $folders = $reset ? [] : ($previous['folders'] ?? []);
        $playlists = $reset ? [] : ($previous['playlists'] ?? []);
        if ($oldLayout && !$reset && $paths) {
            // The library people already had moves into Imported, with their changes, and gains By Artist and Album.
            [$paths, $folders] = LibraryLayout::intoImported($paths, $folders);
            [$paths, $folders] = LibraryLayout::fill($paths, $folders,
                array_intersect_key($allTracks, array_flip(array_values($paths))), $sources, true);
        }
        [$paths, $folders] = LibraryLayout::fill($paths, $folders, $allTracks, $sources);

        $known = VirtualFolders::folders(['paths' => $paths, 'folders' => $folders]);
        return [
            'version' => 1,
            'layout' => self::LAYOUT,
            'source' => $base['source'] ?? ($previous['source'] ?? ''),
            'server' => $base['server'],
            'owner' => $base['owner'],
            'albumId' => $base['albumId'],
            'tracks' => $allTracks,
            'sources' => $sources,
            'paths' => $paths,
            'folders' => $folders,
            'playlists' => array_filter($playlists, static fn ($folder) => isset($known[$folder]), ARRAY_FILTER_USE_KEY),
        ];
    }

    /**
     * Update from Musich: adds every song imported for this Immich account that the library is missing, with
     * the folders recorded for it in Immich. With $reset, the folders and playlists start again from the defaults.
     *
     * @return string what happened, for the person
     */
    public static function refresh(string $email, bool $reset): string
    {
        $file = MusicLibrary::catalog($email);
        $base = dirname($file);
        if (!is_dir($base) && !mkdir($base, 0700, true) && !is_dir($base)) {
            throw new RuntimeException('Could not create the library folder.');
        }
        $lock = fopen($base . '/.import.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new InvalidArgumentException('The library is busy importing. Try again when the import finishes.');
        }
        try {
            $settings = Settings::read(Settings::forUser($email));
            $server = $settings['immich']['server'] ?? '';
            if ($server === '') {
                throw new InvalidArgumentException('Connect Immich first.');
            }
            $remote = new ImmichMusic($server, $settings['immich']['api_key'] ?? '');
            $owner = $remote->owner();
            $previous = Settings::read($file);
            $same = ($previous['server'] ?? null) === $server && ($previous['owner'] ?? null) === $owner;
            $album = $same && is_string($previous['albumId'] ?? null) ? $previous['albumId'] : $remote->album($owner);

            // Every song imported for this account, from the importer's journal.
            $journal = [];
            foreach (glob($base . '/' . hash('sha256', $server . '/' . $owner) . '/*.json') ?: [] as $record) {
                $data = Settings::read($record);
                $hash = basename($record, '.json');
                if (preg_match('/\A[0-9a-f]{64}\z/', $hash) && is_string($data['assetId'] ?? null) && is_array($data['metadata'] ?? null)) {
                    $journal[$hash] = ['assetId' => $data['assetId'], 'metadata' => $data['metadata']];
                }
            }

            // What is in the Music album now, and the folders the importer recorded for each song.
            $assets = $remote->albumAssets($album);
            $tracks = $sources = $keep = [];
            foreach (array_replace($same ? $previous['tracks'] ?? [] : [], $journal) as $hash => $track) {
                $asset = $track['assetId'] ?? null;
                if (!is_string($asset) || !array_key_exists($asset, $assets)) {
                    continue;
                }
                $tracks[$hash] = $track;
                $keep[$hash] = true;
                $sources[$hash] = LibraryLayout::parseDescription($assets[$asset]);
            }

            $catalog = self::update($same ? $previous : [], [
                'server' => $server, 'owner' => $owner, 'albumId' => $album,
            ], $tracks, array_filter($sources), $reset, $keep);
            Settings::save($file, $catalog);
            if ($reset && is_file(self::placesFile($email))) {
                @unlink(self::placesFile($email));
            }
            $before = $same && !$reset ? count(array_unique($previous['paths'] ?? [])) : 0;
            $now = count(array_unique($catalog['paths']));
            return $reset
                ? "Folders reset: $now songs filed into By Artist and Album and Imported."
                : ($now > $before ? 'Updated: ' . ($now - $before) . " new songs, $now in all." : "Up to date: $now songs.");
        } finally {
            fclose($lock);
        }
    }

    /**
     * A catalog from before the default folders gets them the first time the library opens: the folders it had
     * move into Imported, with any changes, and every song is added to By Artist and Album. Nothing is fetched.
     */
    public static function upgrade(string $email): void
    {
        $file = MusicLibrary::catalog($email);
        $catalog = VirtualFolders::catalog($email);
        if (!$catalog || ($catalog['layout'] ?? 1) >= self::LAYOUT) {
            return;
        }
        $lock = fopen(dirname($file) . '/.import.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return;   // an import is running, and will upgrade it itself
        }
        try {
            $catalog = Settings::read($file);
            if (($catalog['layout'] ?? 1) < self::LAYOUT) {
                Settings::save($file, self::update($catalog, $catalog, [], []));
            }
        } finally {
            fclose($lock);
        }
    }

    /** Where an account's saved playlist places are kept. */
    public static function placesFile(string $email): string
    {
        return DataFolder::File('libraries/' . hash('sha256', $email) . '/places.json');
    }

    /** @return array<string, array> playlist id => where it was left */
    public static function places(string $email): array
    {
        return Settings::read(self::placesFile($email));
    }

    /**
     * Remembers where a playlist was left, or forgets it (null): the order, the song and the time, with song paths
     * relative to the playlist's folder so the place survives the folder being renamed or moved.
     */
    public static function savePlace(string $email, string $id, ?array $place): void
    {
        $catalog = VirtualFolders::catalog($email);
        if (!in_array($id, $catalog['playlists'] ?? [], true)) {
            throw new InvalidArgumentException('That playlist is no longer in the library.');
        }
        if ($place !== null) {
            $paths = $place['paths'] ?? null;
            if (!is_array($paths) || count($paths) > 50000 || array_filter($paths, static fn ($path) => !is_string($path) || strlen($path) > 4096)
                || !is_string($place['current'] ?? null) || !is_numeric($place['time'] ?? null)) {
                throw new InvalidArgumentException('That place could not be saved.');
            }
            $place = [
                'paths' => array_values($paths),
                'current' => $place['current'],
                'time' => max(0.0, (float) $place['time']),
                'shuffle' => ($place['shuffle'] ?? false) === true,
                'savedAt' => is_int($place['savedAt'] ?? null) ? $place['savedAt'] : (int) (microtime(true) * 1000),
            ];
        }
        $file = self::placesFile($email);
        $lock = fopen($file . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock playlist places.');
        }
        try {
            $places = array_intersect_key(Settings::read($file), array_flip($catalog['playlists']));
            // Two devices playing the same playlist: the newer place wins.
            if ($place === null) {
                unset($places[$id]);
            } elseif (($places[$id]['savedAt'] ?? 0) <= $place['savedAt']) {
                $places[$id] = $place;
            }
            Settings::save($file, $places);
        } finally {
            fclose($lock);
        }
    }
}
