<?php

declare(strict_types=1);

/**
 * @var array<string, mixed> $account
 * @var array{roles: list<array<string, mixed>>, owners: list<array<string, mixed>>} $options
 * @var App\Domain\User\CurrentUser $currentUser
 */
$isOwn = $account['id'] === $currentUser->user->id;
$isActive = $account['status'] === 'ACTIVE';
?>
<p><a href="/users">Vissza a felhasználók listájához</a></p>
<section class="card" aria-labelledby="account-title">
    <h2 id="account-title"><?= e($account['display_name']) ?></h2>
    <dl class="facts">
        <div><dt>Felhasználónév</dt><dd><?= e($account['username']) ?></dd></div>
        <div><dt>Állapot</dt><dd><?php require __DIR__ . '/user_badges.php'; ?></dd></div>
        <div><dt>Utolsó belépés</dt><dd><?= $account['last_login_at'] === null ? 'még nem lépett be' : e(local_time($account['last_login_at'])) ?></dd></div>
    </dl>
</section>

<div class="columns">
<section class="card" aria-labelledby="edit-title">
    <h2 id="edit-title">Adatok és jogosultságok</h2>
    <form id="user-form" class="form" method="post" novalidate autocomplete="off" data-id="<?= e($account['id']) ?>" data-version="<?= e($account['version']) ?>"
          data-name="<?= e($account['display_name']) ?>" data-username="<?= e($account['username']) ?>"<?= $isOwn ? ' data-own' : '' ?>>
        <div data-form-message role="alert"></div>
<?php
$displayName = $account['display_name'];
$selectedRoles = $account['roles'];
$selectedOwners = $account['owner_ids'];
$rolesLocked = $isOwn;
require __DIR__ . '/user_fields.php';
?>
        <p class="message"><?= $isOwn
            ? 'Ha a saját tulajdonosait módosítja, a rendszer minden eszközén kilépteti, és újra be kell lépnie.'
            : 'A szerepkörök vagy a tulajdonosok módosítása után a rendszer a felhasználót minden eszközén kilépteti. A név módosítása nem jár kiléptetéssel.' ?></p>
        <button type="submit" data-needs-js disabled>Mentés</button>
    </form>
</section>

<section class="card" aria-labelledby="actions-title">
    <h2 id="actions-title">Fiókműveletek</h2>
    <div data-actions-message role="alert"></div>
<?php if ($isOwn): ?>
    <p>Ez a saját fiókja. Inaktiválni, feloldani és ideiglenes jelszót adni hozzá csak másik adminisztrátor tud.</p>
    <p><a class="button button-secondary" href="/password">Saját jelszó cseréje</a></p>
<?php else: ?>
<?php if ($account['locked_until'] !== null): ?>
    <div class="action">
        <p>A fiók a hibás próbálkozások miatt átmenetileg zárolt. A zárolás magától is megszűnik.</p>
        <button type="button" class="button-secondary" data-action="unlock" data-needs-js disabled>Zárolás feloldása</button>
    </div>
<?php endif; ?>
<?php if ($isActive): ?>
    <div class="action">
        <p>Elfelejtett jelszónál: a mostani jelszó érvényét veszti, a felhasználó minden eszközén kilép, a zárolása megszűnik.</p>
        <button type="button" class="button-secondary" data-action="temporary-password" data-needs-js disabled>Ideiglenes jelszó kiadása</button>
    </div>
    <div class="action">
        <p>Távozó munkatársnál: a felhasználó azonnal kilép, és nem tud belépni. Később visszaállítható.</p>
        <button type="button" class="button-danger" data-action="deactivate" data-needs-js disabled>Inaktiválás</button>
    </div>
<?php else: ?>
    <div class="action">
        <p>A fiók inaktív. Visszaállítás után a felhasználó a korábbi jelszavával és jogaival léphet be. Ideiglenes jelszó csak aktív fióknak adható.</p>
        <button type="button" class="button-secondary" data-action="reactivate" data-needs-js disabled>Visszaállítás</button>
    </div>
<?php endif; ?>
<?php endif; ?>
</section>
</div>
