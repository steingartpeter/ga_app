<?php

declare(strict_types=1);

namespace App\Interface\Outbox;

use App\Core\TransactionManager;
use App\Domain\Shared\AuditLog;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\NotFoundException;
use App\Domain\Shared\Page;
use App\Domain\User\Actor;
use App\Domain\User\Permission;

/** Kimenő küldések a felületen. A tartalom nem szerkeszthető. */
final readonly class OutboxService
{
    public function __construct(
        private TransactionManager $transactions,
        private OutboxRepository $messages,
        private AuditLog $audit,
    ) {
    }

    /**
     * Az interfészhibák listája: sikertelen, ismétlődő, illetve csatorna híján várakozó küldések, tartalom nélkül.
     *
     * @return list<array<string, mixed>>
     */
    public function problems(Actor $actor, Page $page = new Page()): array
    {
        $actor->requireAny(Permission::InterfaceManage, Permission::StockViewAll);

        return $this->messages->problems($page->size, $page->offset());
    }

    /** Sikertelen küldés újraindítása teljes próbálkozási kerettel, változatlan fájlnévvel. */
    public function restart(Actor $actor, int $messageId): void
    {
        $actor->requireAny(Permission::InterfaceManage);
        $this->transactions->run(function () use ($actor, $messageId): void {
            $message = $this->messages->lock($messageId)
                ?? throw new NotFoundException(ErrorCode::MessageNotFound, 'A kimenő küldés nem található.');
            if ($message->status !== OutboxStatus::Failed) {
                throw new ConflictException(
                    ErrorCode::MessageStatusNotAllowed,
                    "Csak sikertelen küldés indítható újra. A küldés állapota: {$message->status->label()}.",
                    ['status' => $message->status->value],
                );
            }
            $this->messages->restart($message);
            $this->audit->record(
                $actor,
                $message->ownerId,
                'outbox_message.restart',
                'outbox_message',
                $messageId,
                old: ['status' => $message->status->value, 'attempt_count' => $message->attemptCount],
                new: ['status' => OutboxStatus::Pending->value],
            );
        });
    }
}
