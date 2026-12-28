<?php

namespace App\Support;

/**
 * Adresse employée comme clé d'un limiteur : une IPv6 est ramenée à son préfixe /64 (le réseau d'un
 * abonné), une IPv4 est rendue telle quelle, y compris écrite `::ffff:a.b.c.d`. Illisible : inchangée.
 */
final class PrefixeIp
{
    public static function de(?string $ip): ?string
    {
        $octets = $ip === null ? false : @inet_pton($ip);
        if ($octets === false || strlen($octets) !== 16) {
            return $ip;
        }
        if (str_starts_with($octets, str_repeat("\0", 10) . "\xff\xff")) {
            return inet_ntop(substr($octets, 12)) ?: $ip;
        }

        return inet_ntop(substr($octets, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
