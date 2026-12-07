<?php
declare(strict_types=1);

use QuickDRY\Utilities\DataFolder;

ini_set('display_errors', '0');
umask(0077);

// Raise this whenever a stylesheet or script changes, so browsers fetch it again.
const JS_VERSION = 1;

define('DATA_FOLDER', getenv('MUSICH_DATA_FOLDER') ?: __DIR__ . '/../data');

$autoload = __DIR__ . '/../vendor/autoload.php';
$development = getenv('MUSICH_QUICKDRY_SOURCE');
if ($development !== false && $development !== '') {
    spl_autoload_register(static function (string $class) use ($development): void {
        if (str_starts_with($class, 'QuickDRY\\')) {
            $file = $development . '/' . str_replace('\\', '/', $class) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
} elseif (is_file($autoload)) {
    require $autoload;
} else {
    throw new RuntimeException('Install QuickDRY9 with Composer before starting musich.');
}

$root = realpath(DataFolder::Root());
$public = realpath(__DIR__ . '/../public');
$normalize = static function (string $path): string {
    $path = rtrim(str_replace('\\', '/', $path), '/');
    return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
};
if ($root === false || $public === false || $normalize($root) === $normalize($public)
    || str_starts_with($normalize($root), $normalize($public) . '/')) {
    throw new RuntimeException('Keep the musich data folder outside public/.');
}

require __DIR__ . '/UserAccount.php';
require __DIR__ . '/Settings.php';
