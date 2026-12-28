<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser @var int $itemId A tartalmat a js/mobile/new-part.js tölti be. */
$screenId = $itemId;
$screenPermissions = [
    Permission::PutawayConfirm,
    Permission::PutawayReport,
    Permission::PutawayResolve,
    Permission::TransferConfirm,
    Permission::TransferStart,
    Permission::TransferManage,
];
require __DIR__ . '/screen_frame.php';
