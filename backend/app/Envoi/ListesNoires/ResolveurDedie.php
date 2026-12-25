<?php

namespace App\Envoi\ListesNoires;

use App\Crm\Emails\Dns\MessageDns;
use RuntimeException;

/**
 * Résolveur DÉDIÉ aux listes noires (`LISTES_NOIRES_RESOLVEUR`), interrogé DIRECTEMENT en UDP : dans un conteneur, `resolv.conf` ne
 * montre que le relais de Docker. Adresse seule, ou « adresse:port » (« [IPv6]:port »).
 * Seul NXDOMAIN, sans aucune adresse, veut dire « non listé ». Toute autre réponse sans adresse (SERVFAIL, REFUSED, réponse vide, tronquée ou illisible)
 * et tout silence lèvent une exception. Durée au pire : `essais` × `delaiMs` par question.
 */
final class ResolveurDedie implements ResolveurDns
{
    public const DELAI_MS = 2000;

    public const ESSAIS = 2;

    public function __construct(
        private readonly string $adresse,
        private readonly int $delaiMs = self::DELAI_MS,
        private readonly int $essais = self::ESSAIS,
    ) {}

    /** L'adresse interrogée ; vide si rien n'est réglé ; le texte tel quel s'il est illisible (jugé par le détecteur). */
    public function adresses(): array
    {
        $texte = trim($this->adresse);

        return $texte === '' ? [] : [self::lire($texte)['ip'] ?? $texte];
    }

    public function interroger(string $nom): array
    {
        $cible = self::lire(trim($this->adresse));
        if ($cible === null || DetecteurResolveurPublic::estPublic($cible['ip'])) {
            throw new RuntimeException('Résolveur des listes noires absent ou refusé.');
        }
        $nom = strtolower(rtrim($nom, '.'));
        if (preg_match('/^[a-z0-9_.-]{1,253}$/D', $nom) !== 1) {
            throw new RuntimeException('Nom impossible à interroger tel quel.'); // jamais lu comme « non listé »
        }
        for ($i = 0; $i < $this->essais; $i++) {
            $reponse = $this->essayer($cible, $nom);
            if ($reponse !== null) {
                return self::verdict($reponse);
            }
        }
        throw new RuntimeException('Résolveur des listes noires muet.');
    }

    /** @return array{ip: string, port: int}|null */
    private static function lire(string $texte): ?array
    {
        if (preg_match('/^(?:\[([0-9a-f:.]+)\]|([0-9.]+))(?::(\d{1,5}))?$/Di', $texte, $m, PREG_UNMATCHED_AS_NULL) === 1) {
            $ip = $m[1] ?? $m[2] ?? '';
            $port = (int) ($m[3] ?? 53);
        } else {
            [$ip, $port] = [$texte, 53];
        }

        return filter_var($ip, FILTER_VALIDATE_IP) !== false && $port >= 1 && $port <= 65535 ? ['ip' => $ip, 'port' => $port] : null;
    }

    /**
     * @param  array{ip: string, port: int}  $cible
     * @return array{tronque: bool, rcode: int, enregistrements: list<array{type: int, cible: ?string}>}|null null : pas de réponse à CETTE question
     */
    private function essayer(array $cible, string $nom): ?array
    {
        $hote = str_contains($cible['ip'], ':') ? '[' . $cible['ip'] . ']' : $cible['ip'];
        $socket = @stream_socket_client("udp://{$hote}:{$cible['port']}", $code, $message, 1);
        if ($socket === false) {
            return null;
        }
        try {
            stream_set_blocking($socket, false);
            $id = random_int(0, 0xFFFF);
            @fwrite($socket, MessageDns::requete($id, $nom, MessageDns::TYPE_A));
            $fin = hrtime(true) + $this->delaiMs * 1_000_000;
            while (($reste = $fin - hrtime(true)) > 0) {
                $lecture = [$socket];
                $rien = null;
                if (! @stream_select($lecture, $rien, $rien, 0, max(1, intdiv($reste, 1000)))) {
                    continue; // délai écoulé ou signal : la borne est revérifiée
                }
                $paquet = @stream_socket_recvfrom($socket, 65535);
                if (! is_string($paquet) || $paquet === '') {
                    return null; // port fermé (ICMP) : inutile d'attendre
                }
                try {
                    $r = MessageDns::lire($paquet);
                } catch (RuntimeException) {
                    continue;
                }
                if ($r['reponse'] && $r['id'] === $id && $r['opcode'] === MessageDns::OPCODE_QUESTION
                    && $r['question'] === $nom && $r['qtype'] === MessageDns::TYPE_A && $r['qclasse'] === MessageDns::CLASSE_IN) {
                    return $r;
                }
            }

            return null;
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param  array{tronque: bool, rcode: int, enregistrements: list<array{type: int, cible: ?string}>}  $r
     * @return list<string>
     */
    private static function verdict(array $r): array
    {
        $adresses = [];
        foreach ($r['enregistrements'] as $e) {
            if ($e['type'] === MessageDns::TYPE_A && $e['cible'] !== null) {
                $adresses[] = $e['cible'];
            }
        }
        if (! $r['tronque'] && $r['rcode'] === MessageDns::RCODE_NXDOMAIN && $adresses === []) {
            return [];
        }
        if ($r['tronque'] || $r['rcode'] !== MessageDns::RCODE_OK || $adresses === []) {
            throw new RuntimeException('Réponse sans verdict de la liste noire (code DNS ' . $r['rcode'] . ').');
        }

        return $adresses;
    }
}
