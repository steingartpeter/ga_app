<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser @var int $packageId A tartalmat a js/mobile/package.js tölti be. */
$screenId = $packageId;
$screenPermissions = [
    Permission::InboundAuthorize,
    Permission::PutawayReport,
    Permission::PutawayResolve,
    Permission::TransferConfirm,
    Permission::TransferStart,
    Permission::TransferManage,
];
require __DIR__ . '/screen_frame.php';
