<?php
declare(strict_types=1);

use Musich\CurrentUser;
use Musich\Page;
use QuickDRY\Web\Csrf;

$account = CurrentUser::account();
$title = $this->MetaTitle ?? 'musich';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= h($title) ?> · musich</title>
    <link rel="stylesheet" href="/style.css">
</head>
<body>
<header class="masthead">
    <span class="brand">musich</span>
    <?php if ($account): ?>
    <form method="post" action="/signout" class="identity">
        <?= Csrf::HiddenInput() ?>
        <span><?= h($account->Email) ?></span>
        <button class="secondary">Sign out</button>
    </form>
    <?php endif ?>
</header>
<main<?= in_array($this->CurrentPage, ['/settings', '/library', '/album'], true) ? '' : ' class="narrow"' ?>>
    <h1><?= h($title) ?></h1>
    <?php if (Page::$Error): ?><p class="message error" role="alert"><?= h(Page::$Error) ?></p><?php endif ?>
    <?php if (Page::$Notice): ?><p class="message" role="status"><?= h(Page::$Notice) ?></p><?php endif ?>
    <?= $this->HTML ?>
</main>
</body>
</html>
