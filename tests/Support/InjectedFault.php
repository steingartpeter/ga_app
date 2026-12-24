<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/** A teszt által a tranzakció közben kiváltott hiba. */
final class InjectedFault extends RuntimeException
{
}
