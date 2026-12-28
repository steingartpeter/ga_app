<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser A tartalmat a js/mobile/block-start.js tölti be. */
$screenId = null;
$screenPermissions = [
    Permission::StockBlock,
    Permission::PutawayReport,
    Permission::PutawayResolve,
    Permission::TransferConfirm,
    Permission::TransferStart,
    Permission::TransferManage,
];
require __DIR__ . '/screen_frame.php';
