<?php
use pages\library\library;
?>
<?php if (!library::$Data): ?>
<p class="message">Your library is empty. Connect Immich in <a href="/settings">Settings</a>, then run the music importer.</p>
<?php else: ?>
<script type="application/json" id="library-data"><?= json_encode(library::$Data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?></script>
<div class="library" id="library" data-account="<?= h(library::$Account) ?>" data-keep-days="<?= library::$Player['keep_days'] ?>" data-keep-played="<?= (int) library::$Player['keep_played'] ?>" data-stems="<?= (int) library::$Player['stems_enabled'] ?>">
    <nav class="sidebar" id="tree" aria-label="Folders"></nav>
    <div class="splitter" id="splitter" role="separator" aria-orientation="vertical" aria-label="Resize the folder tree" tabindex="0" title="Drag to resize. Double-click to reset."></div>
    <section class="content">
        <div class="toolbar">
            <div class="path" id="path" aria-label="Current folder"></div>
            <button type="button" id="tree-toggle" class="secondary" aria-label="Show folders" aria-expanded="false">📁</button>
            <button type="button" id="play-folder">▶ Play</button>
            <button type="button" id="shuffle-folder" class="secondary" aria-label="Shuffle play">⤮<span class="wide"> Shuffle play</span></button>
            <button type="button" id="more-toggle" class="secondary" aria-expanded="false">⋯<span class="wide"> Options</span></button>
            <input type="search" id="search" placeholder="Search all music" aria-label="Search all music">
            <div class="more" id="more" hidden>
                <button type="button" id="start-over" class="secondary" disabled>↺ Start over</button>
                <label class="check"><input type="checkbox" id="include-subfolders"> Include subfolders</label>
                <button type="button" id="expand-all" class="secondary" hidden>Expand all</button>
                <button type="button" id="car-open" class="secondary">🚗 Car mode</button>
                <button type="button" class="secondary visual-open">✨ Visualizer</button>
                <button type="button" id="full-screen" class="secondary" hidden>⛶ Full screen</button>
                <button type="button" id="new-folder" class="secondary">New folder</button>
                <button type="button" id="save-offline" class="secondary" hidden>⬇ Save offline</button>
                <button type="button" id="clear-offline" class="secondary" hidden></button>
                <fieldset title="What dragging does. Hold Ctrl to copy or Shift to move.">
                    <legend>Drag to</legend>
                    <label class="check"><input type="radio" name="drag-mode" value="copy" checked> Copy</label>
                    <label class="check"><input type="radio" name="drag-mode" value="move"> Move</label>
                </fieldset>
            </div>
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
    <button type="button" id="loop-toggle" class="secondary" aria-pressed="true" title="Start the playlist again when it ends">🔁 Loop</button>
    <button type="button" id="eq-open" class="secondary" aria-pressed="false">🎚 EQ</button>
    <button type="button" id="resume-track" hidden>Resume playback</button>
</footer>
<script type="application/json" id="presets-data"><?= json_encode((object) library::$Presets, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?></script>
<script type="application/json" id="visuals-data"><?= json_encode((object) library::$Visuals, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?></script>
<dialog id="mixer" class="mixer" aria-label="Equalizer">
    <div class="mixer-row">
        <label class="check"><input type="checkbox" id="eq-on"> Equalizer</label>
        <select id="preset" aria-label="Preset"></select>
        <button type="button" id="save-preset" class="secondary">Save</button>
        <button type="button" id="delete-preset" class="secondary" disabled>Delete</button>
        <button type="button" id="eq-close" class="secondary" aria-label="Close equalizer">✕</button>
    </div>
    <canvas id="spectrum" width="640" height="60" aria-hidden="true"></canvas>
    <div class="bands" id="bands"></div>
    <button type="button" class="secondary visual-open">✨ Full-screen visualizer</button>
    <section id="stem-section" hidden>
        <h2>Stems</h2>
        <div id="stem-controls"></div>
    </section>
</dialog>
<div class="car screen" id="car" hidden>
    <button type="button" id="car-exit" class="secondary">✕ Exit car mode</button>
    <div class="car-song">
        <p id="car-album"></p>
        <p id="car-title"></p>
        <p id="car-artist"></p>
    </div>
    <progress id="car-progress" max="1" value="0" aria-label="Song position"></progress>
    <div class="car-controls">
        <button type="button" id="car-previous" class="secondary" aria-label="Previous track">⏮</button>
        <button type="button" id="car-play" aria-label="Play">▶</button>
        <button type="button" id="car-next" class="secondary" aria-label="Next track">⏭</button>
    </div>
    <div class="car-modes">
        <button type="button" id="car-shuffle" class="secondary" aria-pressed="false">⤮ Shuffle</button>
        <button type="button" id="car-loop" class="secondary" aria-pressed="true">🔁 Loop</button>
    </div>
</div>
<div class="visualizer screen" id="visualizer" hidden>
    <canvas id="visual" aria-hidden="true"></canvas>
    <p id="visual-status" role="status"></p>
    <p id="visual-hint">Tap for options</p>
    <div class="visual-controls" id="visual-controls" hidden>
        <button type="button" id="visual-previous" class="secondary" aria-label="Previous visualization">‹</button>
        <strong id="visual-name"></strong>
        <button type="button" id="visual-next" class="secondary" aria-label="Next visualization">›</button>
        <button type="button" id="visual-save" class="secondary" aria-pressed="false" title="Always use this visualization for this song">📌 Save</button>
        <button type="button" id="visual-close" class="secondary">✕ Exit full screen</button>
    </div>
</div>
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
<script defer src="/library.js?v=<?= JS_VERSION ?>"></script>
<script defer src="/mixer?v=<?= JS_VERSION ?>"></script>
<script defer src="/visualizer?v=<?= JS_VERSION ?>"></script>
<?php endif ?>
