<?php

namespace App\Http\Controllers\Internal;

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
 * V2-21 — `POST /api/internal/partners/v1/reseau-apporteur-synchro` : réception signée d'un apporteur sous
 * contrat (ADR V2-18). Authentification, anti-rejeu et idempotence : `VerificateurCanalPartners` et
 * `IdempotencePartners` (canal N11).
 *
 * - Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO` fermé (défaut) : 503, rien n'est écrit ni mémorisé.
 * - Une ligne par apporteur dans l'espace « reseau-apporteurs », créée ou mise à jour par `reference_externe`,
 *   en UN SEUL `INSERT … ON CONFLICT DO UPDATE` (atomique : pas de lecture préalable, pas de course entre deux messages).
 * - `emis_le` (date-heure d'émission côté Partners, obligatoire) : un message n'écrase la ligne que s'il est
 *   STRICTEMENT plus récent que celui déjà stocké ; un message ancien ou rejoué est ignoré (résultat `ignore`).
 * - Corps à clés FERMÉES : toute autre clé (IBAN, pièce d'identité, adresse, commission, nom…) est refusée en 422 ;
 *   rien de ce que Partners garde chez lui ne transite par le CRM. Aucune commission n'est calculée ici.
 * - V2-32 : si le CRM a modifié la ligne depuis la dernière synchro (`modifie_le` > `derniere_synchro_le`) et que le message
 *   la contredit, rien n'est écrit (`ignore`) tant que les deux côtés ne disent pas la même chose. Ce cas, comme un message
 *   ancien au contenu différent, est noté par `EcartsReseauApporteur`.
 * - Rien n'est supprimé : un apporteur qui part passe en statut `termine`.
 */
class ReseauApporteurSynchroController extends Controller
{
    public const ROUTE = 'reseau-apporteur-synchro';

    public const ESPACE_SLUG = 'reseau-apporteurs';

    public function __construct(private readonly EcartsReseauApporteur $ecarts) {}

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
            // La règle « fin après signature » ne vaut que si la signature est donnée (une fin seule est acceptée,
            // comme en base) ; sans cela Laravel comparerait la fin au texte « contrat_signe_le ».
            'contrat_fin_le' => array_merge(['nullable', 'date_format:Y-m-d'], isset($donnees['contrat_signe_le']) ? ['after_or_equal:contrat_signe_le'] : []),
            'emis_le' => ['required', 'string', 'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/'],
        ]);
        $inconnues = array_diff(array_keys($donnees), ['reference_externe', 'type', 'statut', 'contrat_signe_le', 'contrat_fin_le', 'emis_le']);
        if ($validateur->fails() || $inconnues !== [] || ! self::datesReelles($donnees)) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }
        try {
            $emisLe = CarbonImmutable::parse((string) $donnees['emis_le'])->utc()->format('Y-m-d H:i:s.u');
        } catch (\Throwable) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }

        $espace = DB::table('workspaces')->where('slug', self::ESPACE_SLUG)->whereNull('deleted_at')->value('id');
        if (! is_string($espace)) {
            return response()->json(['erreur' => 'espace_absent'], 503);
        }

        return IdempotencePartners::executer(
            $request,
            self::ROUTE,
            fn (): array => WorkspaceContext::run($espace, function () use ($espace, $donnees, $emisLe): array {
                // Un seul ordre atomique. La ligne n'est réécrite que si le message est plus récent ; sinon
                // RETURNING ne renvoie rien (message ancien ou rejoué). `xmax = 0` : ligne tout juste insérée.
                $ligne = DB::selectOne(
                    <<<'SQL'
                    INSERT INTO reseau_apporteurs
                        (workspace_id, reference_externe, type, statut, contrat_signe_le, contrat_fin_le, emis_le, derniere_synchro_le, modifie_le)
                    VALUES (?, ?, ?, ?, ?, ?, ?::timestamptz, now(), now())
                    ON CONFLICT (workspace_id, reference_externe) DO UPDATE SET
                        type = EXCLUDED.type,
                        statut = EXCLUDED.statut,
                        contrat_signe_le = EXCLUDED.contrat_signe_le,
                        contrat_fin_le = EXCLUDED.contrat_fin_le,
                        emis_le = EXCLUDED.emis_le,
                        derniere_synchro_le = now(),
                        modifie_le = now()
                    WHERE reseau_apporteurs.emis_le IS NULL OR (
                        EXCLUDED.emis_le > reseau_apporteurs.emis_le
                        AND (
                            reseau_apporteurs.derniere_synchro_le IS NULL
                            OR reseau_apporteurs.modifie_le <= reseau_apporteurs.derniere_synchro_le
                            OR (reseau_apporteurs.type, reseau_apporteurs.statut, reseau_apporteurs.contrat_signe_le, reseau_apporteurs.contrat_fin_le)
                                IS NOT DISTINCT FROM (EXCLUDED.type, EXCLUDED.statut, EXCLUDED.contrat_signe_le, EXCLUDED.contrat_fin_le)
                        )
                    )
                    RETURNING (xmax = 0) AS cree
                    SQL,
                    [
                        $espace,
                        $donnees['reference_externe'],
                        $donnees['type'],
                        $donnees['statut'],
                        $donnees['contrat_signe_le'] ?? null,
                        $donnees['contrat_fin_le'] ?? null,
                        $emisLe . '+00',
                    ],
                );

                if ($ligne === null) {
                    $this->noterEcarts($espace, $donnees, $emisLe . '+00');
                }

                return [200, $ligne === null ? 'ignore' : ($ligne->cree ? 'cree' : 'mis_a_jour')];
            }),
            fn (int $code, ?string $resume): array => $code === 200 ? ['ok' => true, 'resultat' => $resume] : ['ok' => false],
        );
    }

    /**
     * Message non appliqué : chaque champ différent de la ligne en base est un écart. Contenu égal : aucun écart.
     *
     * @param  array<string, mixed>  $donnees
     */
    private function noterEcarts(string $espace, array $donnees, string $emisLe): void
    {
        $fiche = DB::table('reseau_apporteurs')->where('workspace_id', $espace)->where('reference_externe', $donnees['reference_externe'])
            ->selectRaw('type, statut, contrat_signe_le, contrat_fin_le, (?::timestamptz > emis_le) AS plus_recent', [$emisLe])->first();
        if ($fiche === null) {
            return;
        }
        $type = $fiche->plus_recent ? EcartsReseauApporteur::MODIFIE_DES_DEUX_COTES : EcartsReseauApporteur::VERSION_ANCIENNE;
        foreach (['type', 'statut', 'contrat_signe_le', 'contrat_fin_le'] as $champ) {
            $recue = $donnees[$champ] ?? null;
            if ($recue !== $fiche->{$champ}) {
                $this->ecarts->noter($espace, $type, (string) $donnees['reference_externe'], $champ, $recue, $fiche->{$champ});
            }
        }
    }

    /** Une date impossible (2026-02-31) est refusée : la date relue au format Y-m-d doit être identique au texte reçu.
     *
     * @param  array<string, mixed>  $donnees
     */
    private static function datesReelles(array $donnees): bool
    {
        foreach (['contrat_signe_le', 'contrat_fin_le'] as $cle) {
            $valeur = $donnees[$cle] ?? null;
            if ($valeur === null) {
                continue;
            }
            $date = is_string($valeur) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur) : false;
            if ($date === false || $date->format('Y-m-d') !== $valeur) {
                return false;
            }
        }

        return true;
    }
}
