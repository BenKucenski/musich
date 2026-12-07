<?php
declare(strict_types=1);

namespace pages\album;

use Musich\CurrentUser;
use Musich\Page;
use Musich\VirtualFolders;

final class album extends Page
{
    public static string $Folder = '';
    public static string $Account = '';
    public static array $Tracks = [];
    public static bool $Found = false;

    public static function Init(): void
    {
        parent::Init();
        if (CurrentUser::account()->MustChangePassword) {
            self::redirect('/change-password');
        }
        self::setMetaTitle('Album');
    }

    public static function Get(): void
    {
        $account = CurrentUser::account();
        $catalog = VirtualFolders::catalog($account->Email);
        self::$Folder = is_string($_GET['folder'] ?? null) ? $_GET['folder'] : '';
        if (!$catalog || !isset(VirtualFolders::folders($catalog)[self::$Folder])) {
            http_response_code(404);
            self::$Error = 'Folder not found.';
            return;
        }

        self::$Found = true;
        self::$Account = hash('sha256', $account->Email);
        self::$Tracks = VirtualFolders::tracks($catalog, self::$Folder);
        uasort(self::$Tracks, static function (array $a, array $b): int {
            $discA = max(1, (int) ($a['tags']['disc'] ?? 1));
            $discB = max(1, (int) ($b['tags']['disc'] ?? 1));
            $trackA = (int) ($a['tags']['track'] ?? 0) ?: PHP_INT_MAX;
            $trackB = (int) ($b['tags']['track'] ?? 0) ?: PHP_INT_MAX;
            return [$discA, $trackA] <=> [$discB, $trackB];
        });
        self::setMetaTitle(self::$Folder === '' ? 'Music' : VirtualFolders::name(self::$Folder));
    }
}
