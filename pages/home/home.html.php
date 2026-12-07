<?php use QuickDRY\Web\Csrf; ?>
<form method="post" action="/home" class="panel">
    <?= Csrf::HiddenInput() ?>
    <label>Email <input name="email" type="email" autocomplete="username" required></label>
    <label>Password <input name="password" type="password" autocomplete="current-password" required></label>
    <button>Sign in</button>
</form>
