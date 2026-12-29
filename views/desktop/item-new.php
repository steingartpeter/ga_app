<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/**
 * @var list<array{id: int, code: string, name: string}> $owners
 * @var array{owner_id: int|null, item_number: string|null, file_id: int|null} $prefill
 * @var App\Domain\User\CurrentUser $currentUser
 */
$selected = $prefill['owner_id'] ?? (count($owners) === 1 ? $owners[0]['id'] : null);
$canRestart = $currentUser->actor->can(Permission::InterfaceManage);
?>
<?php if ($prefill['file_id'] !== null): ?>
<p><a href="/inbound/files/<?= e($prefill['file_id']) ?>">Vissza a fájlhoz</a></p>
<?php endif; ?>
<?php if ($owners === []): ?>
<p class="message">Nincs olyan aktív tulajdonos, akinek a cikkeit kezelheti. Forduljon az adminisztrátorhoz.</p>
<?php else: ?>
<div class="card card-narrow">
    <form id="item-form" class="form" method="post" novalidate autocomplete="off"<?php if ($prefill['file_id'] !== null): ?> data-file-id="<?= e($prefill['file_id']) ?>"<?php endif; ?><?= $canRestart ? ' data-can-restart' : '' ?>>
        <div data-form-message role="alert"></div>
<?php if ($prefill['file_id'] !== null): ?>
        <p class="hint"><?= $canRestart
            ? 'Felvétel után a fájl adatlapjára jut vissza, ott indíthatja újra a fájlt.'
            : 'Felvétel után a fájl adatlapjára jut vissza. A fájlt az adminisztrátor indítja újra.' ?></p>
<?php endif; ?>
        <div class="field">
            <label for="owner_id">Tulajdonos</label>
            <select id="owner_id" name="owner_id" required aria-describedby="owner_id-error">
                <option value="">Válasszon</option>
<?php foreach ($owners as $owner): ?>
                <option value="<?= e($owner['id']) ?>"<?= $owner['id'] === $selected ? ' selected' : '' ?>><?= e($owner['code']) ?> – <?= e($owner['name']) ?></option>
<?php endforeach; ?>
            </select>
            <p class="field-error" id="owner_id-error" data-error-for="owner_id"></p>
        </div>
        <div class="field">
            <label for="item_number">Cikkszám</label>
            <input id="item_number" name="item_number" type="text" maxlength="64" required autocomplete="off" spellcheck="false"
                   value="<?= e($prefill['item_number']) ?>" aria-describedby="item_number-hint item_number-error">
            <p class="hint" id="item_number-hint">A betűk mentéskor nagybetűssé alakulnak.</p>
            <p class="field-error" id="item_number-error" data-error-for="item_number"></p>
        </div>
        <div class="field">
            <label for="name">Megnevezés</label>
            <input id="name" name="name" type="text" maxlength="190" required autocomplete="off" aria-describedby="name-error">
            <p class="field-error" id="name-error" data-error-for="name"></p>
        </div>
        <div class="field">
            <label for="barcode">Vonalkód (elhagyható)</label>
            <input id="barcode" name="barcode" type="text" maxlength="64" autocomplete="off" spellcheck="false" aria-describedby="barcode-error">
            <p class="field-error" id="barcode-error" data-error-for="barcode"></p>
        </div>
        <button type="submit" data-needs-js disabled>Felvétel</button>
    </form>
</div>
<?php endif; ?>
