<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser A tartalmat a js/mobile/putaway.js tölti be. */
$screenId = null;
$screenPermissions = [
    Permission::PutawayReport,
    Permission::PutawayResolve,
    Permission::TransferConfirm,
    Permission::TransferStart,
    Permission::TransferManage,
];
require __DIR__ . '/screen_frame.php';
