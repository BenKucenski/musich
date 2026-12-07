<?php use QuickDRY\Web\Csrf; ?>
<form method="post" action="/change-password" class="panel">
    <?= Csrf::HiddenInput() ?>
    <p>Replace the temporary password before opening settings.</p>
    <label>New password <input name="password" type="password" autocomplete="new-password" minlength="8" required></label>
    <label>Confirm password <input name="confirm" type="password" autocomplete="new-password" minlength="8" required></label>
    <button>Set password</button>
</form>
