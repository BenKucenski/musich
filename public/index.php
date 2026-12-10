<?php
declare(strict_types=1);

use Musich\CurrentUser;
use QuickDRY\Utilities\DataFolder;
use QuickDRY\Utilities\RateLimit;
use QuickDRY\Web\Web;

if (str_starts_with($_SERVER['SERVER_SOFTWARE'] ?? '', 'Microsoft-IIS/')
    && !empty($_SERVER['UNENCODED_URL'])) {
    $_SERVER['REQUEST_URI'] = $_SERVER['UNENCODED_URL'];
}
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = explode('?', $uri, 2)[0];

if (PHP_SAPI === 'cli-server' && in_array($path, ['/style.css', '/library.js'], true)) {
    return false;
}

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; media-src blob:; worker-src 'self'; manifest-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    header('Allow: GET, HEAD, POST');
    http_response_code(405);
    exit;
}

if (strcasecmp($path, '/index.php') === 0) {
    $_SERVER['REQUEST_URI'] = '/' . substr($uri, strlen($path));
    $path = '/';
}
// QuickDRY maps the path to files under pages/. Accept only page-name segments.
if (!preg_match('~\A/(?:[a-z0-9_-]+(?:/[a-z0-9_-]+)*/?)?\z~', $path)) {
    http_response_code(404);
    exit('Page not found.');
}

try {
    $projectRoot = dirname(__DIR__);
    chdir($projectRoot);
    require $projectRoot . '/app/bootstrap.php';
    require $projectRoot . '/app/CurrentUser.php';
    require $projectRoot . '/app/Page.php';
    require $projectRoot . '/app/MusicLibrary.php';
    require $projectRoot . '/app/MusicPlayback.php';
    require $projectRoot . '/app/MusicPackage.php';
    require $projectRoot . '/app/ImmichMusic.php';
    require $projectRoot . '/app/VirtualFolders.php';
    require $projectRoot . '/app/LibraryLayout.php';
    require $projectRoot . '/app/LibraryCatalog.php';
    require $projectRoot . '/app/StemDeck.php';
    require $projectRoot . '/app/Stems.php';
    require $projectRoot . '/app/Visuals.php';

    session_start([
        'use_strict_mode' => true,
        'use_only_cookies' => true,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => !empty($_SERVER['HTTPS']) && strcasecmp($_SERVER['HTTPS'], 'off') !== 0,
        'save_path' => DataFolder::Folder('sessions'),
    ]);
    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('Sessions are unavailable.');
    }

    RateLimit::$Folder = DataFolder::Folder('rate-limit');
    unset($_REQUEST['verb'], $_REQUEST['export']);
    $web = new Web();
    $web->Init('/home', '/library', $projectRoot);
    $web->SignInPage = '/home';
    $web->ProtectedPaths = array_merge($web->ProtectedPaths, ['/settings', '/library', '/audio', '/stems', '/presets', '/visuals', '/change_password', '/signout']);
    $web->SetSignedInCheck(static fn (): bool => CurrentUser::account() !== null);
    $web->RequireCSRFToken = true;
    if ($web->ControllerFile === null) {
        http_response_code(404);
        exit('Page not found.');
    }
    $web->Exec();
} catch (Throwable $e) {
    http_response_code(500);
    error_log('musich: ' . $e::class . ' in ' . basename($e->getFile()) . ' at line ' . $e->getLine());
    exit('Musich could not load. Check the application setup and data folder.');
}
