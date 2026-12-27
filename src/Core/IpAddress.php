<?php

declare(strict_types=1);

namespace App\Core;

/** Egy hálózati címnek egyetlen írásmódja legyen. */
final class IpAddress
{
    /** Az IPv6-ba csomagolt IPv4-cím (::ffff:a.b.c.d) IPv4-ként szerepel. Üres: nem IP-cím. */
    public static function normalize(string $address): string
    {
        $address = explode('%', $address, 2)[0]; // fe80::1%eth0: a hálózati csatoló neve nem a cím része
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return '';
        }
        $packed = (string) inet_pton($address);
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return (string) inet_ntop($packed);
    }

    /**
     * A próbálkozások számlálásának egysége: IPv4-nél a cím, IPv6-nál az első 64 bit, mert egy eszköz a hálózatán belül
     * tetszés szerint válthat címet.
     */
    public static function network(string $address): string
    {
        $address = self::normalize($address);
        if (!str_contains($address, ':')) {
            return $address;
        }

        return inet_ntop(substr((string) inet_pton($address), 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
