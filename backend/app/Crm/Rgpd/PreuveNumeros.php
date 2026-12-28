<?php

namespace App\Crm\Rgpd;

use App\Crm\Ingest\PersonnesIngestService;
use App\Crm\Ingest\SiteSyncEvent;
use App\Jobs\FermerNumerosJob;
use App\Support\ListeSuppression;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Une opposition générale reçue du site a-t-elle eu ses numéros fermés ? La réponse est écrite sur l'activité de cette opposition (`payload.numeros`) :
 * `a_fermer` à la réception, `traites` quand {@see FermerNumerosJob} est allée au bout. Ni adresse, ni numéro. Sans `traites`, rien ne le prouve : la
 * commande `crm:oppositions:reprendre-numeros` relance la tâche. À appeler dans le contexte de l'espace.
 */
final class PreuveNumeros
{
    private const CLE = 'numeros';

    private const TYPES = ['opt_out', 'newsletter_optout'];

    /** Activité de l'événement lui-même, ou celle posée ici quand l'événement n'en laisse pas (accords d'une personne opposée). */
    private const EVENEMENT = 'site:event:';

    private const REPERE = 'site:numeros:';

    /** À la réception, dans sa transaction. Un message déjà reçu rend la même activité, sans effacer une preuve. */
    public static function demander(string $espace, SiteSyncEvent $event): int
    {
        $lire = static fn (): ?stdClass => DB::table('activities')->where('workspace_id', $espace)->whereIn('external_ref', [self::EVENEMENT . $event->eventId, self::REPERE . $event->eventId])->orderBy('id')->first(['id']);
        $lire() ?? DB::table('activities')->insertOrIgnore([
            'workspace_id' => $espace, 'type' => 'opt_out', 'kind' => 'opt_out', 'occurred_at' => $event->occurredAt, 'person_key' => $event->personKey(),
            'external_ref' => self::REPERE . $event->eventId, 'title' => 'Opposition générale reçue du site', 'payload' => '{}', 'created_at' => now(),
        ]);
        $id = (int) $lire()?->id;
        DB::update("UPDATE activities SET payload = COALESCE(payload, '{}'::jsonb) || jsonb_build_object(?::text, 'a_fermer') WHERE workspace_id = ? AND id = ? AND payload ->> ?::text IS NULL", [self::CLE, $espace, $id, self::CLE]);

        return $id;
    }

    public static function prouver(string $espace, int $activite): void
    {
        DB::update(
            "UPDATE activities SET payload = COALESCE(payload, '{}'::jsonb) || jsonb_build_object(?::text, 'traites', ?::text, ?::text) WHERE workspace_id = ? AND id = ?",
            [self::CLE, self::CLE . '_le', now()->toDateString(), $espace, $activite],
        );
    }

    /**
     * Les oppositions générales reçues entre ces deux moments, sans preuve, la plus ancienne d'abord.
     *
     * @return list<stdClass> `id`, `person_key`, `payload` décodé
     */
    public static function manquantes(string $espace, Carbon $depuis, Carbon $avant, int $max): array
    {
        $lignes = DB::table('activities')->where('workspace_id', $espace)->whereBetween('created_at', [$depuis, $avant])
            ->where(static fn ($q) => $q->whereIn('kind', self::TYPES)->orWhereRaw('payload ->> ?::text IS NOT NULL', [self::CLE]))
            ->where(static fn ($q) => $q->where('external_ref', 'like', self::EVENEMENT . '%')->orWhere('external_ref', 'like', self::REPERE . '%'))
            ->whereRaw("payload ->> ?::text IS DISTINCT FROM 'traites'", [self::CLE])
            ->orderBy('id')->limit($max)->get(['id', 'person_key', 'payload'])
            ->map(static fn (stdClass $l): stdClass => (object) ['id' => (int) $l->id, 'person_key' => $l->person_key, 'payload' => (array) json_decode((string) $l->payload, true)]);

        return array_values($lignes->filter(static fn (stdClass $l): bool => self::generale($l->payload))->all());
    }

    /**
     * Même règle qu'à la réception. Reçue avant cette trace, une opposition ne dit que sa portée et ce qu'elle visait.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function generale(array $payload): bool
    {
        if (isset($payload[self::CLE])) {
            return true;
        }
        $sujet = (string) ($payload['subject_ref'] ?? '');
        $lettre = array_filter(PersonnesIngestService::PREFIXES_DESABONNEMENT_LETTRE, static fn (string $p): bool => str_starts_with($sujet, $p)) !== [];

        return $sujet !== '' && ! $lettre && ! in_array($payload['scope'] ?? null, ['vivier', 'reseau'], true);
    }

    /**
     * L'adresse de cette opposition, si elle est toujours opposée : celle du message, sinon celles que le CRM connaît à la clé de la personne.
     *
     * @param  stdClass  $ligne  rendue par {@see self::manquantes()}
     * @return array{adresse: ?string, connue: bool} `connue` : une adresse a été trouvée, opposée ou non
     */
    public static function adresse(string $espace, stdClass $ligne): array
    {
        $adresses = [$ligne->payload['pending_match']['email'] ?? null];
        foreach ($ligne->person_key === null ? [] : ['personnes', 'contacts'] as $table) {
            // Corbeille comprise : la personne s'est opposée, où que soit sa fiche.
            array_push($adresses, ...DB::table($table)->where('workspace_id', $espace)->where('person_key', $ligne->person_key)->whereNotNull('email')->limit(20)->pluck('email')->all());
        }
        $adresses = array_values(array_unique(array_filter(array_map(static fn (mixed $a): string => mb_strtolower(trim((string) $a)), $adresses))));
        $opposees = $adresses === [] ? [] : DB::table('opt_out')->where('scope', 'business')->whereIn('email_hash', array_map(ListeSuppression::empreinte(...), $adresses))->pluck('email_hash')->all();

        return ['adresse' => array_values(array_filter($adresses, static fn (string $a): bool => in_array(ListeSuppression::empreinte($a), $opposees, true)))[0] ?? null, 'connue' => $adresses !== []];
    }
}
