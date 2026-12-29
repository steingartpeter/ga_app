<?php

declare(strict_types=1);

/** @var array{size: int} $list A szűrőűrlap közös mezője. */
$sizes = array_unique([25, 50, 100, 200, $list['size']]);
sort($sizes);
?>
        <div class="field">
            <label for="size">Sor laponként</label>
            <select id="size" name="size">
<?php foreach ($sizes as $size): ?>
                <option<?= $size === $list['size'] ? ' selected' : '' ?>><?= e($size) ?></option>
<?php endforeach; ?>
            </select>
        </div>
