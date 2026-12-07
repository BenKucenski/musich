<?php
use pages\settings\settings;
use QuickDRY\Web\Csrf;

$settings = settings::$Settings;
$servers = settings::$Servers;
?>
<p><a href="/library">Browse music library</a></p>
<div class="grid">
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
