<?php

declare(strict_types=1);

namespace App\Interface\Parser;

/** A bejövő fájl hibakódjai; az inbound_file_errors.code oszlopba kerülnek. */
enum FileErrorCode: string
{
    // Szerkezeti hiba: a tartalom ilyenkor nem értelmezhető, ezért mezőszintű hiba nem készül mellé.
    case FileUnavailable = 'FILE_UNAVAILABLE';
    /** Nem a tartalom hibája: a feldolgozás többször megszakadt. */
    case ProcessingInterrupted = 'PROCESSING_INTERRUPTED';
    case FileEmpty = 'FILE_EMPTY';
    case FileTooLarge = 'FILE_TOO_LARGE';
    case TooManyLines = 'TOO_MANY_LINES';
    case EncodingInvalid = 'ENCODING_INVALID';
    case LineTypeUnknown = 'LINE_TYPE_UNKNOWN';
    case FieldCount = 'FIELD_COUNT';

    // Mező- és összefüggéshiba.
    case FieldInvalid = 'FIELD_INVALID';
    case InvoiceMismatch = 'INVOICE_MISMATCH';
    case ShipmentInconsistent = 'SHIPMENT_INCONSISTENT';
    case PackageDuplicate = 'PACKAGE_DUPLICATE';
    case PackageEmpty = 'PACKAGE_EMPTY';
    case PackageMismatch = 'PACKAGE_MISMATCH';
    case LineWithoutPackage = 'LINE_WITHOUT_PACKAGE';
    case PurchaseLineDuplicate = 'PURCHASE_LINE_DUPLICATE';

    // Üzleti hiba, az adatbázis alapján.
    case OwnerMismatch = 'OWNER_MISMATCH';
    case OwnerInactive = 'OWNER_INACTIVE';
    case CustomerMismatch = 'CUSTOMER_MISMATCH';
    case ItemUnknown = 'ITEM_UNKNOWN';
    case ItemNotActive = 'ITEM_NOT_ACTIVE';
    case InvoiceDuplicate = 'INVOICE_DUPLICATE';
    case ShipmentDuplicate = 'SHIPMENT_DUPLICATE';
}
