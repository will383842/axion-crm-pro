<?php

namespace App\Envoi\Dns;

use InvalidArgumentException;

/**
 * ENV-DNS-N — plan DNS pour N domaines et M IP (couples domaine/IP). MODÈLES seulement : chaque IP est un jeton
 * `{IP_<id>}`, la clé DKIM et la boîte de rapports DMARC sont des jetons à remplir HORS dépôt.
 *  - SPF d'un domaine : liste TOUTES les IP de ses couples, se termine par -all ;
 *  - DKIM : un sélecteur par domaine ; DMARC : rapports agrégés (rua) ;
 *  - par IP : A du nom HELO et PTR = HELO (PTR = HELO = A).
 * Un couple n'entre en rotation que si son SPF autorise l'IP (voir admisEnRotation).
 *
 * LIMITE : un enregistrement TXT SPF dépasse 255 caractères (limite d'une chaîne DNS) au-delà d'environ 12 IP par
 * domaine ; il faudrait alors le découper en plusieurs chaînes ou aplatir/include — non géré ici.
 */
final class PlanDnsPool
{
    /** Points exigés pour entrer en rotation : un SPF juste, pour CE couple. */
    public const POINTS_SPF = ['spf_present', 'spf_unique', 'spf_se_termine_par_all', 'spf_autorise_ip'];

    /**
     * @param  list<string>  $domaines
     * @param  array<string, string>  $ips  id d'IP => nom HELO de cette IP
     * @param  list<array{0: string, 1: string}>  $couples  paires [domaine, id d'IP]
     * @return list<EnregistrementDns>
     */
    public static function enregistrements(array $domaines, array $ips, array $couples, string $selecteur = 'k1'): array
    {
        if ($domaines === [] || $ips === [] || $couples === []) {
            throw new InvalidArgumentException('au moins un domaine, une IP et un couple');
        }
        if (preg_match('/^[a-z0-9-]{1,63}$/', $selecteur) !== 1) {
            throw new InvalidArgumentException('sélecteur DKIM invalide');
        }
        if (count($domaines) !== count(array_unique($domaines))) {
            throw new InvalidArgumentException('domaines en double');
        }
        if (count($ips) !== count(array_unique($ips))) {
            throw new InvalidArgumentException('deux IP au même nom HELO');
        }
        foreach ($domaines as $d) {
            self::nom($d);
        }
        foreach ($ips as $id => $helo) {
            if (preg_match('/^[a-z0-9_-]{1,32}$/i', (string) $id) !== 1) {
                throw new InvalidArgumentException('identifiant d\'IP invalide');
            }
            self::nom($helo);
        }
        $parDomaine = [];
        foreach ($couples as [$d, $ip]) {
            if (! in_array($d, $domaines, true) || ! isset($ips[$ip])) {
                throw new InvalidArgumentException('couple hors des domaines ou des IP déclarés');
            }
            $parDomaine[$d][$ip] = true;
        }

        $lignes = [];
        foreach ($ips as $id => $helo) {
            $lignes[] = new EnregistrementDns('A', $helo, '{IP_' . $id . '}', 'nom du HELO');
            $lignes[] = new EnregistrementDns('PTR', '{IP_' . $id . '}', $helo . '.', 'PTR = HELO = A');
        }
        foreach ($domaines as $d) {
            $mecanismes = array_map(static fn (string $id): string => 'ip4:{IP_' . $id . '}', array_keys($parDomaine[$d] ?? []));
            if ($mecanismes === []) {
                continue; // domaine sans couple : aucun SPF publié, donc jamais en rotation
            }
            $lignes[] = new EnregistrementDns('TXT', $d, 'v=spf1 ' . implode(' ', $mecanismes) . ' -all', 'SPF');
            $lignes[] = new EnregistrementDns('TXT', $selecteur . '._domainkey.' . $d, 'v=DKIM1; k=rsa; p={CLE_PUBLIQUE_DKIM_' . $d . '}', 'DKIM');
            $lignes[] = new EnregistrementDns('TXT', '_dmarc.' . $d, 'v=DMARC1; p=none; rua=mailto:{BOITE_RAPPORTS_DMARC}', 'DMARC');
        }

        return $lignes;
    }

    /** Un couple n'entre en rotation que si le contrôle de CE couple a un SPF juste (4 points « ok ») ET porte sur CE domaine. */
    public static function admisEnRotation(RapportControle $rapport, string $domaine): bool
    {
        if ($rapport->domaine !== $domaine) {
            return false;
        }
        foreach (self::POINTS_SPF as $code) {
            if ($rapport->statutDe($code) !== 'ok') {
                return false;
            }
        }

        return true;
    }

    private static function nom(string $nom): void
    {
        if (filter_var($nom, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false || ! str_contains($nom, '.') || $nom !== mb_strtolower($nom)) {
            throw new InvalidArgumentException('nom de domaine invalide');
        }
    }
}
