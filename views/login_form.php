<?php declare(strict_types=1); /** @var string|null $returnTo Ellenőrzött belső cím. Az irodai és a mobil belépőoldal közös űrlapja. */ ?>
<?php if ($returnTo !== null): ?>
<p class="message">A kért oldalhoz be kell jelentkezni. Ha korábban már belépett, a munkamenete lejárt.</p>
<?php endif; ?>
<?php /* A method="post" miatt a jelszó akkor sem kerülhet a címsorba, ha a modul nem töltődik be. */ ?>
<form id="login-form" class="form" method="post" novalidate data-return-to="<?= e($returnTo) ?>">
    <div data-form-message role="alert"></div>
    <div class="field">
        <label for="username">Felhasználónév</label>
        <input id="username" name="username" type="text" autocomplete="username" autocapitalize="none" autocorrect="off"
               spellcheck="false" maxlength="64" required autofocus aria-describedby="username-error">
        <p class="field-error" id="username-error" data-error-for="username"></p>
    </div>
    <div class="field">
        <label for="password">Jelszó</label>
        <div class="input-group">
            <input id="password" name="password" type="password" autocomplete="current-password" required
                   aria-describedby="password-error">
            <button type="button" class="button-secondary" data-toggle-password="password" data-needs-js disabled>Mutat</button>
        </div>
        <p class="field-error" id="password-error" data-error-for="password"></p>
    </div>
    <button type="submit" class="button-main" data-needs-js disabled>Belépés</button>
</form>
<p class="hint">Elfelejtette a jelszavát? Az adminisztrátor tud ideiglenes jelszót adni.</p>
