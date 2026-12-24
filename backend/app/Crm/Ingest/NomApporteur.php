<?php

namespace App\Crm\Ingest;

use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * MC-06 — « Transmis par » : lu dans l'espace « reseau-apporteurs » AU MOMENT de l'affichage, réservé au rôle owner, jamais copié ni journalisé.
 * Même patron que `HistoriqueApporteursController` : contexte de l'espace du réseau (RLS entière), puis retour à l'espace de travail.
 *
 * Le CRM ne garde aucun nom d'apporteur (ADR V2-18) : le libellé est « Apporteur <référence> », ou un libellé neutre si la référence
 * n'est portée par aucune fiche. Une seule référence à la fois : ni liste, ni compte, ni recherche par apporteur.
 */
final class NomApporteur
{
    public const INCONNU = 'apporteur inconnu';

    /** @throws AuthorizationException tout autre rôle que owner, avant toute lecture */
    public function pour(User $lecteur, string $reference): string
    {
        if (! ProvenanceTiers::lisiblePar($lecteur)) {
            throw new AuthorizationException('Lecture réservée au rôle owner.');
        }
        $reseau = DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->whereNull('deleted_at')->value('id');
        $connu = is_string($reseau) && WorkspaceContext::run($reseau, static fn (): bool => DB::table('reseau_apporteurs')
            ->where('workspace_id', $reseau)->where('reference_externe', $reference)->exists());

        return $connu ? 'Apporteur ' . $reference : self::INCONNU;
    }
}
