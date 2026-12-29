<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/**
 * @var array<string, mixed> $shipment
 * @var array<string, list<array<string, mixed>>> $differences
 * @var App\Domain\User\CurrentUser $currentUser
 */
['badge' => $badge, 'day' => $day, 'time' => $time, 'count' => $count] = require __DIR__ . '/inbound_format.php';
$canResolve = $currentUser->actor->can(Permission::InboundResolve);
$canAuthorize = $currentUser->actor->can(Permission::InboundAuthorize);
$isManual = $shipment['source'] === 'MANUAL';
$isAnnounced = array_all($shipment['notices'], static fn (array $notice): bool => $notice['status'] === 'ANNOUNCED');
$of = static fn (array $rows, int $noticeId): array => array_values(array_filter(
    $rows,
    static fn (array $row): bool => $row['notice_id'] === $noticeId,
));
?>
<p><a href="/inbound">Vissza a beérkezésekhez</a></p>
<section class="card" aria-labelledby="shipment-title">
    <h2 id="shipment-title"><?= e($shipment['shipment_number']) ?></h2>
    <dl class="facts">
        <div><dt>Forrás</dt><dd><?= $isManual ? 'Kézi avizó' : 'Kollilista' ?></dd></div>
        <div><dt>Fuvarozó</dt><dd><?= e($shipment['carrier_name'] ?? '–') ?></dd></div>
        <div><dt>Rendszám</dt><dd><?= e($shipment['vehicle_plate'] ?? '–') ?></dd></div>
        <div><dt>Indulás</dt><dd><?= $day($shipment['departed_on']) ?></dd></div>
        <div><dt>Felvéve</dt><dd><?= $time($shipment['created_at']) ?></dd></div>
    </dl>
<?php if ($isAnnounced && $canResolve): ?>
    <div class="actions" role="group" aria-label="A teljes szállítmány műveletei">
        <button type="button" class="button-secondary" data-action="shipment-not-arrived" data-id="<?= e($shipment['id']) ?>" data-name="<?= e($shipment['shipment_number']) ?>" data-needs-js disabled>Nem érkezett meg, lezárás</button>
        <button type="button" class="button-danger" data-action="shipment-cancel" data-id="<?= e($shipment['id']) ?>" data-name="<?= e($shipment['shipment_number']) ?>" data-needs-js disabled>Szállítmány visszavonása</button>
    </div>
<?php endif; ?>
</section>

<?php foreach ($shipment['notices'] as $notice): ?>
<?php
$id = $notice['id'];
$status = $notice['status'];
$name = "{$shipment['shipment_number']}, {$notice['owner_name']}";
$packages = $of($shipment['packages'], $id);
$missing = $of($differences['missing_packages'], $id);
$untouched = $of($differences['packages_without_stock'], $id);
$lines = $of($differences['lines'], $id);
$goods = $of($differences['unknown_goods'], $id);
$hasOpenGoods = array_any($goods, static fn (array $each): bool => $each['status'] === 'OPEN');
$isOpen = $status === 'ANNOUNCED' || $status === 'RECEIVING';
// Várt avizónál még minden kolli hiányzik, visszavontnál pedig nincs mit számon kérni.
$showsDifferences = in_array($status, ['RECEIVING', 'DISCREPANCY', 'CLOSED'], true);
$canCancel = $status === 'RECEIVING' && $isManual && !$hasOpenGoods
    && array_all($packages, static fn (array $each): bool => !$each['has_receipts'] && !$each['has_open_no_fit']);
?>
<section class="card" aria-labelledby="notice-<?= e($id) ?>">
    <h2 id="notice-<?= e($id) ?>"><?= e($notice['owner_name']) ?> <?= $badge('notice', $status) ?></h2>
    <dl class="facts">
        <div><dt>Érkezett kolli</dt><dd><?= $count($notice['arrived_count']) ?> / <?= $count($notice['package_count']) ?></dd></div>
        <div><dt>Kipakolva</dt><dd><?= $count($notice['done_count']) ?></dd></div>
<?php if (($notice['original_notice_id'] ?? null) !== null): ?>
        <div><dt>Eredeti avizó azonosítója</dt><dd><?= e($notice['original_notice_id']) ?></dd></div>
<?php endif; ?>
<?php if (($notice['closed_at'] ?? null) !== null): ?>
        <div><dt><?= $status === 'CANCELLED' ? 'Visszavonva' : 'Lezárva' ?></dt><dd><?= $time($notice['closed_at']) ?></dd></div>
<?php endif; ?>
<?php if (($notice['closing_note'] ?? null) !== null): ?>
        <div><dt>Megjegyzés</dt><dd><?= e($notice['closing_note']) ?></dd></div>
<?php endif; ?>
    </dl>

<?php if ($showsDifferences): ?>
    <h3>Eltérések</h3>
<?php if ($status === 'RECEIVING'): ?>
    <p class="hint">Az átvétel még tart, ezért a lista változhat: a ki nem pakolt áru is eltérésként látszik.</p>
<?php endif; ?>
<?php if ($missing === [] && $untouched === [] && $lines === []): ?>
    <p>Nincs mennyiségi eltérés.</p>
<?php endif; ?>
<?php foreach (['Hiányzó kollik' => $missing, 'Kipakolva, de betárolt áru nélkül' => $untouched] as $label => $rows): ?>
<?php if ($rows !== []): ?>
    <h4><?= e($label) ?> (<?= $count(count($rows)) ?>)</h4>
    <ul class="inline-list">
<?php foreach ($rows as $row): ?>
        <li><a href="/inbound/packages/<?= e($row['id']) ?>"><?= e($row['package_number']) ?></a></li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php endforeach; ?>
<?php if ($lines !== []): ?>
    <h4>Eltérő tételek (<?= $count(count($lines)) ?>)</h4>
    <div class="table-scroll" role="region" aria-label="Eltérő tételek: <?= e($notice['owner_name']) ?>" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col">Kolli</th>
                    <th scope="col">Cikk</th>
                    <th scope="col" class="number">Várt</th>
                    <th scope="col" class="number">Átvett</th>
                    <th scope="col" class="number">Különbség</th>
                    <th scope="col" class="number">Sérült</th>
                    <th scope="col" class="number">Visszatartott</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($lines as $line): $difference = $line['received_quantity'] - $line['expected_quantity']; ?>
                <tr>
                    <td class="text"><a href="/inbound/packages/<?= e($line['package_id']) ?>"><?= e($line['package_number']) ?></a></td>
                    <th scope="row" class="text"><?= e($line['item_number']) ?><br><span class="muted"><?= e($line['item_name']) ?></span><?php if ($line['origin'] === 'UNADVISED'): ?> <span class="badge badge-warning">Nem avizált</span><?php endif; ?></th>
                    <td class="number"><?= $count($line['expected_quantity']) ?></td>
                    <td class="number"><?= $count($line['received_quantity']) ?></td>
                    <td class="number"><strong><?= $difference > 0 ? '+' : '' ?><?= $count($difference) ?></strong></td>
                    <td class="number"><?= $count($line['damaged_quantity']) ?></td>
                    <td class="number"><?= $count($line['on_hold_quantity']) ?></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php endif; ?>
<?php if ($goods !== []): ?>
    <h3>Ismeretlen áru (<?= $count(count($goods)) ?>)</h3>
    <ul class="entries">
<?php foreach ($goods as $each): ?>
        <li>
            <p><?= $badge('goods', $each['status']) ?> <strong><?= $count($each['quantity']) ?> db</strong> <?= e($each['description']) ?></p>
            <p class="hint">Jelezve: <?= $time($each['reported_at']) ?><?php if (($each['resolution_note'] ?? null) !== null): ?>. Lezárás: <?= e($each['resolution_note']) ?><?php endif; ?></p>
<?php if ($each['status'] === 'OPEN' && $canAuthorize): ?>
            <button type="button" class="button-secondary" data-action="goods-resolve" data-id="<?= e($each['id']) ?>" data-name="<?= e($each['quantity']) ?> db, <?= e($each['description']) ?>" data-needs-js disabled>Jelzés lezárása</button>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>

<?php if ($status === 'DISCREPANCY' && $canResolve): ?>
<?php if ($hasOpenGoods): ?>
    <p class="message message-warning">Az eltérés a nyitott ismeretlenáru-jelzések lezárása után zárható le.</p>
<?php endif; ?>
    <div class="actions" role="group" aria-label="Döntés az eltérésről: <?= e($notice['owner_name']) ?>">
<?php if (!$hasOpenGoods): ?>
        <button type="button" data-action="notice-close" data-id="<?= e($id) ?>" data-name="<?= e($name) ?>" data-needs-js disabled>Eltérés lezárása</button>
<?php endif; ?>
        <button type="button" class="button-secondary" data-action="notice-reopen" data-id="<?= e($id) ?>" data-name="<?= e($name) ?>" data-needs-js disabled>Visszaadás átvételre</button>
    </div>
<?php endif; ?>
<?php if ($canCancel && $canResolve): ?>
    <div class="actions">
        <button type="button" class="button-danger" data-action="notice-cancel" data-id="<?= e($id) ?>" data-name="<?= e($name) ?>" data-needs-js disabled>Kézi avizó megszüntetése</button>
    </div>
<?php endif; ?>

    <h3>Kollik</h3>
<?php if ($packages === []): ?>
    <p>Az avizón nincs kolli.</p>
<?php else: ?>
    <div class="table-scroll" role="region" aria-label="Kollik: <?= e($notice['owner_name']) ?>" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col">Kolli</th>
                    <th scope="col">Típus</th>
                    <th scope="col">Állapot</th>
                    <th scope="col">Zóna</th>
                    <th scope="col">Megérkezett</th>
                    <th scope="col" class="number">Betárolt tétel</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($packages as $package): ?>
                <tr>
                    <th scope="row" class="text"><a href="/inbound/packages/<?= e($package['id']) ?>"><?= e($package['package_number']) ?></a><?php if ($package['origin'] === 'UNADVISED'): ?> <span class="badge badge-warning">Nem avizált</span><?php endif; ?></th>
                    <td class="text"><?= e($package['package_type'] ?? '–') ?></td>
                    <td><?= $badge('package', $package['status']) ?><?php if ($package['has_open_no_fit']): ?> <span class="badge badge-warning">Nem fér el</span><?php endif; ?></td>
                    <td class="text"><?= e($package['zone'] ?? '–') ?></td>
                    <td class="nowrap"><?= $time($package['arrived_at']) ?></td>
                    <td class="number"><?= $count($package['received_line_count']) ?> / <?= $count($package['line_count']) ?></td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php if ($isOpen && $canAuthorize): ?>
    <div class="actions">
        <button type="button" class="button-secondary" data-action="package-add" data-id="<?= e($id) ?>" data-name="<?= e($name) ?>" data-needs-js disabled>Kolli felvétele</button>
    </div>
<?php endif; ?>
</section>
<?php endforeach; ?>
