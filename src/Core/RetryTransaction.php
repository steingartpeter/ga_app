<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Belső jelzés: a zárolás előtt olvasott adat a zárolásra várva elavult. A teljes tranzakció
 * újraindul, ugyanazzal a próbálkozási korláttal, mint deadlock esetén.
 */
final class RetryTransaction extends RuntimeException
{
}
