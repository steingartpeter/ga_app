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
    case LocationHasOtherItem = 'LOCATION_HAS_OTHER_ITEM';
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
    case TaskTaken = 'TASK_TAKEN';
    case TaskWrongType = 'TASK_WRONG_TYPE';
    case TaskNotPickedUp = 'TASK_NOT_PICKED_UP';
    case OpenTaskOnLocation = 'OPEN_TASK_ON_LOCATION';
    case PickInProgress = 'PICK_IN_PROGRESS';
    case SourceNotEmpty = 'SOURCE_NOT_EMPTY';
    case PreviousTargetNotConfirmed = 'PREVIOUS_TARGET_NOT_CONFIRMED';
    case NoPreviousTarget = 'NO_PREVIOUS_TARGET';

    case FileNotFound = 'FILE_NOT_FOUND';
    case FileStatusNotAllowed = 'FILE_STATUS_NOT_ALLOWED';
    case ShipmentNotFound = 'SHIPMENT_NOT_FOUND';
    case ShipmentExists = 'SHIPMENT_EXISTS';
    case NoticeNotFound = 'NOTICE_NOT_FOUND';
    case NoticeStatusNotAllowed = 'NOTICE_STATUS_NOT_ALLOWED';
    case NoticeNotManual = 'NOTICE_NOT_MANUAL';
    case NoticeHasReceipts = 'NOTICE_HAS_RECEIPTS';
    case InvoiceExists = 'INVOICE_EXISTS';
    case PackageNotFound = 'PACKAGE_NOT_FOUND';
    case PackageExists = 'PACKAGE_EXISTS';
    case PackageAlreadyArrived = 'PACKAGE_ALREADY_ARRIVED';
    case PackageNotArrived = 'PACKAGE_NOT_ARRIVED';
    case PackageHasReceipts = 'PACKAGE_HAS_RECEIPTS';
    case PackageHasOpenNoFit = 'PACKAGE_HAS_OPEN_NO_FIT';
    case PackageDone = 'PACKAGE_DONE';
    case PackageNotDone = 'PACKAGE_NOT_DONE';
    case PackagesNotDone = 'PACKAGES_NOT_DONE';
    case ItemOnPackage = 'ITEM_ON_PACKAGE';
    case ItemNotOnNotice = 'ITEM_NOT_ON_NOTICE';
    case SurplusNotConfirmed = 'SURPLUS_NOT_CONFIRMED';
    case ReceiptNotFound = 'RECEIPT_NOT_FOUND';
    case ReceiptNotValid = 'RECEIPT_NOT_VALID';
    case CountLocationRequired = 'COUNT_LOCATION_REQUIRED';
    case UnknownGoodsNotFound = 'UNKNOWN_GOODS_NOT_FOUND';
    case UnknownGoodsOpen = 'UNKNOWN_GOODS_OPEN';
    case UnknownGoodsClosed = 'UNKNOWN_GOODS_CLOSED';
    case NotFound = 'NOT_FOUND';
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';
    case PayloadTooLarge = 'PAYLOAD_TOO_LARGE';
    case UnsupportedMediaType = 'UNSUPPORTED_MEDIA_TYPE';
    case InternalError = 'INTERNAL_ERROR';
    case CsrfInvalid = 'CSRF_INVALID';
    case UserChanged = 'USER_CHANGED';

    case Unauthenticated = 'UNAUTHENTICATED';
    case LoginFailed = 'LOGIN_FAILED';
    case LoginLocked = 'LOGIN_LOCKED';
    case PasswordChangeRequired = 'PASSWORD_CHANGE_REQUIRED';
    case PasswordIncorrect = 'PASSWORD_INCORRECT';
    case PasswordNotAllowed = 'PASSWORD_NOT_ALLOWED';

    case UserNotFound = 'USER_NOT_FOUND';
    case UsernameExists = 'USERNAME_EXISTS';
    case UserStatusNotAllowed = 'USER_STATUS_NOT_ALLOWED';
    case UserRolesNotAllowed = 'USER_ROLES_NOT_ALLOWED';
    case UserNeedsOwner = 'USER_NEEDS_OWNER';
    case OwnAccount = 'OWN_ACCOUNT';
    case LastAdmin = 'LAST_ADMIN';
    case AdminExists = 'ADMIN_EXISTS';

    case MessageNotFound = 'MESSAGE_NOT_FOUND';
    case MessageStatusNotAllowed = 'MESSAGE_STATUS_NOT_ALLOWED';
}
