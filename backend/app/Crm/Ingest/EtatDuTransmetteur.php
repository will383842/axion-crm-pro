<?php

namespace App\Crm\Ingest;

use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * « Transmis par », sur UNE transmission ouverte : l'apporteur est-il connu du CRM, et sous quel état ? De quoi vérifier avant de valider, avec le lien vers
 * sa fiche. Réservé au rôle owner. Ni nom ({@see NomApporteur}) ni référence n'en sort ; rien n'est écrit, compté, filtré ni trié par apporteur (MC-09).
 */
final class EtatDuTransmetteur
{
    /**
     * @return ?array{id: string, statut: string, etape: ?string} statut : en_attente, actif, suspendu, termine ; `null` : inconnu du CRM
     *
     * @throws AuthorizationException tout autre rôle que owner
     */
    public function pour(User $lecteur, string $espace, int $transmission): ?array
    {
        if (! ProvenanceTiers::lisiblePar($lecteur)) {
            throw new AuthorizationException('Lecture réservée au rôle owner.');
        }
        $reference = WorkspaceContext::run($espace, static fn (): mixed => DB::table('reseau_enrichissements')->where('workspace_id', $espace)->where('id', $transmission)->first(['apporteur_ref'])?->apporteur_ref);
        $reseau = EcartsReseauApporteur::espace();
        if (! is_string($reference) || $reseau === null) {
            return null;
        }
        // La référence transmise a pu être remplacée depuis : la fiche courante d'abord, sinon celle qui l'a gardée.
        $fiche = WorkspaceContext::run($reseau, static fn (): mixed => DB::table('reseau_apporteurs')->where('workspace_id', $reseau)
            ->whereRaw('(reference_externe = ? OR ? = ANY(references_precedentes))', [$reference, $reference])
            ->orderByRaw('reference_externe = ? DESC', [$reference])->first(['id', 'statut', 'etape']));

        return $fiche === null ? null : ['id' => (string) $fiche->id, 'statut' => (string) $fiche->statut, 'etape' => $fiche->etape === null ? null : (string) $fiche->etape];
    }
}
