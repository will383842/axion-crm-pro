<?php

namespace App\Support;

use Closure;

use function Illuminate\Support\defer;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * UN CHIFFRE CHER À CALCULER NE FAIT JAMAIS ATTENDRE L'ÉCRAN.
 *
 * Vu à l'écran le 24/12/2026 : la liste Entreprises, les pays, les pastilles des contacts, les fédérations, les
 * étiquettes et les passages mettaient plus de 3 à 4 s. La page elle-même se lit en quelques millisecondes ; c'est le
 * COMPTAGE qui coûtait, dès que le cache était vide (déploiement) ou trop vieux, et il se faisait dans la requête.
 *
 * Trois cas :
 *   1. valeur en cache : rendue tout de suite ; si elle n'est plus fraîche, UN recalcul part APRÈS la réponse ;
 *   2. rien en cache : le calcul est tenté pendant `DELAI_MS` au plus (une petite base répond ainsi juste du premier
 *      coup) ;
 *   3. le délai est dépassé, ou un autre processus calcule déjà : `null`, « pas encore connu », et le calcul complet part
 *      après la réponse. L'écran affiche un inconnu, JAMAIS zéro.
 *
 * Un compte APPROCHÉ (statistiques du planificateur) a été écarté, mesure à l'appui : sous le rôle applicatif, la règle
 * de cloisonnement (`workspace_id::text = …`) fait estimer 4 084 lignes là où il y en a 653 333. Le chiffre serait faux.
 *
 * Le calcul pose lui-même son espace : après la réponse, le middleware l'a retiré, et la sécurité par espace
 * compterait zéro. La clé DOIT porter l'espace.
 */
final class ChiffreLent
{
    /** Temps SQL accordé, par requête, au calcul fait pendant la réponse. */
    public const DELAI_MS = 1000;

    /** Une valeur ancienne reste servie (et recalculée après la réponse) pendant un jour. */
    public const PERIME_SECONDES = 86400;

    /** Délai du calcul complet, hors réponse. */
    private const DELAI_COMPLET_S = 120;

    /** Verrou borné : un processus tué ne bloque pas le calcul pour toujours. */
    private const VERROU_SECONDES = 150;

    /**
     * Rend `mixed` à dessein : le cache peut contenir ce qu'une version antérieure y a laissé, l'appelant vérifie.
     *
     * @param  Closure(): mixed  $calcul
     * @param  bool  $tenter  faux : ne rien tenter pendant la réponse (un premier calcul vient déjà de dépasser)
     */
    public static function lire(string $cle, string $espace, int $fraisSecondes, Closure $calcul, bool $tenter = true): mixed
    {
        if (Cache::has($cle)) {
            return Cache::flexible(
                $cle,
                [$fraisSecondes, self::PERIME_SECONDES],
                self::complet($espace, $calcul),
                lock: ['seconds' => self::VERROU_SECONDES],
            );
        }

        if ($tenter) {
            $verrou = Cache::lock(self::cleVerrou($cle), self::VERROU_SECONDES);
            if (! $verrou->get()) {
                // Un autre processus calcule : ne pas empiler le même balayage.
                return Cache::get($cle);
            }
            try {
                $valeur = self::borner(static fn (): mixed => WorkspaceContext::run($espace, $calcul));
                Cache::flexible($cle, [$fraisSecondes, self::PERIME_SECONDES], static fn (): mixed => $valeur);

                return $valeur;
            } catch (\Throwable $e) {
                if (! DelaiRequeteSql::estDepassement($e)) {
                    throw $e;
                }
            } finally {
                $verrou->release();
            }
        }

        defer(static fn () => self::rechauffer($cle, $espace, $fraisSecondes, $calcul), 'chiffre-lent:' . $cle);

        return null;
    }

    /**
     * Calcule et range la valeur si elle manque, une seule fois à la fois. Rend faux si un autre processus s'en charge
     * ou si le calcul échoue (journalisé : l'écran, lui, dit « inconnu »).
     *
     * @param  Closure(): mixed  $calcul
     */
    public static function rechauffer(string $cle, string $espace, int $fraisSecondes, Closure $calcul): bool
    {
        $verrou = Cache::lock(self::cleVerrou($cle), self::VERROU_SECONDES);
        if (! $verrou->get()) {
            return false;
        }

        try {
            if (! Cache::has($cle)) {
                Cache::flexible($cle, [$fraisSecondes, self::PERIME_SECONDES], self::complet($espace, $calcul));
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('chiffre-lent : calcul complet en échec', ['cle' => $cle, 'exception' => $e::class]);
            report($e);

            return false;
        } finally {
            $verrou->release();
        }
    }

    /** Oublie une valeur ET sa date de calcul (sans elle, la fraîcheur serait fausse). */
    public static function oublier(string $cle): void
    {
        Cache::forget($cle);
        Cache::forget('illuminate:cache:flexible:created:' . $cle);
    }

    /** @param  Closure(): mixed  $calcul */
    private static function complet(string $espace, Closure $calcul): Closure
    {
        return static fn (): mixed => DelaiRequeteSql::etendu(
            self::DELAI_COMPLET_S,
            static fn (): mixed => WorkspaceContext::run($espace, $calcul),
        );
    }

    /** @param  Closure(): mixed  $calcul */
    private static function borner(Closure $calcul): mixed
    {
        $avant = DelaiRequeteSql::courantMs();
        if ($avant === null) {
            return $calcul();
        }

        DelaiRequeteSql::poser($avant === 0 ? self::DELAI_MS : min($avant, self::DELAI_MS));
        try {
            return $calcul();
        } finally {
            try {
                DelaiRequeteSql::poser($avant);
            } catch (\Throwable) {
                // Transaction avortée par le dépassement : son annulation rétablit le délai d'avant.
            }
        }
    }

    private static function cleVerrou(string $cle): string
    {
        return 'crm:chiffre-lent:verrou:' . $cle;
    }
}
