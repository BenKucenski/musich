<?php
declare(strict_types=1);

namespace Musich;

use InvalidArgumentException;
use QuickDRY\API\Security;
use QuickDRY\Utilities\DataFolder;
use RuntimeException;
use SensitiveParameter;

/**
 * A user account, stored as one JSON file in DATA_FOLDER/users.
 * Accounts are created only from the command line (php tasks/create_user.php), which sets
 * "reset_password": the person must choose their own password when they first sign in. People
 * can change their password later on the web (ChangePassword()).
 */
final readonly class UserAccount
{
    public const int PASSWORD_MIN_LENGTH = 8;
    /** bcrypt silently ignores everything after 72 bytes */
    public const int PASSWORD_MAX_BYTES = 72;

    private const string FOLDER = 'users';

    private function __construct(
        public string $Email,
        public string $PasswordHash,
        public string $CreatedAt,
        /** true until the person has chosen a password of their own */
        public bool   $MustChangePassword = false
    )
    {
    }

    /** Email addresses are matched ignoring case and surrounding spaces */
    public static function NormalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** @return string|null what's wrong with it, or null when it's fine */
    public static function EmailProblem(string $email): ?string
    {
        return filter_var(self::NormalizeEmail($email), FILTER_VALIDATE_EMAIL) === false
            ? 'That is not a valid email address.'
            : null;
    }

    /** @return string|null what's wrong with it, or null when it's fine */
    public static function PasswordProblem(#[SensitiveParameter] string $password): ?string
    {
        if (mb_strlen($password) < self::PASSWORD_MIN_LENGTH) {
            return 'The password must be at least ' . self::PASSWORD_MIN_LENGTH . ' characters.';
        }
        if (strlen($password) > self::PASSWORD_MAX_BYTES) {
            return 'The password is too long (the limit is ' . self::PASSWORD_MAX_BYTES . ' bytes).';
        }
        if (str_contains($password, "\0")) {
            return 'The password contains a character that is not allowed.';
        }
        return null;
    }

    public static function Find(string $email): ?self
    {
        $file = self::FileFor($email);
        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string)file_get_contents($file), true);
        if (!is_array($data) || !isset($data['email'], $data['password_hash'], $data['created_at'])) {
            throw new RuntimeException('The account file is damaged: ' . $file);
        }

        // accounts made before the flag existed don't have it, and aren't made to change anything
        return new self($data['email'], $data['password_hash'], $data['created_at'], ($data['reset_password'] ?? false) === true);
    }

    /** The account whose email hashes to this (the name of its file and folders), or null */
    public static function FindByHash(string $hash): ?self
    {
        if (!preg_match('/^[0-9a-f]{64}\z/', $hash)) {
            return null;
        }
        $file = DataFolder::Folder(self::FOLDER) . '/' . $hash . '.json';
        $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        $account = is_array($data) && is_string($data['email'] ?? null) ? self::Find($data['email']) : null;

        return $account && hash('sha256', self::NormalizeEmail($account->Email)) === $hash ? $account : null;
    }

    /**
     * Never overwrites an existing account.
     *
     * @param bool $mustChangePassword the person has to choose a new password when they sign in
     *                                 (set by the command line tool, which makes the first one)
     * @throws InvalidArgumentException for a bad email or password
     * @throws RuntimeException when the account exists or can't be saved
     */
    public static function Create(string $email, #[SensitiveParameter] string $password, bool $mustChangePassword = false): self
    {
        if ($problem = self::EmailProblem($email) ?? self::PasswordProblem($password)) {
            throw new InvalidArgumentException($problem);
        }

        $account = new self(self::NormalizeEmail($email), Security::HashPassword($password), gmdate('c'), $mustChangePassword);
        $file = self::FileFor($account->Email);
        $lock = fopen(dirname($file) . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock the accounts folder.');
        }
        try {
            if (is_file($file)) {
                throw new RuntimeException('An account already exists for ' . $account->Email);
            }
            Settings::save($file, [
                'email' => $account->Email,
                'password_hash' => $account->PasswordHash,
                'created_at' => $account->CreatedAt,
                'reset_password' => $account->MustChangePassword,
            ]);
        } finally {
            fclose($lock);
        }

        return $account;
    }

    /**
     * The account for this email and password, or null. An unknown email takes about as long as
     * a wrong password, so timing doesn't show which addresses have accounts.
     */
    public static function Authenticate(string $email, #[SensitiveParameter] string $password): ?self
    {
        // no account can have such a password, and bcrypt would truncate or reject it
        if (strlen($password) > self::PASSWORD_MAX_BYTES || str_contains($password, "\0")) {
            return null;
        }

        $account = self::Find($email);
        if (!$account) {
            Security::HashPassword($password);
            return null;
        }

        return $account->CheckPassword($password) ? $account : null;
    }

    /**
     * Gives an existing account a new password and clears "reset_password". The new hash makes
     * every session that was signed in with the old password stop working (see CurrentUser).
     * The caller has already checked the old password.
     *
     * @throws InvalidArgumentException for a password that isn't allowed
     * @throws RuntimeException when there's no such account or it can't be saved
     */
    public static function ChangePassword(string $email, #[SensitiveParameter] string $newPassword, string $expectedHash): self
    {
        if ($problem = self::PasswordProblem($newPassword)) {
            throw new InvalidArgumentException($problem);
        }

        $file = self::FileFor($email);
        // one change at a time: a second request waits, then works from what the first one saved
        $lock = fopen(dirname($file) . '/.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock the accounts folder.');
        }
        try {
            $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
            if (!is_array($data) || !isset($data['email'], $data['password_hash'], $data['created_at'])) {
                throw new RuntimeException('There is no account to change: ' . self::NormalizeEmail($email));
            }

            if (!hash_equals($data['password_hash'], $expectedHash)) {
                throw new RuntimeException('The account changed. Sign in again.');
            }
            $data['password_hash'] = Security::HashPassword($newPassword);
            $data['reset_password'] = false;
            $data['password_changed_at'] = gmdate('c');
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

            // written aside and renamed, so a failure can't leave half an account file. A reader
            // holding the file open can make a rename fail for a moment, so it is retried.
            $temp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (@file_put_contents($temp, $json) !== strlen($json)) {
                @unlink($temp);
                throw new RuntimeException('Could not save the new password.');
            }
            for ($try = 0; !@rename($temp, $file); $try++) {
                if ($try >= 20) {
                    @unlink($temp);
                    throw new RuntimeException('Could not save the new password.');
                }
                usleep(50000);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return self::Find($email) ?? throw new RuntimeException('The account disappeared while saving.');
    }

    public function CheckPassword(#[SensitiveParameter] string $password): bool    {
        return Security::VerifyPassword($password, $this->PasswordHash);
    }

    /**
     * The file name is a hash of the email: an address can't escape the folder or contain
     * characters Windows doesn't allow in file names.
     */
    public static function FileFor(string $email): string
    {
        return DataFolder::Folder(self::FOLDER) . '/' . hash('sha256', self::NormalizeEmail($email)) . '.json';
    }
}
