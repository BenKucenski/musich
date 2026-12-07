<?php
declare(strict_types=1);

namespace Musich;

use QuickDRY\Utilities\DataFolder;
use RuntimeException;

final class Settings
{
    public static function read(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new RuntimeException('A settings file is invalid.');
        }
        return $data;
    }

    public static function forUser(string $email): string
    {
        return DataFolder::File('settings/' . hash('sha256', UserAccount::NormalizeEmail($email)) . '.json');
    }

    public static function save(string $file, array $settings): void
    {
        $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $temporary = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            if (@file_put_contents($temporary, $json) !== strlen($json) || !@rename($temporary, $file)) {
                throw new RuntimeException('Could not save settings.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** How this account's player behaves, with defaults for whatever hasn't been chosen. */
    public static function player(string $email): array
    {
        $settings = self::read(self::forUser($email));
        return [
            'login_days' => (int) ($settings['login_days'] ?? 90),
            'keep_days' => (int) ($settings['keep_days'] ?? 30),
            'keep_played' => (bool) ($settings['keep_played'] ?? false),
            'stems_enabled' => (bool) ($settings['stems_enabled'] ?? false),
            'stem_days' => (int) ($settings['stem_days'] ?? 90),
        ];
    }

    public static function serverOptions(): array
    {
        $options = [];
        $site = self::read(DataFolder::File('site.json'));
        foreach ($site['immich_servers'] ?? [] as $url) {
            if (!is_string($url) || !preg_match('~\Ahttps?://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?(?:/[a-zA-Z0-9._\~-]+)*/?\z~D', $url)
                || !filter_var($url, FILTER_VALIDATE_URL)
                || preg_match('~/(?:\.|\.\.)(?:/|$)~', $url)) {
                throw new RuntimeException('An Immich URL in site.json is invalid.');
            }
            $url = rtrim($url, '/');
            $options[] = str_ends_with($url, '/api') ? substr($url, 0, -4) : $url;
        }
        return array_unique($options);
    }

    public static function validRecipient(string $recipient): bool
    {
        return strlen($recipient) <= 4096 && preg_match(
            '/\A(?:age1(?:pq1)?[023456789acdefghjklmnpqrstuvwxyz]{58,}|ssh-(?:ed25519|rsa) [A-Za-z0-9+\/]+=*(?: [^\x00-\x1f\x7f]*)?)\z/',
            $recipient
        ) === 1;
    }

    public static function testImmich(string $server, #[\SensitiveParameter] string $key): string
    {
        if (!in_array($server, self::serverOptions(), true)) {
            throw new RuntimeException('Choose an Immich server from the approved list.');
        }

        $curl = curl_init($server . '/api/users/me');
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS_STR => 'HTTP,HTTPS',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'x-api-key: ' . $key],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 65536) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (curl_exec($curl) === false) {
            throw new RuntimeException('Could not reach Immich. Check the server address and TLS certificate.');
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status === 401 || $status === 403) {
            throw new RuntimeException('Immich rejected the API key or its user.read permission.');
        }
        $user = json_decode($body, true);
        if ($status !== 200 || !is_string($user['id'] ?? null) || $user['id'] === '') {
            throw new RuntimeException('The server did not return an Immich user.');
        }
        return is_string($user['name'] ?? null) && $user['name'] !== '' ? $user['name'] : $user['id'];
    }
}
