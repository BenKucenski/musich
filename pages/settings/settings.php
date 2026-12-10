<?php
declare(strict_types=1);

namespace pages\settings;

use InvalidArgumentException;
use Musich\CurrentUser;
use Musich\LibraryCatalog;
use Musich\Page;
use Musich\Settings as UserSettings;
use Musich\StemDeck;
use Musich\Stems;
use RuntimeException;

final class settings extends Page
{
    private static string $file;
    public static array $Settings = [];
    public static array $Servers = [];
    public static array $Player = [];
    public static string $StemDeck = '';
    public static int $StemBytes = 0;

    public static function Init(): void
    {
        parent::Init();
        $account = CurrentUser::account();
        if ($account->MustChangePassword) {
            self::redirect('/change-password');
        }
        self::setMetaTitle('Settings');
        self::$file = UserSettings::forUser($account->Email);
        self::$Settings = UserSettings::read(self::$file);
        self::$Servers = UserSettings::serverOptions();
        self::$Player = UserSettings::player($account->Email);
        self::$StemDeck = StemDeck::url();
        self::$StemBytes = Stems::bytes($account->Email);
    }

    public static function Post(): void
    {
        $action = self::field('action');
        if (!in_array($action, ['immich', 'test', 'disconnect', 'encryption', 'player', 'stems', 'clear_stems', 'update_library', 'reset_library'], true)) {
            http_response_code(403);
            self::$Error = 'This action is unavailable.';
            return;
        }
        if ($action === 'update_library' || $action === 'reset_library') {
            self::library($action === 'reset_library');
            return;
        }
        $file = self::$file;
        try {
            $lock = fopen($file . '.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX)) {
                throw new RuntimeException('Could not lock settings.');
            }
            try {
                $settings = UserSettings::read($file);
                if ($action === 'disconnect') {
                    unset($settings['immich']);
                    $notice = 'Immich settings cleared.';
                } elseif ($action === 'player') {
                    // Browsers drop cookies after 400 days.
                    $settings['login_days'] = self::days('login_days', 400);
                    $settings['keep_days'] = self::days('keep_days', 3650);
                    $settings['keep_played'] = self::field('keep_played') === '1';
                    $notice = 'Player options saved.';
                } elseif ($action === 'stems') {
                    $settings['stems_enabled'] = self::field('stems_enabled') === '1';
                    $settings['stem_days'] = self::days('stem_days', 3650);
                    $notice = 'Stem options saved.';
                } elseif ($action === 'clear_stems') {
                    Stems::prune(CurrentUser::account()->Email, null);
                    $notice = 'Cached stems deleted.';
                } elseif ($action === 'encryption') {
                    $recipient = trim(self::field('recipient'));
                    if ($recipient !== '' && !UserSettings::validRecipient($recipient)) {
                        throw new InvalidArgumentException('Enter an age or SSH public recipient.');
                    }
                    $settings['age_recipient'] = $recipient;
                    $notice = $recipient === '' ? 'Encryption recipient cleared.' : 'Encryption recipient saved.';
                } else {
                    $server = self::field('server');
                    $key = trim(self::field('api_key'));
                    if ($key === '' && $server === ($settings['immich']['server'] ?? null)) {
                        $key = $settings['immich']['api_key'];
                    }
                    if (!preg_match('/\A[!-~]{1,512}\z/', $key)) {
                        throw new InvalidArgumentException('Enter an API key for the selected server.');
                    }
                    try {
                        $name = UserSettings::testImmich($server, $key);
                    } catch (RuntimeException $e) {
                        throw new InvalidArgumentException($e->getMessage());
                    }
                    $notice = 'Connected to Immich as ' . $name . '.';
                    if ($action === 'immich') {
                        $settings['immich'] = ['server' => $server, 'api_key' => $key, 'user' => $name];
                        $notice .= ' Connection saved.';
                    }
                }
                if ($action !== 'test') {
                    UserSettings::save($file, $settings);
                }
            } finally {
                fclose($lock);
            }
        } catch (InvalidArgumentException $e) {
            self::$Error = $e->getMessage();
            return;
        }
        // A device that is already staying signed in takes the new length right away.
        if ($action === 'player' && CurrentUser::isRemembered()) {
            CurrentUser::signIn(CurrentUser::account(), true);
        }
        $_SESSION['notice'] = $notice;
        self::redirect('/settings');
    }

    /** Update from Musich adds new songs; Reset (confirmed on the form) also starts the folders again. */
    private static function library(bool $reset): void
    {
        if ($reset && self::field('confirm_reset') !== '1') {
            self::$Error = 'Tick the box to confirm that your folders and playlists will be deleted.';
            return;
        }
        try {
            $notice = LibraryCatalog::refresh(CurrentUser::account()->Email, $reset);
        } catch (InvalidArgumentException | RuntimeException $e) {
            self::$Error = $e->getMessage();
            return;
        }
        $_SESSION['notice'] = $notice;
        self::redirect('/settings');
    }

    private static function days(string $name, int $max): int
    {
        $days = filter_var(self::field($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($days === false) {
            throw new InvalidArgumentException("Enter a number of days from 1 to $max.");
        }
        return $days;
    }
}
