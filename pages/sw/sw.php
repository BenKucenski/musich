<?php
declare(strict_types=1);

namespace pages\sw;

use Musich\Page;

final class sw extends Page
{
    public static function Get(): void
    {
        header('Content-Type: text/javascript; charset=utf-8');
        readfile(__DIR__ . '/worker.js');
        exit;
    }
}
