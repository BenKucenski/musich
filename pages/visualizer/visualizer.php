<?php
declare(strict_types=1);

namespace pages\visualizer;

use Musich\Page;

final class visualizer extends Page
{
    // Served as a page, like the mixer, so web.config rewrite rules don't change.
    public static function Get(): void
    {
        header('Content-Type: text/javascript; charset=utf-8');
        readfile(__DIR__ . '/screens.js');
        exit;
    }
}
