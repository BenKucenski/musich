<?php
declare(strict_types=1);

namespace Musich;

use QuickDRY\Web\BasePage;

abstract class Page extends BasePage
{
    public static function Init(): void
    {
        parent::Init();
        unset($_REQUEST['export']);
        self::setMasterPage('layout.php');
    }

    protected static function field(string $name): string
    {
        return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    }

    protected static function redirect(string $path): never
    {
        header('Location: ' . $path, true, 303);
        exit;
    }
}
