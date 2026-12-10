<?php
declare(strict_types=1);

use Musich\CurrentUser;
use Musich\Page;
use QuickDRY\Web\Csrf;

$account = CurrentUser::account();
$title = $this->MetaTitle ?? 'musich';
$app = $this->CurrentPage === '/library';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ($account): ?><?= Csrf::MetaTag() ?><?php endif ?>
    <link rel="manifest" href="/manifest">
    <link rel="icon" href="/icon" type="image/svg+xml">
    <title><?= h($title) ?> · musich</title>
    <link rel="stylesheet" href="/style.css?v=<?= JS_VERSION ?>">
</head>
<body<?= $app ? ' class="app"' : '' ?>>
<header class="masthead">
    <span class="brand">musich</span>
    <?php if ($account && !$account->MustChangePassword): ?>
    <nav class="nav">
        <a href="/library"<?= $app ? ' aria-current="page"' : '' ?>>Library</a>
        <a href="/library#playlists" id="nav-playlists" aria-haspopup="menu">Playlists</a>
        <a href="/settings"<?= $this->CurrentPage === '/settings' ? ' aria-current="page"' : '' ?>>Settings</a>
    </nav>
    <?php endif ?>
    <?php if ($account): ?>
    <form method="post" action="/signout" class="identity">
        <?= Csrf::HiddenInput() ?>
        <span><?= h($account->Email) ?></span>
        <button class="secondary">Sign out</button>
    </form>
    <?php endif ?>
</header>
<main<?= $app || $this->CurrentPage === '/settings' ? '' : ' class="narrow"' ?>>
    <?php if (!$app): ?><h1><?= h($title) ?></h1><?php endif ?>
    <?php if (Page::$Error): ?><p class="message error" role="alert"><?= h(Page::$Error) ?></p><?php endif ?>
    <?php if (Page::$Notice): ?><p class="message" role="status"><?= h(Page::$Notice) ?></p><?php endif ?>
    <?= $this->HTML ?>
</main>
</body>
</html>
