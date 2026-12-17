<?php

namespace App\Crm\Doublons;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * V2-35 — rapprocher les ANCIENS candidats (arrivés avant le 19/09) qui portent la même adresse e-mail.
 *
 * - Empreinte = sha256 de l'adresse en minuscules, sans espaces autour (jamais l'adresse elle-même en sortie).
 * - Dans un groupe de même empreinte, le candidat le plus ancien est la RÉFÉRENCE ; chaque autre est proposé
 *   comme doublon. Le plus ancien doit être arrivé avant la date limite.
 * - Sont écartés : candidats à la corbeille, anonymisés ou opposés (`opt_out`).
 * - JAMAIS de fusion : une proposition `en_attente` est écrite (`proposer`), un humain la confirme ou la refuse.
 *   Confirmer ou refuser ne modifie aucune fiche candidat.
 * - `proposer` est rejouable : une paire déjà proposée (quel que soit son statut) n'est jamais réécrite.
 */
final class RapprochementCandidats
{
    public const DATE_LIMITE = '2026-09-19';

    private const EMPREINTE = "encode(sha256(convert_to(lower(btrim(c.email::text)), 'UTF8')), 'hex')";

    /**
     * @return array{groupes: int, paires: int, creees: int}
     */
    public function proposer(string $workspaceId, bool $appliquer, string $avant = self::DATE_LIMITE): array
    {
        return WorkspaceContext::run($workspaceId, function () use ($workspaceId, $appliquer, $avant): array {
            $paires = $this->paires($workspaceId, $avant);
            $creees = 0;
            if ($appliquer) {
                foreach ($paires as $p) {
                    $creees += DB::affectingStatement(
                        'INSERT INTO candidats_rapprochements (workspace_id, candidat_reference_id, candidat_doublon_id, empreinte_email)
                         VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
                        [$workspaceId, $p->reference_id, $p->doublon_id, $p->empreinte],
                    );
                }
            }

            return [
                'groupes' => count(array_unique(array_map(fn ($p) => $p->empreinte, $paires))),
                'paires' => count($paires),
                'creees' => $creees,
            ];
        });
    }

    /** @return list<object{reference_id: int, doublon_id: int, empreinte: string}> */
    private function paires(string $workspaceId, string $avant): array
    {
        $empreinte = self::EMPREINTE;

        /** @var list<object{reference_id: int, doublon_id: int, empreinte: string}> $paires */
        $paires = DB::select(
            "WITH actifs AS (
                SELECT c.id, c.created_at, {$empreinte} AS empreinte,
                       row_number() OVER (PARTITION BY {$empreinte} ORDER BY c.created_at, c.id) AS rang
                FROM candidates c
                WHERE c.workspace_id = ? AND c.email IS NOT NULL AND btrim(c.email::text) <> ''
                  AND c.deleted_at IS NULL AND c.anonymized_at IS NULL AND c.opt_out = false
            )
            SELECT r.id AS reference_id, d.id AS doublon_id, r.empreinte
            FROM actifs r JOIN actifs d ON d.empreinte = r.empreinte AND d.rang > 1
            WHERE r.rang = 1 AND r.created_at < ?::date
            ORDER BY r.id, d.id",
            [$workspaceId, $avant],
        );

        return $paires;
    }

    /** Confirme une proposition en attente (rien d'autre n'est modifié). Faux si elle n'est plus en attente. */
    public function confirmer(string $workspaceId, int $id, int $parUtilisateur): bool
    {
        return $this->decider($workspaceId, $id, 'confirmee', $parUtilisateur);
    }

    public function refuser(string $workspaceId, int $id, int $parUtilisateur): bool
    {
        return $this->decider($workspaceId, $id, 'refusee', $parUtilisateur);
    }

    private function decider(string $workspaceId, int $id, string $statut, int $par): bool
    {
        return WorkspaceContext::run($workspaceId, fn (): bool => DB::affectingStatement(
            "UPDATE candidats_rapprochements SET statut = ?, decide_par = ?, decide_le = now()
             WHERE workspace_id = ? AND id = ? AND statut = 'en_attente'",
            [$statut, $par, $workspaceId, $id],
        ) === 1);
    }
}
