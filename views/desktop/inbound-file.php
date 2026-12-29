<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var array<string, mixed> $file @var App\Domain\User\CurrentUser $currentUser */
['badge' => $badge, 'time' => $time, 'count' => $count] = require __DIR__ . '/inbound_format.php';
$errors = $file['errors'];
$owners = array_column($file['owners'], 'name', 'id');
$fields = [
    'customer_number' => 'Vevő azonosítója', 'supplier_code' => 'Beszállító azonosítója', 'invoice_number' => 'Számla száma',
    'departed_on' => 'Szállítás kezdőnapja', 'shipment_number' => 'Szállítmány azonosítója', 'carrier_name' => 'Szállító cég neve',
    'vehicle_plate' => 'Jármű rendszáma', 'package_number' => 'Kolli azonosítója', 'package_type' => 'Kolli típusa',
    'item_number' => 'Cikkszám', 'item_name' => 'Megnevezés', 'quantity' => 'Darabszám', 'value' => 'Tétel értéke',
    'purchase_order_number' => 'Beszerzési dokumentum azonosítója', 'purchase_order_line' => 'Beszerzési dokumentum tétele',
    'marker' => 'Sor jelölése',
];
$canManage = $currentUser->actor->can(Permission::InterfaceManage);
$isFailed = $file['status'] === 'FAILED';
// Feldolgozott vagy elvetett fájlhoz és korábbi próbálkozás hibájához már nem kell cikket felvenni.
$canAddItem = $isFailed || $file['status'] === 'RECEIVED';
?>
<p><a href="/inbound/files">Vissza az importfájlokhoz</a></p>
<section class="card" aria-labelledby="file-title">
    <h2 id="file-title"><?= e($file['original_name']) ?></h2>
    <dl class="facts">
        <div><dt>Állapot</dt><dd><?= $badge('file', $file['status']) ?></dd></div>
        <div><dt>Csatorna</dt><dd><?= e($file['channel_code']) ?></dd></div>
        <div><dt>Tulajdonos</dt><dd><?= $file['owners'] === [] ? 'nem állapítható meg' : e(implode(', ', array_column($file['owners'], 'name'))) ?></dd></div>
        <div><dt>Érkezett</dt><dd><?= $time($file['received_at']) ?></dd></div>
        <div><dt>Próbálkozások</dt><dd><?= $count($file['attempt_count']) ?></dd></div>
        <div><dt>Utoljára befejezve</dt><dd><?= $time($file['finished_at']) ?></dd></div>
<?php if (($file['rejection_reason'] ?? null) !== null): ?>
        <div><dt>Elvetés indoka</dt><dd><?= e($file['rejection_reason']) ?></dd></div>
<?php endif; ?>
    </dl>
<?php if ($file['status'] === 'RECEIVED'): ?>
    <p class="hint">A fájl a következő ütemezett futáskor kerül sorra.</p>
<?php endif; ?>
<?php if ($isFailed && $canManage): ?>
    <div class="actions">
        <button type="button" data-action="file-restart" data-id="<?= e($file['id']) ?>" data-name="<?= e($file['original_name']) ?>" data-needs-js disabled>Újraindítás</button>
        <button type="button" class="button-danger" data-action="file-reject" data-id="<?= e($file['id']) ?>" data-name="<?= e($file['original_name']) ?>" data-needs-js disabled>Elvetés</button>
    </div>
<?php elseif ($isFailed): ?>
    <p class="hint">A fájlt az adminisztrátor indítja újra, miután a hibák okát megszüntették.</p>
<?php endif; ?>
</section>

<section aria-labelledby="errors-title">
    <h2 id="errors-title">Hibák</h2>
<?php if ($errors['rows'] !== []): ?>
    <div class="table-scroll" role="region" aria-label="A fájl hibái" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col" class="number">Próbálkozás</th>
                    <th scope="col" class="number">Sor</th>
                    <th scope="col">Tulajdonos</th>
                    <th scope="col">Mező</th>
                    <th scope="col">Kapott érték</th>
                    <th scope="col">Hiba</th>
                    <th scope="col">Időpont</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($errors['rows'] as $error): ?>
                <tr>
                    <td class="number"><?= $count($error['attempt']) ?>.</td>
                    <td class="number"><?= $error['line_number'] === null ? '–' : $count($error['line_number']) ?></td>
                    <td class="text"><?= e($owners[$error['owner_id'] ?? 0] ?? '–') ?></td>
                    <td class="text"><?= e($fields[$error['field'] ?? ''] ?? $error['field'] ?? '–') ?></td>
                    <td class="text"><?= e($error['received_value'] ?? '–') ?></td>
                    <td class="text"><?= e($error['message']) ?>
<?php if ($error['new_item'] !== null && $canAddItem && $error['attempt'] === $file['attempt_count']): ?>
                        <br><a href="/items/new?<?= e(http_build_query($error['new_item'] + ['file_id' => $file['id']])) ?>">Cikk felvétele<span class="visually-hidden">: <?= e($error['new_item']['item_number']) ?></span></a>
<?php endif; ?>
                    </td>
                    <td class="nowrap"><?= $time($error['created_at']) ?></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php
$pager = [
    'path' => "/inbound/files/{$file['id']}", 'query' => [], 'list' => $errors, 'count' => count($errors['rows']),
    'noun' => 'hiba', 'empty' => 'Ehhez a fájlhoz nem látható hiba.',
];
require __DIR__ . '/pager.php';
?>
</section>
