<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/**
 * FTP TLS felett: a 990-es porton azonnali, máshol az AUTH TLS paranccsal kért titkosítással. Titkosítás és
 * érvényes, a gazdanévre szóló tanúsítvány nélkül nincs kapcsolat; az adatcsatorna is titkosított.
 */
final class FtpsTransport extends CurlTransport
{
    private const int IMPLICIT_PORT = 990;

    protected function scheme(): string
    {
        return $this->settings->port === self::IMPLICIT_PORT ? 'ftps' : 'ftp';
    }

    protected function connectionOptions(): array
    {
        $options = [
            CURLOPT_PORT => $this->settings->port ?? 21,
            CURLOPT_PROTOCOLS_STR => $this->scheme(),
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_FTPSSLAUTH => CURLFTPAUTH_TLS,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // Az adatkapcsolat mindig a vezérlőkapcsolat kiszolgálójához épül fel, a válaszában közölt címtől függetlenül.
            CURLOPT_FTP_SKIP_PASV_IP => true,
            CURLOPT_PASSWORD => $this->credentials->password
                ?? throw new TransportException('A csatorna jelszava nincs beállítva.'),
        ];

        return $this->credentials->caFile === null ? $options : $options + [CURLOPT_CAINFO => $this->credentials->caFile];
    }

    protected function urlDirectory(string $directory): string
    {
        $encoded = implode('/', array_map(rawurlencode(...), explode('/', $directory)));

        // FTP-nél a %2F jelöli a kiszolgáló gyökerét.
        return (str_starts_with($this->settings->directory, '/') ? '%2F' : '') . $encoded;
    }

    protected function remotePath(string $directory, string $name): string
    {
        return ltrim(rtrim($directory, '/') . "/{$name}", str_starts_with($directory, '/') ? '' : '/');
    }

    /**
     * Új kapcsolat: a parancs még a mappaváltás előtt fut, egy újrahasznált kapcsolat viszont az előző művelet
     * mappájában áll, így a viszonyított útvonal rossz fájlra mutatna.
     */
    protected function commandOptions(): array
    {
        return [CURLOPT_FRESH_CONNECT => true];
    }

    protected function deleteCommands(string $path): array
    {
        return ["DELE {$path}"];
    }

    protected function renameCommands(string $from, string $to): array
    {
        return ["RNFR {$from}", "RNTO {$to}"];
    }
}
