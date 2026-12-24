<?php

namespace App\Crm\Outbound;

use App\Crm\Rgpd\EffacementCoordonneesFiches;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;

/**
 * MC-08 — RETOUR NEUTRE `reseau_enrichissement_pris_en_compte` : la transmission est arrivée. Il ne dit JAMAIS si elle a été acceptée,
 * refusée, opposée ou déjà connue.
 *
 * Rien ne doit se deviner au délai non plus. Le moment ne dépend donc QUE du jour de réception : toutes les transmissions reçues un même
 * jour partent ensemble, le lendemain à partir de 6 h (Paris), décidées ou non. Cette classe ne lit ni le statut ni la décision. L'ordre est
 * celui de l'empreinte de la référence, pas celui d'arrivée. Une seule fois par transmission, jamais recommencé.
 *
 * ⚠️ La base REFUSE encore ce type (`crm_outbound_events_event_type_check`). Pas de migration ici : tant que la contrainte ne le nomme pas,
 * rien n'est mis en file et le journal le dit, une fois. La migration à écrire est dans `docs/contrats/reseau-transmissions-sortant-v1.md`.
 */
final class AccuseTransmissions
{
    public const EVENT_TYPE = 'reseau_enrichissement_pris_en_compte';

    public const CONTRAINTE = 'crm_outbound_events_event_type_check';

    private const HEURE = 6;

    public static function baseAccepte(): bool
    {
        $def = DB::selectOne('SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = ?', [self::CONTRAINTE]);

        return $def !== null && str_contains((string) $def->def, "'" . self::EVENT_TYPE . "'");
    }

    /** @return int nombre d'accusés mis en file */
    public function mettreEnFile(): int
    {
        if (! TransmissionsSortantes::actives()) {
            return 0;
        }
        if (! self::baseAccepte()) {
            if (Cache::add('crm.outbound.accuse_transmission_impossible', 1)) { // la commande passe toutes les 5 minutes
                Log::warning('crm.outbound.accuse_transmission_impossible', ['contrainte' => self::CONTRAINTE, 'type_absent' => self::EVENT_TYPE]);
            }

            return 0;
        }
        $avant = CarbonImmutable::now('Europe/Paris')->subHours(self::HEURE)->startOfDay();

        return DB::transaction(function () use ($avant): int {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['crm_outbound|' . self::EVENT_TYPE]);
            $refs = [];
            foreach (EffacementCoordonneesFiches::espaces() as $ws) {
                foreach (WorkspaceContext::run($ws, static fn (): array => DB::select(
                    "SELECT e.subject_ref AS ref FROM reseau_enrichissements e WHERE e.workspace_id = ?
                     AND NOT EXISTS (SELECT 1 FROM crm_outbound_events o WHERE o.event_type = ? AND o.email_hash = encode(sha256(convert_to(e.subject_ref, 'UTF8')), 'hex'))
                     GROUP BY e.subject_ref HAVING min(e.recu_le) < ?",
                    [$ws, self::EVENT_TYPE, $avant->toIso8601String()],
                )) as $l) {
                    $refs[TransmissionsSortantes::cle((string) $l->ref)] = (string) $l->ref;
                }
            }
            ksort($refs);
            foreach (array_chunk($refs, 500, true) as $lot) {
                DB::table('crm_outbound_events')->insert(array_map(static fn (string $cle, string $ref): array => [
                    'event_id' => (string) Str::uuid(), 'event_type' => self::EVENT_TYPE, 'email_hash' => $cle, 'scope' => 'business', 'origin' => ConsentOutboundRecorder::ORIGIN_CRM,
                    'payload' => json_encode(['subject_ref' => $ref], JSON_THROW_ON_ERROR), 'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ], array_keys($lot), $lot));
            }

            return count($refs);
        });
    }

    /** @return array<string, mixed> ces six champs et rien d'autre */
    public static function corps(stdClass $row): array
    {
        return [
            'schema_version' => ConsentOutboundRecorder::SCHEMA_VERSION,
            'event_id' => (string) $row->event_id,
            'event_type' => self::EVENT_TYPE,
            'subject_ref' => (string) json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['subject_ref'],
            'origin' => (string) $row->origin,
            'occurred_at' => CarbonImmutable::parse((string) $row->created_at)->toIso8601String(),
        ];
    }
}
