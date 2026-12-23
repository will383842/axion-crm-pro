<?php

namespace App\Crm\Ingest;

use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Illuminate\Support\Facades\DB;

/**
 * V4-13 — réception de `reseau_attribution_historique` (schéma 4) sur `POST /api/internal/site-sync` : un changement
 * d'état de l'attribution d'une entreprise à un apporteur, rangé dans `reseau_apporteur_historique` (V4-12).
 *
 * - Traité À PART de `SiteSyncEvent` : pas de personne, et jamais dans l'espace commercial. Il va dans l'espace
 *   « reseau-apporteurs », sous `WorkspaceContext` (RLS).
 * - Clés FERMÉES aux deux niveaux : tout champ en trop (nom, montant…) = 422, rien n'est écrit.
 * - Interrupteur `CRM_INGEST_RESEAU_ENABLED` fermé (défaut) = 503 : la ligne reste en attente côté site.
 * - Rejeu identique = sans effet. Même `event_id` avec un contenu différent = 422 `event_id_contenu_different`.
 * - Apporteur pas encore connu : la ligne est gardée quand même (pas de clé étrangère).
 */
final class ReseauAttributionIngest
{
    public const EVENT_TYPE = 'reseau_attribution_historique';

    public const SCHEMA_VERSION = 4;

    /**
     * Les 8 états convenus avec le site (mêmes valeurs que le CHECK de la table).
     *
     * L'ORDRE COMPTE : c'est le rang du cycle de vie, qui départage deux états de même date à la lecture. D'abord
     * l'ouverture, puis ce qui la prolonge ou la réattribue, enfin ce qui la termine. À confirmer avec le site ;
     * même ordre dans `docs/contrats/synchro-site-crm.md` (un test compare les deux).
     */
    public const ETATS = ['declaree', 'reservee', 'validee', 'etendue', 'affectee', 'forcee', 'echue', 'reprise'];

    private const CLES = ['schema_version', 'event_id', 'event_type', 'occurred_at', 'subject_ref', 'payload'];

    private const CLES_PAYLOAD = ['siren', 'siret', 'etat', 'le', 'apporteur_ref'];

    /** @param  array<mixed>  $brut */
    public static function concerne(array $brut): bool
    {
        return ($brut['event_type'] ?? null) === self::EVENT_TYPE;
    }

    /**
     * @param  array<mixed>  $brut
     *
     * @throws SiteSyncRejection
     */
    public function recevoir(array $brut): IngestOutcome
    {
        if (! filter_var(config('crm.ingest.reseau_enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            throw SiteSyncRejection::unavailable(
                'reseau_ingest_disabled',
                'La réception du réseau est fermée (CRM_INGEST_RESEAU_ENABLED). La ligne reste en attente côté site.',
            );
        }

        $ligne = self::valider($brut);

        $espace = DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->whereNull('deleted_at')->value('id');
        if (! is_string($espace)) {
            throw SiteSyncRejection::unavailable('workspace_missing', 'Espace du réseau introuvable.');
        }

        return WorkspaceContext::run($espace, function () use ($espace, $ligne): IngestOutcome {
            // Un seul ordre atomique : deux envois simultanés ne font jamais deux lignes.
            if (DB::table('reseau_apporteur_historique')->insertOrIgnore(['workspace_id' => $espace] + $ligne) === 1) {
                return new IngestOutcome(status: IngestOutcome::CREATED);
            }

            $identique = DB::table('reseau_apporteur_historique')->where('workspace_id', $espace)->where($ligne)->exists();
            if (! $identique) {
                throw SiteSyncRejection::invalid('event_id_contenu_different', 'event_id déjà reçu avec un contenu différent : rien n\'a été modifié.');
            }

            return new IngestOutcome(status: IngestOutcome::IDEMPOTENT);
        });
    }

    /**
     * @param  array<mixed>  $brut
     * @return array{event_id: string, apporteur_ref: string, siren: string, siret: ?string, etat: string, survenu_le: string}
     */
    private static function valider(array $brut): array
    {
        self::clesFermees($brut, self::CLES, 'racine');
        if (($brut['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            throw SiteSyncRejection::invalid('unsupported_schema_version', 'Version de schéma non supportée pour ' . self::EVENT_TYPE . ' (attendu : ' . self::SCHEMA_VERSION . ').');
        }
        $eventId = self::texte($brut, 'event_id', '/^[A-Za-z0-9_:.-]{8,128}$/D', 'invalid_event_id');
        self::texte($brut, 'subject_ref', '/^site:\S{1,200}$/D', 'invalid_subject_ref');
        self::date($brut['occurred_at'] ?? null, 'occurred_at');

        $p = $brut['payload'] ?? null;
        if (! is_array($p)) {
            throw SiteSyncRejection::invalid('invalid_type', '« payload » doit être un objet.');
        }
        self::clesFermees($p, self::CLES_PAYLOAD, 'payload');

        $siren = self::texte($p, 'siren', '/^\d{9}$/D', 'invalid_siren');
        $siret = ($p['siret'] ?? null) === null ? null : self::texte($p, 'siret', '/^' . $siren . '\d{5}$/D', 'invalid_siret');

        return [
            'event_id' => $eventId,
            'apporteur_ref' => strtolower(self::texte($p, 'apporteur_ref', '/^site:apporteur:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', 'invalid_apporteur_ref')),
            'siren' => $siren,
            'siret' => $siret,
            'etat' => self::texte($p, 'etat', '/^(' . implode('|', self::ETATS) . ')$/D', 'unknown_etat'),
            'survenu_le' => self::date($p['le'] ?? null, 'payload.le'),
        ];
    }

    /**
     * @param  array<mixed>  $donnees
     * @param  list<string>  $permises
     */
    private static function clesFermees(array $donnees, array $permises, string $ou): void
    {
        $inconnues = array_values(array_map('strval', array_diff(array_keys($donnees), $permises)));
        if ($inconnues !== []) {
            throw SiteSyncRejection::invalid('unknown_field', "Champ(s) inconnu(s) dans « {$ou} » : " . implode(', ', $inconnues) . '.', ['unknown' => $inconnues]);
        }
    }

    /** @param  array<mixed>  $donnees */
    private static function texte(array $donnees, string $cle, string $motif, string $code): string
    {
        $valeur = $donnees[$cle] ?? null;
        if (! is_string($valeur) || preg_match($motif, $valeur) !== 1) {
            // La valeur reçue n'est jamais répétée : elle finirait dans le journal.
            throw SiteSyncRejection::invalid($code, "« {$cle} » absent ou hors contrat.");
        }

        return $valeur;
    }

    /** Date ISO 8601 avec fuseau, ou jour seul (alors minuit à Paris). Rendue en UTC, décalage explicite. */
    private static function date(mixed $valeur, string $ou): string
    {
        if (is_string($valeur)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})(T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2}))?$/D', $valeur, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            try {
                return (new DateTimeImmutable($valeur, new DateTimeZone('Europe/Paris')))
                    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
            } catch (Exception) {
                // Heure impossible : même refus que ci-dessous.
            }
        }

        throw SiteSyncRejection::invalid('invalid_date', "« {$ou} » n'est pas une date ISO 8601 valide.");
    }
}
