<?php
declare(strict_types=1);

namespace pages\mixer;

use Musich\Page;

final class mixer extends Page
{
    // Served as a page, like the service worker, so web.config rewrite rules don't change.
    public static function Get(): void
    {
        header('Content-Type: text/javascript; charset=utf-8');
        readfile(__DIR__ . '/equalizer.js');
        exit;
    }
}
