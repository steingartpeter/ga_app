<?php

declare(strict_types=1);

/** @var App\Domain\User\CurrentUser $currentUser @var string $surface A két kezdőlap közös menüje. */
$items = array_filter(
    (require __DIR__ . '/menu.php')[$surface],
    static fn (array $item): bool => $currentUser->actor->canAny(...$item['permissions']),
);
?>
<?php if ($items === []): ?>
<p class="message">Jelenleg nincs olyan menüpont ezen a felületen, amely a jogosultságaihoz tartozik. Ha a munkájához szüksége lenne valamire, forduljon az adminisztrátorhoz.</p>
<?php else: ?>
<nav aria-label="Elérhető funkciók">
    <ul class="menu-cards">
<?php foreach ($items as $item): ?>
        <li><a class="menu-card" href="<?= e($item['path']) ?>"><strong><?= e($item['label']) ?></strong> <span><?= e($item['description']) ?></span></a></li>
<?php endforeach; ?>
    </ul>
</nav>
<?php endif; ?>
