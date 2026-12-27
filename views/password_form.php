<?php

declare(strict_types=1);

/**
 * Az irodai és a mobil jelszócsere közös űrlapja.
 *
 * @var string|null $returnTo ellenőrzött belső cím
 * @var bool $isTemporary
 * @var App\Domain\User\CurrentUser $currentUser
 * @var string $home
 */

use App\Domain\User\PasswordPolicy;

$passwordField = static function (string $name, string $label, string $autocomplete, string $describedBy = ''): void { ?>
    <div class="field">
        <label for="<?= e($name) ?>"><?= e($label) ?></label>
        <div class="input-group">
            <input id="<?= e($name) ?>" name="<?= e($name) ?>" type="password" autocomplete="<?= e($autocomplete) ?>" required
                   aria-describedby="<?= e(trim("{$describedBy} {$name}-error")) ?>">
            <button type="button" class="button-secondary" data-toggle-password="<?= e($name) ?>" data-needs-js disabled>Mutat</button>
        </div>
        <p class="field-error" id="<?= e($name) ?>-error" data-error-for="<?= e($name) ?>"></p>
    </div>
<?php };
?>
<?php if ($isTemporary): ?>
<p class="message">Most ideiglenes jelszóval lépett be. A munka megkezdése előtt adjon meg egy saját jelszót, amelyet csak Ön ismer.</p>
<?php endif; ?>
<form id="password-form" class="form" method="post" novalidate data-return-to="<?= e($returnTo) ?>"
      data-min-characters="<?= e(PasswordPolicy::MIN_CHARACTERS) ?>" data-max-bytes="<?= e(PasswordPolicy::MAX_BYTES) ?>">
    <div data-form-message role="alert"></div>
<?php /* A jelszókezelő ebből tudja, melyik fiókhoz mentse az új jelszót. */ ?>
    <input class="visually-hidden" type="text" name="username" autocomplete="username" readonly tabindex="-1" aria-hidden="true"
           value="<?= e($currentUser->user->username) ?>">
<?php $passwordField('current_password', $isTemporary ? 'Ideiglenes jelszó' : 'Jelenlegi jelszó', 'current-password'); ?>
    <div class="rules" id="password-rules">
        <p>Az új jelszó szabályai:</p>
        <ul>
            <li>legalább <?= e(PasswordPolicy::MIN_CHARACTERS) ?> karakter; jó választás egy több szóból álló mondat</li>
            <li>legfeljebb <?= e(PasswordPolicy::MAX_BYTES) ?> bájt (egy ékezetes betű két bájt)</li>
            <li>nem tartalmazhatja a felhasználónevét</li>
            <li>nem lehet könnyen kitalálható, gyakori jelszó</li>
            <li>nem egyezhet a jelenlegivel</li>
        </ul>
    </div>
<?php $passwordField('new_password', 'Új jelszó', 'new-password', 'password-rules'); ?>
<?php $passwordField('new_password_again', 'Új jelszó még egyszer', 'new-password'); ?>
    <p class="hint">A csere után a többi eszközén újra be kell lépnie.</p>
    <button type="submit" class="button-main" data-needs-js disabled>Jelszó cseréje</button>
<?php if (!$isTemporary): ?>
    <a class="button button-secondary" href="<?= e($returnTo ?? $home) ?>">Mégse</a>
<?php endif; ?>
</form>
