<?php

declare(strict_types=1);

namespace App\Domain\Inbound;

use App\Interface\Parser\FileError;
use RuntimeException;

/** Belső jelzés: a fájl hibás, a befogadás tranzakciója visszagördül, a hibák külön tranzakcióban rögzülnek. */
final class InvalidFile extends RuntimeException
{
    /** @param non-empty-list<FileError> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('A bejövő fájl hibás.');
    }
}
