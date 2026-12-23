<?php

namespace App\Crm\Outbound;

use App\Socle\Alertes\Alerte;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * MC-08 — le site a 72 heures. À chaque passage de `crm:flush-outbound`, AVANT tout refus de réglage (adresse ou secret absents) :
 *  - message non acquitté 24 h après sa mise en file : une ALERTE, une seule fois par message, marquée quand elle est partie ;
 *  - 72 h après le geste : une ligne de suivi par message, acquitté ou non, au journal et sur la ligne elle-même.
 *
 * Aucune donnée personnelle : l'identifiant de l'événement, son type, son état, un nombre d'heures. `updated_at` n'est pas touché :
 * `crm:canaux:etat` y lit la date d'un abandon.
 */
final class SuiviTransmissions
{
    public const ALERTE_HEURES = 24;

    public const SUIVI_HEURES = 72;

    private const GESTE = "COALESCE((payload ->> 'geste_le')::timestamptz, created_at)";

    /** @return array{alertes: int, suivis: int} nombre de messages */
    public function passer(): array
    {
        if (! TransmissionsSortantes::actives()) {
            return ['alertes' => 0, 'suivis' => 0];
        }

        return ['alertes' => $this->alerter(), 'suivis' => $this->suivre()];
    }

    private function alerter(): int
    {
        $partis = 0;
        foreach (['Oppositions de personnes transmises' => ['consent_optout', 'erasure'], 'Retours neutres de transmissions' => [AccuseTransmissions::EVENT_TYPE]] as $objet => $types) {
            $ids = self::messages()->whereIn('event_type', $types)->where('status', '<>', 'sent')->where('created_at', '<=', now()->subHours(self::ALERTE_HEURES))
                ->whereRaw("payload ->> 'alerte_24h_le' IS NULL")->orderBy('id')->pluck('event_id')->all();
            if ($ids === []) {
                continue;
            }
            $partie = app(Alerte::class)->envoyer( // ne lève jamais
                $objet . ' : le site n’a pas accusé réception',
                count($ids) . ' message(s) attendent depuis plus de ' . self::ALERTE_HEURES . ' h (délai à tenir : ' . self::SUIVI_HEURES . ' h). Vérifier le site et les réglages d’émission.',
                'crm',
                'critique',
                null,
                ['messages' => count($ids), 'event_ids' => array_slice($ids, 0, 50)],
            );
            // Ni partie, ni au journal seul (canal éteint, règle du socle) : absorbée ou en panne, elle est rejouée au passage suivant.
            if ($partie || ! filter_var(config('alertes.actif', false), FILTER_VALIDATE_BOOLEAN)) {
                $this->marquer($ids, ['alerte_24h_le' => now()->toIso8601String()]);
                $partis += count($ids);
            }
        }

        return $partis;
    }

    private function suivre(): int
    {
        $lignes = self::messages()->whereRaw(self::GESTE . ' <= ?', [now()->subHours(self::SUIVI_HEURES)->toIso8601String()])
            ->whereRaw("payload ->> 'suivi_72h_le' IS NULL")->orderBy('id')->selectRaw('event_id, event_type, status, sent_at, ' . self::GESTE . ' AS geste')->get();
        foreach ($lignes as $l) {
            $etat = match ((string) $l->status) {
                'sent' => 'acquitte',
                'gave_up' => 'abandonne',
                default => 'en_attente',
            };
            $heures = (int) CarbonImmutable::parse((string) $l->geste)->diffInHours($l->sent_at === null ? now() : CarbonImmutable::parse((string) $l->sent_at));
            $dansLeDelai = $etat === 'acquitte' && $heures < self::SUIVI_HEURES;
            $this->marquer([(string) $l->event_id], ['suivi_72h_le' => now()->toIso8601String(), 'suivi_72h_etat' => $etat]);
            Log::log($dansLeDelai ? 'info' : 'error', 'crm.outbound.transmission_suivi_72h', ['event_id' => (string) $l->event_id, 'event_type' => (string) $l->event_type, 'etat' => $etat, 'heures' => $heures, 'dans_le_delai' => $dansLeDelai]);
        }

        return $lignes->count();
    }

    private static function messages(): Builder
    {
        return DB::table('crm_outbound_events')->whereRaw("payload ->> 'subject_ref' LIKE ?", [TransmissionsSortantes::PREFIXE . '%']);
    }

    /**
     * @param  array<mixed>  $eventIds
     * @param  array<string, string>  $marques
     */
    private function marquer(array $eventIds, array $marques): void
    {
        foreach (array_chunk($eventIds, 500) as $lot) {
            DB::update('UPDATE crm_outbound_events SET payload = payload || ?::jsonb WHERE event_id = ANY(?::uuid[])', [json_encode($marques, JSON_THROW_ON_ERROR), '{' . implode(',', $lot) . '}']);
        }
    }
}
