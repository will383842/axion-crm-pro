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
            $ligne = trim((string) preg_replace('/#.*$/', '', $ligne));
            $deuxPoints = strpos($ligne, ':');
            if ($deuxPoints === false) {
                continue;
            }
            $cle = strtolower(trim(substr($ligne, 0, $deuxPoints)));
            $valeur = trim(substr($ligne, $deuxPoints + 1));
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
        $chemin = self::chemin($chemin);
        $meilleur = -1;
        $autorise = true;
        foreach ($regles[$retenu] ?? [] as $regle) {
            $longueur = strlen(self::forme($regle['motif']));
            if (($longueur > $meilleur || ($longueur === $meilleur && $regle['autorise'])) && self::correspond($regle['motif'], $chemin)) {
                $meilleur = $longueur;
                $autorise = $regle['autorise'];
            }
        }

        return ['autorise' => $autorise, 'delai' => $delais[$retenu] ?? 0.0];
    }

    /** Le nom de produit seul : « AxionCRM/1.0 » → « axioncrm ». */
    private static function nom(string $agent): string
    {
        return strtolower(substr($agent, 0, strspn($agent, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_-')));
    }

    /** UTF-16 (avec ou sans BOM) converti, BOM retiré. */
    private static function texte(string $contenu): string
    {
        if (str_contains($contenu, "\0")) {
            $petit = str_starts_with($contenu, "\xFF\xFE") || (! str_starts_with($contenu, "\xFE\xFF") && ($contenu[0] ?? '') !== "\0");
            $contenu = (string) mb_convert_encoding($contenu, 'UTF-8', $petit ? 'UTF-16LE' : 'UTF-16BE');
        }

        return str_starts_with($contenu, "\xEF\xBB\xBF") ? substr($contenu, 3) : $contenu;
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
