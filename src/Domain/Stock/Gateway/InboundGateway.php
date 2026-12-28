<?php

declare(strict_types=1);

namespace App\Domain\Stock\Gateway;

use App\Domain\Stock\StockStatus;

/**
 * A beérkeztetési modul valósítja meg. Minden hívás a készletművelet nyitott tranzakciójában fut, saját tranzakciót
 * nem nyit; a dobott kivétel a könyvelést is visszagörgeti.
 */
interface InboundGateway
{
    /** Van-e le nem zárt avizó, amely a cikket tartalmazza. */
    public function hasOpenNotice(int $ownerId, int $itemId): bool;

    /** @return list<string> a nyitott avizók szállítmányazonosítói a hibaüzenethez, legfeljebb öt */
    public function openNoticeNumbers(int $ownerId, int $itemId): array;

    /** A kolli tulajdonosa, zárolás nélkül; a kolli tulajdonosa soha nem változik. NULL: nincs ilyen kolli. */
    public function packageOwner(int $packageId): ?int;

    /**
     * A megadott cikkek közül a kolliban szereplők, zárolás nélkül, a szkennelt kód feloldásához.
     *
     * @param list<int> $itemIds
     * @return list<int>
     */
    public function itemsOnPackage(int $packageId, array $itemIds): array;

    /**
     * A cikk ACTIVE állapotában befogadott avizón szerepel-e, zárolás nélkül: a tétel eredete nem változik, és egy cikk egy
     * kolliban egyféle eredetű. NULL: a kolliban nincs ilyen cikk.
     */
    public function isAdvised(int $packageId, int $itemId): ?bool;

    /**
     * A cikk és a tulajdonos zárolása után, a könyvelés előtt: zárolja az avizót, a kollit és a cikk tételeit, majd
     * ellenőrzi, hogy a kolli kipakolásra vár, a cikk szerepel benne, és a többletet megerősítették.
     */
    public function lockForReceipt(int $packageId, int $itemId, int $quantity, bool $surplusConfirmed): void;

    /**
     * Mint a lockForReceipt(), a „nem fér el” jelzéshez. Az avizó zárja miatt a kolli nem jelenthető készre, mielőtt a
     * jelzés véglegesül.
     */
    public function lockForNoFit(int $packageId, int $itemId): void;

    /**
     * A lockForReceipt() és a RECEIPT könyvelése után: átvételi sor, és a darabok elosztása a tételek között.
     *
     * @return int az átvétel azonosítója
     */
    public function recordReceipt(
        int $packageId,
        int $itemId,
        int $operationId,
        int $quantity,
        StockStatus $status,
    ): int;

    /** Zárolás nélkül, a zárolandó sorok kijelöléséhez. */
    public function findReceipt(int $receiptId): ?PackageReceipt;

    /** Mint a lockForReceipt(), de egy érvényes, még javítható átvételre. */
    public function lockForCorrection(int $receiptId): PackageReceipt;

    /**
     * A lockForCorrection() és a visszakönyvelés után.
     *
     * @param int|null $operationId a helyébe lépő átvétel művelete; NULL, ha a valós mennyiség nulla
     * @return int a helyébe lépő átvétel, nulla mennyiségnél a visszakönyvelt átvétel azonosítója
     */
    public function recordCorrection(
        PackageReceipt $receipt,
        int $userId,
        string $reason,
        int $reversalOperationId,
        ?int $operationId,
        int $quantity,
    ): int;

    /** A lockForCorrection() után, ha a különbséget a leltár javítja majd. */
    public function recordCountRequested(PackageReceipt $receipt, int $userId, string $reason, int $quantity): void;
}
