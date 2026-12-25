<?php

declare(strict_types=1);

namespace App\Interface\Transport;

/** SFTP, a csatornán rögzített SHA-256 kiszolgálókulccsal. Eltérő kulcsnál a belépési adat el sem indul. */
final class SftpTransport extends CurlTransport
{
    protected function scheme(): string
    {
        return 'sftp';
    }

    protected function connectionOptions(): array
    {
        // Az ssh-keygen -l alakja: SHA256: és 43 karakter, kiegészítő egyenlőségjel nélkül.
        if (preg_match('~\ASHA256:([A-Za-z0-9+/]{43})=?\z~', $this->settings->hostKeyFingerprint ?? '', $match) !== 1) {
            throw new TransportException('A csatorna SHA-256 kiszolgálókulcsa hiányzik vagy hibás.');
        }
        $options = [
            CURLOPT_PORT => $this->settings->port ?? 22,
            CURLOPT_PROTOCOLS_STR => 'sftp',
            CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256 => $match[1],
        ];
        if ($this->credentials->privateKeyFile !== null) {
            return $options + [
                CURLOPT_SSH_AUTH_TYPES => CURLSSH_AUTH_PUBLICKEY,
                CURLOPT_SSH_PRIVATE_KEYFILE => $this->credentials->privateKeyFile,
                CURLOPT_KEYPASSWD => $this->credentials->passphrase ?? '',
            ];
        }

        return $options + [
            CURLOPT_SSH_AUTH_TYPES => CURLSSH_AUTH_PASSWORD | CURLSSH_AUTH_KEYBOARD,
            CURLOPT_PASSWORD => $this->credentials->password
                ?? throw new TransportException('A csatorna jelszava vagy titkos kulcsa nincs beállítva.'),
        ];
    }

    protected function urlDirectory(string $directory): string
    {
        $encoded = implode('/', array_map(rawurlencode(...), explode('/', $directory)));

        return str_starts_with($this->settings->directory, '/') ? $encoded : rtrim("~/{$encoded}", '/');
    }

    protected function remotePath(string $directory, string $name): string
    {
        // Parancsban a cURL nem oldja fel a ~ jelet; a perjel nélkül kezdődő útvonal a belépési mappához képest értendő.
        return (str_starts_with($directory, '/') ? '/' : '') . ltrim(trim($directory, '/') . "/{$name}", '/');
    }

    protected function deleteCommands(string $path): array
    {
        return ['rm ' . self::quote($path)];
    }

    protected function renameCommands(string $from, string $to): array
    {
        return ['rename ' . self::quote($from) . ' ' . self::quote($to)];
    }

    private static function quote(string $path): string
    {
        return '"' . addcslashes($path, '"\\') . '"';
    }
}
