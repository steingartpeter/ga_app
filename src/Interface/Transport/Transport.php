<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/**
 * Egy csatorna távoli mappája. Minden művelet csak puszta fájlnevet fogad el, és a beállított mappában dolgozik.
 * Adatbázis-tranzakció közben tilos hívni.
 */
interface Transport
{
    /** @throws TransportException */
    public function list(): RemoteListing;

    /** @throws TransportException */
    public function stat(string $name): RemoteFile;

    /**
     * Letöltés egy még nem létező helyi fájlba; hiba esetén a félkész helyi fájl törlődik.
     *
     * @throws TransportException
     */
    public function download(string $name, string $localPath, int $maxBytes): void;

    /** @throws TransportException */
    public function delete(string $name): void;

    /**
     * Áthelyezés a csatorna archív mappájába, új néven.
     *
     * @throws TransportException
     */
    public function archive(string $name, string $archivedName): void;

    /**
     * Feltöltés ideiglenes néven, majd átnevezés: a végleges néven csak teljes fájl jelenhet meg. Bizonytalan küldés
     * után ugyanazzal a névvel ismételhető, a korábbi félkész és kész példányt lecseréli.
     *
     * @throws TransportException
     */
    public function upload(string $name, string $content): void;
}
