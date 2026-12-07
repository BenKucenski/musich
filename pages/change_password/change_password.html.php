<?php use QuickDRY\Web\Csrf; ?>
<form method="post" action="/change-password" class="panel">
    <?= Csrf::HiddenInput() ?>
    <p>Replace the temporary password before opening settings.</p>
    <label for="password">New password</label>
    <div class="password">
        <input id="password" name="password" type="password" autocomplete="new-password" minlength="8" required>
        <button type="button" class="reveal" title="Show password" aria-label="Show password" aria-pressed="false" hidden><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/><path class="slash" d="M4 4l16 16"/></svg></button>
    </div>
    <label for="confirm">Confirm password</label>
    <div class="password">
        <input id="confirm" name="confirm" type="password" autocomplete="new-password" minlength="8" required>
        <button type="button" class="reveal" title="Show password" aria-label="Show password" aria-pressed="false" hidden><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/><path class="slash" d="M4 4l16 16"/></svg></button>
    </div>
    <button>Set password</button>
</form>
<script defer src="/reveal?v=<?= JS_VERSION ?>"></script>
