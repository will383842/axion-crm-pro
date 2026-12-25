<?php

namespace App\Envoi\ListesNoires;

/**
 * Spamhaus refuse les résolveurs publics : leur réponse n'est pas un « vert ».
 * Fiable = adresse locale (boucle, privée, lien local) et absente de la liste
 * des résolveurs publics connus. Tout le reste (y compris vide/illisible) = public.
 * 127.0.0.11 (DNS embarqué de Docker) relaie souvent vers un résolveur public : non fiable.
 */
final class DetecteurResolveurPublic
{
    private const PUBLICS = ['8.8.8.8', '8.8.4.4', '1.1.1.1', '1.0.0.1', '9.9.9.9', '149.112.112.112', '208.67.222.222', '208.67.220.220', '94.140.14.14', '2001:4860:4860::8888', '2606:4700:4700::1111'];

    private const RELAIS_DOCKER = '127.0.0.11';

    /** Raison d'un contrôle rouge => ce qu'il faut faire (journal et sortie de la commande). */
    public const EXPLICATIONS = [
        'resolveur_absent' => 'aucun résolveur réglé : poser LISTES_NOIRES_RESOLVEUR (docs/envoi/resolveur-listes-noires.md)',
        'resolveur_invalide' => 'LISTES_NOIRES_RESOLVEUR n’est pas une adresse IP, ou « adresse:port » : la corriger',
        'resolveur_relais_docker' => 'LISTES_NOIRES_RESOLVEUR désigne le relais DNS de Docker, qui passe par un autre résolveur : donner celui du résolveur dédié',
        'resolveur_public' => 'LISTES_NOIRES_RESOLVEUR désigne une adresse publique, que les listes refusent : donner un résolveur dédié, privé ou local',
        'sonde_ko' => 'le résolveur de LISTES_NOIRES_RESOLVEUR ne lit pas la liste (son point de test ne répond pas « listé ») : il est muet, refusé par la liste, ou transmet à un résolveur public',
        'sonde_negative_ko' => 'le résolveur de LISTES_NOIRES_RESOLVEUR n’est pas fidèle (il ne répond pas « absent » pour un nom jamais listé)',
        'passage_trop_long' => 'le résolveur de LISTES_NOIRES_RESOLVEUR répond trop lentement ou pas du tout : le passage s’est arrêté avant de tout contrôler',
        'ressource_invalide' => 'domaine vide, ou entrée de ENVOI_LISTES_IPS qui n’est pas une adresse IP utilisable (une IPv4 s’écrit en IPv4, jamais dans une IPv6)',
    ];

    /**
     * Pourquoi ces adresses ne conviennent pas (clé de {@see self::EXPLICATIONS}), ou null si elles conviennent toutes.
     *
     * @param  list<string>  $adresses
     */
    public static function raison(array $adresses): ?string
    {
        if ($adresses === []) {
            return 'resolveur_absent';
        }
        foreach ($adresses as $a) {
            if (self::estPublic($a)) {
                return match (true) {
                    filter_var(trim($a), FILTER_VALIDATE_IP) === false => 'resolveur_invalide',
                    trim($a) === self::RELAIS_DOCKER => 'resolveur_relais_docker',
                    default => 'resolveur_public',
                };
            }
        }

        return null;
    }

    /** Fiable = au moins un serveur de noms et AUCUN public/relayé (un seul suffit à fausser la réponse). */
    /** @param  list<string>  $adresses */
    public static function estFiable(array $adresses): bool
    {
        return self::raison($adresses) === null;
    }

    public static function estPublic(string $adresse): bool
    {
        $a = trim($adresse);
        if (filter_var($a, FILTER_VALIDATE_IP) === false || in_array($a, self::PUBLICS, true) || $a === self::RELAIS_DOCKER) {
            return true;
        }
        if ($a === '::1' || preg_match('/^(?:fe80|f[cd][0-9a-f]{2}):/i', $a) === 1) {
            return false;
        }
        if (str_contains($a, ':')) {
            return true;
        }
        $o = array_map('intval', explode('.', $a));

        $local = $o[0] === 127 || $o[0] === 10 || ($o[0] === 172 && $o[1] >= 16 && $o[1] <= 31)
            || ($o[0] === 192 && $o[1] === 168) || ($o[0] === 169 && $o[1] === 254);

        return ! $local;
    }
}
