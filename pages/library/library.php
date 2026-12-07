<?php
declare(strict_types=1);

namespace pages\library;

use InvalidArgumentException;
use Musich\CurrentUser;
use Musich\Page;
use Musich\VirtualFolders;

final class library extends Page
{
    public static string $Folder = '';
    public static array $Folders = [];
    public static array $Tracks = [];
    public static bool $Imported = false;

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
        $catalog = VirtualFolders::catalog(CurrentUser::account()->Email);
        if (!$catalog) {
            return;
        }
        self::$Imported = true;
        self::$Folders = VirtualFolders::folders($catalog);
        self::$Folder = is_string($_GET['folder'] ?? null) ? $_GET['folder'] : '';
        if (!isset(self::$Folders[self::$Folder])) {
            http_response_code(404);
            self::$Error = 'Folder not found.';
            self::$Folder = '';
        }
        self::$Tracks = VirtualFolders::tracks($catalog, self::$Folder);
    }

    public static function Post(): void
    {
        try {
            $action = self::field('action');
            VirtualFolders::edit(CurrentUser::account()->Email, $action, self::field('source'), self::field('destination'), trim(self::field('name')));
            $_SESSION['notice'] = match ($action) {
                'create' => 'Folder created.',
                'move' => 'Item moved.',
                default => 'Item copied.',
            };
            self::redirect('/library?folder=' . rawurlencode(self::field('destination')));
        } catch (InvalidArgumentException $e) {
            self::$Error = $e->getMessage();
            self::Get();
        }
    }
}
