<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/**
 * @var array<string, mixed> $package
 * @var list<array<string, mixed>> $receipts
 * @var App\Domain\User\CurrentUser $currentUser
 */
['badge' => $badge, 'time' => $time, 'count' => $count, 'money' => $money] = require __DIR__ . '/inbound_format.php';
$status = $package['notice_status'];
$canCorrect = $currentUser->actor->can(Permission::InboundResolve) && in_array($status, ['RECEIVING', 'DISCREPANCY'], true);
$canAddLine = $currentUser->actor->can(Permission::InboundAuthorize) && $package['status'] !== 'DONE'
    && in_array($status, ['ANNOUNCED', 'RECEIVING'], true);
// Jog nélkül a két kulcs hiányzik, ezért az oszlop sem készül el.
$showsValue = $currentUser->actor->can(Permission::InboundViewValue);
$itemNames = array_column($package['items'], 'item_name', 'item_id');
?>
<p><a href="/inbound/shipments/<?= e($package['shipment_id']) ?>">Vissza a szállítmányhoz: <?= e($package['shipment_number']) ?></a></p>
<section class="card" aria-labelledby="package-title">
    <h2 id="package-title"><?= e($package['package_number']) ?> <?= $badge('package', $package['status']) ?></h2>
    <dl class="facts">
        <div><dt>Tulajdonos</dt><dd><?= e($package['owner_name']) ?></dd></div>
        <div><dt>Avizó</dt><dd><?= $badge('notice', $status) ?></dd></div>
        <div><dt>Forrás</dt><dd><?= $package['source'] === 'MANUAL' ? 'Kézi avizó' : 'Kollilista' ?><?= $package['origin'] === 'UNADVISED' ? ', nem avizált kolli' : '' ?></dd></div>
        <div><dt>Típus</dt><dd><?= e($package['package_type'] ?? '–') ?></dd></div>
        <div><dt>Számlaszám</dt><dd><?= e($package['invoice_number'] ?? '–') ?></dd></div>
        <div><dt>Átvételi zóna</dt><dd><?= e($package['zone'] ?? '–') ?></dd></div>
        <div><dt>Megérkezett</dt><dd><?= $time($package['arrived_at']) ?></dd></div>
        <div><dt>Kipakolva</dt><dd><?= $time($package['done_at']) ?><?= $package['done_by'] === null ? '' : ', ' . e($package['done_by']) ?></dd></div>
    </dl>
</section>

<section class="block" aria-labelledby="lines-title">
    <h2 id="lines-title">Tételek</h2>
<?php if ($package['lines'] === []): ?>
    <p class="message">A kollinak nincs felvett tétele.</p>
<?php else: ?>
    <div class="table-scroll" role="region" aria-label="A kolli tételei" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col">Cikk</th>
                    <th scope="col">Rendelés / sor</th>
                    <th scope="col" class="number">Várt</th>
                    <th scope="col" class="number">Átvett</th>
                    <th scope="col" class="number">Sérült</th>
                    <th scope="col" class="number">Visszatartott</th>
<?php if ($showsValue): ?>
                    <th scope="col" class="number">Érték</th>
<?php endif; ?>
                </tr>
            </thead>
            <tbody>
<?php foreach ($package['lines'] as $line): ?>
                <tr>
                    <th scope="row" class="text"><?= e($line['item_number']) ?><br><span class="muted"><?= e($line['item_name']) ?></span><?php if ($line['origin'] === 'UNADVISED'): ?> <span class="badge badge-warning">Nem avizált</span><?php endif; ?></th>
                    <td class="text"><?= $line['purchase_order_number'] === null ? '–' : e("{$line['purchase_order_number']} / {$line['purchase_order_line']}") ?></td>
                    <td class="number"><?= $count($line['expected_quantity']) ?></td>
                    <td class="number"><?= $count($line['received_quantity']) ?></td>
                    <td class="number"><?= $count($line['damaged_quantity']) ?></td>
                    <td class="number"><?= $count($line['on_hold_quantity']) ?></td>
<?php if ($showsValue): ?>
                    <td class="number nowrap"><?= $money($line['value_amount'], $line['value_currency']) ?></td>
<?php endif; ?>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php if ($canAddLine): ?>
    <div class="actions">
        <button type="button" class="button-secondary" data-action="line-add" data-id="<?= e($package['id']) ?>" data-name="<?= e($package['package_number']) ?>, <?= e($package['owner_name']) ?>" data-needs-js disabled>Tétel felvétele</button>
    </div>
<?php endif; ?>
</section>

<section class="block" aria-labelledby="receipts-title">
    <h2 id="receipts-title">Átvételek</h2>
<?php if ($receipts === []): ?>
    <p class="message">Ebből a kolliból még nem tároltak be árut.</p>
<?php else: ?>
    <div class="table-scroll" role="region" aria-label="A kolli átvételei" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col">Cikk</th>
                    <th scope="col" class="number">Könyvelt</th>
                    <th scope="col">Áru</th>
                    <th scope="col">Hely</th>
                    <th scope="col">Átvette</th>
                    <th scope="col">Állapot</th>
<?php if ($canCorrect): ?>
                    <th scope="col">Művelet</th>
<?php endif; ?>
                </tr>
            </thead>
            <tbody>
<?php foreach ($receipts as $receipt): ?>
                <tr>
                    <th scope="row" class="text"><?= e($receipt['item_number']) ?></th>
                    <td class="number"><?= $count($receipt['quantity']) ?></td>
                    <td><?= $badge('stock', $receipt['stock_status']) ?></td>
                    <td class="text"><?= e($receipt['location']) ?></td>
                    <td class="text"><?= e($receipt['received_by']) ?><br><?= $time($receipt['received_at']) ?></td>
                    <td class="text"><?= $badge('receipt', $receipt['status']) ?>
<?php if ($receipt['reported_quantity'] !== null): ?>
                        <br>Valós: <?= $count($receipt['reported_quantity']) ?> db
<?php endif; ?>
<?php if ($receipt['corrected_at'] !== null): ?>
                        <br><?= $time($receipt['corrected_at']) ?>
<?php endif; ?>
<?php if ($receipt['correction_reason'] !== null): ?>
                        <br><?= e($receipt['correction_reason']) ?>
<?php endif; ?>
                    </td>
<?php if ($canCorrect): ?>
                    <td>
<?php if ($receipt['status'] === 'VALID'): ?>
                        <button type="button" class="button-secondary" data-action="receipt-correct" data-id="<?= e($receipt['id']) ?>" data-quantity="<?= e($receipt['quantity']) ?>" data-item="<?= e($receipt['item_number']) ?>" data-item-name="<?= e($itemNames[$receipt['item_id']] ?? '') ?>" data-location="<?= e($receipt['location']) ?>" data-needs-js disabled>Javítás<span class="visually-hidden">: <?= e($receipt['item_number']) ?>, <?= e($receipt['quantity']) ?> db</span></button>
<?php endif; ?>
                    </td>
<?php endif; ?>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
</section>
