<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/** A kezelőnek szánt, kiírható migrációs hiba. */
final class MigrationException extends RuntimeException
{
}
