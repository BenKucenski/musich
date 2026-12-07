<?php
declare(strict_types=1);

namespace pages\home;

use Musich\CurrentUser;
use Musich\Page;
use Musich\UserAccount;
use QuickDRY\Utilities\RateLimit;

final class home extends Page
{
    public static function Init(): void
    {
        parent::Init();
        self::setMetaTitle('Sign in');
        if ($account = CurrentUser::account()) {
            self::redirect(CurrentUser::landingPage($account));
        }
    }

    public static function Post(): void
    {
        $email = UserAccount::NormalizeEmail(self::field('email'));
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        if (RateLimit::TooMany('login-ip', $ip, 25, 900) || RateLimit::TooMany('login-email', $email, 10, 900)) {
            self::$Error = RateLimit::MESSAGE;
            return;
        }
        RateLimit::Hit('login-ip', $ip, 900);
        RateLimit::Hit('login-email', $email, 900);
        $account = UserAccount::Authenticate($email, self::field('password'));
        if (!$account) {
            self::$Error = 'Email or password is incorrect.';
            return;
        }
        RateLimit::Clear('login-email', $email);
        CurrentUser::signIn($account, self::field('remember') === '1');
        self::redirect(CurrentUser::landingPage($account));
    }
}
