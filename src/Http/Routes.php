<?php

declare(strict_types=1);

namespace App\Http;

use App\Core\Access;
use App\Core\Router;
use App\Core\Surface;
use App\Domain\User\Permission;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BlockingController;
use App\Http\Controllers\InboundFileController;
use App\Http\Controllers\ItemController;
use App\Http\Controllers\NewPartController;
use App\Http\Controllers\NoFitReportController;
use App\Http\Controllers\NoticeController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PutawayController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\ShipmentController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\UserController;

/** Az alkalmazás összes útvonala a hozzáférési szabályával. A leírásuk: docs/api.md. */
final class Routes
{
    public static function register(
        Router $router,
        AuthController $auth,
        UserController $users,
        PageController $pages,
        RequestController $requests,
        ShipmentController $shipments,
        PackageController $packages,
        NoticeController $notices,
        PutawayController $putaway,
        NewPartController $newParts,
        NoFitReportController $reports,
        TransferController $transfers,
        BlockingController $blocking,
        InboundFileController $files,
        ItemController $items,
    ): void {
        $manage = Access::permission(Permission::UserManage);
        $receive = Access::permission(Permission::ReceiptConfirm);
        $authorize = Access::permission(Permission::InboundAuthorize);
        $store = Access::permission(Permission::PutawayConfirm);
        $report = Access::permission(Permission::PutawayReport);
        $reportOrResolve = Access::permission(Permission::PutawayReport, Permission::PutawayResolve);
        $assign = Access::permission(Permission::AssignmentCreate);
        $startTransfer = Access::permission(Permission::TransferStart);
        $manageTransfer = Access::permission(Permission::TransferManage);
        $confirmTransfer = Access::permission(Permission::TransferConfirm);
        $anyTransfer = Access::permission(Permission::TransferConfirm, Permission::TransferStart, Permission::TransferManage);
        $block = Access::permission(Permission::StockBlock);
        $confirmOrBlock = Access::permission(Permission::TransferConfirm, Permission::StockBlock);
        $read = Access::permission(Permission::StockView, Permission::StockViewAll);
        $resolve = Access::permission(Permission::InboundResolve);
        $interfaces = Access::permission(Permission::InterfaceManage);
        $manageItems = Access::permission(Permission::ItemManage, Permission::ItemManageAll);
        $anyone = Access::authenticated();
        $evenTemporary = Access::authenticated(withTemporaryPassword: true);

        foreach (Surface::cases() as $surface) {
            $router->add('GET', $surface->loginPath(), Access::public(), static fn (Context $c) => $pages->login($c, $surface));
            $router->add('GET', $surface->passwordPath(), $evenTemporary, static fn (Context $c) => $pages->password($c, $surface));
            $router->add('GET', $surface->home(), $anyone, static fn (Context $c) => $pages->home($c, $surface));
        }
        $router->add('GET', '/users', $manage, $pages->users(...));
        $router->add('GET', '/users/{id}', $manage, $pages->user(...));

        $router->add('GET', '/inbound', $read, $pages->inbound(...));
        $router->add('GET', '/inbound/pending', $read, $pages->inboundPending(...));
        $router->add('GET', '/inbound/shipments/{id}', $read, $pages->inboundShipment(...));
        $router->add('GET', '/inbound/packages/{id}', $read, $pages->inboundPackage(...));
        $router->add('GET', '/inbound/files', $read, $pages->inboundFiles(...));
        $router->add('GET', '/inbound/files/{id}', $read, $pages->inboundFile(...));
        $router->add('GET', '/items/new', $manageItems, $pages->newItem(...));

        $router->add('GET', '/m/receiving', $receive, $pages->receiving(...));
        $router->add('GET', '/m/shipments/{id}', $receive, $pages->shipment(...));
        $router->add('GET', '/m/shipments/{id}/finish', $receive, $pages->finish(...));
        $router->add('GET', '/m/unpack', $receive, $pages->unpack(...));
        $router->add('GET', '/m/packages/{id}', $receive, $pages->package(...));
        $router->add('GET', '/m/putaway', $store, $pages->putaway(...));
        $router->add('GET', '/m/no-fit', $reportOrResolve, $pages->noFitReports(...));
        $router->add('GET', '/m/no-fit/{id}', $reportOrResolve, $pages->noFitReport(...));
        $router->add('GET', '/m/new-parts', $assign, $pages->newParts(...));
        $router->add('GET', '/m/new-parts/{id}', $assign, $pages->newPart(...));
        $router->add('GET', '/m/transfers', $anyTransfer, $pages->transfers(...));
        $router->add('GET', '/m/transfers/new', $startTransfer, $pages->transferStart(...));
        $router->add('GET', '/m/transfers/{id}', $anyTransfer, $pages->transfer(...));
        $router->add('GET', '/m/blocks', $confirmOrBlock, $pages->blocks(...));
        $router->add('GET', '/m/blocks/new', $block, $pages->blockStart(...));
        $router->add('GET', '/m/blocks/{id}', $confirmOrBlock, $pages->block(...));

        $router->add('POST', '/api/login', Access::public(), $auth->login(...));
        $router->add('POST', '/api/logout', $evenTemporary, $auth->logout(...));
        $router->add('POST', '/api/password', $evenTemporary, $auth->changePassword(...));
        $router->add('GET', '/api/session', Access::authenticated(withoutExpectedUser: true), $auth->session(...));

        $router->add('POST', '/api/requests/cancel', $anyone, $requests->cancel(...));

        $router->add('GET', '/api/users', $manage, $users->index(...));
        $router->add('POST', '/api/users', $manage, $users->create(...));
        $router->add('GET', '/api/users/options', $manage, $users->options(...));
        $router->add('GET', '/api/users/{id}', $manage, $users->show(...));
        $router->add('PUT', '/api/users/{id}', $manage, $users->update(...));
        $router->add('POST', '/api/users/{id}/deactivate', $manage, $users->deactivate(...));
        $router->add('POST', '/api/users/{id}/reactivate', $manage, $users->reactivate(...));
        $router->add('POST', '/api/users/{id}/temporary-password', $manage, $users->issuePassword(...));
        $router->add('POST', '/api/users/{id}/unlock', $manage, $users->unlock(...));

        // Az olvasáshoz az InboundOverview a készlet olvasásának jogát is megköveteli.
        $router->add('GET', '/api/shipments', $receive, $shipments->index(...));
        $router->add('GET', '/api/shipments/{id}', $receive, $shipments->show(...));
        $router->add('GET', '/api/shipments/{id}/differences', $receive, $shipments->differences(...));
        $router->add('POST', '/api/shipments/{id}/arrivals', $receive, $shipments->arrive(...));
        $router->add('POST', '/api/shipments/{id}/finish', $receive, $shipments->finish(...));
        $router->add('GET', '/api/packages', $receive, $packages->waiting(...));
        $router->add('GET', '/api/packages/{id}', $receive, $packages->show(...));
        $router->add('GET', '/api/packages/{id}/item', $receive, $packages->item(...));
        $router->add('GET', '/api/packages/{id}/receipts', $receive, $packages->receipts(...));
        $router->add('POST', '/api/packages/{id}/receipts', $receive, $packages->receive(...));
        $router->add('POST', '/api/packages/{id}/undo-arrival', $receive, $packages->undoArrival(...));
        $router->add('POST', '/api/packages/{id}/done', $receive, $packages->finish(...));
        $router->add('POST', '/api/packages/{id}/reopen', $receive, $packages->reopen(...));
        $router->add('POST', '/api/packages/{id}/lines', $authorize, $packages->addLine(...));
        $router->add('POST', '/api/notices/{id}/unknown-goods', $receive, $notices->reportUnknownGoods(...));
        $router->add('POST', '/api/notices/{id}/packages', $authorize, $notices->addPackage(...));

        $router->add('GET', '/api/inbound/pending-items', $read, $packages->pendingItems(...));

        $router->add('POST', '/api/notices/{id}/close', $resolve, $notices->close(...));
        $router->add('POST', '/api/notices/{id}/reopen', $resolve, $notices->reopen(...));
        $router->add('POST', '/api/notices/{id}/cancel', $resolve, $notices->cancel(...));
        $router->add('POST', '/api/shipments/{id}/close-not-arrived', $resolve, $shipments->closeNotArrived(...));
        $router->add('POST', '/api/shipments/{id}/cancel', $resolve, $shipments->cancel(...));
        $router->add('POST', '/api/unknown-goods/{id}/resolve', $authorize, $notices->resolveUnknownGoods(...));
        $router->add('POST', '/api/receipts/{id}/correct', $resolve, $packages->correctReceipt(...));
        $router->add('POST', '/api/inbound-files/{id}/restart', $interfaces, $files->restart(...));
        $router->add('POST', '/api/inbound-files/{id}/reject', $interfaces, $files->reject(...));
        $router->add('POST', '/api/items', $manageItems, $items->create(...));

        // Az olvasáshoz a StockOverview a készlet olvasásának jogát is megköveteli.
        $router->add('GET', '/api/stock/location', Access::permission(
            Permission::PutawayConfirm,
            Permission::PutawayResolve,
            Permission::TransferStart,
            Permission::StockBlock,
        ), $putaway->location(...));
        $router->add('GET', '/api/locations/free', Access::permission(
            Permission::AssignmentCreate,
            Permission::PutawayResolve,
            Permission::TransferStart,
            Permission::TransferManage,
        ), $putaway->freeLocations(...));
        $router->add('GET', '/api/putaway/target', $store, $putaway->target(...));
        $router->add('POST', '/api/putaways', $store, $putaway->putAway(...));

        $router->add('GET', '/api/new-parts', $assign, $newParts->index(...));
        $router->add('GET', '/api/new-parts/{id}', $assign, $newParts->show(...));
        $router->add('GET', '/api/new-parts/{id}/item', $assign, $newParts->item(...));
        $router->add('PUT', '/api/items/{id}/dimensions', $assign, $newParts->recordDimensions(...));
        $router->add('POST', '/api/assignments', $assign, $newParts->assign(...));

        $router->add('GET', '/api/no-fit-reports', $reportOrResolve, $reports->index(...));
        $router->add('GET', '/api/no-fit-reports/{id}', $reportOrResolve, $reports->show(...));
        $router->add('POST', '/api/no-fit-reports', $report, $reports->report(...));
        $router->add('POST', '/api/no-fit-reports/{id}/cancel', $reportOrResolve, $reports->cancel(...));
        // A rendezéshez a transfer.start is kell; az útvonal csak „bármelyik elég” szabályt ismer, ezt a szolgáltatás vizsgálja.
        $router->add('POST', '/api/no-fit-reports/{id}/resolve', Access::permission(Permission::PutawayResolve), $reports->resolve(...));

        $router->add('GET', '/api/transfers', $anyTransfer, $transfers->index(...));
        $router->add('GET', '/api/transfers/{id}', $anyTransfer, $transfers->show(...));
        $router->add('GET', '/api/transfers/{id}/item', $confirmTransfer, $transfers->item(...));
        $router->add('POST', '/api/transfers', $startTransfer, $transfers->start(...));
        $router->add('POST', '/api/transfers/{id}/pick-up', $confirmTransfer, $transfers->pickUp(...));
        $router->add('POST', '/api/transfers/{id}/confirm', $confirmTransfer, $transfers->confirm(...));
        $router->add('POST', '/api/transfers/{id}/change-target', $manageTransfer, $transfers->changeTarget(...));
        $router->add('POST', '/api/transfers/{id}/previous-target-empty', $confirmTransfer, $transfers->previousTargetEmpty(...));
        $router->add('POST', '/api/transfers/{id}/cancel', $manageTransfer, $transfers->cancel(...));

        $router->add('GET', '/api/blocks', $confirmOrBlock, $blocking->index(...));
        $router->add('GET', '/api/blocks/target', $block, $blocking->target(...));
        $router->add('GET', '/api/blocks/{id}', $confirmOrBlock, $blocking->show(...));
        $router->add('POST', '/api/blocks', $block, $blocking->startBlock(...));
        $router->add('POST', '/api/unblocks', $block, $blocking->startUnblock(...));
        $router->add('POST', '/api/blocks/{id}/confirm', $confirmOrBlock, $blocking->confirmBlock(...));
        $router->add('POST', '/api/unblocks/{id}/confirm', $confirmOrBlock, $blocking->confirmUnblock(...));
        $router->add('POST', '/api/blocks/{id}/cancel', $block, $blocking->cancel(...));
    }
}
