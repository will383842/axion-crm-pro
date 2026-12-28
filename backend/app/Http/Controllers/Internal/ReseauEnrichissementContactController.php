<?php

namespace App\Http\Controllers\Internal;

use App\Crm\Ingest\ApporteurActif;
use App\Crm\Ingest\EcartsReseauApporteur;
use App\Crm\Ingest\RapprochementApporteur;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Http\Controllers\Controller;
use App\Support\PanneSansCoordonnee;
use App\Support\Partners\IdempotencePartners;
use App\Support\WorkspaceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * MC-03 — `POST /api/internal/partners/v1/reseau-enrichissement-contact` : contact transmis par un apporteur (plan 14 §3).
 * Canal N11 (signature, anti-rejeu, idempotence). Drapeau `CRM_INGEST_RESEAU_ENRICHISSEMENTS_ENABLED` fermé = 503.
 * VERROU : même drapeau ouvert, 503 tant que la colonne `charge` n'est pas couverte par l'export et l'effacement (`ReseauEnrichissementIngest::ouverte()`).
 * Corps à clés FERMÉES (note, date de contact, nom d'apporteur… : 422 `cle_inconnue`). Le traitement est dans
 * `ReseauEnrichissementIngest`. Apporteur inconnu ou non `actif` : 422 (`ApporteurActif`), jamais mémorisé. Un 429 (plafond) n'est jamais mémorisé : le site réessaie le lendemain, sans trace.
 */
class ReseauEnrichissementContactController extends Controller
{
    public const ROUTE = 'reseau-enrichissement-contact';

    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    public function __construct(private readonly ReseauEnrichissementIngest $ingest, private readonly ApporteurActif $apporteur) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (! ReseauEnrichissementIngest::ouverte()) {
            return response()->json(['erreur' => 'canal_ferme'], 503);
        }

        $d = $request->json()->all();
        $e = is_array($d['entreprise'] ?? null) ? $d['entreprise'] : [];
        $p = is_array($d['personne'] ?? null) ? $d['personne'] : [];
        $inconnues = array_merge(
            array_diff(array_keys($d), ['event_id', 'event_type', 'schema_version', 'occurred_at', 'sequence', 'subject_ref', 'carnet_ref', 'apporteur_ref', 'entreprise', 'personne', 'attestation_art13', 'information_art14']),
            array_diff(array_keys($e), ['siren', 'siret', 'denomination', 'code_postal', 'ville', 'site_web', 'est_media']),
            array_diff(array_keys($p), ['prenom', 'nom', 'fonction', 'email', 'telephone']),
            is_array($d['information_art14'] ?? null) ? array_diff(array_keys($d['information_art14']), ['version']) : [],
        );
        if ($inconnues !== []) {
            return response()->json(['erreur' => 'cle_inconnue'], 422);
        }
        if (($d['attestation_art13'] ?? null) !== true) {
            return response()->json(['erreur' => 'attestation_absente'], 422);
        }
        $v = Validator::make($d, [
            'event_id' => ['required', 'uuid'],
            'event_type' => ['required', 'in:reseau_enrichissement_contact'],
            'schema_version' => ['required', 'in:1'],
            'occurred_at' => ['required', 'date'],
            'sequence' => ['required', 'integer', 'min:0'],
            'subject_ref' => ['required', 'string', 'regex:/^site:transmission:' . self::UUID . '$/'],
            'carnet_ref' => ['required', 'string', 'regex:/^site:carnet-interlocuteur:' . self::UUID . '$/'],
            'apporteur_ref' => ['required', 'string', 'regex:/^site:apporteur:' . self::UUID . '$/'],
            'entreprise' => ['required', 'array'],
            'entreprise.denomination' => ['required', 'string', 'max:200'],
            'entreprise.siren' => ['nullable', 'string', 'regex:/^\d{9}$/'],
            'entreprise.siret' => ['nullable', 'string', 'regex:/^\d{14}$/'],
            'entreprise.code_postal' => ['nullable', 'string', 'max:10'],
            'entreprise.ville' => ['nullable', 'string', 'max:100'],
            'entreprise.site_web' => ['nullable', 'string', 'max:300'],
            'entreprise.est_media' => ['required', 'boolean'],
            'personne' => ['nullable', 'array'],
            'personne.prenom' => ['nullable', 'string', 'max:100'],
            'personne.nom' => ['required_with:personne', 'string', 'max:100'],
            'personne.fonction' => ['nullable', 'string', 'max:100'],
            'personne.email' => ['nullable', 'email', 'max:254'],
            'personne.telephone' => ['nullable', 'string', 'max:30'],
            'information_art14.version' => ['required', 'string', 'regex:/^information-article-14\/v[0-9]{1,3}$/'],
        ]);
        if ($v->fails() || (($e['siret'] ?? null) !== null && ($e['siren'] ?? null) !== null && substr((string) $e['siret'], 0, 9) !== $e['siren'])) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }
        // SIREN/SIRET : clé de Luhn exigée (RapprochementApporteur ignore les autres ; un identifiant faux créerait un doublon).
        if (($e['siren'] ?? null) !== null && RapprochementApporteur::chiffresLuhn($e['siren'], 9) === null) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }
        if (($e['siret'] ?? null) !== null && ! self::siretValide((string) $e['siret'])) {
            return response()->json(['erreur' => 'corps_invalide'], 422);
        }
        if (array_key_exists('personne', $d) && $d['personne'] === []) {
            return response()->json(['erreur' => 'corps_invalide'], 422); // objet vide : ni personne, ni absence (jamais 500)
        }
        if ($p !== [] && empty($p['email']) && empty($p['telephone'])) {
            return response()->json(['erreur' => 'corps_invalide'], 422); // personne sans moyen de contact : jamais transmise
        }
        if (($e['est_media'] ?? false) === true && ($d['personne'] ?? null) !== null) {
            return response()->json(['erreur' => 'hors_perimetre'], 422); // v1 : pas de journaliste personne
        }

        try {
            return $this->recevoir($request, $d);
        } catch (Throwable $e) {
            return PanneSansCoordonnee::repondre($e, 'reseau-enrichissement-contact en erreur'); // rien n'est mémorisé : la même clé retente
        }
    }

    /** @param  array<string, mixed>  $d  corps validé */
    private function recevoir(Request $request, array $d): JsonResponse
    {
        $cible = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace'))->whereNull('deleted_at')->value('id');
        $reseau = EcartsReseauApporteur::espace();
        if (! is_string($cible) || $reseau === null) {
            return response()->json(['erreur' => 'espace_absent'], 503);
        }
        $refus = $this->apporteur->refus($reseau, $d['apporteur_ref']);
        if ($refus !== null) {
            return $refus;
        }
        // Plafond : avant l'exécuteur (un 4xx y serait mémorisé), après le rejeu et l'opposition (ni l'un ni l'autre n'y compte).
        $nouveau = WorkspaceContext::run($cible, fn (): bool => ! $this->ingest->dejaRecu($cible, $d['event_id'])
            && ! $this->ingest->estOppose($cible, $d['personne']['email'] ?? null, $d['personne']['telephone'] ?? null, ReseauEnrichissementIngest::siren($d['entreprise'])));
        if ($nouveau && $this->ingest->plafondAtteint($d['apporteur_ref'])) {
            return response()->json(['erreur' => 'plafond'], 429);
        }

        return IdempotencePartners::executer(
            $request,
            self::ROUTE,
            fn (): array => [200, WorkspaceContext::run($cible, fn (): string => $this->ingest->recevoir($cible, $d))],
            fn (int $code, ?string $resume): array => $code === 200 ? ['status' => $resume] : ['erreur' => 'refuse'],
        );
    }

    /** SIRET : clé de Luhn, sauf l'exception connue de La Poste (SIREN 356000000 : somme des chiffres multiple de 5). */
    private static function siretValide(string $siret): bool
    {
        if (RapprochementApporteur::chiffresLuhn($siret, 14) !== null) {
            return true;
        }

        return str_starts_with($siret, '356000000') && array_sum(str_split($siret)) % 5 === 0;
    }
}
