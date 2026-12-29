<?php

declare(strict_types=1);

/**
 * Lapozó a kiszolgálón készült táblázat alá; üres listánál az üzenete.
 *
 * @var array{path: string, query: array<string, string|null>, list: array{page: int, size: int, total: int}, count: int, noun: string, empty: string} $pager
 *     query: a megtartandó szűrők; count: az ezen a lapon látható sorok száma
 */
$lastPage = max(1, (int) ceil($pager['list']['total'] / $pager['list']['size']));
$first = ($pager['list']['page'] - 1) * $pager['list']['size'] + 1;
$pageUrl = static fn (int $page): string => $pager['path'] . '?' . http_build_query(
    array_filter($pager['query'], static fn (?string $value): bool => $value !== null)
        + ['size' => $pager['list']['size'], 'page' => $page],
);
?>
<?php if ($pager['count'] === 0): ?>
<p class="message"><?= e($pager['list']['total'] > 0 ? "Ezen a lapon már nincs {$pager['noun']}." : $pager['empty']) ?>
<?php if ($pager['list']['total'] > 0): ?> <a href="<?= e($pageUrl(1)) ?>">Első lap</a><?php endif; ?></p>
<?php else: ?>
<nav class="pager" aria-label="Lapozás">
    <p>Összesen <?= e($pager['list']['total']) ?> <?= e($pager['noun']) ?>, ebből látható: <?= e($first) ?>–<?= e($first + $pager['count'] - 1) ?>.</p>
<?php if ($lastPage > 1): ?>
    <p class="pager-links">
<?php if ($pager['list']['page'] > 1): ?>
        <a class="button button-secondary" rel="prev" href="<?= e($pageUrl($pager['list']['page'] - 1)) ?>">Előző lap</a>
<?php endif; ?>
        <span><?= e($pager['list']['page']) ?>. lap / <?= e($lastPage) ?></span>
<?php if ($pager['list']['page'] < $lastPage): ?>
        <a class="button button-secondary" rel="next" href="<?= e($pageUrl($pager['list']['page'] + 1)) ?>">Következő lap</a>
<?php endif; ?>
    </p>
<?php endif; ?>
</nav>
<?php endif; ?>
