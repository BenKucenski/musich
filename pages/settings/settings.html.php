<?php
use pages\settings\settings;
use QuickDRY\Web\Csrf;

$settings = settings::$Settings;
$servers = settings::$Servers;
?>
<div class="grid">
    <section class="panel">
        <h2>Player</h2>
        <form method="post" action="/settings">
            <?= Csrf::HiddenInput() ?>
            <label>Days to stay signed in <input type="number" name="login_days" min="1" max="400" required value="<?= settings::$Player['login_days'] ?>"></label>
            <p class="help">Applies when you tick <strong>Stay signed in on this device</strong> at sign-in.</p>
            <label>Days to keep saved songs <input type="number" name="keep_days" min="1" max="3650" required value="<?= settings::$Player['keep_days'] ?>"></label>
            <label class="check"><input type="checkbox" name="keep_played" value="1" <?= settings::$Player['keep_played'] ? 'checked' : '' ?>> Keep every song I play for offline listening</label>
            <p class="help">Saved songs are decrypted copies in the browser. Offline listening needs HTTPS.</p>
            <button name="action" value="player">Save player options</button>
        </form>
    </section>
    <section class="panel">
        <h2>Immich connection</h2>
        <?php if (isset($settings['immich'])): ?>
        <p>Saved for <?= h($settings['immich']['user']) ?> at <?= h($settings['immich']['server']) ?>.</p>
        <?php endif ?>
        <?php if ($servers): ?>
        <form method="post" action="/settings">
            <?= Csrf::HiddenInput() ?>
            <label>Server
                <select name="server" required>
                    <option value="">Choose a server</option>
                    <?php foreach ($servers as $server): ?>
                    <option value="<?= h($server) ?>" <?= $server === ($settings['immich']['server'] ?? '') ? 'selected' : '' ?>><?= h($server) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <label>API key <input type="password" name="api_key" autocomplete="off" maxlength="512" aria-describedby="api-help"></label>
            <p id="api-help" class="help">Use a key with the user.read permission. Leave blank to reuse the saved key for this server.</p>
            <div class="actions">
                <button name="action" value="immich">Test and save</button>
                <button class="secondary" name="action" value="test">Test only</button>
            </div>
        </form>
        <?php else: ?>
        <p>Add an approved Immich server to <code>site.json</code> in the data folder.</p>
        <?php endif ?>
        <?php if (isset($settings['immich'])): ?>
        <form method="post" action="/settings" class="disconnect">
            <?= Csrf::HiddenInput() ?>
            <button class="secondary" name="action" value="disconnect">Clear connection</button>
        </form>
        <?php endif ?>
    </section>
    <section class="panel">
        <h2>MP3 encryption</h2>
        <form method="post" action="/settings">
            <?= Csrf::HiddenInput() ?>
            <label>Public recipient
                <textarea name="recipient" rows="4" maxlength="4096" spellcheck="false" aria-describedby="recipient-help"><?= h($settings['age_recipient'] ?? '') ?></textarea>
            </label>
            <p id="recipient-help" class="help">Paste an age public key or an SSH Ed25519 or RSA public key. Keep the matching private key on your own device. An empty field clears the recipient.</p>
            <button name="action" value="encryption">Save recipient</button>
        </form>
    </section>
</div>
