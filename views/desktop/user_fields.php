<?php

declare(strict_types=1);

/**
 * A felvétel és az adatlap közös mezői.
 *
 * @var array{roles: list<array<string, mixed>>, owners: list<array<string, mixed>>} $options
 * @var string $displayName
 * @var list<string> $selectedRoles
 * @var list<int> $selectedOwners
 * @var bool $rolesLocked a saját szerepkörök nem módosíthatók
 */
// A szabályok előrejelzéséhez; betartatni a UserRules osztály tartatja be.
$exclusiveRoles = ['owner_user'];
$ownerRoles = ['owner_user', 'purchaser'];
?>
<div class="field">
    <label for="display_name">Megjelenített név</label>
    <input id="display_name" name="display_name" type="text" maxlength="190" required autocomplete="off"
           value="<?= e($displayName) ?>" aria-describedby="display_name-error">
    <p class="field-error" id="display_name-error" data-error-for="display_name"></p>
</div>
<fieldset class="field" aria-describedby="roles-hint roles-error">
    <legend>Szerepkörök</legend>
    <p class="hint" id="roles-hint"><?= $rolesLocked
        ? 'A saját szerepköreit nem módosíthatja; ezt egy másik adminisztrátor teheti meg.'
        : 'Legalább egy kötelező. A tulajdonosi felhasználó szerepkör csak egyedül adható.' ?></p>
    <div class="choices">
<?php foreach ($options['roles'] as $role): ?>
        <label class="choice">
            <input type="checkbox" name="roles" value="<?= e($role['code']) ?>"<?= in_array($role['code'], $selectedRoles, true) ? ' checked' : '' ?><?= $rolesLocked ? ' disabled' : '' ?><?= in_array($role['code'], $exclusiveRoles, true) ? ' data-exclusive' : '' ?><?= in_array($role['code'], $ownerRoles, true) ? ' data-needs-owner' : '' ?>>
            <span><?= e($role['name']) ?></span>
        </label>
<?php endforeach; ?>
    </div>
    <p class="field-error" id="roles-error" data-error-for="roles"></p>
</fieldset>
<fieldset class="field" aria-describedby="owners-hint owner_ids-error">
    <legend>Tulajdonosok</legend>
    <p class="hint" id="owners-hint">A tulajdonosi felhasználóhoz és a beszerzőhöz legalább egy kötelező: csak ezek adatait látja, illetve kezeli.</p>
<?php if ($options['owners'] === []): ?>
    <p>Még nincs felvett tulajdonos.</p>
<?php else: ?>
    <div class="choices choices-scroll">
<?php foreach ($options['owners'] as $owner): ?>
        <label class="choice">
            <input type="checkbox" name="owner_ids" value="<?= e($owner['id']) ?>"<?= in_array($owner['id'], $selectedOwners, true) ? ' checked' : '' ?>>
            <span><?= e($owner['code']) ?> – <?= e($owner['name']) ?><?= $owner['status'] === 'ACTIVE' ? '' : ' (inaktív)' ?></span>
        </label>
<?php endforeach; ?>
    </div>
<?php endif; ?>
    <p class="field-error" id="owner_ids-error" data-error-for="owner_ids"></p>
</fieldset>
