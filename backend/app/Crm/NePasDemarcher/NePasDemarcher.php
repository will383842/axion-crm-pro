<?php

namespace App\Crm\NePasDemarcher;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * V2-38 / V2-39 — LES ENTREPRISES À NE PAS DÉMARCHER.
 *
 * Liste reçue par le canal signé `/internal/ne-pas-demarcher` : SIREN ou SIRET, date de fin facultative, JAMAIS de motif.
 * Ajout seul : une levée ou une prolongation est une nouvelle ligne, la plus récente d'un même (SIREN, SIRET) fait foi.
 *
 * HYPOTHÈSE (à confirmer) : une fiche du CRM est une entreprise (un SIREN) ; une entrée avec SIRET exclut donc toute la fiche de
 * ce SIREN, par prudence (on ne sait pas de quel établissement vient l'adresse). La date de fin est INCLUSE.
 */
final class NePasDemarcher
{
    /**
     * Écrit les déclarations reçues, DANS l'espace donné. Rejeu = aucune ligne de plus.
     *
     * @param  list<array{siren: string, siret: ?string, fin_le: ?string}>  $lignes  déjà validées
     * @return array{recues: int, ajoutees: int}
     */
    public static function recevoir(string $workspaceId, array $lignes): array
    {
        return WorkspaceContext::run($workspaceId, static function () use ($workspaceId, $lignes): array {
            $ajoutees = 0;
            foreach ($lignes as $l) {
                $ajoutees += DB::affectingStatement(
                    'INSERT INTO entreprises_ne_pas_demarcher (workspace_id, siren, siret, fin_le, empreinte) VALUES (?, ?, ?, ?, ?) ON CONFLICT (workspace_id, empreinte) DO NOTHING',
                    [$workspaceId, $l['siren'], $l['siret'], $l['fin_le'], self::empreinte($l['siren'], $l['siret'], $l['fin_le'])],
                );
            }

            return ['recues' => count($lignes), 'ajoutees' => $ajoutees];
        });
    }

    public static function empreinte(string $siren, ?string $siret, ?string $finLe): string
    {
        return hash('sha256', $siren . '|' . ($siret ?? '') . '|' . ($finLe ?? ''));
    }

    /**
     * Parmi ces SIREN, ceux à ne pas démarcher AUJOURD'HUI. À appeler dans le contexte d'espace de l'appelant (sous la RLS, une
     * lecture hors contexte ne verrait rien : la garde doit fermer, pas ouvrir — l'appelant laisse remonter l'exception).
     *
     * @param  list<string>  $sirens
     * @return array<string, true> siren => true
     */
    public static function exclues(string $workspaceId, array $sirens, ?string $aujourdhui = null): array
    {
        $sirens = array_values(array_unique(array_filter($sirens, static fn (string $s): bool => preg_match('/^[0-9]{9}$/', trim($s)) === 1)));
        if ($sirens === []) {
            return [];
        }
        $jour = $aujourdhui ?? gmdate('Y-m-d');
        $liste = '{' . implode(',', array_map('trim', $sirens)) . '}';
        $sortie = [];
        foreach (DB::select(
            "SELECT DISTINCT siren FROM (
                SELECT DISTINCT ON (siren, COALESCE(siret, '')) siren, fin_le
                  FROM entreprises_ne_pas_demarcher
                 WHERE workspace_id = ? AND siren = ANY(?::text[])
                 ORDER BY siren, COALESCE(siret, ''), recu_le DESC, id DESC
             ) d WHERE fin_le IS NULL OR fin_le >= ?::date",
            [$workspaceId, $liste, $jour],
        ) as $r) {
            $sortie[trim((string) $r->siren)] = true;
        }

        return $sortie;
    }
}
