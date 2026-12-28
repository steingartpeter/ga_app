<?php

declare(strict_types=1);

use App\Domain\User\Permission;

/** @var App\Domain\User\CurrentUser $currentUser A tartalmat a js/mobile/blocks.js tölti be. */
$screenId = null;
$screenPermissions = [
    Permission::StockBlock,
];
require __DIR__ . '/screen_frame.php';
