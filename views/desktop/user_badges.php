<?php declare(strict_types=1); /** @var array<string, mixed> $account A felhasználó állapotjelzői; a jelentést a szöveg hordozza, nem a szín. */ ?>
<ul class="badges">
    <li class="badge <?= $account['status'] === 'ACTIVE' ? 'badge-ok' : 'badge-off' ?>"><?= $account['status'] === 'ACTIVE' ? 'Aktív' : 'Inaktív' ?></li>
<?php if ($account['locked_until'] !== null): ?>
    <li class="badge badge-danger">Zárolva eddig: <time datetime="<?= e($account['locked_until']) ?>"><?= e(local_time($account['locked_until'])) ?></time></li>
<?php endif; ?>
<?php if ($account['temporary_password_expires_at'] !== null): ?>
    <li class="badge badge-warning">Ideiglenes jelszó, <?= strtotime($account['temporary_password_expires_at']) > time() ? 'érvényes eddig:' : 'lejárt ekkor:' ?> <time datetime="<?= e($account['temporary_password_expires_at']) ?>"><?= e(local_time($account['temporary_password_expires_at'])) ?></time></li>
<?php endif; ?>
</ul>
