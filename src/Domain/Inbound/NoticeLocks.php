<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\NotFoundException;
use App\Domain\User\Actor;
use LogicException;

/**
 * Láthatósági ellenőrzés és zárolás a kötelező sorrendben: avizók növekvő azonosítóval, majd a kolli. Az avizó
 * tulajdonosa, szállítmánya és a kolli avizója soha nem változik, ezért ezek zárolás nélkül is olvashatók.
 */
final readonly class NoticeLocks
{
    public function __construct(private NoticeRepository $notices)
    {
    }

    /**
     * A teljes szállítmányra szóló művelethez minden érintett tulajdonost látni kell; más esetben a szállítmány
     * „nem található”.
     *
     * @return list<Notice>
     */
    public function wholeShipment(Actor $actor, int $shipmentId): array
    {
        $seen = $this->notices->ofShipment($shipmentId);
        if ($seen === [] || !array_all($seen, static fn (Notice $n): bool => $actor->canSeeOwner($n->ownerId))) {
            throw self::shipmentNotFound();
        }

        return $this->shipment($shipmentId);
    }

    /** A hívó a láthatóságot már ellenőrizte. @return list<Notice> */
    public function shipment(int $shipmentId): array
    {
        return array_map(
            fn (Notice $seen): Notice => $this->notices->lock($seen->id)
                ?? throw new LogicException("A(z) {$seen->id} avizó nem létezik."),
            $this->notices->ofShipment($shipmentId),
        );
    }

    public function visibleNotice(Actor $actor, int $noticeId): Notice
    {
        $notice = $this->notices->find($noticeId);
        if ($notice === null || !$actor->canSeeOwner($notice->ownerId)) {
            throw new NotFoundException(ErrorCode::NoticeNotFound, 'Az avizó nem található.');
        }

        return $notice;
    }

    public function visiblePackage(Actor $actor, ?int $packageId): Package
    {
        $package = $packageId === null ? null : $this->notices->findPackage($packageId);
        if ($package === null || !$actor->canSeeOwner($package->ownerId)) {
            throw new NotFoundException(ErrorCode::PackageNotFound, 'A kolli nem található.');
        }

        return $package;
    }

    public function notice(Actor $actor, int $noticeId): Notice
    {
        return $this->notices->lock($this->visibleNotice($actor, $noticeId)->id)
            ?? throw new LogicException("A(z) {$noticeId} avizó nem létezik.");
    }

    /** Az avizó zárolása után hívandó. */
    public function package(int $packageId): Package
    {
        return $this->notices->lockPackage($packageId)
            ?? throw new LogicException("A(z) {$packageId} kolli nem létezik.");
    }

    public static function shipmentNotFound(): NotFoundException
    {
        return new NotFoundException(ErrorCode::ShipmentNotFound, 'A szállítmány nem található.');
    }
}
