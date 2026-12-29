<?php

declare(strict_types=1);

/** @var array{items: list<array<string, mixed>>, page: int, size: int, total: int} $list */
['badge' => $badge, 'count' => $count] = require __DIR__ . '/inbound_format.php';
?>
<p class="message">Az okmány szerint, még nem ellenőrzött mennyiség. Nem készlet, és nem foglalható; a kollik kipakolásakor válik azzá.</p>
<div class="toolbar">
    <form class="filters" method="get" action="/inbound/pending">
<?php require __DIR__ . '/page_size.php'; ?>
        <button type="submit" class="button-secondary">Megjelenítés</button>
    </form>
</div>
<?php if ($list['items'] !== []): ?>
<div class="table-scroll" role="region" aria-label="Betárolásra váró áru táblázata" tabindex="0">
    <table>
        <thead>
            <tr>
                <th scope="col">Tulajdonos</th>
                <th scope="col">Cikkszám</th>
                <th scope="col">Megnevezés</th>
                <th scope="col" class="number">Hátralévő (db)</th>
                <th scope="col" class="number">Kolli</th>
            </tr>
        </thead>
        <tbody>
<?php foreach ($list['items'] as $item): ?>
            <tr>
                <td class="text"><?= e($item['owner_name']) ?></td>
                <th scope="row" class="text"><?= e($item['item_number']) ?></th>
                <td class="text"><?= e($item['item_name']) ?><?= $item['item_status'] === 'ACTIVE' ? '' : ' ' . $badge('item', $item['item_status']) ?></td>
                <td class="number"><?= $count($item['pending_quantity']) ?></td>
                <td class="number"><?= $count($item['package_count']) ?></td>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php
$pager = [
    'path' => '/inbound/pending', 'query' => [], 'list' => $list, 'count' => count($list['items']),
    'noun' => 'cikk', 'empty' => 'Jelenleg nincs megérkezett, betárolásra váró áru.',
];
require __DIR__ . '/pager.php';
