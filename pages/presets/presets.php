<?php
declare(strict_types=1);

namespace pages\presets;

use Musich\CurrentUser;
use Musich\Page;
use Musich\Settings;

/** The account's own equalizer presets, shared by all its devices. */
final class presets extends Page
{
    public static function Post(): void
    {
        $account = CurrentUser::account();
        if ($account->MustChangePassword) {
            http_response_code(403);
            exit;
        }
        $name = trim(self::field('name'));
        if ($name === '' || mb_strlen($name) > 40) {
            self::fail('Use a name of up to 40 characters.');
        }
        $preset = null;
        if (self::field('action') === 'save') {
            $preset = self::clean($_POST['preset'] ?? null);
        }

        $file = Settings::forUser($account->Email);
        $lock = fopen($file . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            self::fail('Could not lock settings.');
        }
        $settings = Settings::read($file);
        $saved = $settings['presets'] ?? [];
        if ($preset === null) {
            unset($saved[$name]);
        } else {
            $saved[$name] = $preset;
            if (count($saved) > 50) {
                self::fail('Delete a preset before saving another.');
            }
        }
        $settings['presets'] = $saved;
        Settings::save($file, $settings);
        fclose($lock);

        header('Content-Type: application/json');
        echo json_encode(['presets' => (object) $saved], JSON_THROW_ON_ERROR);
        exit;
    }

    private static function clean(mixed $preset): array
    {
        $number = static fn (mixed $value, float $min, float $max): float =>
            is_int($value) || is_float($value) ? max($min, min($max, (float) $value)) : 0.0;
        $bands = $preset['bands'] ?? null;
        if (!is_array($bands) || count($bands) !== 10) {
            self::fail('That preset is not valid.');
        }
        $stems = [];
        foreach (array_slice(is_array($preset['stems'] ?? null) ? $preset['stems'] : [], 0, 16, true) as $name => $level) {
            if (preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/', (string) $name)) {
                $stems[$name] = $number($level, 0, 1.5);
            }
        }
        return [
            'preamp' => $number($preset['preamp'] ?? 0, -12, 12),
            'bands' => array_map(static fn ($value) => $number($value, -12, 12), array_values($bands)),
            'stems' => (object) $stems,
        ];
    }

    private static function fail(string $message): never
    {
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(['error' => $message]);
        exit;
    }
}
