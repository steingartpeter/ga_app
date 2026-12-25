<?php

declare(strict_types=1);

namespace App\Interface\Storage;

/** A bejövő fájl útja: inbound → processing → archive vagy error. */
enum StorageFolder: string
{
    case Inbound = 'inbound';
    case Processing = 'processing';
    case Archive = 'archive';
    case Error = 'error';
}
