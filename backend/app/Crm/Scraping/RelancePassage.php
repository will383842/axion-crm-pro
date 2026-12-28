<?php

namespace App\Crm\Scraping;

use App\Jobs\LaunchZoneScrapingJob;
use App\Models\ScraperRun;
use App\Models\ScrapingCampaign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * « Relancer » un passage en échec ou annulé. On ne relance que ce qu'une tâche sait refaire : une zone lancée depuis la carte, ou une
 * zone d'une collecte encore en cours. Le reste est refusé avec sa raison : une ligne « En attente » que rien ne traite tromperait.
 */
final class RelancePassage
{
    /** Types écrits par les tâches (`campaign`, `coverage_launch`) ; `zone-launch` : ancien nom. */
    private const TYPES = ['campaign', 'coverage_launch', 'zone-launch'];

    /** Ce que la ligne seule permet de dire, sans lire la collecte : l'écran cache « Relancer » quand la réponse n'est pas `null`. */
    public static function refusDeLaLigne(ScraperRun $run): ?string
    {
        $demande = $run->request_payload ?? [];

        return match (true) {
            ! in_array($demande['type'] ?? null, self::TYPES, true) => 'Ce passage a complété une fiche : il ne se relance pas d’ici. Relancez l’enrichissement depuis la fiche de l’entreprise.',
            ! in_array($run->source, EtapesCollecte::SOURCES_BACKEND, true) => 'Cette source n’est pas en service : la relancer ne donnerait rien.',
            self::zone($run) === '' => 'Le département de ce passage n’est pas connu : relancez la zone depuis la carte.',
            ($run->response_payload['motif_arret'] ?? null) === EtapesCollecte::MOTIF_PAUSE => 'Cette zone attend la fin de la pause : elle repart avec « Reprendre » sur la collecte.',
            default => null,
        };
    }

    public static function refus(ScraperRun $run): ?string
    {
        $refus = self::refusDeLaLigne($run);
        if ($refus !== null || ! self::estDeCollecte($run)) {
            return $refus;
        }

        return ScrapingCampaign::find($run->campaign_id)?->status === 'running' ? null
            : 'La collecte de ce passage n’est plus en cours : reprenez-la, ou dupliquez-la.';
    }

    /**
     * Crée la ligne « En attente » et la tâche qui la remplira. Mise en file impossible : la ligne passe en échec, et l'erreur remonte.
     * Deux demandes pour le même passage : tant que la première relance attend ou tourne, la seconde rend cette relance, sans rien lancer.
     */
    public static function lancer(ScraperRun $run): ScraperRun
    {
        [$nouveau, $tache, $place] = DB::transaction(static function () use ($run): array {
            // Le passage d'origine est verrouillé : deux clics passent l'un après l'autre.
            $demande = ScraperRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail()->request_payload ?? [];
            $dejaRelance = ($demande['relance_vers'] ?? null) === null ? null
                : self::enRoute()->whereKey($demande['relance_vers'])->first();
            if ($dejaRelance !== null) {
                return [$dejaRelance, null, null];
            }
            unset($demande['relance_vers']);
            $campagne = self::estDeCollecte($run) ? ScrapingCampaign::query()->whereKey($run->campaign_id)->lockForUpdate()->firstOrFail() : null;
            // La même zone de la même collecte attend ou tourne déjà sous une autre ligne.
            $dejaEnRoute = $campagne === null ? null : self::enRoute()->where('campaign_id', $campagne->id)->where('source', $run->source)
                ->whereRaw(EtapesCollecte::zoneSql('scraper_runs') . ' = ?', [self::zone($run)])->first();
            if ($dejaEnRoute !== null) {
                return [$dejaEnRoute, null, null];
            }
            $nouveau = ScraperRun::create([
                'workspace_id' => $run->workspace_id,
                'campaign_id' => $campagne?->id,
                'company_id' => $run->company_id,
                'source' => $run->source,
                'status' => 'pending',
                'started_at' => now(),
                'request_payload' => ['relance' => true] + $demande,
            ]);
            $run->update(['request_payload' => ['relance_vers' => $nouveau->id] + $demande]);
            $tache = new LaunchZoneScrapingJob(
                (string) $run->workspace_id,
                self::zone($run),
                $demande['naf'] ?? null,
                $demande['size_category'] ?? null,
                (int) ($demande['limit'] ?? 100),
                $campagne?->id,
                $run->source,
                // Un ancien passage de la carte ne dit pas s'il enrichissait : dans le doute, non.
                (bool) ($demande['enrich'] ?? $campagne !== null),
            );
            $tache->passageId = $nouveau->id;
            $tache->relance = true;
            $tache->pourEspace((string) $run->workspace_id)->auDepart($campagne?->jetonDepart());

            // La zone relancée prend sa place dans le rythme de la collecte, comme les autres.
            return [$nouveau, $tache, $campagne === null ? null : EtapesCollecte::prendreUnePlace($campagne, $campagne->runs_total)];
        });

        if ($tache === null) {
            return $nouveau;
        }

        try {
            dispatch($tache->delay($place));
        } catch (\Throwable $e) {
            Log::error('Relance d’un passage : mise en file impossible.', ['run_id' => $nouveau->id, 'exception' => $e::class]);
            $nouveau->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'La file de travail ne répond pas : passage non lancé.']);
            throw $e;
        }

        return $nouveau;
    }

    /**
     * Les passages qui attendent ou tournent vraiment. « En cours » depuis plus longtemps que le délai de la tâche (30 min) : elle a été tuée, la ligne ne
     * doit pas empêcher de relancer.
     *
     * @return Builder<ScraperRun>
     */
    private static function enRoute(): Builder
    {
        return ScraperRun::query()->where(static fn (Builder $q) => $q->where('status', 'pending')
            ->orWhere(static fn (Builder $q) => $q->where('status', 'running')->where('started_at', '>', now()->subMinutes(35))));
    }

    private static function estDeCollecte(ScraperRun $run): bool
    {
        return ($run->request_payload['type'] ?? null) === 'campaign';
    }

    private static function zone(ScraperRun $run): string
    {
        $demande = $run->request_payload ?? [];
        $code = $demande['department'] ?? $demande['zone']['code'] ?? '';

        return is_scalar($code) ? (string) $code : '';
    }
}
