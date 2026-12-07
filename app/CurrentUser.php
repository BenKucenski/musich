<?php
declare(strict_types=1);

namespace Musich;

use QuickDRY\Utilities\DataFolder;

final class CurrentUser
{
    private const string COOKIE = 'musich_remember';

    public static function account(): ?UserAccount
    {
        if (!isset($_SESSION['email'])) {
            return self::remembered();
        }

        $account = UserAccount::Find($_SESSION['email']);
        if (!$account || !hash_equals($account->PasswordHash, $_SESSION['password_hash'] ?? '')) {
            $_SESSION = [];
            return null;
        }
        return $account;
    }

    public static function signIn(UserAccount $account, bool $remember = false): void
    {
        self::forget();
        self::start($account);
        if (!$remember) {
            return;
        }
        foreach (glob(DataFolder::Folder('remember') . '/*.json') ?: [] as $old) {
            if ((Settings::read($old)['expires'] ?? 0) < time()) {
                @unlink($old);
            }
        }
        $token = bin2hex(random_bytes(32));
        $expires = time() + Settings::player($account->Email)['login_days'] * 86400;
        Settings::save(self::file($token), [
            'email' => $account->Email,
            'password_hash' => $account->PasswordHash,
            'expires' => $expires,
        ]);
        self::cookie($token, $expires);
    }

    public static function isRemembered(): bool
    {
        return isset($_COOKIE[self::COOKIE]);
    }

    public static function signOut(): void
    {
        self::forget();
        $_SESSION = [];
        session_regenerate_id(true);
    }

    public static function landingPage(UserAccount $account): string
    {
        return $account->MustChangePassword ? '/change-password' : '/library';
    }

    private static function start(UserAccount $account): void
    {
        session_regenerate_id(true);
        $_SESSION = ['email' => $account->Email, 'password_hash' => $account->PasswordHash];
    }

    /** Starts a new session from the cookie. A password change ends every remembered sign-in. */
    private static function remembered(): ?UserAccount
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        if (!is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token)) {
            return null;
        }
        $saved = Settings::read(self::file($token));
        $account = $saved && $saved['expires'] > time() ? UserAccount::Find($saved['email']) : null;
        if (!$account || !hash_equals($account->PasswordHash, $saved['password_hash'])) {
            self::forget();
            return null;
        }
        self::start($account);
        return $account;
    }

    private static function forget(): void
    {
        $token = $_COOKIE[self::COOKIE] ?? null;
        if ($token === null) {
            return;
        }
        if (is_string($token) && is_file(self::file($token))) {
            @unlink(self::file($token));
        }
        unset($_COOKIE[self::COOKIE]);
        self::cookie('', 1);
    }

    /** Only a hash of the token is kept on the server. */
    private static function file(string $token): string
    {
        return DataFolder::File('remember/' . hash('sha256', $token) . '.json');
    }

    private static function cookie(string $value, int $expires): void
    {
        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => !empty($_SERVER['HTTPS']) && strcasecmp($_SERVER['HTTPS'], 'off') !== 0,
        ]);
    }
}
