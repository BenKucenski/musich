<?php
declare(strict_types=1);

use Musich\ImmichMusic;
use Musich\MusicLibrary;
use Musich\Settings;
use Musich\UserAccount;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc < 3 || $argc > 4 || ($argc === 4 && $argv[3] !== '--dry-run')) {
    fwrite(STDERR, "Usage: php tasks/import_music.php EMAIL SOURCE_FOLDER [--dry-run]\n");
    exit(1);
}

try {
    require __DIR__ . '/../app/bootstrap.php';
    require __DIR__ . '/../app/MusicPackage.php';
    require __DIR__ . '/../app/ImmichMusic.php';
    require __DIR__ . '/../app/MusicLibrary.php';
    require __DIR__ . '/../app/VirtualFolders.php';
    require __DIR__ . '/../app/LibraryLayout.php';
    require __DIR__ . '/../app/LibraryCatalog.php';

    $account = UserAccount::Find($argv[1]);
    if (!$account || $account->MustChangePassword) {
        throw new RuntimeException('Sign in and finish Musich account setup first.');
    }
    $source = realpath($argv[2]);
    if ($source === false || !is_dir($source)) {
        throw new RuntimeException('Choose an existing source folder.');
    }
    $source = rtrim(str_replace('\\', '/', $source), '/');
    if ($source === '' || str_ends_with($source, ':')) {
        throw new RuntimeException('Choose a music folder below the filesystem root.');
    }
    $files = MusicLibrary::scan($source);
    $paths = MusicLibrary::hashes($files);
    printf("%d MP3 paths, %d unique hashes.\n", count($paths), count(array_unique($paths)));
    if ($argc === 4) {
        exit;
    }
    if (!$paths && $files) {
        echo "All MP3s exceeded 32 MB. The existing catalog was kept.\n";
        exit;
    }
    if (!$paths) {
        throw new RuntimeException('No MP3 files found. The existing catalog was kept.');
    }

    $settings = Settings::read(Settings::forUser($account->Email));
    $recipient = $settings['age_recipient'] ?? '';
    if ($recipient === '' || !Settings::validRecipient($recipient)) {
        throw new RuntimeException('Save an encryption recipient in Musich settings first.');
    }
    $server = $settings['immich']['server'] ?? '';
    $remote = new ImmichMusic($server, $settings['immich']['api_key'] ?? '');
    MusicLibrary::import(MusicLibrary::catalog($account->Email), $source, $files, $paths, $server, $remote, $recipient);
    echo "Updated the virtual library.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
