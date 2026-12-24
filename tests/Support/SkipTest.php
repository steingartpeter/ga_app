<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/** A teszt itt nem futtatható; az üzenet az indok. */
final class SkipTest extends RuntimeException
{
}
