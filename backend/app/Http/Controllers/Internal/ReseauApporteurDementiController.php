<?php

namespace App\Http\Controllers\Internal;

use App\Crm\Ingest\DementiPresentation;
use App\Http\Controllers\Controller;
use App\Support\Partners\IdempotencePartners;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * V3-05 — `POST /api/internal/partners/v1/reseau-apporteur-dementi` : une présentation déclarée par un apporteur est démentie.
 * Canal N11 (signature, anti-rejeu, idempotence). Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_DEMENTI` fermé (défaut) = 503. Corps à
 * clés FERMÉES : aucune donnée de personne, aucun texte libre. Le statut de l'apporteur n'est pas regardé : la personne peut
 * démentir après son départ. Le traitement est dans `DementiPresentation`.
 */
class ReseauApporteurDementiController extends Controller
{
    public const ROUTE = 'reseau-apporteur-dementi';

    public function __construct(private readonly DementiPresentation $dementi) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (config('crm.partners.reseau_apporteur_dementi') !== true) {
            return response()->json(['erreur' => 'canal_ferme'], 503);
        }

        $d = $request->json()->all();
        $v = Validator::make($d, [
            'apporteur_ref' => ['required', 'string', 'regex:/^[A-Za-z0-9_:-]{8,128}$/D'],
            'declaration_ref' => ['required', 'string', 'min:1', 'max:200'],
            'dementi_par' => ['required', 'string', 'in:entreprise,personne'],
            'emis_le' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D'],
        ]);
        if ($v->fails() || array_diff(array_keys($d), ['apporteur_ref', 'declaration_ref', 'dementi_par', 'emis_le']) !== []) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }
        try {
            $quand = CarbonImmutable::parse((string) $d['emis_le'])->utc()->toDateTimeImmutable();
        } catch (\Throwable) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }

        $cible = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace'))->whereNull('deleted_at')->value('id');
        if (! is_string($cible)) {
            return response()->json(['erreur' => 'espace_absent'], 503);
        }
        // Avant l'idempotence : un démenti arrivé avant sa déclaration n'est pas mémorisé, la même clé repassera.
        $contact = WorkspaceContext::run($cible, fn (): ?int => $this->dementi->contactDe($cible, $d['apporteur_ref'], $d['declaration_ref']));
        if ($contact === null) {
            return response()->json(['erreur' => 'declaration_inconnue'], 422);
        }

        return IdempotencePartners::executer(
            $request,
            self::ROUTE,
            fn (): array => [200, WorkspaceContext::run($cible, fn (): string => $this->dementi->enregistrer($cible, $contact, $d['apporteur_ref'], $d['declaration_ref'], $d['dementi_par'], $quand))],
            fn (int $code, ?string $resume): array => $code === 200 ? ['ok' => true, 'resultat' => $resume] : ['ok' => false],
        );
    }
}
