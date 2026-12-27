<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser @var int $packageId A tartalmat a js/mobile/package.js tölti be. */
?>
<div id="screen" data-id="<?= e($packageId) ?>"<?= $currentUser->actor->can(Permission::InboundAuthorize) ? ' data-authorize' : '' ?>></div>
