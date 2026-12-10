<?php
declare(strict_types=1);

namespace pages\library;

use InvalidArgumentException;
use Musich\CurrentUser;
use Musich\LibraryCatalog;
use Musich\Page;
use Musich\Settings;
use Musich\VirtualFolders;
use Musich\Visuals;

final class library extends Page
{
    public static array $Data = [];
    public static string $Account = '';
    public static array $Player = [];
    public static array $Presets = [];
    public static array $Visuals = [];

    public static function Init(): void
    {
        parent::Init();
        if (CurrentUser::account()->MustChangePassword) {
            self::redirect('/change-password');
        }
        self::setMetaTitle('Music library');
    }

    public static function Get(): void
    {
        $email = CurrentUser::account()->Email;
        self::$Account = hash('sha256', $email);
        LibraryCatalog::upgrade($email);
        self::$Data = self::data($email);
        self::$Player = Settings::player($email);
        self::$Presets = Settings::read(Settings::forUser($email))['presets'] ?? [];
        self::$Visuals = Visuals::all($email);
    }

    /** Changes come from library.js, which stays on the page so the music keeps playing. */
    public static function Post(): void
    {
        $email = CurrentUser::account()->Email;
        $response = [];
        try {
            $items = $_POST['items'] ?? [];
            VirtualFolders::edit($email, self::field('action'), is_array($items) ? array_values($items) : [],
                self::field('destination'), trim(self::field('name')));
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            $response['error'] = $e->getMessage();
        }
        $response['library'] = self::data($email);
        header('Content-Type: application/json');
        echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        exit;
    }

    private static function data(string $email): array
    {
        $catalog = VirtualFolders::catalog($email);
        if (!$catalog) {
            return [];
        }
        return [
            'folders' => array_map('strval', array_keys(VirtualFolders::folders($catalog))),
            'tracks' => VirtualFolders::tracks($catalog),
            'playlists' => (object) ($catalog['playlists'] ?? []),
            'places' => (object) LibraryCatalog::places($email),
        ];
    }
}
