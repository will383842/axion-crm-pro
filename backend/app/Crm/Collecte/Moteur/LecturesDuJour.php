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
 * Compte du jour (UTC) = requêtes des passages du jour + lectures hors passage (compteur de cache, 2 jours).
 */
final class LecturesDuJour
{
    /** Durée du verrou : au-delà du temps maximal d'une lecture (budget du transport : 120 s). */
    public const VERROU_SECONDES = 240;

    /** Le « jour » vient de l'horloge applicative (la même que la clé du compteur de cache), pas de `now()` SQL. */
    public static function faits(string $espace, string $site): int
    {
        $passages = (int) DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site)
            ->where('debut_le', '>=', now('UTC')->startOfDay()->toIso8601String())->sum(DB::raw("COALESCE((compteurs->>'requetes')::int, 0)"));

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
     * @throws LockTimeoutException une lecture est déjà en cours pour ce site
     */
    public static function sous(string $site, Closure $f): mixed
    {
        $verrou = Cache::lock('collecte:site-lecture:' . $site, self::VERROU_SECONDES);
        if (! $verrou->get()) {
            throw new LockTimeoutException;
        }
        try {
            return $f();
        } finally {
            $verrou->release();
        }
    }

    private static function cle(string $site): string
    {
        return 'collecte:lectures-jour:' . $site . ':' . now('UTC')->format('Ymd');
    }
}
