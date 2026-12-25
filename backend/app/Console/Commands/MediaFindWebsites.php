<?php

namespace App\Console\Commands;

use App\Crm\Medias\MediasOpposes;
use App\Crm\Presse\QualificationPresse;
use App\Models\Media;
use App\Services\Domain\DomainFinderService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Enrichissement L3 des MÉDIAS : trouve le site web des médias sans URL (surtout
 * les titres CPPAP et agences, la plupart des médias NAF/SPEL ayant déjà un site)
 * par devinette de domaine — MÊME moteur {@see DomainFinderService} que les
 * entreprises (le modèle Media expose un alias `denomination` → `name`).
 *
 * REPRENABLE : ne traite que website_status='pending'. Le volume est petit
 * (~5k) → une seule exécution suffit, pas de service systemd nécessaire.
 *
 * Un média opposé, ou dont la fiche l'est (SIREN, adresse, numéro), n'est ni cherché ni modifié : {@see MediasOpposes}, relu avant
 * de valider l'écriture. Un site saisi pendant la recherche est gardé.
 */
class MediaFindWebsites extends Command
{
    protected $signature = 'media:find-websites {--limit=0} {--batch=100}';

    protected $description = 'Trouve le site web des médias (devinette de domaine). Reprenable.';

    public function handle(DomainFinderService $finder): int
    {
        $limit = (int) $this->option('limit');
        $batch = max(50, (int) $this->option('batch'));
        $processed = 0;
        $found = 0;
        $start = microtime(true);

        $lastId = 0;
        $selection = static fn (): Builder => Media::query()
            ->where('website_status', 'pending')
            ->whereNull('website')
            ->whereNotNull('name')
            // Anti-divergence : les médias LIÉS à une entreprise héritent du site
            // de celle-ci (media:sync-from-companies). On ne devine QUE pour les
            // médias autonomes (titres CPPAP, agences) — sans fiche, ou portés
            // par la fiche PROVISOIRE `media:<id>` que l'harmonisation de la
            // presse leur a donnée (elle n'est pas une entreprise éditrice).
            ->whereRaw(QualificationPresse::conditionMediaAutonome('media'));
        $libre = MediasOpposes::clause('media.workspace_id', ['media.siren'], ['media.company_id']);
        $ecartes = MediasOpposes::lire(static fn (): int => $selection()->whereRaw("NOT {$libre}")->count());

        while (true) {
            // Curseur : un média écarté reste `pending`, il ne doit pas revenir sans fin.
            $medias = MediasOpposes::lire(static fn () => $selection()->whereRaw($libre)->where('id', '>', $lastId)->orderBy('id')->limit($batch)->get());
            if ($medias->isEmpty()) {
                break;
            }

            $lastId = (int) $medias->last()->id;
            $groupes = $medias->groupBy('workspace_id')->map(static fn (Collection $g, string $espace): Collection => $g->except(
                MediasOpposes::parmi($espace, 'm.id', MediasOpposes::MEDIA_ET_FICHE, MediasOpposes::DE_MEDIA_ET_FICHE, array_values($g->modelKeys())),
            ));
            $permis = $groupes->flatten(1);
            $ecartes += $medias->count() - $permis->count();

            $urls = $permis->isEmpty() ? [] : $finder->guessDomainsBatch($permis);
            foreach ($groupes as $espace => $groupe) {
                [$tardifs, $nombres] = $this->flushBatch((string) $espace, $groupe, $urls);
                $ecartes += count($tardifs);
                $processed += $nombres[0] ?? 0;
                $found += $nombres[1] ?? 0;
            }

            $elapsed = max(1, (int) round(microtime(true) - $start));
            $this->info("  … {$processed} traités · {$found} sites · " . round($processed / $elapsed, 1) . '/s');
            if ($limit > 0 && $processed >= $limit) {
                break;
            }
        }

        $pct = $processed > 0 ? round($found / $processed * 100, 1) : 0;
        $this->info("✅ Terminé : {$processed} traités · {$found} sites trouvés ({$pct}%) · {$ecartes} écartés (opposition).");

        return self::SUCCESS;
    }

    /**
     * Écrit les médias d'un espace en UNE requête (bulk UPDATE ... FROM VALUES).
     *
     * @param  Collection<int, Media>  $medias
     * @param  array<int, string|null>  $urls
     * @return array{0: list<int>, 1: list<int>} médias opposés entre-temps ; [traités, sites posés]
     */
    private function flushBatch(string $espace, Collection $medias, array $urls): array
    {
        $now = now()->format('Y-m-d H:i:sP');
        $rows = [];
        // Trois placeholders de tête (ordre du SQL) : website_checked_at,
        // enriched_at, updated_at.
        $bindings = [$now, $now, $now];

        foreach ($medias as $m) {
            $url = $urls[$m->id] ?? null;
            $rows[] = '(?::bigint, ?::text, ?::text, ?::text)';
            $bindings[] = $m->id;
            $bindings[] = $url;
            $bindings[] = $url ? 'found' : 'not_found';
            $bindings[] = $url ? 'guess' : null;
        }

        if ($rows === []) {
            return [[], []];
        }

        $values = implode(',', $rows);
        // Un site trouvé ⇒ média enrichi (COALESCE conserve le 1er enriched_at) ;
        // un not_found ne change pas enrich_status. Cohérent avec le backfill migration.
        $sql = "UPDATE media AS m
                SET website = v.website,
                    website_status = v.status,
                    website_method = v.method,
                    website_checked_at = ?::timestamptz,
                    enrich_status = CASE WHEN v.status = 'found' THEN 'enriched' ELSE m.enrich_status END,
                    enriched_at = CASE WHEN v.status = 'found' THEN COALESCE(m.enriched_at, ?::timestamptz) ELSE m.enriched_at END,
                    updated_at = ?::timestamptz
                FROM (VALUES {$values}) AS v(id, website, status, method)
                WHERE m.id = v.id AND m.id = ANY(?::bigint[]) AND m.website IS NULL
                RETURNING v.status";

        return MediasOpposes::ecrire($espace, 'm.id', MediasOpposes::MEDIA_ET_FICHE, MediasOpposes::DE_MEDIA_ET_FICHE, array_values($medias->map(static fn (Media $m): int => $m->id)->all()), static function (string $permis) use ($sql, $bindings): array {
            $statuts = array_column(DB::select($sql, [...$bindings, $permis]), 'status');

            return [count($statuts), count(array_keys($statuts, 'found', true))];
        });
    }
}
