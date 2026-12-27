<?php declare(strict_types=1); /** @var App\Domain\User\CurrentUser $currentUser */ ?>
<p class="lead">Bejelentkezve: <strong><?= e($currentUser->user->displayName) ?></strong></p>
<?php $surface = 'mobile'; require __DIR__ . '/../home_menu.php'; ?>
<div class="bottom-actions">
    <a class="button button-secondary" href="/m/password">Jelszócsere</a>
    <button type="button" class="button-secondary" data-logout data-needs-js disabled>Kilépés</button>
</div>
