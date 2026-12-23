<?php

namespace App\Crm\Collecte\Moteur;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lectures d'UN site hors passage (analyse, page d'exemple de la création assistée) : le compte du jour est donné à
 * `Rythme` (plafond_jour respecté) et une seule lecture à la fois par site (verrou).
 *
 * Compte du jour (jour de Paris, comme la clé du passage planifié et les plages des sites) = requêtes des passages du jour + lectures hors passage (compteur de cache, 2 jours).
 */
final class LecturesDuJour
{
    /** Durée du verrou : au-delà du temps maximal d'une lecture (budget du transport : 120 s). */
    public const VERROU_SECONDES = 240;

    /** Fuseau du « jour » de la collecte : plafond du jour, clé du passage planifié, plages horaires (défaut de `Rythme`). */
    public const FUSEAU = 'Europe/Paris';

    /** Le « jour » vient de l'horloge applicative (la même que la clé du compteur de cache), pas de `now()` SQL. */
    public static function faits(string $espace, string $site): int
    {
        $passages = (int) DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site)
            ->where('debut_le', '>=', now(self::FUSEAU)->startOfDay()->toIso8601String())->sum(DB::raw("COALESCE((compteurs->>'requetes')::int, 0)"));

        return $passages + (int) Cache::get(self::cle($site), 0);
    }

    public static function compter(string $site, int $requetes): void
    {
        if ($requetes > 0) {
            Cache::add(self::cle($site), 0, 2 * 86400);
            Cache::increment(self::cle($site), $requetes);
        }
    }

    /**
     * Exécute `$f` sous le verrou du site, sans attendre.
     *
     * @template T
     *
     * @param  Closure(): T  $f
     * @return T
     *
     * `$passage` : le passage qui lit, noté tant que le verrou est tenu (l'analyse et la création assistée n'en notent aucun).
     *
     * @throws LockTimeoutException une lecture est déjà en cours pour ce site
     */
    public static function sous(string $site, Closure $f, ?string $passage = null): mixed
    {
        $verrou = Cache::lock('collecte:site-lecture:' . $site, self::VERROU_SECONDES);
        if (! $verrou->get()) {
            throw new LockTimeoutException;
        }
        if ($passage !== null) {
            Cache::put(self::cleTenant($site), $passage, self::VERROU_SECONDES);
        }
        try {
            return $f();
        } finally {
            if ($passage !== null && self::tenuPar($site, $passage)) { // verrou expiré puis repris : ne pas effacer le jeton d'un autre
                Cache::forget(self::cleTenant($site));
            }
            $verrou->release();
        }
    }

    /** Vrai si le verrou du site est tenu par une lecture de CE passage (et non par une analyse ou un autre passage). */
    public static function tenuPar(string $site, string $passage): bool
    {
        return Cache::get(self::cleTenant($site)) === $passage;
    }

    private static function cleTenant(string $site): string
    {
        return 'collecte:site-lecture-passage:' . $site;
    }

    private static function cle(string $site): string
    {
        return 'collecte:lectures-jour:' . $site . ':' . now(self::FUSEAU)->format('Ymd');
    }
}
