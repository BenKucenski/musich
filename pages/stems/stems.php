<?php
declare(strict_types=1);

namespace pages\stems;

use Musich\CurrentUser;
use Musich\ImmichMusic;
use Musich\MusicPlayback;
use Musich\Page;
use Musich\Settings;
use Musich\Stems as Cache;
use Musich\VirtualFolders;
use QuickDRY\Utilities\DataFolder;

final class stems extends Page
{
    /** ?track=hash reports progress; &stem=name streams one saved stem. */
    public static function Get(): void
    {
        [$email, $hash] = self::track($_GET['track'] ?? null);
        $name = $_GET['stem'] ?? null;
        if ($name === null) {
            self::json(Cache::summary(Cache::state($email, $hash)));
        }
        $file = is_string($name) ? Cache::file($email, $hash, $name) : null;
        if (!$file) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: ' . $file[1]);
        header('Content-Length: ' . filesize($file[0]));
        readfile($file[0]);
        exit;
    }

    public static function Post(): void
    {
        [$email, $hash, $catalog] = self::track($_POST['track'] ?? null);
        set_time_limit(300);
        Cache::prune($email, Settings::player($email)['stem_days']);
        try {
            $state = Cache::advance($email, $hash, self::field('action') === 'start', static function () use ($email, $hash, $catalog): string {
                $settings = Settings::read(Settings::forUser($email));
                $remote = new ImmichMusic($settings['immich']['server'], $settings['immich']['api_key']);
                return MusicPlayback::audio($remote, $catalog['tracks'][$hash]['assetId'], $hash, DataFolder::File('identity.txt'));
            });
        } catch (\Throwable $e) {
            error_log('Musich stems: ' . $e->getMessage());
            http_response_code(502);
            self::json(['error' => str_starts_with($e->getMessage(), 'StemDeck') || str_contains($e->getMessage(), 'StemDeck')
                ? $e->getMessage() : 'Could not prepare the song for splitting.']);
        }
        self::json(Cache::summary($state));
    }

    /** The account, a track it owns, and its catalog. */
    private static function track(mixed $hash): array
    {
        $account = CurrentUser::account();
        if ($account->MustChangePassword || !Settings::player($account->Email)['stems_enabled']) {
            http_response_code(403);
            self::json(['error' => 'Stem splitting is turned off in Settings.']);
        }
        $catalog = VirtualFolders::catalog($account->Email);
        if (!is_string($hash) || !preg_match('/\A[0-9a-f]{64}\z/', $hash) || !in_array($hash, $catalog['paths'] ?? [], true)) {
            http_response_code(404);
            self::json(['error' => 'That song is not in your library.']);
        }
        // Splitting is slow; don't hold up other requests while it runs.
        session_write_close();
        return [$account->Email, $hash, $catalog];
    }

    private static function json(array $data): never
    {
        header('Content-Type: application/json');
        echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        exit;
    }
}
