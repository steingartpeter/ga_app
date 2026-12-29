<?php

declare(strict_types=1);

/**
 * @var array{users: list<array<string, mixed>>, page: int, size: int, total: int} $list
 * @var array{q: string|null, status: string|null} $filter
 * @var array{roles: list<array<string, mixed>>, owners: list<array<string, mixed>>} $options
 */
$roleNames = array_column($options['roles'], 'name', 'code');
$isFiltered = $filter['q'] !== null || $filter['status'] !== null;
?>
<div class="toolbar">
    <form class="filters" method="get" action="/users" role="search">
        <div class="field">
            <label for="q">Név vagy felhasználónév</label>
            <input id="q" name="q" type="search" maxlength="190" autocomplete="off" value="<?= e($filter['q']) ?>">
        </div>
        <div class="field">
            <label for="status">Állapot</label>
            <select id="status" name="status">
                <option value="">Mind</option>
                <option value="ACTIVE"<?= $filter['status'] === 'ACTIVE' ? ' selected' : '' ?>>Aktív</option>
                <option value="INACTIVE"<?= $filter['status'] === 'INACTIVE' ? ' selected' : '' ?>>Inaktív</option>
            </select>
        </div>
<?php require __DIR__ . '/page_size.php'; ?>
        <button type="submit" class="button-secondary">Szűrés</button>
<?php if ($isFiltered): ?>
        <a class="button button-secondary" href="/users">Szűrők törlése</a>
<?php endif; ?>
    </form>
    <button type="button" id="new-user" data-needs-js disabled>Új felhasználó</button>
</div>

<?php if ($list['users'] !== []): ?>
<div class="table-scroll" role="region" aria-label="Felhasználók táblázata" tabindex="0">
    <table>
        <thead>
            <tr>
                <th scope="col">Név</th>
                <th scope="col">Felhasználónév</th>
                <th scope="col">Szerepkörök</th>
                <th scope="col">Állapot</th>
                <th scope="col">Utolsó belépés</th>
            </tr>
        </thead>
        <tbody>
<?php foreach ($list['users'] as $account): ?>
            <tr>
                <th scope="row"><a href="/users/<?= e($account['id']) ?>"><?= e($account['display_name']) ?></a></th>
                <td><?= e($account['username']) ?></td>
                <td><?= e(implode(', ', array_map(static fn (string $code): string => $roleNames[$code] ?? $code, $account['roles']))) ?></td>
                <td><?php require __DIR__ . '/user_badges.php'; ?></td>
                <td class="nowrap"><?= $account['last_login_at'] === null ? 'még nem lépett be' : e(local_time($account['last_login_at'])) ?></td>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php
$pager = [
    'path' => '/users', 'query' => $filter, 'list' => $list, 'count' => count($list['users']),
    'noun' => 'felhasználó', 'empty' => 'Nincs a szűrésnek megfelelő felhasználó.',
];
require __DIR__ . '/pager.php';
?>

<dialog id="new-user-dialog" class="dialog dialog-wide" aria-labelledby="new-user-title">
    <h2 id="new-user-title">Új felhasználó</h2>
    <form id="new-user-form" class="form" method="post" novalidate>
        <div data-form-message role="alert"></div>
        <div class="field">
            <label for="username">Felhasználónév</label>
            <input id="username" name="username" type="text" maxlength="64" required autocomplete="off" autocapitalize="none"
                   spellcheck="false" aria-describedby="username-hint username-error">
            <p class="hint" id="username-hint">3–64 karakter: ékezet nélküli betű, számjegy, pont, kötőjel, aláhúzás; betűvel vagy számjeggyel kezdődik. Később nem módosítható.</p>
            <p class="field-error" id="username-error" data-error-for="username"></p>
        </div>
<?php $displayName = ''; $selectedRoles = []; $selectedOwners = []; $rolesLocked = false; require __DIR__ . '/user_fields.php'; ?>
        <p class="hint">Mentés után a rendszer ideiglenes jelszót ad, amelyet egyszer mutat meg.</p>
        <div class="dialog-actions">
            <button type="button" class="button-secondary" data-close-dialog>Mégse</button>
            <button type="submit">Felvétel</button>
        </div>
    </form>
</dialog>
