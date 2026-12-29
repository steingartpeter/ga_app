<?php

declare(strict_types=1);

/**
 * @var array{files: list<array<string, mixed>>, page: int, size: int, total: int} $list
 * @var array{status: string|null} $filter
 */
['names' => $names, 'badge' => $badge, 'time' => $time, 'count' => $count] = require __DIR__ . '/inbound_format.php';
?>
<div class="toolbar">
    <form class="filters" method="get" action="/inbound/files" role="search">
        <div class="field">
            <label for="status">Állapot</label>
            <select id="status" name="status">
                <option value="">Mind</option>
<?php foreach ($names['file'] as $value => $label): ?>
                <option value="<?= e($value) ?>"<?= $value === $filter['status'] ? ' selected' : '' ?>><?= e($label) ?></option>
<?php endforeach; ?>
            </select>
        </div>
<?php require __DIR__ . '/page_size.php'; ?>
        <button type="submit" class="button-secondary">Szűrés</button>
<?php if ($filter['status'] !== null): ?>
        <a class="button button-secondary" href="/inbound/files">Szűrők törlése</a>
<?php endif; ?>
    </form>
</div>

<?php if ($list['files'] !== []): ?>
<div class="table-scroll" role="region" aria-label="Importfájlok táblázata" tabindex="0">
    <table>
        <thead>
            <tr>
                <th scope="col">Fájlnév</th>
                <th scope="col">Csatorna</th>
                <th scope="col">Tulajdonos</th>
                <th scope="col">Érkezett</th>
                <th scope="col">Állapot</th>
                <th scope="col" class="number">Próbálkozás</th>
            </tr>
        </thead>
        <tbody>
<?php foreach ($list['files'] as $file): ?>
            <tr>
                <th scope="row" class="text"><a href="/inbound/files/<?= e($file['id']) ?>"><?= e($file['original_name']) ?></a></th>
                <td class="text"><?= e($file['channel_code']) ?></td>
                <td class="text"><?= $file['owners'] === [] ? '–' : e(implode(', ', array_column($file['owners'], 'name'))) ?></td>
                <td class="nowrap"><?= $time($file['received_at']) ?></td>
                <td><?= $badge('file', $file['status']) ?></td>
                <td class="number"><?= $count($file['attempt_count']) ?></td>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php
$pager = [
    'path' => '/inbound/files', 'query' => $filter, 'list' => $list, 'count' => count($list['files']),
    'noun' => 'fájl', 'empty' => 'Nincs a szűrésnek megfelelő fájl.',
];
require __DIR__ . '/pager.php';
