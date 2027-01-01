<?php

namespace App\Http\Controllers\Internal;

use App\Crm\Ingest\ApporteurActif;
use App\Crm\Ingest\PlafondComplements;
use App\Crm\Ingest\ReseauComplementIngest;
use App\Http\Controllers\Controller;
use App\Support\Partners\IdempotencePartners;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * V3-08a — `POST /api/internal/partners/v1/reseau-complement-entreprise` : « Compléter » une entreprise (liste fermée,
 * sans personne). Canal N11 (signature, anti-rejeu, idempotence). Drapeau `CRM_PARTNERS_RESEAU_COMPLEMENT_ENTREPRISE`
 * fermé (défaut) = 503. Corps à clés FERMÉES et types fermés : tout le reste (contact, dirigeant, IBAN…) = 422.
 * Le traitement est dans `ReseauComplementIngest`. Plafond par apporteur (`PlafondComplements`) : 429, jamais mémorisé.
 */
class ReseauComplementEntrepriseController extends Controller
{
    public const ROUTE = 'reseau-complement-entreprise';

    public function __construct(private readonly ReseauComplementIngest $ingest, private readonly ApporteurActif $apporteur) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (config('crm.partners.reseau_complement_entreprise') !== true) {
            return response()->json(['erreur' => 'canal_ferme'], 503);
        }

        $d = $request->json()->all();
        $v = Validator::make($d, [
            'apporteur_ref' => ['required', 'string', 'regex:/^[A-Za-z0-9_:-]{8,128}$/'],
            'complement_ref' => ['required', 'string', 'min:1', 'max:64'],
            'emis_le' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/'],
            'siret' => ['nullable', 'string', 'regex:/^\d{14}$/'],
            'siren' => ['nullable', 'string', 'regex:/^\d{9}$/'],
            'complements' => ['required', 'array', 'min:1', 'max:' . count(ReseauComplementIngest::TYPES)],
            'complements.*' => ['array'],
            'complements.*.type' => ['required', 'string', 'in:' . implode(',', array_keys(ReseauComplementIngest::TYPES))],
            'complements.*.valeur' => ['required', 'string', 'min:1', 'max:200'],
        ]);
        $complements = is_array($d['complements'] ?? null) ? $d['complements'] : [];
        $inconnues = array_diff(array_keys($d), ['apporteur_ref', 'complement_ref', 'emis_le', 'siret', 'siren', 'complements']);
        foreach ($complements as $c) {
            if (is_array($c)) {
                $inconnues = array_merge($inconnues, array_diff(array_keys($c), ['type', 'valeur']));
            }
        }
        $types = array_filter(array_column(array_filter($complements, 'is_array'), 'type'), 'is_string');
        $formatInvalide = false;
        foreach ($complements as $c) {
            if (is_array($c) && is_string($c['type'] ?? null) && is_string($c['valeur'] ?? null)
                && isset(ReseauComplementIngest::FORMATS[$c['type']])
                && preg_match(ReseauComplementIngest::FORMATS[$c['type']], $c['valeur']) !== 1) {
                $formatInvalide = true;
            }
        }
        $doublon = count($types) !== count(array_unique($types));
        $sirenSiret = ($d['siret'] ?? null) === null && ($d['siren'] ?? null) === null
            || (is_string($d['siret'] ?? null) && is_string($d['siren'] ?? null) && substr($d['siret'], 0, 9) !== $d['siren']);
        if ($v->fails() || $formatInvalide || $inconnues !== [] || $doublon || $sirenSiret) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }
        try {
            $quand = CarbonImmutable::parse((string) $d['emis_le'])->utc()->toDateTimeImmutable();
        } catch (\Throwable) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }
        // Une date d'émission très en avance ferait passer tous les envois suivants pour plus anciens.
        if ($quand->getTimestamp() > now()->addDay()->getTimestamp()) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }

        $reseau = DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->whereNull('deleted_at')->value('id');
        $cible = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace'))->whereNull('deleted_at')->value('id');
        if (! is_string($reseau) || ! is_string($cible)) {
            return response()->json(['erreur' => 'espace_absent'], 503);
        }
        $refus = $this->apporteur->refus($reseau, (string) $d['apporteur_ref']);
        if ($refus !== null) {
            return $refus;
        }

        // Plafond : avant l'exécuteur (un 4xx y serait mémorisé). Un rejeu passe et ne compte pas.
        if (! IdempotencePartners::dejaRecue($request, self::ROUTE) && PlafondComplements::atteint((string) $d['apporteur_ref'])) {
            return response()->json(['erreur' => 'plafond'], 429);
        }

        $reponse = IdempotencePartners::executer(
            $request,
            self::ROUTE,
            fn (): array => [200, mb_substr(WorkspaceContext::run($cible, fn (): string => DB::transaction(fn (): string => $this->ingest->ingerer($cible, $d, $quand))), 0, IdempotencePartners::RESUME_MAX)],
            fn (int $code, ?string $resume): array => $code === 200 ? ['ok' => true, 'resultat' => $resume] : ['ok' => false],
        );
        // Compté une fois écrit pour de bon : ni le rejeu, ni le 409, ni une transaction annulée.
        if ($reponse->getStatusCode() === 200 && ! $reponse->headers->has('Idempotent-Replayed')) {
            PlafondComplements::compter($cible, (string) $d['apporteur_ref']);
        }

        return $reponse;
    }
}
