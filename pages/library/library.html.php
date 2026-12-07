<?php
use pages\library\library;
?>
<?php if (!library::$Data): ?>
<p class="message">Your library is empty. Connect Immich in <a href="/settings">Settings</a>, then run the music importer.</p>
<?php else: ?>
<script type="application/json" id="library-data"><?= json_encode(library::$Data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?></script>
<div class="library" id="library" data-account="<?= h(library::$Account) ?>" data-keep-days="<?= library::$Player['keep_days'] ?>" data-keep-played="<?= (int) library::$Player['keep_played'] ?>">
    <nav class="sidebar" id="tree" aria-label="Folders"></nav>
    <section class="content">
        <div class="toolbar">
            <div class="path" id="path" aria-label="Current folder"></div>
            <button type="button" id="play-folder">▶ Play</button>
            <button type="button" id="start-over" class="secondary" disabled>↺ Start over</button>
            <button type="button" id="shuffle-folder" class="secondary">⤮ Shuffle play</button>
            <label><input type="checkbox" id="include-subfolders"> Include subfolders</label>
            <button type="button" id="expand-all" class="secondary" hidden>Expand all</button>
            <button type="button" id="new-folder" class="secondary">New folder</button>
            <button type="button" id="save-offline" class="secondary" hidden>⬇ Save offline</button>
            <button type="button" id="clear-offline" class="secondary" hidden></button>
            <span title="What dragging does. Hold Ctrl to copy or Shift to move.">
                Drag to
                <label><input type="radio" name="drag-mode" value="copy" checked> Copy</label>
                <label><input type="radio" name="drag-mode" value="move"> Move</label>
            </span>
            <input type="search" id="search" placeholder="Search all music" aria-label="Search all music">
        </div>
        <div class="list" id="list" tabindex="0" aria-label="Tracks"></div>
        <div class="selection-bar" id="selection-bar" hidden>
            <strong id="selection-count"></strong>
            <button type="button" id="copy-to">Copy to…</button>
            <button type="button" id="move-to" class="secondary">Move to…</button>
            <button type="button" id="remove-items" class="secondary">Remove copy</button>
            <button type="button" id="clear-selection" class="secondary">Clear</button>
        </div>
    </section>
</div>
<footer class="player">
    <div class="now">
        <p>
            <span class="play-state" id="play-state" role="status" hidden><span class="indicator" aria-hidden="true"><i></i><i></i><i></i></span> <span id="play-state-text"></span></span>
            <span id="now-playing">Nothing playing</span>
        </p>
        <button type="button" id="queue-source" title="Show this song's folder" hidden></button>
    </div>
    <button type="button" id="previous-track" class="secondary" aria-label="Previous track" disabled>⏮</button>
    <audio id="track-audio" controls preload="auto"></audio>
    <button type="button" id="next-track" class="secondary" aria-label="Next track" disabled>⏭</button>
    <button type="button" id="shuffle-toggle" class="secondary" aria-pressed="false">⤮ Shuffle</button>
    <button type="button" id="resume-track" hidden>Resume playback</button>
</footer>
<div class="context-menu" id="menu" role="menu" hidden></div>
<dialog id="dialog">
    <form method="dialog">
        <h2 id="dialog-title"></h2>
        <p id="dialog-text"></p>
        <label id="dialog-name-field">Name <input id="dialog-name" maxlength="200" autocomplete="off"></label>
        <label id="dialog-folder-field">Folder <select id="dialog-folder"></select></label>
        <div class="actions">
            <button id="dialog-ok" value="ok"></button>
            <button class="secondary" value="cancel" formnovalidate>Cancel</button>
        </div>
    </form>
</dialog>
<p class="message toast" id="toast" role="status" hidden></p>
<script defer src="/library.js"></script>
<?php endif ?>
