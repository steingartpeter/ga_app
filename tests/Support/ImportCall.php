<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Inbound\InboundServices;
use PDO;

/** Egy letöltött fájl feldolgozása adatként, külön folyamatban futtatáshoz; az eredménye a fájl állapota. */
final readonly class ImportCall implements DatabaseCall
{
    public function __construct(private string $root, private int $fileId)
    {
    }

    public function run(PDO $pdo): string
    {
        return InboundServices::create($pdo, Inbox::config($this->root))->processor->process($this->fileId)->value;
    }
}
