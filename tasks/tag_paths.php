<?php
declare(strict_types=1);

use Musich\ImmichMusic;
use Musich\MusicLibrary;
use Musich\Settings;
use Musich\UserAccount;

/*
 * Writes each song's folder paths into its Immich asset description ("musich-paths" then one path per line),
 * so the Windows player can rebuild your folders from Immich. New imports do this by themselves; run this once
 * for songs imported before that. Safe to run again: songs already written are skipped.
 * The Immich API key needs the asset.update permission.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc < 2 || $argc > 3 || ($argc === 3 && $argv[2] !== '--dry-run')) {
    fwrite(STDERR, "Usage: php tasks/tag_paths.php EMAIL [--dry-run]\n");
    exit(1);
}

try {
    require __DIR__ . '/../app/bootstrap.php';
    require __DIR__ . '/../app/MusicPackage.php';
    require __DIR__ . '/../app/ImmichMusic.php';
    require __DIR__ . '/../app/MusicLibrary.php';
    require __DIR__ . '/../app/VirtualFolders.php';

    $account = UserAccount::Find($argv[1]);
    if (!$account || $account->MustChangePassword) {
        throw new RuntimeException('Sign in and finish Musich account setup first.');
    }
    $file = MusicLibrary::catalog($account->Email);
    $catalog = Settings::read($file);
    if (!$catalog || empty($catalog['paths']) || empty($catalog['tracks'])) {
        throw new RuntimeException('This account has no imported music yet.');
    }
    $settings = Settings::read(Settings::forUser($account->Email));
    $server = $settings['immich']['server'] ?? '';
    if (($catalog['server'] ?? null) !== $server) {
        throw new RuntimeException('The catalog was imported from a different Immich server than the one in Settings.');
    }
    $songs = count(array_unique($catalog['paths']));
    printf("%d paths for %d songs.\n", count($catalog['paths']), $songs);
    if ($argc === 3) {
        exit;
    }
    $remote = new ImmichMusic($server, $settings['immich']['api_key'] ?? '');
    $scope = dirname($file) . '/' . hash('sha256', $server . '/' . ($catalog['owner'] ?? ''));
    $written = MusicLibrary::describeAll($remote, is_dir($scope) ? $scope : null, $catalog['tracks'], $catalog['paths']);
    printf("Wrote the paths of %d songs to Immich (%d were already up to date).\n", $written, $songs - $written);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
