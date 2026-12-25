<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/** A letöltés helyi célfájlja: a partneradatot az umask értékétől függetlenül csak a futtató felhasználó olvashatja. */
final class LocalFile
{
    /** @return resource */
    public static function create(string $path)
    {
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw new TransportException('A helyi fájl nem hozható létre.');
        }
        // Még üres a fájl, így a beállításig sem olvasható ki belőle semmi.
        if (!@chmod($path, 0600)) {
            fclose($file);
            unlink($path);
            throw new TransportException('A helyi fájl jogosultsága nem állítható be.');
        }

        return $file;
    }
}
