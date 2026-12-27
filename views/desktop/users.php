<?php /** @var array{users: list<array<string, mixed>>, total: int} $list A képernyő a 2. szakaszban készül. */ ?>
<p>Összesen: <?= e($list['total']) ?></p>
<ul>
<?php foreach ($list['users'] as $user): ?>
    <li><a href="/users/<?= e($user['id']) ?>"><?= e($user['display_name']) ?></a> (<?= e($user['username']) ?>)</li>
<?php endforeach; ?>
</ul>
