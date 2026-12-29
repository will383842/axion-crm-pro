<?php

namespace App\Http\Controllers\Api\Crm;

use App\Crm\Affaires\Affaires;
use App\Models\Company;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Affaires (lot G2-D, cahier G1-G2 § 11). Aucune suppression : ni route, ni requête.
 */
class AffairesController extends ConsoleController
{
    public function index(Request $request): JsonResponse
    {
        $ws = $this->businessWorkspace($request);
        $data = WorkspaceContext::run($ws, fn (): array => Affaires::liste($ws));

        return $this->ok(['aujourdhui' => Affaires::aujourdhui(CarbonImmutable::now('UTC')), 'limite' => Affaires::LIMITE, 'data' => $data]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::forUser($this->currentUser($request))->authorize('gererAffaires', Company::class);

        $d = $request->validate([
            'entreprise_id' => ['required', 'integer', 'min:1'],
            'titre' => ['nullable', 'string', 'max:300'],
            'montant' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'chance' => ['nullable', 'integer', 'between:0,100'],
            'signature_prevue' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $ws = $this->businessWorkspace($request);

        $affaire = WorkspaceContext::run($ws, fn (): ?array => Affaires::creer(
            $ws,
            (int) $d['entreprise_id'],
            $d['titre'] ?? null,
            isset($d['montant']) ? (float) $d['montant'] : null,
            isset($d['chance']) ? (int) $d['chance'] : null,
            $d['signature_prevue'] ?? null,
        ));
        if ($affaire === null) {
            abort(404, 'Entreprise introuvable.');
        }

        return $this->ok($affaire, 201);
    }

    /**
     * Corrige le montant, la date ou la chance (défaut 34). Saisie à plusieurs champs : `If-Match` porte la version lue, une version
     * périmée répond 409 sans rien écrire. Seuls les champs envoyés changent.
     */
    public function modifier(Request $request, int $id): JsonResponse
    {
        Gate::forUser($this->currentUser($request))->authorize('gererAffaires', Company::class);

        $d = $request->validate([
            'montant' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
            'chance' => ['sometimes', 'nullable', 'integer', 'between:0,100'],
            'signature_prevue' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        $champs = [];
        if (array_key_exists('montant', $d)) {
            $champs['montant'] = $d['montant'] === null ? null : (float) $d['montant'];
        }
        if (array_key_exists('chance', $d)) {
            $champs['chance'] = $d['chance'] === null ? null : (int) $d['chance'];
        }
        if (array_key_exists('signature_prevue', $d)) {
            $champs['signature_prevue'] = $d['signature_prevue'] === null ? null : (string) $d['signature_prevue'];
        }
        if ($champs === []) {
            abort(422, 'Aucun champ à modifier.');
        }
        $version = trim((string) $request->header('If-Match', ''), ' "');
        $ws = $this->businessWorkspace($request);
        $moi = (string) $this->currentUser($request)->getKey();

        $affaire = WorkspaceContext::run($ws, fn (): array|false|null => Affaires::modifier($ws, $moi, $id, $champs, $version === '' ? null : $version));
        if ($affaire === null) {
            abort(404, 'Affaire introuvable.');
        }
        if ($affaire === false) {
            return $this->ok([
                'error' => 'version_conflict',
                'message' => 'Cette affaire a été modifiée par quelqu’un d’autre depuis votre lecture. Rechargez-la avant de recommencer.',
            ], 409);
        }

        return $this->ok($affaire);
    }

    /**
     * Change l'étape d'UNE affaire (geste explicite et idempotent, sans saisie multi-champs à perdre : pas de
     * verrou optimiste ; la ligne est verrouillée le temps du changement). Nommée `deplacer`, pas `update`.
     */
    public function deplacer(Request $request, int $id): JsonResponse
    {
        Gate::forUser($this->currentUser($request))->authorize('gererAffaires', Company::class);

        $d = $request->validate([
            'etape' => ['required', 'string', Rule::in(Affaires::ETAPES)],
            // « Annuler » : l'étape où l'écran croit trouver l'affaire. Déplacée depuis, elle ne bouge pas.
            'etape_attendue' => ['nullable', 'string', Rule::in(Affaires::ETAPES)],
            'raison_perte' => [
                Rule::requiredIf(fn () => $request->input('etape') === 'perdu'),
                Rule::prohibitedIf(fn () => $request->input('etape') !== 'perdu'),
                'nullable', 'string', 'min:1', 'max:500',
            ],
        ]);
        $ws = $this->businessWorkspace($request);
        $moi = (string) $this->currentUser($request)->getKey();

        $affaire = WorkspaceContext::run($ws, fn (): array|false|null => Affaires::deplacer(
            $ws,
            $moi,
            $id,
            (string) $d['etape'],
            $d['raison_perte'] ?? null,
            CarbonImmutable::now('UTC'),
            $d['etape_attendue'] ?? null,
        ));
        if ($affaire === null) {
            abort(404, 'Affaire introuvable.');
        }
        if ($affaire === false) {
            return $this->ok(['error' => 'etape_changee', 'message' => 'Cette affaire a changé d’étape depuis : elle n’a pas été déplacée.'], 409);
        }

        return $this->ok($affaire);
    }
}
