<?php

namespace App\Http\Controllers\Api;

use App\Crm\Console\ConsoleAccess;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Models\User;
use App\Socle\Espace\FonctionsEspace;
use App\Socle\Produits\ProduitsEspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * DRAPEAUX D'INTERFACE, lus au RUNTIME.
 *
 * Pourquoi pas une variable `VITE_*` : une variable Vite est figée au BUILD.
 * Or l'image frontend est construite une fois et déployée partout ; activer la
 * console v2 supposerait alors de reconstruire et redéployer le frontend, donc
 * de ne PAS pouvoir revenir en arrière en une minute. Le drapeau vit côté API,
 * il se bascule par une variable d'environnement et un redémarrage — c'est la
 * même poignée que celle qui ouvre les routes, et il n'y en a qu'une.
 *
 * Cette route reste accessible drapeau FERMÉ (elle répond alors
 * `console_v2: false`) : c'est précisément son rôle. La mettre derrière le
 * drapeau qu'elle annonce aurait été circulaire.
 *
 * `universes` dit au frontend ce qu'il a le droit d'AFFICHER, pour qu'une
 * entrée de navigation menant à un 403 n'existe simplement pas — l'étanchéité
 * se lit dans la navigation elle-même (conception §2.2), elle ne se découvre
 * pas au clic.
 */
class FeaturesController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $consoleV2 = filter_var(config('crm.console_v2', false), FILTER_VALIDATE_BOOLEAN);

        $user = $request->user();
        $vivier = false;
        $business = false;
        $apporteurs = false;
        $affaires = null;

        if ($user instanceof User) {
            $vivier = ConsoleAccess::canAccessVivier($user);
            $affaires = ConsoleAccess::businessWorkspaceId($user);
            $business = $affaires !== null;
            // La question même que pose la route : le menu ne propose jamais une liste que ce compte verrait vide faute de droit.
            $apporteurs = ConsoleAccess::espaceLisible($user, ReseauApporteurSynchroController::ESPACE_SLUG) !== null;
        }

        // Droits par produit (contrat `Features.produits`). Même source que la garde `produit-envoi` : ProduitsEspace.
        // CRM : produit d'origine, toujours actif ; Envoi : `workspaces.settings` (fermé par défaut, y compris sans session).
        $espace = $user instanceof User ? $user->current_workspace_id : null;

        // Lectures que l'écran peut demander : fermée ou refusée ⇒ false, et l'écran n'appelle pas une route qui
        // répondrait 403 ou 404. Mêmes portes que `prospection-linkedin/file` et que `GardeOrigines` ; le serveur reste juge.
        $lectures = [
            'linkedin' => (bool) config('prospection_linkedin.active', false)
                && $user instanceof User && $user->can('workspaces.manage'),
            'origines' => (bool) config('origines.lecture_enabled', false)
                && $user instanceof User && $affaires !== null && $user->can('companies.view')
                && ConsoleAccess::isMemberOf($user, $affaires)
                && FonctionsEspace::ouverte($affaires, FonctionsEspace::ORIGINES_LECTURE),
            // MC-07 — « Contacts à valider » : mêmes portes que `ReseauAValiderController::ouvrir()`.
            'a_valider' => $consoleV2 && ReseauEnrichissementIngest::ouverte()
                && $user instanceof User && $affaires !== null && $user->can('companies.view') && ProvenanceTiers::lisiblePar($user),
        ];

        return $this->ok([
            'console_v2' => $consoleV2,
            'produits' => [
                'crm' => 'actif',
                'envoi' => ProduitsEspace::etat(is_string($espace) ? $espace : null, 'envoi'),
            ],
            'universes' => [
                'business' => $consoleV2 && $business,
                'vivier' => $consoleV2 && $vivier,
                'apporteurs' => $consoleV2 && $apporteurs,
            ],
            'lectures' => $lectures,
        ]);
    }
}
