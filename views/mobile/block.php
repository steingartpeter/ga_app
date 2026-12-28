<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser @var int $taskId A tartalmat a js/mobile/block.js tölti be. */
$screenId = $taskId;
$screenPermissions = [
    Permission::StockBlock,
    Permission::PutawayReport,
    Permission::PutawayResolve,
    Permission::TransferConfirm,
    Permission::TransferStart,
    Permission::TransferManage,
];
require __DIR__ . '/screen_frame.php';
