<?php

declare(strict_types=1);

/**
 * @var array{users: list<array<string, mixed>>, page: int, size: int, total: int} $list
 * @var array{q: string|null, status: string|null} $filter
 * @var array{roles: list<array<string, mixed>>, owners: list<array<string, mixed>>} $options
 */
$roleNames = array_column($options['roles'], 'name', 'code');
$isFiltered = $filter['q'] !== null || $filter['status'] !== null;
$lastPage = max(1, (int) ceil($list['total'] / $list['size']));
$first = ($list['page'] - 1) * $list['size'] + 1;
$pageUrl = static fn (int $page): string => '/users?' . http_build_query(
    array_filter($filter, static fn (?string $value): bool => $value !== null) + ['size' => $list['size'], 'page' => $page],
);
$sizes = array_unique([25, 50, 100, 200, $list['size']]);
sort($sizes);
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
        <div class="field">
            <label for="size">Sor laponként</label>
            <select id="size" name="size">
<?php foreach ($sizes as $size): ?>
                <option<?= $size === $list['size'] ? ' selected' : '' ?>><?= e($size) ?></option>
<?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="button-secondary">Szűrés</button>
<?php if ($isFiltered): ?>
        <a class="button button-secondary" href="/users">Szűrők törlése</a>
<?php endif; ?>
    </form>
    <button type="button" id="new-user" data-needs-js disabled>Új felhasználó</button>
</div>

<?php if ($list['users'] === []): ?>
<p class="message"><?= $list['total'] > 0 ? 'Ezen a lapon már nincs felhasználó.' : 'Nincs a szűrésnek megfelelő felhasználó.' ?>
<?php if ($list['total'] > 0): ?> <a href="<?= e($pageUrl(1)) ?>">Első lap</a><?php endif; ?></p>
<?php else: ?>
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
<nav class="pager" aria-label="Lapozás">
    <p>Összesen <?= e($list['total']) ?> felhasználó, ebből látható: <?= e($first) ?>–<?= e($first + count($list['users']) - 1) ?>.</p>
<?php if ($lastPage > 1): ?>
    <p class="pager-links">
<?php if ($list['page'] > 1): ?>
        <a class="button button-secondary" rel="prev" href="<?= e($pageUrl($list['page'] - 1)) ?>">Előző lap</a>
<?php endif; ?>
        <span><?= e($list['page']) ?>. lap / <?= e($lastPage) ?></span>
<?php if ($list['page'] < $lastPage): ?>
        <a class="button button-secondary" rel="next" href="<?= e($pageUrl($list['page'] + 1)) ?>">Következő lap</a>
<?php endif; ?>
    </p>
<?php endif; ?>
</nav>
<?php endif; ?>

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
