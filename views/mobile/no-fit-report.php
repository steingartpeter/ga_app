<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser @var int $reportId A tartalmat a js/mobile/no-fit-report.js tölti be. */
$screenId = $reportId;
$screenPermissions = [
    Permission::ReceiptConfirm,
    Permission::PutawayResolve,
    Permission::TransferStart,
    Permission::TransferConfirm,
    Permission::TransferManage,
    Permission::StockBlock,
];
require __DIR__ . '/screen_frame.php';
