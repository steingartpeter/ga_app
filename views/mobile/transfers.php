<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser A tartalmat a js/mobile/transfers.js tölti be. */
$screenId = null;
$screenPermissions = [
    Permission::TransferStart,
];
require __DIR__ . '/screen_frame.php';
