<?php
use pages\album\album;
?>
<p><a href="/library?folder=<?= rawurlencode(album::$Folder) ?>">Back to folders</a></p>
<?php if (album::$Found && !album::$Tracks): ?>
<p>No tracks directly in this folder.</p>
<?php elseif (album::$Tracks): ?>
<section class="panel album" id="album-player" data-account="<?= h(album::$Account) ?>" data-folder="<?= h(album::$Folder) ?>">
    <ol class="album-tracks">
        <?php $index = 0; foreach (album::$Tracks as $path => $track):
            $seconds = (int) round(($track['durationMs'] ?? 0) / 1000);
        ?>
        <li>
            <button type="button" class="album-track" data-path="<?= h($path) ?>" data-hash="<?= h($track['hash']) ?>">
                <span class="track-number"><?= ++$index ?></span>
                <span class="play-icon" aria-hidden="true">▶</span>
                <span class="track-name"><strong><?= h($track['title']) ?></strong><?php if (!empty($track['artist'])): ?><small><?= h($track['artist']) ?></small><?php endif ?></span>
                <span class="track-duration"><?= $seconds > 0 ? sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60) : '' ?></span>
            </button>
        </li>
        <?php endforeach ?>
    </ol>
    <div class="player-bar">
        <p id="now-playing" role="status">Choose a track</p>
        <div class="player-controls">
            <button type="button" id="previous-track" class="secondary" disabled>Previous</button>
            <audio id="track-audio" controls preload="none"></audio>
            <button type="button" id="next-track" class="secondary" disabled>Next</button>
        </div>
        <button type="button" id="resume-track" hidden>Resume playback</button>
        <p id="player-error" class="error player-error" role="alert" hidden></p>
    </div>
</section>
<script defer src="/album.js"></script>
<?php endif ?>
