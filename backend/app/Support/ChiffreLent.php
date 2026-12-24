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
 *   1. valeur en cache : rendue tout de suite avec sa DATE ; si elle n'est plus fraîche, UN recalcul part APRÈS la
 *      réponse, et l'écran sait qu'il doit la redemander (`a_relire`) ;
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

    /** Temps SQL accordé, par requête, au calcul complet fait après la réponse. */
    public const DELAI_COMPLET_MS = 60_000;

    /** Une valeur ancienne reste servie, DATÉE, et recalculée après la réponse, pendant un jour. */
    public const PERIME_SECONDES = 86400;

    /** Calculs complets en même temps, tous écrans et tous espaces confondus : chacun occupe un processus et la base. */
    public const PLACES = 2;

    /** Verrous bornés : un processus tué ne bloque pas le calcul pour toujours. */
    private const VERROU_SECONDES = 150;

    /** Un calcul ne doit jamais durer plus que sa place : au-delà, un autre partirait en plus. */
    public const PLACE_SECONDES = 400;

    /**
     * Rend `mixed` à dessein : le cache peut contenir ce qu'une version antérieure y a laissé, l'appelant vérifie.
     *
     * @param  Closure(): mixed  $calcul
     */
    public static function lire(string $cle, string $espace, int $fraisSecondes, Closure $calcul, bool $tenter = true): mixed
    {
        return self::lireDate($cle, $espace, $fraisSecondes, $calcul, $tenter)['valeur'];
    }

    /**
     * La valeur, sa date, et s'il faut la redemander (`a_relire` : inconnue, ou ancienne et en cours de recalcul).
     *
     * @param  Closure(): mixed  $calcul
     * @param  bool  $tenter  faux : ne rien tenter pendant la réponse (un premier calcul vient déjà de dépasser)
     * @return array{valeur: mixed, calcule_le: ?string, a_relire: bool}
     */
    public static function lireDate(string $cle, string $espace, int $fraisSecondes, Closure $calcul, bool $tenter = true): array
    {
        $valeur = Cache::get($cle);
        if ($valeur !== null) {
            $ancienne = ! self::estFraiche($cle, $fraisSecondes);
            if ($ancienne) {
                self::recalculerApres($cle, $espace, $fraisSecondes, $calcul);
            }

            return ['valeur' => $valeur, 'calcule_le' => self::calculeLe($cle), 'a_relire' => $ancienne];
        }

        if ($tenter) {
            $verrou = Cache::lock(self::cleVerrou($cle), self::VERROU_SECONDES);
            if (! $verrou->get()) {
                // Un autre processus calcule : ne pas empiler le même balayage.
                return ['valeur' => null, 'calcule_le' => null, 'a_relire' => true];
            }
            try {
                $valeur = self::borner(self::DELAI_MS, static fn (): mixed => WorkspaceContext::run($espace, $calcul));
                self::ranger($cle, $valeur);

                return ['valeur' => $valeur, 'calcule_le' => self::calculeLe($cle), 'a_relire' => false];
            } catch (\Throwable $e) {
                if (! DelaiRequeteSql::estDepassement($e)) {
                    throw $e;
                }
            } finally {
                $verrou->release();
            }
        }

        self::recalculerApres($cle, $espace, $fraisSecondes, $calcul);

        return ['valeur' => null, 'calcule_le' => null, 'a_relire' => true];
    }

    /**
     * Programme le calcul complet après la réponse. `$force` : même si la valeur est encore fraîche (elle est contredite).
     *
     * @param  Closure(): mixed  $calcul
     */
    public static function recalculerApres(string $cle, string $espace, int $fraisSecondes, Closure $calcul, bool $force = false): void
    {
        defer(static fn () => self::rechauffer($cle, $espace, $fraisSecondes, $calcul, $force), 'chiffre-lent:' . $cle . ($force ? ':force' : ''));
    }

    /**
     * Calcule et range la valeur si elle manque ou date, une seule fois à la fois et avec une place libre. Rend faux si un
     * autre processus s'en charge, si toutes les places sont prises, ou si le calcul échoue (journalisé) : l'écran garde
     * l'ancienne valeur datée, ou « inconnu », et le redemandera.
     *
     * @param  Closure(): mixed  $calcul
     */
    public static function rechauffer(string $cle, string $espace, int $fraisSecondes, Closure $calcul, bool $force = false): bool
    {
        try {
            return self::rechaufferOuEchouer($cle, $espace, $fraisSecondes, $calcul, $force);
        } catch (\Throwable $e) {
            Log::warning('chiffre-lent : calcul complet en échec', ['cle' => $cle, 'exception' => $e::class]);
            report($e);

            return false;
        }
    }

    /**
     * Comme `rechauffer`, mais l'échec remonte (commande de réchauffage).
     *
     * @param  Closure(): mixed  $calcul
     */
    public static function rechaufferOuEchouer(string $cle, string $espace, int $fraisSecondes, Closure $calcul, bool $force = false): bool
    {
        $verrou = Cache::lock(self::cleVerrou($cle), self::VERROU_SECONDES);
        if (! $verrou->get()) {
            return false;
        }

        try {
            if (! $force && Cache::has($cle) && self::estFraiche($cle, $fraisSecondes)) {
                return true;
            }

            return self::avecPlace(static fn () => self::ranger(
                $cle,
                self::borner(self::DELAI_COMPLET_MS, static fn (): mixed => WorkspaceContext::run($espace, $calcul)),
            ));
        } finally {
            $verrou->release();
        }
    }

    /**
     * Exécute un calcul lourd s'il reste une place ({@see self::PLACES} en tout). Sinon rend faux tout de suite : attendre
     * tiendrait un processus de plus.
     *
     * @param  Closure(): mixed  $travail
     */
    public static function avecPlace(Closure $travail): bool
    {
        for ($i = 0; $i < self::PLACES; $i++) {
            $place = Cache::lock(self::clePlace($i), self::PLACE_SECONDES);
            if ($place->get()) {
                try {
                    $travail();

                    return true;
                } finally {
                    $place->release();
                }
            }
        }

        return false;
    }

    public static function clePlace(int $i): string
    {
        return 'crm:chiffre-lent:place:' . $i;
    }

    public static function estFraiche(string $cle, int $fraisSecondes): bool
    {
        $cree = self::creeLe($cle);

        return $cree !== null && now()->getTimestamp() - $cree <= $fraisSecondes;
    }

    /** Date du calcul, en temps universel ; `null` si elle n'est pas connue. */
    public static function calculeLe(string $cle): ?string
    {
        $cree = self::creeLe($cle);

        return $cree === null ? null : now()->utc()->setTimestamp($cree)->toIso8601ZuluString();
    }

    /** Range la valeur et sa date, dans la forme de `Cache::flexible` (mêmes clés que les versions antérieures). */
    public static function ranger(string $cle, mixed $valeur): void
    {
        Cache::putMany([$cle => $valeur, self::cleDate($cle) => now()->getTimestamp()], self::PERIME_SECONDES);
    }

    /** Oublie une valeur ET sa date de calcul (sans elle, la fraîcheur serait fausse). */
    public static function oublier(string $cle): void
    {
        Cache::forget($cle);
        Cache::forget(self::cleDate($cle));
    }

    private static function creeLe(string $cle): ?int
    {
        $cree = Cache::get(self::cleDate($cle));

        return is_numeric($cree) ? (int) $cree : null;
    }

    private static function cleDate(string $cle): string
    {
        return 'illuminate:cache:flexible:created:' . $cle;
    }

    /**
     * Pose ce délai SQL pendant le calcul, puis rend le précédent. En ligne de commande il n'y en a AUCUN : celui-ci vaut
     * donc aussi pour le réchauffage du déploiement.
     *
     * @template T
     *
     * @param  Closure(): T  $calcul
     * @return T
     */
    public static function borner(int $delaiMs, Closure $calcul): mixed
    {
        $avant = DelaiRequeteSql::courantMs();
        if ($avant === null) {
            return $calcul();
        }

        DelaiRequeteSql::poser($delaiMs);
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
