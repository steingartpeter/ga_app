<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/**
 * Raktári képernyő kerete; a tartalmat a sablonnal azonos nevű js/mobile modul tölti be.
 *
 * @var App\Domain\User\CurrentUser $currentUser
 * @var int|null $screenId a rekord azonosítója
 * @var list<Permission> $screenPermissions amelyek a képernyő műveleteinek láthatóságát eldöntik
 */
$granted = array_filter($screenPermissions, $currentUser->actor->can(...));
$codes = implode(' ', array_map(static fn (Permission $permission): string => $permission->value, $granted));
?>
<div id="screen"<?php if ($screenId !== null): ?> data-id="<?= e($screenId) ?>"<?php endif; ?> data-can="<?= e($codes) ?>"></div>
