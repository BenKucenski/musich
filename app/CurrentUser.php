<?php
declare(strict_types=1);

namespace Musich;

final class CurrentUser
{
    public static function account(): ?UserAccount
    {
        if (!isset($_SESSION['email'])) {
            return null;
        }

        $account = UserAccount::Find($_SESSION['email']);
        if (!$account || !hash_equals($account->PasswordHash, $_SESSION['password_hash'] ?? '')) {
            $_SESSION = [];
            return null;
        }
        return $account;
    }

    public static function signIn(UserAccount $account): void
    {
        session_regenerate_id(true);
        $_SESSION = ['email' => $account->Email, 'password_hash' => $account->PasswordHash];
    }

    public static function signOut(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    public static function landingPage(UserAccount $account): string
    {
        return $account->MustChangePassword ? '/change-password' : '/settings';
    }
}
