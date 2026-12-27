<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser @var int $shipmentId A tartalmat a js/mobile/shipment.js tölti be. */
?>
<div id="screen" data-id="<?= e($shipmentId) ?>"<?= $currentUser->actor->can(Permission::InboundAuthorize) ? ' data-authorize' : '' ?>></div>
