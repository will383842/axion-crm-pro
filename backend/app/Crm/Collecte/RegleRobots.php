<?php

namespace App\Crm\Collecte;

use GuzzleHttp\Psr7\UriResolver;

/**
 * robots.txt permet-il ce chemin à notre robot (RFC 9309) ? LA règle de tous les lecteurs. Jumeau de `workers/src/utils/regle-robots.ts` :
 * les deux sont jugés par les mêmes cas (`tests/fixtures/robots-cas.json`).
 *
 * Règle et chemin sont comparés sous UNE forme : caractères codés décodés (sauf « / », « ? », « # » et « % »), texte en UTF-8, et, pour le
 * chemin, points « .. » simplifiés comme le fait curl avant d'envoyer. Au moindre doute de forme, l'interdiction gagne.
 */
final class RegleRobots
{
    /** Espaces de bord d'un mot : blancs ASCII, espaces insécables (UTF-8 ou ISO-8859-1) et BOM. Le même motif, octets à l'envers, juge la fin. */
    private const BORD = '/^(?:[ \t\x0B\f]|\xC2\xA0|\xE2\x80\xAF|\xEF\xBB\xBF|\xA0)++/';

    private const BORD_INVERSE = '/^(?:[ \t\x0B\f]|\xA0\xC2|\xAF\x80\xE2|\xBF\xBB\xEF|\xA0++(?=[\x00-\x7F]|$))++/';

    /**
     * Le groupe qui nous NOMME (nom entier, version ignorée), sinon le groupe `*` ; la règle la plus longue gagne, `Allow` à égalité.
     *
     * @return array{autorise: bool, delai: float}
     */
    public static function juger(string $contenu, string $agent, string $chemin): array
    {
        $agent = self::nom($agent);
        // Deux groupes seulement comptent : celui qui nous nomme (`nous`) et `*`.
        $vus = [];
        /** @var array<string, list<array{autorise: bool, motif: string}>> $regles */
        $regles = [];
        /** @var array<string, float> $delais */
        $delais = [];
        $actifs = [];
        $dansAgents = false;
        // Fins de ligne CRLF, CR seul ou LF seul (échappements PCRE : jamais d'octet CR brut dans le source).
        foreach (preg_split('/\r\n|\r|\n/', self::texte($contenu)) ?: [] as $ligne) {
            $ligne = explode('#', $ligne, 2)[0];
            $deuxPoints = strpos($ligne, ':');
            if ($deuxPoints === false) {
                continue;
            }
            $cle = strtolower(self::sansBords(substr($ligne, 0, $deuxPoints)));
            $valeur = self::sansBords(substr($ligne, $deuxPoints + 1));
            if ($cle === 'user-agent') {
                $actifs = $dansAgents ? $actifs : [];
                $dansAgents = true;
                $groupe = $valeur === '*' ? '*' : (self::nom($valeur) === $agent ? 'nous' : null);
                if ($groupe !== null) {
                    $actifs[$groupe] = $groupe;
                    $vus[$groupe] = true;
                }

                continue;
            }
            $dansAgents = false;
            foreach ($actifs as $groupe) {
                if (($cle === 'allow' || $cle === 'disallow') && $valeur !== '') {
                    $regles[$groupe][] = ['autorise' => $cle === 'allow', 'motif' => $valeur];
                } elseif ($cle === 'crawl-delay' && is_numeric($valeur)) {
                    $delais[$groupe] = max($delais[$groupe] ?? 0.0, (float) $valeur);
                }
            }
        }
        $retenu = isset($vus['nous']) ? 'nous' : '*';
        // « /liste? » : selon l'outil, l'adresse part avec ou sans ce « ? » vide. Les deux doivent être permises.
        $autorise = self::permis($regles[$retenu] ?? [], self::chemin($chemin))
            && (strpos($chemin, '?') !== strlen($chemin) - 1 || self::permis($regles[$retenu] ?? [], self::chemin(substr($chemin, 0, -1))));

        return ['autorise' => $autorise, 'delai' => $delais[$retenu] ?? 0.0];
    }

    /** @param list<array{autorise: bool, motif: string}> $regles */
    private static function permis(array $regles, string $chemin): bool
    {
        $meilleur = -1;
        $autorise = true;
        foreach ($regles as $regle) {
            $longueur = strlen(self::forme($regle['motif']));
            if (($longueur > $meilleur || ($longueur === $meilleur && $regle['autorise'])) && self::correspond($regle['motif'], $chemin)) {
                $meilleur = $longueur;
                $autorise = $regle['autorise'];
            }
        }

        return $autorise;
    }

    private static function sansBords(string $mot): string
    {
        $mot = preg_replace(self::BORD, '', $mot) ?? $mot;

        return strrev(preg_replace(self::BORD_INVERSE, '', strrev($mot)) ?? strrev($mot));
    }

    /** Le nom de produit seul : « AxionCRM/1.0 » → « axioncrm ». */
    private static function nom(string $agent): string
    {
        return strtolower(substr($agent, 0, strspn($agent, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_-')));
    }

    /**
     * UTF-16 converti, reconnu à la répartition de ses octets nuls. Des octets nuls isolés dans un autre fichier sont ignorés.
     * Le BOM UTF-8 est retiré avec les espaces de bord.
     */
    private static function texte(string $contenu): string
    {
        $nuls = [0, 0];
        for ($i = strpos($contenu, "\0"); $i !== false; $i = strpos($contenu, "\0", $i + 1)) {
            $nuls[$i % 2]++;
        }
        $annonce = ["\xFF\xFE" => 'UTF-16LE', "\xFE\xFF" => 'UTF-16BE'][substr($contenu, 0, 2)] ?? null;
        // Annoncé par un BOM : un dixième d'octets nuls d'un côté suffit ; sinon, la moitié, et presque aucun de l'autre côté.
        if ($annonce !== null ? max($nuls) * 20 > strlen($contenu) : max($nuls) * 4 > strlen($contenu) && min($nuls) * 4 < max($nuls)) {
            $contenu = (string) mb_convert_encoding($contenu, 'UTF-8', $annonce ?? ($nuls[1] > $nuls[0] ? 'UTF-16LE' : 'UTF-16BE'));
        } elseif ($annonce !== null) {
            $contenu = substr($contenu, 2);
        }

        return str_replace("\0", '', $contenu);
    }

    private static function chemin(string $chemin): string
    {
        $partie = strstr($chemin, '?', true);
        $requete = $partie === false ? '' : substr($chemin, strlen($partie));
        $partie = $partie === false ? $chemin : $partie;

        return UriResolver::removeDotSegments(self::forme($partie)) . self::forme($requete);
    }

    private static function forme(string $texte): string
    {
        $texte = (string) preg_replace_callback(
            '/%([0-9a-f]{2})/i',
            static fn (array $m): string => in_array($c = strtoupper($m[1]), ['23', '25', '2F', '3F'], true) ? '%' . $c : chr((int) hexdec($c)),
            $texte,
        );

        // Un octet qui n'est pas de l'UTF-8 est lu en ISO-8859-1.
        return (string) preg_replace_callback(
            '/[\x00-\x7F]+|[\xC2-\xDF][\x80-\xBF]|[\xE0-\xEF][\x80-\xBF]{2}|[\xF0-\xF4][\x80-\xBF]{3}|([\x80-\xFF])/',
            static fn (array $m): string => isset($m[1]) ? chr(0xC0 | ord($m[1]) >> 6) . chr(0x80 | ord($m[1]) & 0x3F) : $m[0],
            $texte,
        );
    }

    /** `*` : n'importe quoi ; `$` final : fin exacte. Sans expression régulière : une règle ne peut pas épuiser le calcul. */
    private static function correspond(string $motif, string $chemin): bool
    {
        $exact = str_ends_with($motif, '$');
        $morceaux = array_map(self::forme(...), explode('*', $exact ? substr($motif, 0, -1) : $motif));
        $premier = array_shift($morceaux);
        if (! str_starts_with($chemin, $premier)) {
            return false;
        }
        $position = strlen($premier);
        $dernier = $exact ? array_pop($morceaux) : null;
        foreach ($morceaux as $m) {
            $ici = strpos($chemin, $m, $position);
            if ($ici === false) {
                return false;
            }
            $position = $ici + strlen($m);
        }

        return ! $exact || ($dernier === null ? $position === strlen($chemin) : strlen($chemin) - $position >= strlen($dernier) && str_ends_with($chemin, $dernier));
    }
}
