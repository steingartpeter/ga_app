<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Core\TransactionManager;
use App\Domain\Shared\AuditLog;
use App\Domain\Shared\ConflictException;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Input;
use App\Domain\Shared\NotFoundException;
use App\Domain\User\Actor;
use App\Domain\User\Permission;

/** Hibás fájl kezelése a felületről. A fájl tartalma nem szerkeszthető. */
final readonly class InboundFileService
{
    public function __construct(
        private TransactionManager $transactions,
        private InboundFileRepository $files,
        private AuditLog $audit,
    ) {
    }

    /** A következő ütemezett futás elölről feldolgozza; az eddigi próbálkozások hibái megmaradnak. */
    public function restart(Actor $actor, int $fileId): void
    {
        $this->changeFailed($actor, $fileId, InboundFileStatus::Received, 'inbound_file.restart', null);
    }

    /** Az elvetett fájlt csak azonos tartalom ismételt beküldése indítja újra. */
    public function reject(Actor $actor, int $fileId, string $reason): void
    {
        $actor->requireAny(Permission::InterfaceManage);
        $reason = Input::text($reason, 'Elvetés indoka', 500);
        $this->changeFailed($actor, $fileId, InboundFileStatus::Rejected, 'inbound_file.reject', $reason);
    }

    private function changeFailed(
        Actor $actor,
        int $fileId,
        InboundFileStatus $status,
        string $action,
        ?string $reason,
    ): void {
        $actor->requireAny(Permission::InterfaceManage);

        $this->transactions->run(function () use ($actor, $fileId, $status, $action, $reason): void {
            $file = $this->files->lock($fileId)
                ?? throw new NotFoundException(ErrorCode::FileNotFound, 'A fájl nem található.');
            if ($file->status !== InboundFileStatus::Failed) {
                throw new ConflictException(
                    ErrorCode::FileStatusNotAllowed,
                    "Csak hibás fájl indítható újra vagy vethető el. A fájl állapota: {$file->status->label()}.",
                    ['status' => $file->status->value],
                );
            }
            $this->files->changeStatus($file, $status, $reason === null ? null : $actor->userId, $reason);
            $this->audit->record(
                $actor,
                null,
                $action,
                'inbound_file',
                $fileId,
                old: ['status' => $file->status->value, 'attempt_count' => $file->attemptCount],
                new: ['status' => $status->value] + ($reason === null ? [] : ['reason' => $reason]),
            );
        });
    }
}
