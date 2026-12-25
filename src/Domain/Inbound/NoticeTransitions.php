<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Domain\Shared\AuditLog;
use App\Domain\Shared\RequestId;
use App\Domain\User\Actor;
use LogicException;

/** Az avizó állapotváltásának egyetlen útja: naplózás, és lezáráskor a visszajelzés ugyanabban a tranzakcióban. */
final readonly class NoticeTransitions
{
    public function __construct(
        private NoticeRepository $notices,
        private ReceiptFeedback $feedback,
        private AuditLog $audit,
    ) {
    }

    /** @param Notice $notice a zárolt avizó */
    public function change(
        Actor $actor,
        RequestId $requestId,
        Notice $notice,
        NoticeStatus $status,
        ?string $note = null,
    ): void {
        if (!$notice->status->canChangeTo($status)) {
            throw new LogicException("Tiltott avizóállapot-váltás: {$notice->status->value} → {$status->value}.");
        }
        $this->notices->changeStatus($notice->id, $status, $status->isFinal() ? $actor->userId : null, $note);
        $this->audit->record(
            $actor,
            $notice->ownerId,
            'inbound_notice.change_status',
            'inbound_notice',
            $notice->id,
            $requestId,
            ['status' => $notice->status->value],
            ['status' => $status->value] + ($note === null ? [] : ['note' => $note]),
        );
        if ($status === NoticeStatus::Closed) {
            $this->feedback->queue($notice);
        }
    }
}
