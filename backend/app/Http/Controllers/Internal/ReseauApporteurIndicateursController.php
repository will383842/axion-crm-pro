<?php

namespace App\Http\Controllers\Internal;

use App\Crm\ReseauSegments\Criteres;
use App\Http\Controllers\Controller;
use App\Support\Partners\IdempotencePartners;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * V2-36c — `POST /api/internal/partners/v1/reseau-apporteur-indicateurs` (canal N11). Drapeau
 * `CRM_PARTNERS_RESEAU_APPORTEUR_INDICATEURS` fermé (défaut) = 503.
 *
 * Un message porte l'ÉTAT COMPLET d'un apporteur déjà connu : il remplace le précédent s'il est strictement plus récent.
 * Corps à clés FERMÉES (G17 : jamais d'IBAN, de taux, de palier ni de ligne de commission). Ventes : totaux par jour.
 * Lu par le seul constructeur de segments (G9).
 */
class ReseauApporteurIndicateursController extends Controller
{
    public const ROUTE = 'reseau-apporteur-indicateurs';

    private const CLES = ['reference_externe', 'departement', 'cooptations', 'ventes', 'emis_le'];

    public function __invoke(Request $request): JsonResponse
    {
        if (config('crm.partners.reseau_apporteur_indicateurs') !== true) {
            return response()->json(['erreur' => 'canal_ferme'], 503);
        }

        $d = $request->json()->all();
        $v = Validator::make($d, [
            'reference_externe' => ['required', 'string', 'regex:/^[A-Za-z0-9_:-]{8,128}$/'],
            'departement' => ['nullable', 'string', 'regex:/^(0[1-9]|1[0-9]|2[1-9]|[3-8][0-9]|9[0-5]|2A|2B|97[1-6])$/'],
            'cooptations' => ['required', 'integer', 'min:0', 'max:100000'],
            'ventes' => ['present', 'array', 'max:3660'],
            'ventes.*' => ['array:jour,nombre,ca_centimes'],
            'ventes.*.jour' => ['required', 'date_format:Y-m-d', 'distinct'],
            'ventes.*.nombre' => ['required', 'integer', 'min:0', 'max:100000'],
            'ventes.*.ca_centimes' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'emis_le' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/'],
        ]);
        if ($v->fails() || array_diff(array_keys($d), self::CLES) !== []
            // La règle `integer` accepte `true` et « 1 » : la somme SQL échouerait ensuite pour tout le réseau.
            || ! is_int($d['cooptations'])
            || array_filter($d['ventes'], fn ($l) => ! Criteres::estUneDate($l['jour']) || ! is_int($l['nombre']) || ! is_int($l['ca_centimes'])) !== []) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }
        try {
            $emisLe = CarbonImmutable::parse((string) $d['emis_le'])->utc()->format('Y-m-d H:i:s.u');
        } catch (\Throwable) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }

        $espace = DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->whereNull('deleted_at')->value('id');
        if (! is_string($espace)) {
            return response()->json(['erreur' => 'espace_absent'], 503);
        }
        $apporteur = WorkspaceContext::run($espace, fn () => DB::table('reseau_apporteurs')
            ->where('workspace_id', $espace)->where('reference_externe', $d['reference_externe'])->value('id'));
        if ($apporteur === null) {
            return response()->json(['erreur' => 'apporteur_inconnu'], 422);
        }

        return IdempotencePartners::executer(
            $request,
            self::ROUTE,
            fn (): array => WorkspaceContext::run($espace, function () use ($espace, $apporteur, $d, $emisLe): array {
                $ligne = DB::selectOne(
                    <<<'SQL'
                    INSERT INTO reseau_apporteurs_indicateurs (workspace_id, apporteur_id, departement, cooptations, ventes, emis_le)
                    VALUES (?, ?, ?, ?, ?::jsonb, ?::timestamptz)
                    ON CONFLICT (workspace_id, apporteur_id) DO UPDATE SET
                        departement = EXCLUDED.departement, cooptations = EXCLUDED.cooptations,
                        ventes = EXCLUDED.ventes, emis_le = EXCLUDED.emis_le, modifie_le = now()
                    WHERE EXCLUDED.emis_le > reseau_apporteurs_indicateurs.emis_le
                    RETURNING (xmax = 0) AS cree
                    SQL,
                    [$espace, $apporteur, $d['departement'] ?? null, $d['cooptations'], json_encode(array_values($d['ventes']), JSON_THROW_ON_ERROR), $emisLe . '+00'],
                );

                return [200, $ligne === null ? 'ignore' : ($ligne->cree ? 'cree' : 'mis_a_jour')];
            }),
            fn (int $code, ?string $resume): array => $code === 200 ? ['ok' => true, 'resultat' => $resume] : ['ok' => false],
        );
    }
}
