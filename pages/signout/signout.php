<?php
declare(strict_types=1);

namespace pages\signout;

use Musich\CurrentUser;
use Musich\Page;

final class signout extends Page
{
    public static function Get(): void
    {
        self::redirect('/');
    }

    public static function Post(): void
    {
        CurrentUser::signOut();
        self::redirect('/');
    }
}
