<?php

namespace App\Http\Controllers\Api\Compte;

use App\Crm\SuiviBoites\DemandeReleve;
use App\Crm\SuiviBoites\DepotSuiviBoites;
use App\Crm\SuiviBoites\HotesSuivis;
use App\Crm\SuiviBoites\SuiviBoites;
use App\Http\Controllers\Api\ApiController;
use App\Support\AuditLogger;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * EM-16 — « Ma boîte e-mail » : chacun branche, voit et débranche SA boîte. Aucun paramètre ne désigne un autre compte. Le mot de passe entre et ne
 * ressort jamais (le journal d'audit masque `mot_de_passe` et `adresse`).
 */
class BoiteRelieeController extends ApiController
{
    public function __construct(private readonly DepotSuiviBoites $depot) {}

    public function lire(Request $request): JsonResponse
    {
        return $this->ok(['data' => $this->etat($request)]);
    }

    public function brancher(Request $request): JsonResponse
    {
        if (! SuiviBoites::ouvert()) {
            return $this->fermee();
        }
        $v = $request->validate([
            'hote' => ['required', 'string', Rule::in(array_keys(HotesSuivis::LISTE))],
            'adresse' => ['required', 'string', 'max:254', 'email:rfc'],
            'mot_de_passe' => ['required', 'string', 'max:512', 'not_regex:/[\x00-\x1F\x7F]/'],
            'avec_texte' => ['required', 'boolean'],
        ]);
        // Google affiche son mot de passe d'application par groupes de quatre lettres.
        $motDePasse = HotesSuivis::LISTE[$v['hote']] === 'gmail' ? str_replace(' ', '', (string) $v['mot_de_passe']) : (string) $v['mot_de_passe'];
        try {
            $id = $this->depot->brancher($this->espace(), $this->moi($request), (string) $v['hote'], (string) $v['adresse'], $motDePasse, (bool) $v['avec_texte']);
        } catch (\Throwable $e) {
            // Message fixe : celui d'origine pourrait citer des valeurs liées.
            throw new \RuntimeException('Échec du branchement de la boîte (' . $e::class . ').');
        }
        if ($id === null) {
            return response()->json(['error' => 'deja_branchee', 'message' => 'Une autre boîte est déjà branchée. Débranchez-la d’abord.'], 409);
        }
        $this->tracer($request, 'compte.boite_reliee.branchee', $id);
        $this->demander($request, $id);

        return $this->ok(['data' => $this->etat($request)]);
    }

    /** « Lire maintenant » ou « Réessayer ». Un mot de passe refusé se saisit de nouveau : il ne se réessaie pas. */
    public function relever(Request $request): JsonResponse
    {
        $boite = $this->depot->lire($this->espace(), $this->moi($request));
        if (! SuiviBoites::ouvert()) {
            return $this->fermee();
        }
        if ($boite === null) {
            return response()->json(['error' => 'introuvable', 'message' => 'Aucune boîte branchée.'], 404);
        }
        if ($boite->etat === 'mot_de_passe_refuse') {
            return response()->json(['error' => 'mot_de_passe_refuse', 'message' => 'Le mot de passe a été refusé : saisissez-le de nouveau.'], 409);
        }
        $this->demander($request, (string) $boite->id);

        return $this->ok(['data' => $this->etat($request)]);
    }

    /** Toujours permis, même fonction éteinte : on peut retirer son accès à tout moment. */
    public function debrancher(Request $request): JsonResponse
    {
        $boite = $this->depot->lire($this->espace(), $this->moi($request));
        if ($boite !== null && $this->depot->debrancher($this->espace(), $this->moi($request))) {
            $this->tracer($request, 'compte.boite_reliee.debranchee', (string) $boite->id);
        }

        return $this->ok(['data' => $this->etat($request)]);
    }

    /** @return array{disponible: bool, boite: ?array<string, mixed>} */
    private function etat(Request $request): array
    {
        $b = $this->depot->lire($this->espace(), $this->moi($request));
        $date = static fn (?string $d): ?string => $d === null ? null : Carbon::parse($d)->utc()->toIso8601String();

        return ['disponible' => SuiviBoites::ouvert(), 'boite' => $b === null ? null : [
            'adresse' => $b->adresse, 'hote' => $b->hote, 'avec_texte' => $b->texte_accepte_le !== null,
            'etat' => $b->etat, 'point_rouge' => $b->etat !== 'branchee',
            'branchee_le' => $date($b->branchee_le), 'derniere_lecture_le' => $date($b->derniere_releve_le),
        ]];
    }

    private function demander(Request $request, string $boiteId): void
    {
        try {
            DemandeReleve::pour($this->espace(), $this->moi($request), $boiteId);
        } catch (\Throwable $e) {
            Log::warning('suivi_boites : lecture non demandée.', ['boite_id' => $boiteId, 'exception' => $e::class]);
        }
    }

    private function tracer(Request $request, string $geste, string $boiteId): void
    {
        AuditLogger::log($geste, ['workspace_id' => $this->espace(), 'user_id' => $this->moi($request), 'boite_id' => $boiteId]);
    }

    private function fermee(): JsonResponse
    {
        return response()->json(['error' => 'indisponible', 'message' => 'Cette fonction n’est pas encore ouverte.'], 503);
    }

    private function espace(): string
    {
        return WorkspaceContext::require('boîte reliée');
    }

    private function moi(Request $request): string
    {
        return (string) $request->user()?->id;
    }
}
