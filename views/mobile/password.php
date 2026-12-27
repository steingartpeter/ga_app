<?php declare(strict_types=1); /** @var string|null $returnTo @var bool $isTemporary @var App\Domain\User\CurrentUser $currentUser */ ?>
<?php $home = '/m'; require __DIR__ . '/../password_form.php'; ?>
<?php if ($isTemporary): ?>
<button type="button" class="button-secondary button-wide" data-logout data-needs-js disabled>Kilépés</button>
<?php endif; ?>
