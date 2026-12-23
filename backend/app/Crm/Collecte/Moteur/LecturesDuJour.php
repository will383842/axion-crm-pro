<?php

namespace App\Crm\Collecte\Moteur;

use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\Lock as VerrouCache;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lectures d'UN site hors passage (analyse, page d'exemple de la création assistée) : le compte du jour est donné à
 * `Rythme` (plafond_jour respecté) et une seule lecture à la fois par site (verrou).
 *
 * Compte du jour (jour de Paris, comme la clé du passage planifié et les plages des sites) = requêtes des passages du jour + lectures hors passage (compteur de cache, 2 jours).
 *
 * Verrou d'un passage : court, et repoussé juste avant CHAQUE requête. Un passage long garde donc le site pour lui ; un processus tué ne
 * donne plus signe de vie, le site redevient libre au plus `VERROU_SECONDES` plus tard. Verrou perdu : la requête n'est pas faite.
 * Chaque requête d'un passage est notée AVANT de partir, au jour où elle est faite (`compteurs.jour_AAAAMMJJ`) : le plafond du jour la voit
 * tout de suite, et la garde après un arrêt brutal ou une reprise le lendemain.
 */
final class LecturesDuJour
{
    /** Durée du verrou : au-delà de l'attente (120 s au plus) et de la durée d'une requête, ou d'une lecture hors passage (budget du transport : 180 s). */
    public const VERROU_SECONDES = 240;

    /** Fuseau du « jour » de la collecte : plafond du jour, clé du passage planifié, plages horaires (défaut de `Rythme`). */
    public const FUSEAU = 'Europe/Paris';

    /** Motif d'arrêt d'un passage dont le verrou a expiré ou a été pris par un autre. */
    public const VERROU_PERDU = 'verrou_perdu';

    /** Compteurs par jour d'un passage : `jour_20261216` => requêtes faites ce jour-là. */
    private const PREFIXE_JOUR = 'jour_';

    /** @var array<string, Lock> site => verrou tenu par CE processus */
    private static array $tenus = [];

    /** Le « jour » vient de l'horloge applicative (la même que la clé du compteur de cache), pas de `now()` SQL. */
    public static function faits(string $espace, string $site): int
    {
        $passages = (int) DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $site)
            ->selectRaw('COALESCE(SUM(' . self::sqlDuJour() . '), 0) AS n', self::valeursDuJour())->value('n');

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
     * @param  Closure(Closure(): ?string): T  $f  reçoit le contrôle à appeler avant chaque requête d'un passage : repousse le verrou, note la
     *                                             requête, et rend `VERROU_PERDU` si elle ne doit pas partir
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
        if ($verrou instanceof Lock) {
            self::$tenus[$site] = $verrou;
        }
        if ($passage !== null) {
            Cache::put(self::cleTenant($site), self::jeton($passage, $verrou), self::VERROU_SECONDES);
        }
        try {
            return $f(static function () use ($site, $passage): ?string {
                if (! self::prolonger($site, $passage)) {
                    return self::VERROU_PERDU;
                }
                $passage !== null && self::noter($site, $passage);

                return null;
            });
        } finally {
            self::oublierJeton($site, $verrou);
            unset(self::$tenus[$site]);
            $verrou->release();
        }
    }

    /** Repousse la fin du verrou tenu par ce processus ; faux s'il a expiré ou s'il est à un autre (il n'est alors jamais repris). */
    public static function prolonger(string $site, ?string $passage = null): bool
    {
        if (! isset(self::$tenus[$site]) || ! self::$tenus[$site]->refresh(self::VERROU_SECONDES)) {
            return false;
        }
        $passage !== null && Cache::put(self::cleTenant($site), self::jeton($passage, self::$tenus[$site]), self::VERROU_SECONDES);

        return true;
    }

    /**
     * Arrêt brutal (`failed()`, appelé dans le processus que la file va tuer) : rend le verrou que CE processus tenait, jamais celui d'un autre.
     * Vrai si ce processus croyait tenir le verrou et l'avait PERDU : un autre job a pu reprendre le même passage (voir `tenuPar`).
     */
    public static function liberer(string $site): bool
    {
        $verrou = self::$tenus[$site] ?? null;
        unset(self::$tenus[$site]);
        if ($verrou === null) {
            return false;
        }
        self::oublierJeton($site, $verrou);

        return ! $verrou->release();
    }

    /** Le jeton dit QUEL passage est lu et par QUEL verrou : le même passage peut être repris par un autre job. */
    private static function jeton(string $passage, VerrouCache $verrou): string
    {
        return $passage . '|' . $verrou->owner();
    }

    /** Efface le jeton posé avec ce verrou, jamais celui d'un autre job, même s'il lit le même passage. */
    private static function oublierJeton(string $site, VerrouCache $verrou): void
    {
        if (Str::endsWith((string) Cache::get(self::cleTenant($site)), '|' . $verrou->owner())) {
            Cache::forget(self::cleTenant($site));
        }
    }

    /** Une requête de plus pour ce passage, au compte d'aujourd'hui. `requetes` avance aussi : un passage tué garde un total juste. */
    private static function noter(string $site, string $passage): void
    {
        DB::update('UPDATE collecte_passages SET compteurs = compteurs || jsonb_build_object(?::text, ' . self::sqlDuJour() . " + 1, 'requetes', COALESCE((compteurs->>'requetes')::int, 0) + 1)
            WHERE id = ? AND site_id = ?", [self::cleJour(), ...self::valeursDuJour(), $passage, $site]);
    }

    /** Requêtes d'un passage faites aujourd'hui ; sans compte par jour (essai, passage d'avant ce compte) : son total, s'il a commencé aujourd'hui. */
    private static function sqlDuJour(): string
    {
        return "COALESCE((compteurs->>?::text)::int, CASE WHEN debut_le >= ?::timestamptz THEN (compteurs->>'requetes')::int END, 0)";
    }

    /** @return list<string> */
    private static function valeursDuJour(): array
    {
        return [self::cleJour(), now(self::FUSEAU)->startOfDay()->toIso8601String()];
    }

    private static function cleJour(): string
    {
        return self::PREFIXE_JOUR . now(self::FUSEAU)->format('Ymd');
    }

    /** Vrai si le verrou du site est tenu par une lecture de CE passage (et non par une analyse ou un autre passage). */
    public static function tenuPar(string $site, string $passage): bool
    {
        return Str::before((string) Cache::get(self::cleTenant($site)), '|') === $passage;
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
