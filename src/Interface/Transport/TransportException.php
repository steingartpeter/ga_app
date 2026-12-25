<?php

declare(strict_types=1);

namespace App\Interface\Transport;

use RuntimeException;

/**
 * A csatorna nem használható: hibás beállítás, elérhetetlen kiszolgáló, sikertelen azonosítás.
 * Az üzenet naplóba kerül, ezért titkot és a kiszolgáló szövegét nem tartalmazhatja.
 */
class TransportException extends RuntimeException
{
}
