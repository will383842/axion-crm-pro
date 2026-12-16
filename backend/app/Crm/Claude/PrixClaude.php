<?php

namespace App\Crm\Claude;

use InvalidArgumentException;

/**
 * LA TABLE DE PRIX DE CLAUDE, DANS LE CODE (Haiku 5.5 et Sonnet 5.5).
 *
 * Seuls `claude-haiku-5-5` et `claude-sonnet-5-5` ont un prix. Tout autre modèle est
 * REFUSÉ : un modèle absent de la table ne peut pas valoir 0 et rendre le plafond aveugle.
 *
 * Tout est en micro-dollars (entiers). Les tarifs sont en micro-dollars par
 * million de jetons, donc 1 000 000 = 1 micro-dollar par jeton (1 $ le million).
 *
 * Source des tarifs (relevé du 09/12/2026) : https://platform.claude.com/docs/en/about-claude/pricing
 * - Haiku 5.5, prompt jusqu'à 100 000 jetons : entrée 0,10 $ ; sortie 0,50 $ ; écriture cache 5 min 0,125 $ ; lecture cache 0,01 $.
 * - Haiku 5.5, prompt au-dessus de 100 000 jetons (cache compris) : 0,50 $ ; 2,50 $ ; 0,625 $ ; 0,05 $.
 * - Sonnet 5.5, un seul tarif : 2 $ ; 10 $ ; 2,50 $ ; 0,10 $.
 * - Recherche web : 10 $ les 1 000 recherches.
 * À revérifier sur la grille officielle avant toute mise en service.
 */
final class PrixClaude
{
    /** Modèle par défaut de l'enrichissement. */
    public const MODELE = 'claude-haiku-5-5';

    /** Les seuls modèles qui ont un prix. */
    public const MODELES = ['claude-haiku-5-5', 'claude-sonnet-5-5'];

    /** Plafond codé en dur du chantier, en micro-dollars. La config ne peut que le baisser. */
    public const PLAFOND_TOTAL_MICRO = 200_000_000;

    /**
     * Plafond « recettes » (création et réparation de recettes), SÉPARÉ de celui de l'enrichissement : 20 $ par mois.
     * Seul le responsable du projet le relève, par la configuration.
     */
    public const PLAFOND_RECETTES_MOIS_MICRO = 20_000_000;

    /** Plafond maximal du poste recettes (100 $) : la config ne peut pas le dépasser. */
    public const PLAFOND_RECETTES_MAX_MICRO = 100_000_000;

    /** Au-delà de ce nombre de jetons de prompt (entrée + cache) : drapeau d'anomalie, et tarif fort pour Haiku. */
    public const SEUIL_ENTREE_FORT = 100_000;

    /** Une recherche web : 10 000 micro-dollars. */
    public const RECHERCHE_MICRO = 10_000;

    /** @var array<string, array{normal: array<string,int>, fort: array<string,int>}> */
    private const TARIFS = [
        'claude-haiku-5-5' => [
            'normal' => ['entree' => 100_000, 'sortie' => 500_000, 'cache_ecriture' => 125_000, 'cache_lecture' => 10_000],
            'fort' => ['entree' => 500_000, 'sortie' => 2_500_000, 'cache_ecriture' => 625_000, 'cache_lecture' => 50_000],
        ],
        // Sonnet 5.5 n'a pas de tarif selon la longueur du prompt : le « fort » est le même.
        'claude-sonnet-5-5' => [
            'normal' => ['entree' => 2_000_000, 'sortie' => 10_000_000, 'cache_ecriture' => 2_500_000, 'cache_lecture' => 100_000],
            'fort' => ['entree' => 2_000_000, 'sortie' => 10_000_000, 'cache_ecriture' => 2_500_000, 'cache_lecture' => 100_000],
        ],
    ];

    public static function verifierModele(string $modele): void
    {
        if (! in_array($modele, self::MODELES, true)) {
            throw new InvalidArgumentException('Modèle refusé : seuls claude-haiku-5-5 et claude-sonnet-5-5 ont un prix dans le code.');
        }
    }

    /**
     * @param  array<string,mixed>  $usage  le bloc `usage` de la réponse
     * @return array{micro:int, anomalie:bool}
     */
    public static function cout(string $modele, array $usage): array
    {
        self::verifierModele($modele);

        $entree = (int) ($usage['input_tokens'] ?? 0);
        $cacheEcriture = (int) ($usage['cache_creation_input_tokens'] ?? 0);
        $cacheLecture = (int) ($usage['cache_read_input_tokens'] ?? 0);
        // La longueur du prompt compte tous les jetons d'entrée, cache compris (grille officielle).
        $anomalie = $entree + $cacheEcriture + $cacheLecture > self::SEUIL_ENTREE_FORT;
        $t = self::TARIFS[$modele][$anomalie ? 'fort' : 'normal'];
        $recherches = (int) ($usage['server_tool_use']['web_search_requests'] ?? 0);

        $micro = self::jetons($entree, $t['entree'])
            + self::jetons((int) ($usage['output_tokens'] ?? 0), $t['sortie'])
            + self::jetons($cacheEcriture, $t['cache_ecriture'])
            + self::jetons($cacheLecture, $t['cache_lecture'])
            + $recherches * self::RECHERCHE_MICRO;

        return ['micro' => $micro, 'anomalie' => $anomalie];
    }

    /** Coût MAXIMAL à réserver avant l'appel : entrée estimée, sortie au plafond, recherches permises. */
    public static function coutMaximal(int $entreeEstimee, int $maxTokens, int $recherches, string $modele): int
    {
        return self::cout($modele, [
            'input_tokens' => $entreeEstimee,
            'output_tokens' => $maxTokens,
            'server_tool_use' => ['web_search_requests' => $recherches],
        ])['micro'];
    }

    /** Le plafond total en micro-dollars : la config (en dollars) ne peut que baisser la constante ; 0 ou négatif = tout fermé. */
    public static function plafondTotalMicro(?float $configUsd): int
    {
        if ($configUsd === null) {
            return self::PLAFOND_TOTAL_MICRO;
        }
        if ($configUsd <= 0) {
            return 0;
        }

        return min(self::PLAFOND_TOTAL_MICRO, (int) round($configUsd * 1_000_000));
    }

    /** Le plafond « recettes » mensuel en micro-dollars : 20 $ par défaut (null) ; la config (en dollars) le remplace, bornée à 100 $ ; 0 ou négatif = poste coupé. */
    public static function plafondRecettesMicro(?float $configUsd): int
    {
        if ($configUsd === null) {
            return self::PLAFOND_RECETTES_MOIS_MICRO;
        }
        // 0 ou négatif : coupure du poste (échec fermé), jamais le défaut en silence.
        if ($configUsd <= 0) {
            return 0;
        }

        return min(self::PLAFOND_RECETTES_MAX_MICRO, (int) round($configUsd * 1_000_000));
    }

    private static function jetons(int $nombre, int $tarif): int
    {
        return intdiv($nombre * $tarif + 999_999, 1_000_000);
    }
}
