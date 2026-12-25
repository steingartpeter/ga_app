<?php

declare(strict_types=1);

namespace App\Domain\Shared;

/** Géppel olvasható hibakódok; a JSON válasz error.code mezőjébe kerülnek. */
enum ErrorCode: string
{
    case Forbidden = 'FORBIDDEN';
    case InvalidInput = 'INVALID_INPUT';
    case Busy = 'BUSY_TRY_AGAIN';

    case RequestIdReused = 'REQUEST_ID_REUSED';
    case ConcurrentChange = 'CONCURRENT_CHANGE';

    case OwnerNotFound = 'OWNER_NOT_FOUND';
    case OwnerInactive = 'OWNER_INACTIVE';

    case ItemNotFound = 'ITEM_NOT_FOUND';
    case ItemAmbiguous = 'ITEM_AMBIGUOUS';
    case ItemNumberExists = 'ITEM_NUMBER_EXISTS';
    case ItemBarcodeExists = 'ITEM_BARCODE_EXISTS';
    case ItemStatusNotAllowed = 'ITEM_STATUS_NOT_ALLOWED';
    case ItemStatusChangeNotAllowed = 'ITEM_STATUS_CHANGE_NOT_ALLOWED';
    case ItemNotClosable = 'ITEM_NOT_CLOSABLE';
    case ItemHasNoLocation = 'ITEM_HAS_NO_LOCATION';
    case ItemHasLocation = 'ITEM_HAS_LOCATION';
    case ItemHasNoDimensions = 'ITEM_HAS_NO_DIMENSIONS';
    case ItemHasNoFitReport = 'ITEM_HAS_NO_FIT_REPORT';
    case ItemInTransfer = 'ITEM_IN_TRANSFER';

    case LocationNotFound = 'LOCATION_NOT_FOUND';
    case LocationWrongType = 'LOCATION_WRONG_TYPE';
    case LocationStatusNotAllowed = 'LOCATION_STATUS_NOT_ALLOWED';
    case LocationNotUsable = 'LOCATION_NOT_USABLE';
    case LocationNotFree = 'LOCATION_NOT_FREE';
    case WrongLocation = 'WRONG_LOCATION';
    case WrongItem = 'WRONG_ITEM';

    case InsufficientStock = 'INSUFFICIENT_STOCK';
    case QuantityLimitExceeded = 'QUANTITY_LIMIT_EXCEEDED';
    case InsufficientReservation = 'INSUFFICIENT_RESERVATION';

    case ReportNotFound = 'REPORT_NOT_FOUND';
    case ReportClosed = 'REPORT_CLOSED';
    case TaskNotFound = 'TASK_NOT_FOUND';
    case TaskClosed = 'TASK_CLOSED';
    case TaskWrongType = 'TASK_WRONG_TYPE';
    case TaskNotPickedUp = 'TASK_NOT_PICKED_UP';
    case OpenTaskOnLocation = 'OPEN_TASK_ON_LOCATION';
    case PickInProgress = 'PICK_IN_PROGRESS';
    case SourceNotEmpty = 'SOURCE_NOT_EMPTY';
    case PreviousTargetNotConfirmed = 'PREVIOUS_TARGET_NOT_CONFIRMED';
    case NoPreviousTarget = 'NO_PREVIOUS_TARGET';
    case CancelBelowReserved = 'CANCEL_BELOW_RESERVED';

    case FileNotFound = 'FILE_NOT_FOUND';
    case FileStatusNotAllowed = 'FILE_STATUS_NOT_ALLOWED';
}
