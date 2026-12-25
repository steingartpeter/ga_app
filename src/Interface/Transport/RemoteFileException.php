<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/** Csak az adott fájlt érintő hiba; a csatorna többi fájlja feldolgozható. */
final class RemoteFileException extends TransportException
{
}
