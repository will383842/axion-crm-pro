<?php

namespace App\Http\Controllers\Api;

use App\Crm\Campagnes\GardeApporteurs;
use App\Crm\Rgpd\ApporteursDuDemandeur;
use App\Envoi\Sante\VueSante;
use App\Support\TracePanne;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Écran « Santé des envois » : forme du contrat `openapi/envoi/pilotage.yaml`, espace courant seulement. Lecture seule. */
class EnvoiSanteController extends ApiController
{
    public function index(VueSante $vue): JsonResponse
    {
        $espace = (string) WorkspaceContext::current();

        // Un autre espace que le principal ou celui du réseau n'apprend rien des apporteurs.
        return response()->json($vue->pour($espace, now()->toDateTimeImmutable()) + $this->nonProteges($espace));
    }

    /**
     * Un comptage en panne ne ferme pas la page (la suspension, elle, ne dépend pas de ce nombre), mais il est dit : un nombre nul seul signifie
     * « cet espace n'a pas à le savoir ».
     *
     * @return array{apporteurs_non_proteges: ?int, apporteurs_comptage_en_panne?: true}
     */
    private function nonProteges(string $espace): array
    {
        try {
            return ['apporteurs_non_proteges' => ApporteursDuDemandeur::lisibleDepuis($espace) ? GardeApporteurs::nonProteges() : null];
        } catch (Throwable $e) {
            Log::error('envoi.sante.comptage_en_panne', TracePanne::de($e));

            return ['apporteurs_non_proteges' => null, 'apporteurs_comptage_en_panne' => true];
        }
    }

    /**
     * Test du matin : fermé au palier 0 (D4). Aucun message ne part, rien n'est écrit, aucune lecture :
     * `ServeurEnvoi` n'est jamais résolu. Le stop gagne : ni envoi, ni levée de pause ou de frein.
     */
    public function test(): JsonResponse
    {
        return response()->json(['error' => 'envoi_ferme_palier_0', 'message' => 'Les envois sont fermés pour le moment : le test du matin ne part pas et rien n’a changé.'], 409);
    }
}
