<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Item\Item;
use App\Domain\Item\ItemRepository;
use App\Domain\Item\ItemStatus;
use App\Domain\Stock\StockLocks;
use App\Domain\Tenant\OwnerRepository;
use App\Interface\Parser\ColliList;
use App\Interface\Parser\ColliPackage;
use App\Interface\Parser\FileError;
use App\Interface\Parser\FileErrorCode;
use PDOException;

/**
 * Az értelmezett kolli lista ellenőrzése a törzsadatokkal, és az avizók létrehozása. A hívó tranzakciójában fut.
 *
 * Sorrend: cikkek zárolása → tulajdonosok → ellenőrzés → avizó. A cikk sora a kapu: a kivezetés ugyanezt a zárat
 * kéri, ezért vagy látja a nyitott avizót, vagy a befogadás látja a megváltozott állapotot.
 */
final readonly class NoticeImporter
{
    public function __construct(
        private StockLocks $locks,
        private ItemRepository $items,
        private OwnerRepository $owners,
        private NoticeRepository $notices,
    ) {
    }

    /**
     * @param array<array-key, ChannelOwner> $channelOwners beszállító-azonosító szerint
     * @throws InvalidFile az összes megtalált hibával; ilyenkor avizó nem jöhet létre
     */
    public function import(int $fileId, ColliList $list, array $channelOwners): void
    {
        $errors = $list->errors;
        $accepted = [];
        $itemIds = [];
        foreach ($list->packages as $package) {
            $owner = $package->supplierCode === null ? null : $channelOwners[$package->supplierCode] ?? null;
            if ($owner === null) {
                if ($package->supplierCode !== null) {
                    $errors[] = self::error(
                        $package,
                        FileErrorCode::OwnerMismatch,
                        'A beszállító azonosítója ezen a csatornán nem engedélyezett.',
                        'supplier_code',
                        $package->supplierCode,
                    );
                }
                continue;
            }
            array_push($errors, ...self::customerErrors($package, $owner));
            $accepted[] = [$package, $owner->ownerId];
            foreach ($package->lines as $line) {
                if ($line->itemNumber !== null && !array_key_exists($line->itemNumber, $itemIds[$owner->ownerId] ?? [])) {
                    $itemIds[$owner->ownerId][$line->itemNumber]
                        = $this->items->findIdByNumber($owner->ownerId, $line->itemNumber);
                }
            }
        }

        $locked = $this->locks->itemRows(array_values(array_filter(
            array_merge(...array_map(array_values(...), array_values($itemIds))),
            static fn (?int $id): bool => $id !== null,
        )));
        array_push($errors, ...$this->ownerErrors($accepted));
        array_push($errors, ...self::itemErrors($accepted, $itemIds, $locked));
        array_push($errors, ...$this->duplicateErrors($accepted));
        if ($errors !== []) {
            usort($errors, static fn (FileError $a, FileError $b): int => $a->lineNumber <=> $b->lineNumber);
            throw new InvalidFile($errors);
        }

        $this->store($fileId, $accepted, $itemIds);
    }

    /** @return list<FileError> */
    private static function customerErrors(ColliPackage $package, ChannelOwner $owner): array
    {
        if ($owner->customerNumber === null) {
            return [];
        }
        $errors = [];
        foreach ([$package, ...$package->lines] as $row) {
            if ($row->customerNumber !== null && $row->customerNumber !== $owner->customerNumber) {
                $errors[] = self::error(
                    $package,
                    FileErrorCode::CustomerMismatch,
                    'A vevő azonosítója eltér a csatornán beállítottól.',
                    'customer_number',
                    $row->customerNumber,
                    $row->lineNumber,
                );
            }
        }

        return $errors;
    }

    /**
     * @param list<array{ColliPackage, int}> $accepted
     * @return list<FileError>
     */
    private function ownerErrors(array $accepted): array
    {
        $first = [];
        foreach ($accepted as [$package, $ownerId]) {
            $first[$ownerId] ??= $package;
        }
        ksort($first);
        $errors = [];
        foreach ($first as $ownerId => $package) {
            if ($this->owners->lockIsActive($ownerId) !== true) {
                $errors[] = self::error(
                    $package,
                    FileErrorCode::OwnerInactive,
                    'A tulajdonos inaktív, avizó nem fogadható.',
                    'supplier_code',
                    $package->supplierCode,
                );
            }
        }

        return $errors;
    }

    /**
     * @param list<array{ColliPackage, int}> $accepted
     * @param array<int, array<array-key, int|null>> $itemIds
     * @param array<int, Item> $locked
     * @return list<FileError>
     */
    private static function itemErrors(array $accepted, array $itemIds, array $locked): array
    {
        $errors = [];
        foreach ($accepted as [$package, $ownerId]) {
            foreach ($package->lines as $line) {
                if ($line->itemNumber === null) {
                    continue;
                }
                $id = $itemIds[$ownerId][$line->itemNumber];
                if ($id === null) {
                    $name = $line->itemName === null || FileError::looksLikeAmount($line->itemName) ? '' : " Megnevezése a fájlban: {$line->itemName}.";
                    $code = FileErrorCode::ItemUnknown;
                    $message = "Ismeretlen cikkszám, a cikket előbb létre kell hozni.{$name}";
                } elseif ($locked[$id]->status !== ItemStatus::Active) {
                    $code = FileErrorCode::ItemNotActive;
                    $message = "A cikk állapota {$locked[$id]->status->label()}, új avizó nem fogadható rá.";
                } else {
                    continue;
                }
                $errors[] = self::error($package, $code, $message, 'item_number', $line->itemNumber, $line->lineNumber);
            }
        }

        return $errors;
    }

    /**
     * Számlánként és szállítmányonként egy hiba, az első előfordulásnál.
     *
     * @param list<array{ColliPackage, int}> $accepted
     * @return list<FileError>
     */
    private function duplicateErrors(array $accepted): array
    {
        $errors = [];
        $invoices = [];
        $shipments = [];
        foreach ($accepted as [$package, $ownerId]) {
            $invoice = $package->invoiceNumber;
            if ($invoice !== null && !isset($invoices[$ownerId][$invoice])) {
                $invoices[$ownerId][$invoice] = true;
                if ($this->notices->invoiceExists($ownerId, $invoice)) {
                    $errors[] = self::invoiceDuplicate($package);
                }
            }
            $shipment = $package->shipmentNumber;
            if ($shipment !== null && !isset($shipments[$ownerId][$shipment])) {
                $shipments[$ownerId][$shipment] = true;
                if ($this->notices->shipmentExists($ownerId, $shipment)) {
                    $errors[] = self::shipmentDuplicate($package);
                }
            }
        }

        return $errors;
    }

    /**
     * @param list<array{ColliPackage, int}> $accepted
     * @param array<int, array<array-key, int|null>> $itemIds
     */
    private function store(int $fileId, array $accepted, array $itemIds): void
    {
        $shipments = [];
        $notices = [];
        $invoices = [];
        foreach ($accepted as [$package, $ownerId]) {
            $number = $package->shipmentNumber;
            $shipmentId = $shipments[$number] ??= $this->notices->addShipment($fileId, $package);
            $noticeId = $notices[$number][$ownerId] ??= self::orDuplicate(
                fn (): int => $this->notices->addNotice($shipmentId, $number, $ownerId),
                self::shipmentDuplicate($package),
            );
            $invoiceId = $invoices[$ownerId][$package->invoiceNumber] ??= self::orDuplicate(
                fn (): int => $this->notices->addInvoice($noticeId, $ownerId, $package->invoiceNumber),
                self::invoiceDuplicate($package),
            );
            $packageId = $this->notices->addPackage($noticeId, $ownerId, $invoiceId, $package);
            foreach ($package->lines as $line) {
                $this->notices->addLine($packageId, $ownerId, $itemIds[$ownerId][$line->itemNumber], $line);
            }
        }
    }

    /**
     * Az ellenőrzés után egy párhuzamosan feldolgozott fájl is véglegesíthette ugyanazt az azonosítót; ezt az
     * egyedi kulcs jelzi.
     *
     * @param callable(): int $insert
     */
    private static function orDuplicate(callable $insert, FileError $error): int
    {
        try {
            return $insert();
        } catch (PDOException $e) {
            throw ($e->errorInfo[1] ?? null) === 1062 ? new InvalidFile([$error]) : $e;
        }
    }

    private static function invoiceDuplicate(ColliPackage $package): FileError
    {
        return self::error(
            $package,
            FileErrorCode::InvoiceDuplicate,
            'A beszállítói számla már szerepel egy korábbi avizón. A meglévő avizó változatlan.',
            'invoice_number',
            $package->invoiceNumber,
        );
    }

    private static function shipmentDuplicate(ColliPackage $package): FileError
    {
        return self::error(
            $package,
            FileErrorCode::ShipmentDuplicate,
            'A szállítmány már szerepel egy korábbi avizón. A meglévő avizó változatlan.',
            'shipment_number',
            $package->shipmentNumber,
        );
    }

    private static function error(
        ColliPackage $package,
        FileErrorCode $code,
        string $message,
        string $field,
        ?string $value,
        ?int $lineNumber = null,
    ): FileError {
        return new FileError($code, $message, $lineNumber ?? $package->lineNumber, $field, $value, $package->supplierCode);
    }
}
