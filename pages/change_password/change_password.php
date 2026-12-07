<?php
declare(strict_types=1);

namespace pages\change_password;

use Musich\CurrentUser;
use Musich\Page;
use Musich\UserAccount;

final class change_password extends Page
{
    public static function Init(): void
    {
        parent::Init();
        self::setMetaTitle('Choose your password');
    }

    public static function Post(): void
    {
        $account = CurrentUser::account();
        $password = self::field('password');
        if ($password !== self::field('confirm') || $account->CheckPassword($password)) {
            self::$Error = 'Enter a different password and confirm it.';
            return;
        }
        try {
            $updated = UserAccount::ChangePassword($account->Email, $password, $account->PasswordHash);
        } catch (\InvalidArgumentException $e) {
            self::$Error = $e->getMessage();
            return;
        }
        CurrentUser::signIn($updated, CurrentUser::isRemembered());
        self::redirect('/settings');
    }
}
