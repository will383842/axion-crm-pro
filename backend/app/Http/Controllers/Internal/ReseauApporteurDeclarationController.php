<?php

namespace App\Http\Controllers\Internal;

use App\Crm\Ingest\DeclarationApporteurIngest;
use App\Crm\Ingest\EcartsReseauApporteur;
use App\Http\Controllers\Controller;
use App\Support\Partners\IdempotencePartners;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * V3-06 — `POST /api/internal/partners/v1/reseau-apporteur-declaration` : déclaration d'une entreprise et d'un contact
 * par un apporteur sous contrat. Canal N11 (signature, anti-rejeu, idempotence). Drapeau
 * `CRM_PARTNERS_RESEAU_APPORTEUR_DECLARATION` fermé (défaut) = 503. Corps à clés FERMÉES : IBAN, pièce d'identité,
 * commission, etc. refusés en 422. Le traitement est dans `DeclarationApporteurIngest`.
 */
class ReseauApporteurDeclarationController extends Controller
{
    public const ROUTE = 'reseau-apporteur-declaration';

    public function __construct(private readonly DeclarationApporteurIngest $ingest, private readonly EcartsReseauApporteur $ecarts) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (config('crm.partners.reseau_apporteur_declaration') !== true) {
            return response()->json(['erreur' => 'canal_ferme'], 503);
        }

        $d = $request->json()->all();
        $v = Validator::make($d, [
            'apporteur_ref' => ['required', 'string', 'regex:/^[A-Za-z0-9_:-]{8,128}$/'],
            'declaration_ref' => ['required', 'string', 'min:1', 'max:200'],
            'emis_le' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/'],
            'information_version' => ['nullable', 'string', 'max:32'],
            'entreprise' => ['required', 'array'],
            'entreprise.siret' => ['nullable', 'string', 'regex:/^\d{14}$/'],
            'entreprise.siren' => ['nullable', 'string', 'regex:/^\d{9}$/'],
            'entreprise.denomination' => ['nullable', 'string', 'max:200'],
            'entreprise.address' => ['nullable', 'string', 'max:300'],
            'entreprise.postcode' => ['nullable', 'string', 'max:10'],
            'entreprise.city' => ['nullable', 'string', 'max:100'],
            'entreprise.phone' => ['nullable', 'string', 'max:30'],
            'contact' => ['nullable', 'array'],
            'contact.prenom' => ['nullable', 'string', 'max:100'],
            'contact.nom' => ['nullable', 'string', 'max:100'],
            'contact.email' => ['nullable', 'email', 'max:254'],
            'contact.telephone' => ['nullable', 'string', 'max:30'],
            'contact.fonction' => ['nullable', 'string', 'max:100'],
        ]);
        $e = is_array($d['entreprise'] ?? null) ? $d['entreprise'] : [];
        $contact = is_array($d['contact'] ?? null) ? $d['contact'] : [];
        $inconnues = array_merge(
            array_diff(array_keys($d), ['apporteur_ref', 'declaration_ref', 'emis_le', 'information_version', 'entreprise', 'contact']),
            array_diff(array_keys($e), ['siret', 'siren', 'denomination', 'address', 'postcode', 'city', 'phone']),
            array_diff(array_keys($contact), ['prenom', 'nom', 'email', 'telephone', 'fonction']),
        );
        $sirenSiret = ($e['siret'] ?? null) === null && ($e['siren'] ?? null) === null
            || (($e['siret'] ?? null) !== null && ($e['siren'] ?? null) !== null && substr((string) $e['siret'], 0, 9) !== $e['siren']);
        if ($v->fails() || $inconnues !== [] || $sirenSiret) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }
        try {
            $quand = CarbonImmutable::parse((string) $d['emis_le'])->utc()->toDateTimeImmutable();
        } catch (\Throwable) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }

        $reseau = DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->whereNull('deleted_at')->value('id');
        $cible = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace'))->whereNull('deleted_at')->value('id');
        if (! is_string($reseau) || ! is_string($cible)) {
            return response()->json(['erreur' => 'espace_absent'], 503);
        }
        $statut = WorkspaceContext::run($reseau, fn () => DB::table('reseau_apporteurs')
            ->where('workspace_id', $reseau)->where('reference_externe', $d['apporteur_ref'])->value('statut'));
        if ($statut === null) {
            $this->ecarts->noter($reseau, EcartsReseauApporteur::FICHE_INTROUVABLE, (string) $d['apporteur_ref'], 'reference');

            return response()->json(['erreur' => 'apporteur_inconnu'], 422);
        }
        if ($statut !== 'actif') { // termine, suspendu, en_attente : refus, rien n'est écrit
            return response()->json(['erreur' => 'apporteur_inactif'], 422);
        }

        return IdempotencePartners::executer(
            $request,
            self::ROUTE,
            fn (): array => [200, mb_substr(WorkspaceContext::run($cible, fn (): string => $this->ingest->ingerer($cible, $d, $quand)), 0, IdempotencePartners::RESUME_MAX)],
            fn (int $code, ?string $resume): array => $code === 200 ? ['ok' => true, 'resultat' => $resume] : ['ok' => false],
        );
    }
}
