<?php

namespace App\Crm\Ingest;

use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * MC-06 — l'humain refuse une transmission (seule issue possible pour un média). Aucune fiche n'est lue ni touchée ; la ligne reste, avec qui et
 * quand. Mêmes verrous que la validation : un clic « Valider » et un clic « Refuser » simultanés se suivent, le second est refusé.
 */
final class RefuserEnrichissement
{
    /** @throws EnrichissementRefuse */
    public function refuser(string $espace, int $id, string $par): void
    {
        if (! ReseauEnrichissementIngest::ouverte()) {
            throw new EnrichissementRefuse(EnrichissementRefuse::FERME);
        }
        WorkspaceContext::run($espace, fn () => DB::transaction(function () use ($espace, $id, $par): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['reseau_enrichissements:' . $espace]);
            $statut = DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)->lockForUpdate()->value('statut');
            if (! in_array($statut, ['a_valider', 'a_arbitrer'], true)) {
                throw new EnrichissementRefuse($statut === null ? EnrichissementRefuse::INTROUVABLE : EnrichissementRefuse::DEJA_DECIDEE);
            }
            DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $id)
                ->update(['statut' => 'refusee', 'decidee_par' => $par, 'decidee_le' => now(), 'updated_at' => now()]);
        }));
    }
}
