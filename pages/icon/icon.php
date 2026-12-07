<?php
declare(strict_types=1);

namespace pages\icon;

use Musich\Page;

final class icon extends Page
{
    public static function Get(): void
    {
        header('Content-Type: image/svg+xml');
        echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">'
            . '<rect width="512" height="512" rx="96" fill="#13131b"/>'
            . '<path fill="#c9bcff" d="M200 120l200-40v260a60 50 0 1 1-30-43V160l-140 28v192a60 50 0 1 1-30-43z"/></svg>';
        exit;
    }
}
