<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Support\Partners\IdempotencePartners;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * V2-21 — `POST /api/internal/partners/v1/reseau-apporteur-synchro` : réception signée d'un apporteur sous
 * contrat (ADR V2-18). Authentification, anti-rejeu et idempotence : `VerificateurCanalPartners` et
 * `IdempotencePartners` (canal N11).
 *
 * - Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO` fermé (défaut) : 503, rien n'est écrit ni mémorisé.
 * - Une ligne par apporteur dans l'espace « reseau-apporteurs », créée ou mise à jour par `reference_externe`.
 * - Corps à clés FERMÉES : toute autre clé (IBAN, pièce d'identité, adresse, commission, nom…) est refusée en 422 ;
 *   rien de ce que Partners garde chez lui ne transite par le CRM. Aucune commission n'est calculée ici.
 * - Rien n'est supprimé : un apporteur qui part passe en statut `termine`.
 */
class ReseauApporteurSynchroController extends Controller
{
    public const ROUTE = 'reseau-apporteur-synchro';

    public const ESPACE_SLUG = 'reseau-apporteurs';

    public function __invoke(Request $request): JsonResponse
    {
        if (config('crm.partners.reseau_apporteur_synchro') !== true) {
            return response()->json(['erreur' => 'canal_ferme'], 503);
        }

        $donnees = $request->json()->all();
        $validateur = Validator::make($donnees, [
            'reference_externe' => ['required', 'string', 'regex:/^[A-Za-z0-9_:-]{8,128}$/'],
            'type' => ['required', 'in:particulier,societe'],
            'statut' => ['required', 'in:en_attente,actif,suspendu,termine'],
            'contrat_signe_le' => ['nullable', 'date_format:Y-m-d'],
            'contrat_fin_le' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:contrat_signe_le'],
        ]);
        $inconnues = array_diff(array_keys($donnees), ['reference_externe', 'type', 'statut', 'contrat_signe_le', 'contrat_fin_le']);
        if ($validateur->fails() || $inconnues !== []) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }

        $espace = DB::table('workspaces')->where('slug', self::ESPACE_SLUG)->value('id');
        if (! is_string($espace)) {
            return response()->json(['erreur' => 'espace_absent'], 503);
        }

        return IdempotencePartners::executer(
            $request,
            self::ROUTE,
            fn (): array => WorkspaceContext::run($espace, function () use ($espace, $donnees): array {
                $existe = DB::table('reseau_apporteurs')
                    ->where('workspace_id', $espace)
                    ->where('reference_externe', $donnees['reference_externe'])
                    ->exists();
                $champs = [
                    'type' => $donnees['type'],
                    'statut' => $donnees['statut'],
                    'contrat_signe_le' => $donnees['contrat_signe_le'] ?? null,
                    'contrat_fin_le' => $donnees['contrat_fin_le'] ?? null,
                    'derniere_synchro_le' => now(),
                    'modifie_le' => now(),
                ];
                if ($existe) {
                    DB::table('reseau_apporteurs')
                        ->where('workspace_id', $espace)
                        ->where('reference_externe', $donnees['reference_externe'])
                        ->update($champs);
                } else {
                    DB::table('reseau_apporteurs')->insert($champs + [
                        'workspace_id' => $espace,
                        'reference_externe' => $donnees['reference_externe'],
                    ]);
                }

                return [200, $existe ? 'mis_a_jour' : 'cree'];
            }),
            fn (int $code, ?string $resume): array => $code === 200 ? ['ok' => true, 'resultat' => $resume] : ['ok' => false],
        );
    }
}
