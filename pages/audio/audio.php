<?php
declare(strict_types=1);

namespace pages\audio;

use Musich\CurrentUser;
use Musich\ImmichMusic;
use Musich\MusicPlayback;
use Musich\Page;
use Musich\Settings;
use Musich\VirtualFolders;
use QuickDRY\Utilities\DataFolder;

final class audio extends Page
{
    public static function Get(): void
    {
        $account = CurrentUser::account();
        if ($account->MustChangePassword) {
            http_response_code(403);
            exit;
        }
        $hash = $_GET['track'] ?? null;
        $catalog = VirtualFolders::catalog($account->Email);
        if (!is_string($hash) || !preg_match('/\A[0-9a-f]{64}\z/', $hash) || !in_array($hash, $catalog['paths'] ?? [], true)) {
            http_response_code(404);
            exit;
        }
        $asset = $catalog['tracks'][$hash]['assetId'];
        unset($catalog);
        $settings = Settings::read(Settings::forUser($account->Email));
        $identity = DataFolder::File('identity.txt');
        session_write_close();
        if (!is_readable($identity)) {
            http_response_code(503);
            exit('The Musich server cannot read its playback identity.');
        }
        try {
            $remote = new ImmichMusic($settings['immich']['server'], $settings['immich']['api_key']);
            $audio = MusicPlayback::audio($remote, $asset, $hash, $identity);
        } catch (\Throwable $e) {
            error_log('Musich playback: ' . $e->getMessage());
            http_response_code(503);
            exit('Could not prepare the track. Check the server playback setup and try again.');
        }
        header('Content-Type: audio/mpeg');
        header('Content-Length: ' . strlen($audio));
        if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
            echo $audio;
        }
        exit;
    }

    public static function Post(): void
    {
        header('Allow: GET, HEAD');
        http_response_code(405);
        exit;
    }
}
