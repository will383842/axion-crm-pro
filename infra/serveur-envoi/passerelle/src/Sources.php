<?php

declare(strict_types=1);

namespace Passerelle;

/**
 * Liste UNIQUE des sources d'envoi : sources.json = {"source": {"ip": "...", "ehlo": "..."}, ...}, lue aussi par kumomta/sources.lua
 * (mêmes règles). `ehlo` : nom que le moteur annonce depuis cette IP, celui de son DNS inverse. Un seul nom par IP, jamais partagé.
 * Relue à chaque appel. Absente ou invalide : exception (échec fermé), jamais de source par défaut.
 */
final class Sources
{
    public const FICHIER = '/etc/axion-envoi/sources.json';

    public const MAX = 8;

    public const NOM = '/^[a-z0-9][a-z0-9-]{0,30}$/D';

    /** Nom complet, minuscules, sans point final ; cas communs avec le Lua et l'installateur : tests/cas-noms.txt. */
    public const NOM_ANNONCE = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D';

    public function __construct(private readonly string $fichier) {}

    /**
     * Source demandée, par son nom OU par son IP (le CRM connaît l'IP liée au domaine, pas le nom) ; sans demande, la seule de la
     * liste. Null si aucune ne convient, jamais une autre. Nom et IP viennent de la MÊME lecture du fichier. Les IP sont comparées
     * sous leur forme binaire (IPv6 abrégée ou non).
     *
     * @return array{0: string, 1: string, 2: string}|null source, IP et nom annoncé, tels qu'écrits dans la liste
     *
     * @throws \RuntimeException
     */
    public function choisir(?string $demandee): ?array
    {
        ['valide' => $valide, 'ips' => $ips, 'noms' => $noms] = $this->etat();
        if (! $valide) {
            throw new \RuntimeException('sources_invalides');
        }
        if ($demandee === null) {
            return count($ips) === 1 ? [(string) array_key_first($ips), reset($ips), reset($noms)] : null;
        }
        if (isset($ips[$demandee])) {
            return [$demandee, $ips[$demandee], $noms[$demandee]];
        }
        $ip = filter_var($demandee, FILTER_VALIDATE_IP) === false ? null : inet_pton($demandee);
        foreach ($ips as $nom => $connue) {
            if ($ip !== null && inet_pton($connue) === $ip) {
                return [(string) $nom, $connue, $noms[$nom]];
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
     * Nom annoncé par IP, pour le contrôle DNS du CRM. Liste refusée : aucun, puisque rien ne part.
     *
     * @return array<string, string>
     */
    public function nomsParIp(): array
    {
        ['valide' => $valide, 'ips' => $ips, 'noms' => $noms] = $this->etat();

        return $valide ? array_combine($ips, $noms) : [];
    }

    /**
     * Sans exception, pour la pause SEULEMENT : toutes les étiquettes lisibles, même si la liste est refusée (IP fausse, trop de
     * sources…). Une injection passe toujours par choisir().
     *
     * @return array{etiquettes: list<string>, valide: bool, ips: array<array-key, string>, noms: array<array-key, string>} ips et noms : source => IP valide, nom annoncé valide
     */
    public function etat(): array
    {
        $d = is_readable($this->fichier) ? json_decode((string) file_get_contents($this->fichier)) : null;
        $d = $d instanceof \stdClass ? get_object_vars($d) : []; // un tableau JSON n'a pas de noms
        $etiquettes = $ips = $noms = $vues = [];
        $valide = $d !== [] && count($d) <= self::MAX;
        foreach ($d as $nom => $source) {
            // Une IP seule (ancienne forme) reste lisible pour une pause, mais la liste est refusée : elle n'a pas de nom à annoncer.
            $ip = $source instanceof \stdClass ? ($source->ip ?? null) : $source;
            $annonce = $source instanceof \stdClass && count(get_object_vars($source)) === 2 ? ($source->ehlo ?? null) : null;
            if (preg_match(self::NOM, (string) $nom) === 1) {
                $etiquettes[] = is_string($ip) ? self::etiquette((string) $nom, $ip) : (string) $nom;
            } else {
                $valide = false;
            }
            if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $ips[$nom] = $ip;
                $valide = $valide && ! in_array(inet_pton($ip), $vues, true);
                $vues[] = inet_pton($ip);
            } else {
                $valide = false;
            }
            if (is_string($annonce) && preg_match(self::NOM_ANNONCE, $annonce) === 1 && ! in_array($annonce, $noms, true)) {
                $noms[$nom] = $annonce;
            } else {
                $valide = false;
            }
        }

        return ['etiquettes' => $etiquettes, 'valide' => $valide, 'ips' => $ips, 'noms' => $noms];
    }
}
