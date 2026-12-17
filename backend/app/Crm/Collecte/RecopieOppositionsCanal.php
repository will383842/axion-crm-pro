<?php

namespace App\Crm\Collecte;

use Illuminate\Support\Facades\DB;

/**
 * V2-47 — au rattachement d'un doublon à une fiche survivante, les oppositions PAR CANAL du doublon sont recopiées sur la survivante
 * (sinon un canal fermé se rouvrirait par la fusion). Service réutilisable : à appeler par tout code qui rattache/fusionne
 * (ex. ProspectsApporteursController, PR #881) AVANT de supprimer ou de masquer le doublon.
 *
 * Ajout seul : rien n'est retiré du doublon ; une opposition déjà présente sur la survivante est laissée telle quelle (idempotent).
 * Le déclencheur de base recalcule `canaux_disponibles` de la survivante. Si le doublon est opposé (`oppose_le`), la survivante
 * doit l'être aussi (garde V2-01) : ce service ne pose pas `oppose_le`, il retourne seulement ce qu'il a copié.
 */
final class RecopieOppositionsCanal
{
    /** @return int nombre d'oppositions de canal ajoutées sur la survivante */
    public function recopier(string $workspaceId, string $doublonId, string $survivantId): int
    {
        if ($doublonId === $survivantId) {
            return 0;
        }

        return DB::affectingStatement(
            'INSERT INTO commerciaux_collectes_oppositions_canaux (workspace_id, commercial_id, canal, source)
             SELECT o.workspace_id, ?::uuid, o.canal, ?
             FROM commerciaux_collectes_oppositions_canaux o
             WHERE o.workspace_id = ?::uuid AND o.commercial_id = ?::uuid
               AND EXISTS (SELECT 1 FROM commerciaux_collectes s WHERE s.workspace_id = o.workspace_id AND s.id = ?::uuid)
             ON CONFLICT (commercial_id, canal) DO NOTHING',
            [$survivantId, 'rattachement_doublon', $workspaceId, $doublonId, $survivantId],
        );
    }
}
