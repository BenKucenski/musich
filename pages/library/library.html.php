<?php
use Musich\VirtualFolders;
use pages\library\library;
use QuickDRY\Web\Csrf;

$folder = library::$Folder;
$location = '/library?folder=' . rawurlencode($folder);
?>
<p><a href="/settings">Settings</a></p>
<?php if (!library::$Imported): ?>
<p>Run the music importer to build your library.</p>
<?php else: ?>
<div class="organizer" id="organizer">
    <aside class="panel">
        <form id="organize-form" action="<?= h($location) ?>" method="post">
            <?= Csrf::HiddenInput() ?>
            <fieldset class="operation">
                <legend>Drag and drop mode</legend>
                <label><input type="radio" name="action" value="copy" checked> Copy</label>
                <label><input type="radio" name="action" value="move"> Move</label>
            </fieldset>
            <input type="hidden" name="source" id="organize-source">
            <input type="hidden" name="destination" id="organize-destination">
        </form>
        <h2>Folders</h2>
        <p class="help">Drag a track or folder onto a destination folder. Right-click a folder to open it as an album.</p>
        <ul class="folder-list">
            <?php foreach (library::$Folders as $path => $_): $path = (string) $path; ?>
            <li data-folder="<?= h($path) ?>" data-album="/album?folder=<?= rawurlencode($path) ?>"<?= $path !== '' ? ' draggable="true" data-item="' . h($path) . '"' : '' ?>>
                <a href="/library?folder=<?= rawurlencode($path) ?>" <?= $path === $folder ? 'aria-current="page"' : '' ?>><?= h($path === '' ? 'Music' : $path) ?></a>
            </li>
            <?php endforeach ?>
        </ul>
        <form method="post" action="<?= h($location) ?>">
            <?= Csrf::HiddenInput() ?>
            <input type="hidden" name="destination" value="<?= h($folder) ?>">
            <label>New folder in <?= h($folder === '' ? 'Music' : VirtualFolders::name($folder)) ?>
                <input name="name" maxlength="200" required>
            </label>
            <button class="secondary" name="action" value="create">Create folder</button>
        </form>
    </aside>
    <section class="panel">
        <div class="track-heading">
            <h2><?= h($folder === '' ? 'Music' : $folder) ?></h2>
            <a href="/album?folder=<?= rawurlencode($folder) ?>">Open as album</a>
        </div>
        <?php if (!library::$Tracks): ?><p>No tracks in this folder.</p><?php endif ?>
        <ul class="organizer-tracks">
            <?php foreach (library::$Tracks as $path => $track): ?>
            <li draggable="true" data-item="<?= h($path) ?>">
                <strong><?= h($track['title']) ?></strong>
                <span class="muted"><?= h($track['artist'] ?? VirtualFolders::name($path)) ?></span>
            </li>
            <?php endforeach ?>
        </ul>
        <details>
            <summary>Copy or move without dragging</summary>
            <label>Item
                <select id="organize-picker">
                    <option value="">Choose a track or folder</option>
                    <?php foreach (library::$Tracks as $path => $track): ?>
                    <option value="<?= h($path) ?>"><?= h(VirtualFolders::name($path)) ?></option>
                    <?php endforeach ?>
                    <?php foreach (library::$Folders as $path => $_): if ((string) $path === '') continue; ?>
                    <option value="<?= h((string) $path) ?>"><?= h((string) $path) ?>/</option>
                    <?php endforeach ?>
                </select>
            </label>
            <label>Destination
                <select id="organize-target">
                    <?php foreach (library::$Folders as $path => $_): ?>
                    <option value="<?= h((string) $path) ?>"><?= h((string) $path === '' ? 'Music' : (string) $path) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <button type="button" class="secondary" id="organize-apply">Apply selected mode</button>
        </details>
    </section>
    <div id="folder-menu" class="folder-menu panel" popover><a id="folder-album-link">Open as album</a></div>
</div>
<script defer src="/library.js"></script>
<?php endif ?>
