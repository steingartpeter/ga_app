<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser @var int $taskId A tartalmat a js/mobile/transfer.js tölti be. */
$screenId = $taskId;
$screenPermissions = [
    Permission::ReceiptConfirm,
    Permission::TransferConfirm,
    Permission::TransferManage,
    Permission::PutawayReport,
    Permission::PutawayResolve,
];
require __DIR__ . '/screen_frame.php';
