<?php

declare(strict_types=1);

/**
 * @var array{shipments: list<array<string, mixed>>, page: int, size: int, total: int} $list
 * @var array{status: list<string>, q: string|null} $filter
 */
['names' => $names, 'badge' => $badge, 'day' => $day, 'count' => $count] = require __DIR__ . '/inbound_format.php';
$status = $filter['status'] === [] ? null : implode(',', $filter['status']);
$statuses = ['ANNOUNCED,RECEIVING' => 'Nyitott (várt vagy folyamatban)'] + $names['notice'];
if ($status !== null) {
    // Kézzel írt címben más összeállítás is állhat; a mező ilyenkor is a tényleges szűrőt mutassa.
    $statuses += [$status => implode(', ', array_map(static fn (string $one): string => $names['notice'][$one] ?? $one, $filter['status']))];
}
?>
<div class="toolbar">
    <form class="filters" method="get" action="/inbound" role="search">
        <div class="field">
            <label for="q">Szállítmány vagy rendszám</label>
            <input id="q" name="q" type="search" maxlength="64" autocomplete="off" value="<?= e($filter['q']) ?>">
        </div>
        <div class="field">
            <label for="status">Állapot</label>
            <select id="status" name="status">
                <option value="">Mind</option>
<?php foreach ($statuses as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $value === $status ? ' selected' : '' ?>><?= e($label) ?></option>
<?php endforeach; ?>
            </select>
        </div>
<?php require __DIR__ . '/page_size.php'; ?>
        <button type="submit" class="button-secondary">Szűrés</button>
<?php if ($status !== null || $filter['q'] !== null): ?>
        <a class="button button-secondary" href="/inbound">Szűrők törlése</a>
<?php endif; ?>
    </form>
<?php if ($status !== 'DISCREPANCY'): ?>
    <a class="button" href="/inbound?status=DISCREPANCY">Eltérésre várók</a>
<?php endif; ?>
</div>

<?php if ($list['shipments'] !== []): ?>
<div class="table-scroll" role="region" aria-label="Szállítmányok táblázata" tabindex="0">
    <table>
        <thead>
            <tr>
                <th scope="col">Szállítmány</th>
                <th scope="col">Fuvarozó</th>
                <th scope="col">Indulás</th>
                <th scope="col">Tulajdonos</th>
                <th scope="col" class="number">Érkezett kolli</th>
                <th scope="col">Állapot</th>
            </tr>
        </thead>
<?php foreach ($list['shipments'] as $shipment): $rows = max(1, count($shipment['notices'])); ?>
        <tbody>
<?php foreach ($shipment['notices'] as $index => $notice): ?>
            <tr>
<?php if ($index === 0): ?>
                <th scope="rowgroup" rowspan="<?= e($rows) ?>" class="text"><a href="/inbound/shipments/<?= e($shipment['id']) ?>"><?= e($shipment['shipment_number']) ?></a><?php if ($shipment['source'] === 'MANUAL'): ?> <span class="badge badge-off">Kézi</span><?php endif; ?></th>
                <td rowspan="<?= e($rows) ?>" class="text"><?= e($shipment['carrier_name'] ?? '–') ?><?php if ($shipment['vehicle_plate'] !== null): ?><br><?= e($shipment['vehicle_plate']) ?><?php endif; ?></td>
                <td rowspan="<?= e($rows) ?>" class="nowrap"><?= $day($shipment['departed_on']) ?></td>
<?php endif; ?>
                <td class="text"><?= e($notice['owner_name']) ?></td>
                <td class="number"><?= $count($notice['arrived_count']) ?> / <?= $count($notice['package_count']) ?></td>
                <td><?= $badge('notice', $notice['status']) ?></td>
            </tr>
<?php endforeach; ?>
        </tbody>
<?php endforeach; ?>
    </table>
</div>
<?php endif; ?>
<?php
$pager = [
    'path' => '/inbound', 'query' => ['status' => $status, 'q' => $filter['q']], 'list' => $list,
    'count' => count($list['shipments']), 'noun' => 'szállítmány', 'empty' => 'Nincs a szűrésnek megfelelő szállítmány.',
];
require __DIR__ . '/pager.php';
