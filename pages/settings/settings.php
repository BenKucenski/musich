<?php
declare(strict_types=1);

namespace pages\settings;

use InvalidArgumentException;
use Musich\CurrentUser;
use Musich\Page;
use Musich\Settings as UserSettings;
use RuntimeException;

final class settings extends Page
{
    private static string $file;
    public static array $Settings = [];
    public static array $Servers = [];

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
    }

    public static function Post(): void
    {
        $action = self::field('action');
        if (!in_array($action, ['immich', 'test', 'disconnect', 'encryption'], true)) {
            http_response_code(403);
            self::$Error = 'This action is unavailable.';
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
        $_SESSION['notice'] = $notice;
        self::redirect('/settings');
    }
}
