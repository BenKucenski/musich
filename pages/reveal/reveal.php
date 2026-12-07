<?php
declare(strict_types=1);

namespace pages\reveal;

use Musich\Page;

final class reveal extends Page
{
    public static function Get(): void
    {
        header('Content-Type: text/javascript; charset=utf-8');
        readfile(__DIR__ . '/eye.js');
        exit;
    }
}
