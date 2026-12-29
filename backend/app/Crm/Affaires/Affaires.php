<?php

namespace App\Crm\Affaires;

use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * « AFFAIRES » (lot G2-D, cahier G1-G2 § 11) : lecture et écriture des affaires (`deals`) de l'espace business.
 *
 * Les 7 étapes de l'écran vivent dans `deals.etape` (migration G2-C) ; `deals.status` est recalculé dans la même
 * requête. On ne SUPPRIME JAMAIS une affaire (ni requête de suppression ici, ni route : test de source). Les
 * étapes par espace (`pipeline_stages`) ne sont pas utilisées, et l'historique `deal_history` n'est jamais écrit :
 * le journal est une ligne `activities` de nature `stage_changed`.
 *
 * Le filtre `workspace_id` reste explicite dans chaque requête (le propriétaire, superutilisateur en test,
 * ignore la RLS) ; l'appelant pose aussi le `WorkspaceContext`.
 */
final class Affaires
{
    public const FUSEAU = 'Europe/Paris';

    public const LIMITE = 500;

    public const ETAPES = ['a_contacter', 'contacte', 'repondu', 'rendez_vous', 'devis', 'gagne', 'perdu'];

    private const STATUT_PAR_ETAPE = ['gagne' => 'won', 'perdu' => 'lost'];

    private const SELECTION = "d.id, d.titre, c.denomination, d.company_id, d.value_eur, d.etape, d.probability, d.raison_perte,
        (d.expected_close AT TIME ZONE 'Europe/Paris')::date::text AS signature";

    public static function aujourdhui(CarbonImmutable $maintenant): string
    {
        return $maintenant->setTimezone(self::FUSEAU)->format('Y-m-d');
    }

    /** @return list<array<string,mixed>> */
    public static function liste(string $workspaceId): array
    {
        $lignes = DB::select(
            'SELECT ' . self::SELECTION . '
             FROM deals d JOIN companies c ON c.id = d.company_id AND c.workspace_id = d.workspace_id
             WHERE d.workspace_id = :ws AND c.deleted_at IS NULL
             ORDER BY d.created_at DESC, d.id DESC
             LIMIT ' . self::LIMITE,
            ['ws' => $workspaceId],
        );

        $rdv = self::rendezVous($workspaceId, array_map(static fn (\stdClass $l): int => (int) $l->company_id, array_values($lignes)));

        $gains = self::gains($workspaceId, array_values($lignes));

        return array_map(static fn (\stdClass $l): array => self::projeter($l, $gains[(int) $l->id] ?? null) + ['rendez_vous' => $rdv[(int) $l->company_id] ?? null], array_values($lignes));
    }

    /**
     * Le jour (à Paris) du dernier passage à « gagné » de chaque affaire ACTUELLEMENT gagnée, lu au journal
     * en une seule requête. Une affaire gagnée sans ligne au journal garde la date de signature prévue.
     *
     * @param  list<\stdClass>  $affaires
     * @return array<int,string>
     */
    private static function gains(string $workspaceId, array $affaires): array
    {
        $ids = [];
        $sortie = [];
        foreach ($affaires as $a) {
            if ($a->etape === 'gagne') {
                $ids[] = (int) $a->id;
                if ($a->signature !== null) {
                    $sortie[(int) $a->id] = (string) $a->signature;
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $lignes = DB::select(
            "SELECT subject_id, ((max(occurred_at)::timestamptz AT TIME ZONE 'Europe/Paris')::date)::text AS jour
             FROM activities
             WHERE workspace_id = ? AND subject_type = 'deal' AND kind = 'stage_changed' AND payload->>'vers' = 'gagne'
               AND subject_id IN ($in)
             GROUP BY subject_id",
            [$workspaceId, ...$ids],
        );
        foreach ($lignes as $l) {
            $sortie[(int) $l->subject_id] = (string) $l->jour;
        }

        return $sortie;
    }

    /**
     * V4-22 : le rendez-vous Calendly le plus récemment réservé de chaque entreprise (lecture seule de `activities`).
     * `date` = date de DÉBUT lue dans `payload` (dateDebut, date_debut ou start_time), sinon null : `occurred_at`
     * peut n'être que la date de réservation, on ne la présente donc pas comme celle du rendez-vous.
     * `reserve_le` = date de réservation (`occurred_at`).
     * `annule` = une annulation portant le MÊME `subject_ref` que la réservation retenue (pas l'ordre des dates :
     * un rendez-vous reporté en B ne rend pas B annulé).
     *
     * @param  list<int>  $entreprises
     * @return array<int,array{date:?string,reserve_le:string,annule:bool}>
     */
    private static function rendezVous(string $workspaceId, array $entreprises): array
    {
        if ($entreprises === []) {
            return [];
        }
        $entreprises = array_values(array_unique($entreprises));
        $in = implode(',', array_fill(0, count($entreprises), '?'));
        $lignes = DB::select(
            "SELECT subject_id, kind, payload->>'subject_ref' AS ref,
                    ((occurred_at::timestamptz AT TIME ZONE 'Europe/Paris')::date)::text AS jour,
                    left(COALESCE(payload->>'dateDebut', payload->>'date_debut', payload->>'start_time'), 10) AS debut
             FROM activities
             WHERE workspace_id = ? AND subject_type = 'company' AND kind IN ('calendly_booked', 'calendly_canceled')
               AND subject_id IN ($in)
             ORDER BY occurred_at ASC, id ASC",
            [$workspaceId, ...$entreprises],
        );
        $sortie = [];
        $annulees = [];
        foreach ($lignes as $l) {
            $id = (int) $l->subject_id;
            if ($l->kind === 'calendly_booked') {
                $debut = is_string($l->debut) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $l->debut) === 1 ? $l->debut : null;
                $sortie[$id] = ['date' => $debut, 'reserve_le' => (string) $l->jour, 'annule' => false, 'ref' => $l->ref];
            } elseif (is_string($l->ref) && $l->ref !== '') {
                $annulees[$id][$l->ref] = true;
            }
        }
        foreach ($sortie as $id => $rdv) {
            $sortie[$id]['annule'] = is_string($rdv['ref']) && isset($annulees[$id][$rdv['ref']]);
            unset($sortie[$id]['ref']);
        }

        return $sortie;
    }

    /**
     * Crée une affaire ouverte à l'étape initiale. Null = entreprise introuvable ou en corbeille (404).
     *
     * @return array<string,mixed>|null
     */
    public static function creer(string $workspaceId, int $entrepriseId, ?string $titre, ?float $montant, ?int $chance, ?string $signaturePrevue): ?array
    {
        $existe = DB::selectOne(
            'SELECT id FROM companies WHERE workspace_id = :ws AND id = :id AND deleted_at IS NULL',
            ['ws' => $workspaceId, 'id' => $entrepriseId],
        );
        if ($existe === null) {
            return null;
        }

        $id = (int) DB::table('deals')->insertGetId([
            'workspace_id' => $workspaceId,
            'company_id' => $entrepriseId,
            'titre' => $titre,
            'value_eur' => $montant,
            'probability' => $chance,
            'expected_close' => self::echeance($signaturePrevue),
            'etape' => 'a_contacter',
            'status' => 'open',
        ]);

        return self::une($workspaceId, $id);
    }

    /** Midi à Paris : hors de tout bord de date. */
    private static function echeance(?string $jour): ?string
    {
        return $jour === null ? null : CarbonImmutable::parse($jour . ' 12:00', self::FUSEAU)->utc()->format('Y-m-d H:i:sP');
    }

    /**
     * Corrige le montant, la chance ou la date de signature : seules les clés présentes changent, jamais l'étape. Null = introuvable
     * (autre espace, entreprise en corbeille) ; `false` = quelqu'un a changé ces champs depuis la lecture (`$version`), rien n'est écrit.
     *
     * @param  array{montant?: ?float, chance?: ?int, signature_prevue?: ?string}  $champs
     * @return array<string,mixed>|false|null
     */
    public static function modifier(string $workspaceId, string $userId, int $id, array $champs, ?string $version): array|false|null
    {
        return DB::transaction(function () use ($workspaceId, $userId, $id, $champs, $version): array|false|null {
            $ligne = DB::selectOne(
                'SELECT ' . self::SELECTION . '
                 FROM deals d JOIN companies c ON c.id = d.company_id AND c.workspace_id = d.workspace_id
                 WHERE d.workspace_id = :ws AND d.id = :id AND c.deleted_at IS NULL FOR UPDATE OF d',
                ['ws' => $workspaceId, 'id' => $id],
            );
            if ($ligne === null) {
                return null;
            }
            if ($version !== null && ! hash_equals(self::version($ligne), $version)) {
                return false;
            }

            $colonnes = [];
            if (array_key_exists('montant', $champs)) {
                $colonnes['value_eur'] = $champs['montant'];
            }
            if (array_key_exists('chance', $champs)) {
                $colonnes['probability'] = $champs['chance'];
            }
            if (array_key_exists('signature_prevue', $champs)) {
                $colonnes['expected_close'] = self::echeance($champs['signature_prevue']);
            }
            DB::table('deals')->where('workspace_id', $workspaceId)->where('id', $id)->update($colonnes);
            AuditLogger::log('affaire.modifiee', [
                'workspace_id' => $workspaceId, 'actor_user_id' => $userId,
                'resource_type' => 'deal', 'resource_id' => (string) $id, 'champs' => array_keys($champs),
            ]);

            return self::une($workspaceId, $id);
        });
    }

    /** Ce que la fenêtre de modification écrit, et rien d'autre : déplacer l'affaire ne périme pas une saisie en cours. */
    private static function version(\stdClass $l): string
    {
        return substr(hash('sha256', json_encode([$l->id, $l->value_eur, $l->probability, $l->signature], JSON_THROW_ON_ERROR)), 0, 32);
    }

    /**
     * Change l'étape, recalcule `status`, journalise. Null = introuvable (autre espace, entreprise en corbeille).
     *
     * @return array<string,mixed>|false|null faux : elle n’est plus à l’étape attendue
     */
    public static function deplacer(string $workspaceId, string $userId, int $id, string $etape, ?string $raison, CarbonImmutable $maintenant, ?string $attendue = null): array|false|null
    {
        return DB::transaction(function () use ($workspaceId, $userId, $id, $etape, $raison, $maintenant, $attendue): array|false|null {
            $ligne = DB::selectOne(
                'SELECT d.id, d.etape FROM deals d JOIN companies c ON c.id = d.company_id AND c.workspace_id = d.workspace_id
                 WHERE d.workspace_id = :ws AND d.id = :id AND c.deleted_at IS NULL FOR UPDATE OF d',
                ['ws' => $workspaceId, 'id' => $id],
            );
            if ($ligne === null) {
                return null;
            }
            if ($attendue !== null && $ligne->etape !== $attendue) {
                return false;
            }

            $status = self::STATUT_PAR_ETAPE[$etape] ?? 'open';
            DB::table('deals')->where('workspace_id', $workspaceId)->where('id', $id)->update([
                'etape' => $etape,
                'status' => $status,
                'raison_perte' => $etape === 'perdu' ? $raison : null,
            ]);

            if ($ligne->etape !== $etape) {
                DB::table('activities')->insert([
                    'workspace_id' => $workspaceId,
                    'user_id' => $userId,
                    'type' => 'stage_changed',
                    'kind' => 'stage_changed',
                    'occurred_at' => $maintenant->utc()->format('Y-m-d H:i:sP'),
                    'subject_type' => 'deal',
                    'subject_id' => $id,
                    'deal_id' => $id,
                    'title' => 'Étape : ' . $ligne->etape . ' → ' . $etape,
                    'payload' => json_encode(['de' => $ligne->etape, 'vers' => $etape], JSON_THROW_ON_ERROR),
                    'created_at' => $maintenant->utc()->format('Y-m-d H:i:sP'),
                ]);
            }

            return self::une($workspaceId, $id);
        });
    }

    /** @return array<string,mixed>|null */
    private static function une(string $workspaceId, int $id): ?array
    {
        $ligne = DB::selectOne(
            'SELECT ' . self::SELECTION . '
             FROM deals d JOIN companies c ON c.id = d.company_id AND c.workspace_id = d.workspace_id
             WHERE d.workspace_id = :ws AND d.id = :id',
            ['ws' => $workspaceId, 'id' => $id],
        );

        return $ligne === null ? null : self::projeter($ligne, self::gains($workspaceId, [$ligne])[$id] ?? null);
    }

    /** @return array<string,mixed> */
    private static function projeter(\stdClass $l, ?string $gagneeLe): array
    {
        return [
            'id' => (string) $l->id,
            'titre' => $l->titre,
            'entreprise' => (string) $l->denomination,
            'entreprise_id' => (int) $l->company_id,
            'montant' => $l->value_eur === null ? null : (float) $l->value_eur,
            'etape' => (string) $l->etape,
            'chance' => (int) ($l->probability ?? 0),
            'signature_prevue' => $l->signature,
            'gagnee_le' => $gagneeLe,
            'raison_perte' => $l->raison_perte,
            'version' => self::version($l),
        ];
    }
}
