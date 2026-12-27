<?php

declare(strict_types=1);

namespace App\Domain\User;

enum Permission: string
{
    case OwnerManage = 'owner.manage';
    case ItemManage = 'item.manage';
    case ItemManageAll = 'item.manage_all';
    case LocationManage = 'location.manage';
    case PutawayConfirm = 'putaway.confirm';
    case PutawayReport = 'putaway.report';
    case PutawayResolve = 'putaway.resolve';
    case TransferStart = 'transfer.start';
    case TransferManage = 'transfer.manage';
    case TransferConfirm = 'transfer.confirm';
    case AssignmentCreate = 'assignment.create';
    case AssignmentRelease = 'assignment.release';
    case StockBlock = 'stock.block';
    case LocationLock = 'location.lock';
    case StockScrap = 'stock.scrap';
    case StockView = 'stock.view';
    case StockViewAll = 'stock.view_all';
    case ReceiptConfirm = 'receipt.confirm';
    case InboundAuthorize = 'inbound.authorize';
    case InboundResolve = 'inbound.resolve';
    case InboundViewValue = 'inbound.view_value';
    case InterfaceManage = 'interface.manage';
    case UserManage = 'user.manage';

    /*
     * Szándékosan nincs a permissions táblában, így szerepkörhöz sem rendelhető: készletet csak az
     * automatikus rendelésfeldolgozás foglalhat, amely a jogot a saját Actor példányában kapja meg.
     */
    case StockReserve = 'stock.reserve';
}
