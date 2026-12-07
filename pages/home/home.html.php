<?php use QuickDRY\Web\Csrf; ?>
<form method="post" action="/home" class="panel">
    <?= Csrf::HiddenInput() ?>
    <label>Email <input name="email" type="email" autocomplete="username" required></label>
    <label for="password">Password</label>
    <div class="password">
        <input id="password" name="password" type="password" autocomplete="current-password" required>
        <button type="button" class="reveal" title="Show password" aria-label="Show password" aria-pressed="false" hidden><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/><path class="slash" d="M4 4l16 16"/></svg></button>
    </div>
    <label class="check"><input type="checkbox" name="remember" value="1"> Stay signed in on this device</label>
    <button>Sign in</button>
</form>
<script defer src="/reveal?v=<?= JS_VERSION ?>"></script>
