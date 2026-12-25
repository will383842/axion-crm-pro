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

    /** @return non-empty-list<string> @throws \RuntimeException */
    public function noms(): array
    {
        ['noms' => $noms, 'valide' => $valide] = $this->etat();
        if (! $valide || $noms === []) {
            throw new \RuntimeException('sources_invalides');
        }

        return $noms;
    }

    /**
     * Nom de la source demandée, par son nom OU par son IP (le CRM connaît l'IP liée au domaine, pas le nom) ; null si elle n'est
     * pas dans la liste, jamais une autre. Les IP sont comparées sous leur forme binaire (IPv6 abrégée ou non).
     */
    public function nomDe(string $demandee): ?string
    {
        if (in_array($demandee, $this->noms(), true)) {
            return $demandee;
        }
        $ip = filter_var($demandee, FILTER_VALIDATE_IP) === false ? null : inet_pton($demandee);
        foreach ($this->etat()['ips'] as $nom => $connue) {
            if ($ip !== null && inet_pton($connue) === $ip) {
                return (string) $nom;
            }
        }

        return null;
    }

    /**
     * Sans exception, pour la pause SEULEMENT : tous les noms lisibles, même si la liste est refusée (IP fausse, trop de
     * sources…). Une injection passe toujours par noms().
     *
     * @return array{noms: list<string>, valide: bool, ips: array<array-key, string>} ips : nom => IP, les lisibles
     */
    public function etat(): array
    {
        $d = is_readable($this->fichier) ? json_decode((string) file_get_contents($this->fichier)) : null;
        $d = $d instanceof \stdClass ? get_object_vars($d) : []; // un tableau JSON n'a pas de noms
        $noms = $ips = [];
        $valide = $d !== [] && count($d) <= self::MAX;
        foreach ($d as $nom => $ip) {
            if (preg_match(self::NOM, (string) $nom) === 1) {
                $noms[] = (string) $nom;
            } else {
                $valide = false;
            }
            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $ips[$nom] = $ip;
            } else {
                $valide = false;
            }
        }

        return ['noms' => $noms, 'valide' => $valide, 'ips' => $ips];
    }
}
