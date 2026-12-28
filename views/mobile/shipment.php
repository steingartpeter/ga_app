<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser @var int $shipmentId A tartalmat a js/mobile/shipment.js tölti be. */
$screenId = $shipmentId;
$screenPermissions = [
    Permission::InboundAuthorize,
];
require __DIR__ . '/screen_frame.php';
