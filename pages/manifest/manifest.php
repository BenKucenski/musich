<?php
declare(strict_types=1);

namespace pages\manifest;

use Musich\Page;

final class manifest extends Page
{
    public static function Get(): void
    {
        header('Content-Type: application/manifest+json');
        echo json_encode([
            'name' => 'musich',
            'short_name' => 'musich',
            'start_url' => '/library',
            'display' => 'standalone',
            'background_color' => '#13131b',
            'theme_color' => '#13131b',
            'icons' => [['src' => '/icon', 'sizes' => 'any', 'type' => 'image/svg+xml']],
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }
}
