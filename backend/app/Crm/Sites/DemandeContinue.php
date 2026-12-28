<?php

namespace App\Crm\Sites;

use App\Crm\Annuaire\EnrichissementAnnuaire;
use App\Crm\Insee\MiseAJourMensuelle;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LA DEMANDE D'UN PASSAGE CONTINU de la vérification des sites : une ligne par
 * espace dans `curseurs_traitements` (colonne `demande`). À appeler dans le
 * contexte de l'espace.
 *
 * `active` ne passe à faux que par un arrêt demandé, la fin du parcours ou
 * l'abandon après des essais sans avancée : une coupure du conteneur la laisse
 * vraie, et le planificateur reprend. `numero` change à chaque demande : un
 * passage ancien n'écrit jamais dans une demande nouvelle.
 */
final class DemandeContinue
{
    public const TRAITEMENT = VerificationSite::TRAITEMENT . ':continu';

    /** Essais de suite sans un seul paquet validé avant l'abandon. */
    public const ESSAIS_MAX = 3;

    /**
     * Pause avant le seul autre traitement lourd planifié (annuaire officiel,
     * 15:00, heure de Paris), qui prend le même verrou : de `PAUSE_DEBUT` à
     * `PAUSE_FIN`, puis tant qu'il tient le verrou.
     */
    private const PAUSE_DEBUT = '14:50';

    private const PAUSE_FIN = '15:10';

    /** La clé du verrou consultatif de la vérification d'un espace. */
    public static function verrou(string $workspaceId): string
    {
        return 'crm:entreprises:verifier-sites:' . $workspaceId;
    }

    /** @return array<string, mixed>|null */
    public static function lire(string $workspaceId): ?array
    {
        $brut = DB::table('curseurs_traitements')->where('workspace_id', $workspaceId)
            ->where('traitement', self::TRAITEMENT)->value('demande');
        $demande = is_string($brut) ? json_decode($brut, true) : null;

        return is_array($demande) ? $demande : null;
    }

    /**
     * Une demande nouvelle, active, qui remplace la précédente.
     *
     * @param  array<string, int|string|null>  $options
     * @return string son numéro
     */
    public static function enregistrer(string $workspaceId, array $options): string
    {
        $numero = (string) Str::uuid();
        $demande = $options + [
            'numero' => $numero, 'active' => true, 'echecs' => 0, 'vues' => 0,
            'restantes' => 0, 'avancee_le' => null, 'fin' => null,
        ];
        DB::statement(
            'INSERT INTO curseurs_traitements (workspace_id, traitement, dernier_id, mis_a_jour_le, demande)
             VALUES (?, ?, 0, now(), ?::jsonb)
             ON CONFLICT (workspace_id, traitement)
             DO UPDATE SET demande = EXCLUDED.demande, mis_a_jour_le = now()',
            [$workspaceId, self::TRAITEMENT, json_encode($demande, JSON_THROW_ON_ERROR)],
        );

        return $numero;
    }

    /** La demande `$numero` est-elle toujours celle en place, et active ? */
    public static function active(string $workspaceId, string $numero): bool
    {
        $demande = self::lire($workspaceId);

        return $demande !== null && ($demande['active'] ?? false) === true && ($demande['numero'] ?? null) === $numero;
    }

    /**
     * Fusionne `$champs` dans la demande `$numero`.
     *
     * @param  array<string, int|string|bool|null>  $champs
     */
    public static function noter(string $workspaceId, string $numero, array $champs): void
    {
        DB::update(
            "UPDATE curseurs_traitements SET demande = demande || ?::jsonb, mis_a_jour_le = now()
              WHERE workspace_id = ? AND traitement = ? AND demande ->> 'numero' = ?",
            [json_encode($champs, JSON_THROW_ON_ERROR), $workspaceId, self::TRAITEMENT, $numero],
        );
    }

    /**
     * Un paquet validé, dans SA transaction : les fiches vues, la date, et les
     * essais sans avancée remis à zéro. `active` n'est jamais touché ici.
     */
    public static function avancer(string $workspaceId, string $numero, int $fiches): void
    {
        DB::update(
            "UPDATE curseurs_traitements
                SET demande = demande || jsonb_build_object(
                        'vues', COALESCE((demande ->> 'vues')::bigint, 0) + ?::bigint,
                        'restantes', GREATEST(COALESCE((demande ->> 'restantes')::bigint, 0) - ?::bigint, 0),
                        'echecs', 0,
                        'avancee_le', ?::text),
                    mis_a_jour_le = now()
              WHERE workspace_id = ? AND traitement = ? AND demande ->> 'numero' = ?",
            [$fiches, $fiches, Carbon::now(VerificationSite::FUSEAU)->format('Y-m-d H:i'), $workspaceId, self::TRAITEMENT, $numero],
        );
    }

    /** Clôt la demande active (`arrete`, `termine` ou `echecs`). Rend faux s'il n'y en avait pas. */
    public static function clore(string $workspaceId, string $motif): bool
    {
        return DB::update(
            "UPDATE curseurs_traitements SET demande = demande || ?::jsonb, mis_a_jour_le = now()
              WHERE workspace_id = ? AND traitement = ? AND demande ->> 'active' = 'true'",
            [json_encode(['active' => false, 'fin' => $motif], JSON_THROW_ON_ERROR), $workspaceId, self::TRAITEMENT],
        ) > 0;
    }

    public static function abandonner(string $workspaceId): void
    {
        if (self::clore($workspaceId, 'echecs')) {
            Log::critical('[SITES] vérification continue arrêtée après ' . self::ESSAIS_MAX . ' essais sans avancée : voir les lignes précédentes du journal, puis la redemander.');
        }
    }

    /** Faut-il laisser le verrou à l'annuaire officiel, dont le passage est dû ? */
    public static function doitCeder(string $workspaceId, CarbonInterface $instant): bool
    {
        $heure = $instant->copy()->setTimezone(VerificationSite::FUSEAU)->format('H:i');

        return $heure >= self::PAUSE_DEBUT && $heure < self::PAUSE_FIN
            && EnrichissementAnnuaire::estJourPlanifie($instant)
            && ! EnrichissementAnnuaire::moisTermine($workspaceId, $instant)
            && ! MiseAJourMensuelle::repriseEnAttente($workspaceId);
    }

    /**
     * Le verrou de la vérification est-il tenu — par CETTE connexion
     * (`$parMoi`), ou par n'importe laquelle ?
     */
    public static function verrouTenu(string $workspaceId, bool $parMoi = false): bool
    {
        return DB::selectOne(
            "SELECT 1 AS tenu FROM pg_locks
              WHERE locktype = 'advisory' AND granted AND objsubid = 1
                AND ((classid::bigint << 32) | objid::bigint) = hashtext(?)::bigint"
            . ($parMoi ? ' AND pid = pg_backend_pid()' : '') . ' LIMIT 1',
            [self::verrou($workspaceId)],
        ) !== null;
    }
}
