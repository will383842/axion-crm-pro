<?php

namespace App\Crm\Ingest;

use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Contrôle commun aux réceptions qui viennent d'un apporteur (déclaration, complément, contact transmis) : il est connu du CRM et `actif`.
 *
 * À appeler AVANT `IdempotencePartners` : le refus n'est alors jamais mémorisé, et la même clé repasse une fois l'apporteur actif.
 * Jamais sur un geste de retrait (démenti, opposition, effacement) : ceux-là sont acceptés quel que soit l'apporteur.
 */
final class ApporteurActif
{
    public function __construct(private readonly EcartsReseauApporteur $ecarts) {}

    /**
     * @param  string  $reseau  l'espace des apporteurs
     * @return JsonResponse|null le refus à rendre (422 `apporteur_inconnu`, avec l'écart noté, ou `apporteur_inactif`) ; null : il est actif
     */
    public function refus(string $reseau, string $reference): ?JsonResponse
    {
        $statut = WorkspaceContext::run($reseau, fn () => DB::table('reseau_apporteurs')
            ->where('workspace_id', $reseau)->where('reference_externe', $reference)->value('statut'));
        if ($statut === null) {
            $this->ecarts->noter($reseau, EcartsReseauApporteur::FICHE_INTROUVABLE, $reference, 'reference');

            return response()->json(['erreur' => 'apporteur_inconnu'], 422);
        }

        // Terminé, suspendu, en attente : refus, rien n'est écrit.
        return $statut === 'actif' ? null : response()->json(['erreur' => 'apporteur_inactif'], 422);
    }
}
