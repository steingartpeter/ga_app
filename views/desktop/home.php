<?php declare(strict_types=1); /** @var App\Domain\User\CurrentUser $currentUser */ ?>
<p class="lead">Üdvözöljük, <?= e($currentUser->user->displayName) ?>!</p>
<?php $surface = 'desktop'; require __DIR__ . '/../home_menu.php'; ?>
