<?php
declare(strict_types=1);

namespace Musich;

use QuickDRY\Utilities\DataFolder;
use RuntimeException;

/**
 * Which visualization each of an account's songs uses: ['mode' => ..., 'saved' => bool].
 * A saved one was chosen on purpose; the others only note what was last used for the song.
 */
final class Visuals
{
    public const MODES = ['bars', 'scope', 'tunnel', 'starburst', 'starfield', 'hippy', 'stems', 'lava'];

    public static function all(string $email): array
    {
        return Settings::read(self::file($email));
    }

    /** An empty mode forgets the songs' choice. A note never replaces a saved choice. */
    public static function set(string $email, array $hashes, string $mode, bool $saved): array
    {
        $file = self::file($email);
        $lock = fopen($file . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock visualizations.');
        }
        $visuals = Settings::read($file);
        foreach ($hashes as $hash) {
            if ($mode === '') {
                unset($visuals[$hash]);
            } elseif ($saved || empty($visuals[$hash]['saved'])) {
                $visuals[$hash] = ['mode' => $mode, 'saved' => $saved];
            }
        }
        Settings::save($file, $visuals);
        fclose($lock);
        return $visuals;
    }

    private static function file(string $email): string
    {
        return DataFolder::File('visuals/' . hash('sha256', UserAccount::NormalizeEmail($email)) . '.json');
    }
}
