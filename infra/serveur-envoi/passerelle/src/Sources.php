<?php

declare(strict_types=1);

namespace Passerelle;

/**
 * Liste UNIQUE des sources d'envoi : sources.json = {"nom": "ip", ...}, lue aussi par kumomta/sources.lua (mêmes règles).
 * Relue à chaque appel. Absente ou invalide : exception (échec fermé), jamais de source par défaut.
 */
final class Sources
{
    public const FICHIER = '/etc/axion-envoi/sources.json';

    public const MAX = 8;

    public const NOM = '/^[a-z0-9][a-z0-9-]{0,30}$/D';

    public function __construct(private readonly string $fichier) {}

    /**
     * Source demandée, par son nom OU par son IP (le CRM connaît l'IP liée au domaine, pas le nom) ; sans demande, la seule de la
     * liste. Null si aucune ne convient, jamais une autre. Nom et IP viennent de la MÊME lecture du fichier. Les IP sont comparées
     * sous leur forme binaire (IPv6 abrégée ou non).
     *
     * @return array{0: string, 1: string}|null nom et IP, tels qu'écrits dans la liste
     *
     * @throws \RuntimeException
     */
    public function choisir(?string $demandee): ?array
    {
        ['valide' => $valide, 'ips' => $ips] = $this->etat();
        if (! $valide) {
            throw new \RuntimeException('sources_invalides');
        }
        if ($demandee === null) {
            return count($ips) === 1 ? [(string) array_key_first($ips), reset($ips)] : null;
        }
        if (isset($ips[$demandee])) {
            return [$demandee, $ips[$demandee]];
        }
        $ip = filter_var($demandee, FILTER_VALIDATE_IP) === false ? null : inet_pton($demandee);
        foreach ($ips as $nom => $connue) {
            if ($ip !== null && inet_pton($connue) === $ip) {
                return [(string) $nom, $connue];
            }
        }

        return null;
    }

    /**
     * Source et IP en une étiquette, « ip-1.192-0-2-1 » (kumomta/sources.lua : même écriture). Portée par le tenant jusqu'au départ :
     * si l'IP d'un nom change, un message étiqueté avant ne peut pas partir par la nouvelle.
     */
    public static function etiquette(string $nom, string $ip): string
    {
        return $nom.'.'.strtr($ip, ['.' => '-', ':' => '_']);
    }

    /**
     * Sans exception, pour la pause SEULEMENT : toutes les étiquettes lisibles, même si la liste est refusée (IP fausse, trop de
     * sources…). Une injection passe toujours par choisir().
     *
     * @return array{etiquettes: list<string>, valide: bool, ips: array<array-key, string>} ips : nom => IP valide
     */
    public function etat(): array
    {
        $d = is_readable($this->fichier) ? json_decode((string) file_get_contents($this->fichier)) : null;
        $d = $d instanceof \stdClass ? get_object_vars($d) : []; // un tableau JSON n'a pas de noms
        $etiquettes = $ips = [];
        $valide = $d !== [] && count($d) <= self::MAX;
        foreach ($d as $nom => $ip) {
            if (preg_match(self::NOM, (string) $nom) === 1) {
                $etiquettes[] = is_string($ip) ? self::etiquette((string) $nom, $ip) : (string) $nom;
            } else {
                $valide = false;
            }
            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $ips[$nom] = $ip;
            } else {
                $valide = false;
            }
        }

        return ['etiquettes' => $etiquettes, 'valide' => $valide, 'ips' => $ips];
    }
}
