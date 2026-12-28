<?php

namespace App\Http\Controllers\Internal;

use App\Crm\Ingest\EcartsReseauApporteur;
use App\Crm\ReseauApporteurs\ContratSynchro;
use App\Crm\ReseauApporteurs\Etape;
use App\Crm\ReseauApporteurs\NomApporteurReseau;
use App\Crm\ReseauApporteurs\ReferenceDejaPrise;
use App\Crm\ReseauApporteurs\ReferencesApporteur;
use App\Http\Controllers\Controller;
use App\Support\PanneSansCoordonnee;
use App\Support\Partners\IdempotencePartners;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * V2-21 — `POST /api/internal/partners/v1/reseau-apporteur-synchro` : réception signée d'un apporteur, du premier contact à la fin du
 * contrat (ADR V2-18, complété par l'ADR « apporteurs par étape »). Authentification, anti-rejeu et idempotence : `VerificateurCanalPartners` et
 * `IdempotencePartners` (canal N11).
 *
 * - Drapeau `CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO` fermé (défaut) : 503, rien n'est écrit ni mémorisé.
 * - Une ligne par apporteur dans l'espace « reseau-apporteurs », créée ou mise à jour par `reference_externe`,
 *   en UN SEUL `INSERT … ON CONFLICT DO UPDATE` (atomique). `remplace_ref` garde cette ligne quand la référence change ({@see ReferencesApporteur}).
 * - `emis_le` (date-heure d'émission côté Partners, obligatoire) : un message n'écrase la ligne que s'il est
 *   STRICTEMENT plus récent que celui déjà stocké ; un message ancien ou rejoué est ignoré (résultat `ignore`).
 * - Corps à clés FERMÉES ({@see ContratSynchro}) : toute autre clé (IBAN, pièce d'identité, adresse, téléphone, commission…) est refusée en 422 ;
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

        $message = ContratSynchro::lire($request->json()->all());
        if ($message === null) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }

        $espace = DB::table('workspaces')->where('slug', self::ESPACE_SLUG)->whereNull('deleted_at')->value('id');
        if (! is_string($espace)) {
            return response()->json(['erreur' => 'espace_absent'], 503);
        }

        try {
            return IdempotencePartners::executer(
                $request,
                self::ROUTE,
                fn (): array => [200, WorkspaceContext::run($espace, fn (): string => $this->recevoir($espace, $message))],
                ContratSynchro::reponse(...),
            );
        } catch (ReferenceDejaPrise) {
            // Tout est annulé, rien n'est mémorisé : la même clé peut repasser une fois l'écart traité.
            WorkspaceContext::run($espace, fn (): bool => $this->ecarts->noter($espace, EcartsReseauApporteur::REFERENCE_DEJA_PRISE, (string) $message['reference_externe'], 'reference', $message['remplace_ref']));

            return response()->json(['erreur' => 'reference_deja_prise'], 409);
        } catch (Throwable $e) {
            return PanneSansCoordonnee::repondre($e, 'reseau-apporteur-synchro en erreur'); // une erreur SQL recopie ses valeurs : ni nom ni empreinte au journal
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @return string le résultat et les champs pris en compte
     */
    private function recevoir(string $espace, array $message): string
    {
        ReferencesApporteur::verrouiller($espace);
        $reference = (string) $message['reference_externe'];
        $empreintes = $message['empreintes'] ?? [];
        $ancienne = $message['remplace_ref'] ?? null;

        // Référence déjà remplacée : la personne a une fiche plus avancée. Seules ses adresses à bloquer sont prises.
        $fiche = ReferencesApporteur::remplacee($espace, $reference);
        if ($fiche !== null) {
            if ($fiche->emis_le !== null && CarbonImmutable::parse($message['emis_le'])->gt(CarbonImmutable::parse($fiche->emis_le))) {
                $this->ecarts->noter($espace, EcartsReseauApporteur::REFERENCE_REMPLACEE, $reference, 'reference');
            }

            // Remplacements en chaîne arrivés dans le désordre : une troisième référence, que rien ne relie à cette fiche. Un humain regarde.
            if ($ancienne !== null && ReferencesApporteur::remplacee($espace, $ancienne)?->id !== $fiche->id) {
                $this->ecarts->noter($espace, EcartsReseauApporteur::REFERENCE_REMPLACEE, $reference, 'remplace_ref', $ancienne);
            }
            $bloquees = ReferencesApporteur::bloquer($espace, $fiche->id, $empreintes);
            NomApporteurReseau::taire($espace, $fiche->id);

            return ContratSynchro::resume($message, 'ignore', $bloquees ? ['empreintes'] : []);
        }

        $renommee = $ancienne !== null && ReferencesApporteur::remplacer($espace, $reference, $ancienne);
        $ligne = $this->ecrire($espace, $message);
        if ($ligne === null) {
            $this->noterEcarts($espace, $message);
        }

        $id = (string) ReferencesApporteur::courante($espace, $reference);
        if ($ancienne !== null) {
            ReferencesApporteur::retenir($espace, $id, $ancienne);
        }
        // Dans cet ordre : les empreintes disent si la personne a été effacée, et alors son nom ne revient pas.
        $bloquees = ReferencesApporteur::bloquer($espace, $id, $empreintes);
        NomApporteurReseau::taire($espace, $id);
        $nom = $ligne === null ? ['pris' => false, 'refuses' => []] : NomApporteurReseau::appliquer($espace, $id, $message);
        foreach ($nom['refuses'] as $champ) {
            $this->ecarts->noter($espace, EcartsReseauApporteur::NOM_REFUSE, $reference, $champ);
        }
        $pris = array_keys(array_filter([
            'etape' => $ligne !== null && isset($message['etape']),
            'etape_le' => $ligne !== null && isset($message['etape_le']),
            'nom' => $nom['pris'],
            'empreintes' => $bloquees,
            'remplace_ref' => $ancienne !== null,
        ]));

        return ContratSynchro::resume($message, match (true) {
            $ligne?->cree === true => 'cree',
            $ligne !== null, $renommee => 'mis_a_jour',
            default => 'ignore',
        }, $pris);
    }

    /**
     * Un seul ordre atomique. La ligne n'est réécrite que si le message est plus récent ; sinon RETURNING ne renvoie rien (message ancien
     * ou rejoué). `xmax = 0` : ligne tout juste insérée.
     *
     * @param  array<string, mixed>  $message
     */
    private function ecrire(string $espace, array $message): ?stdClass
    {
        return DB::selectOne(
            <<<'SQL'
            INSERT INTO reseau_apporteurs
                (workspace_id, reference_externe, type, statut, etape, etape_le, contrat_signe_le, contrat_fin_le, emis_le, derniere_synchro_le, modifie_le)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::timestamptz, now(), now())
            ON CONFLICT (workspace_id, reference_externe) DO UPDATE SET
                type = COALESCE(EXCLUDED.type, reseau_apporteurs.type),
                statut = EXCLUDED.statut,
                -- Message sans étape : celle connue reste si le nouveau statut la permet, sinon elle serait fausse.
                etape = COALESCE(EXCLUDED.etape, CASE WHEN reseau_apporteurs.etape = ANY(?::text[]) THEN reseau_apporteurs.etape END),
                etape_le = COALESCE(EXCLUDED.etape_le, CASE WHEN reseau_apporteurs.etape = COALESCE(EXCLUDED.etape, reseau_apporteurs.etape)
                    AND reseau_apporteurs.etape = ANY(?::text[]) THEN reseau_apporteurs.etape_le END),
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
                        IS NOT DISTINCT FROM (COALESCE(EXCLUDED.type, reseau_apporteurs.type), EXCLUDED.statut, EXCLUDED.contrat_signe_le, EXCLUDED.contrat_fin_le)
                )
            )
            RETURNING (xmax = 0) AS cree
            SQL,
            [
                $espace,
                $message['reference_externe'],
                $message['type'] ?? null,
                $message['statut'],
                $message['etape'] ?? null,
                $message['etape_le'] ?? null,
                $message['contrat_signe_le'] ?? null,
                $message['contrat_fin_le'] ?? null,
                $message['emis_le'],
                ...array_fill(0, 2, '{' . implode(',', Etape::possibles($message['statut'])) . '}'),
            ],
        );
    }

    /**
     * Message non appliqué : chaque champ différent de la ligne en base est un écart. Contenu égal : aucun écart. Le nom et les empreintes n'en font
     * jamais un : rien d'eux n'entre au journal.
     *
     * @param  array<string, mixed>  $message
     */
    private function noterEcarts(string $espace, array $message): void
    {
        $fiche = DB::table('reseau_apporteurs')->where('workspace_id', $espace)->where('reference_externe', $message['reference_externe'])
            ->selectRaw('type, statut, etape, contrat_signe_le, contrat_fin_le, (?::timestamptz > emis_le) AS plus_recent', [$message['emis_le']])->first();
        if ($fiche === null) {
            return;
        }
        $type = $fiche->plus_recent ? EcartsReseauApporteur::MODIFIE_DES_DEUX_COTES : EcartsReseauApporteur::VERSION_ANCIENNE;
        foreach (['type', 'statut', 'contrat_signe_le', 'contrat_fin_le', 'etape'] as $champ) {
            $recue = $message[$champ] ?? null;
            if ($recue === null && in_array($champ, ['type', 'etape'], true)) {
                continue; // non dit par le message : aucun désaccord
            }
            if ($recue !== $fiche->{$champ}) {
                $this->ecarts->noter($espace, $type, (string) $message['reference_externe'], $champ, $recue, $fiche->{$champ});
            }
        }
    }
}
