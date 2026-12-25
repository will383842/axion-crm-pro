<?php

namespace App\Console\Commands;

use App\Crm\FichesProtegees;
use App\Crm\Opposition\GardeCoordonnees;
use App\Models\Company;
use App\Services\Waterfall\WaterfallOrchestrator;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Enrichit N entreprises de façon SYNCHRONE (test) via le waterfall :
 * dirigeants + CA (annuaire-entreprises), site web (DomainFinder), email/tél
 * (mentions légales), GPS (BAN). Affiche la config MOCK réelle + un résumé.
 */
class ProspectionEnrich extends Command
{
    protected $signature = 'prospection:enrich {--count=20} {--department=} {--workspace=} '
        . '{--tag= : slug de tag — restreint la sélection à un segment tagué (ex. implantation-ro)} '
        . '{--force : repasse sur les fiches DÉJÀ enrichies (après un changement de donnée d\'entrée, ex. site web backfillé). Exige un périmètre.} '
        . '{--refresh-incomplete : reprend aussi les fiches déjà enrichies mais incomplètes (pas de lat/lon, aucun email, ou Google Places en attente)} '
        . '{--with-website : ne sélectionne que les entreprises ayant déjà un site VIVANT (ROI email max)} '
        . '{--shard= : index de partition (0..shards-1) pour exécution distribuée} '
        . '{--shards= : nombre total de partitions (id % shards == shard)}';

    /** `companies.metadata` : `{essais, reprise}` d'une fiche en échec. Retirée au premier passage réussi. */
    private const CLE_ECHEC = 'enrichissement_echec';

    /** L'attente double à chaque échec (1, 2, 4… jours) jusqu'à 2^6 = 64 jours : une fiche cassée ne tient pas la tête de file. */
    private const ECHECS_COMPTES_MAX = 7;

    protected $description = 'Enrichit N entreprises (dirigeants, site, email, tél, GPS) — test synchrone.';

    public function handle(WaterfallOrchestrator $orch): int
    {
        // Lot L0 : hors requête HTTP, le contexte workspace doit être posé
        // EXPLICITEMENT (WorkspaceScope strict + RLS), sinon la sélection
        // Eloquent jette MissingWorkspaceContextException. Même défaut de
        // résolution que prospection:collect : --workspace sinon 1er créé.
        $workspaceId = (string) ($this->option('workspace')
            ?: DB::table('workspaces')->orderBy('created_at')->value('id'));
        if ($workspaceId === '') {
            $this->error('Aucun workspace cible (--workspace=UUID).');

            return self::FAILURE;
        }

        return (int) WorkspaceContext::run($workspaceId, fn (): int => $this->enrichBatch($orch));
    }

    private function enrichBatch(WaterfallOrchestrator $orch): int
    {
        $this->info('Config MOCK réelle (false = source réelle) :');
        foreach ([
            'MOCK_MODE', 'MOCK_INSEE', 'MOCK_ANNUAIRE_ENTREPRISES', 'MOCK_BODACC',
            'MOCK_BAN', 'MOCK_SCRAPERS', 'MOCK_SMTP', 'MOCK_LLM', 'MOCK_PROXIES',
        ] as $f) {
            $v = env($f);
            $this->line("  {$f} = " . ($v === null ? '(défaut)' : var_export($v, true)));
        }
        $this->line('');

        $count = max(1, (int) $this->option('count'));

        // Sharding optionnel (run parallèle supervisé, cf. prospection:find-websites) :
        // partitionne la sélection par id % shards == shard, sans chevauchement entre
        // instances → N runs simultanés sur des machines distinctes, débit ≈ ×N.
        $shards = $this->option('shards') !== null ? max(1, (int) $this->option('shards')) : null;
        $shard = $this->option('shard') !== null ? (int) $this->option('shard') : null;
        if ($shards !== null && ($shard === null || $shard < 0 || $shard >= $shards)) {
            $this->error("--shard doit être dans [0, {$shards}-1] quand --shards est fourni.");

            return self::FAILURE;
        }

        $q = Company::query();
        // Sans cette exclusion, une fiche protégée (que le waterfall refuse)
        // resterait `enriched_at IS NULL` et serait re-choisie à chaque run.
        FichesProtegees::exclure($q);
        if ($this->option('force')) {
            // AUCUN filtre sur enriched_at : on repasse sur les fiches déjà
            // enrichies. Réservé au cas où une DONNÉE D'ENTRÉE a changé — un
            // site web vient d'être backfillé, par exemple : sans site, l'étape
            // mentions légales retourne immédiatement, donc la fiche a été
            // « enrichie » sans que la recherche d'email ait jamais tourné.
            // La garde anti-churn des 7 jours resterait bloquante ici, alors
            // qu'un nouveau passage a cette fois de quoi trouver.
            // À utiliser AVEC --tag : sans filtre, ce serait toute la base.
            if (! $this->option('tag') && ! $this->option('department') && ! $this->option('workspace')) {
                $this->error('--force exige un périmètre (--tag, --department ou --workspace) : sinon la sélection couvre toute la base.');

                return self::FAILURE;
            }
        } elseif ($this->option('refresh-incomplete')) {
            // Élargit la sélection : jamais enrichie OU enrichie mais incomplète.
            // Reste reprenable (enrich() repose enriched_at ; les fiches encore
            // incomplètes seront re-sélectionnées aux prochains passages).
            //
            // Garde-fou anti-churn : les conditions « incomplète » (pas de lat/lon,
            // aucun email, Google Places en attente) ne re-sélectionnent une fiche
            // que si elle n'a pas été touchée depuis > 7 jours. Sans cette borne,
            // une fiche non réparable (ex. lat IS NULL définitif) serait re-choisie
            // en boucle à chaque run sans jamais progresser.
            $q->where(function ($w) {
                $w->whereNull('enriched_at')
                    ->orWhere(function ($stale) {
                        $stale->whereRaw("enriched_at < now() - interval '7 days'")
                            ->where(function ($e) {
                                $e->whereNull('lat')
                                    ->orWhere(function ($mail) {
                                        $mail->whereNull('email_generic')
                                            ->whereNotExists(function ($sub) {
                                                $sub->selectRaw('1')
                                                    ->from('contacts')
                                                    ->whereColumn('contacts.company_id', 'companies.id')
                                                    ->whereNotNull('contacts.email');
                                            });
                                    })
                                    ->orWhereRaw("jsonb_exists(signals, 'google_places_pending')");
                            });
                    });
            });
        } else {
            $q->whereNull('enriched_at');
        }
        // Une fiche en échec garde `enriched_at` vide : sans attente, les mêmes seraient reprises en tête à chaque passage.
        if (! $this->option('force')) {
            $q->whereRaw("COALESCE((metadata -> ? ->> 'reprise')::timestamptz, '-infinity') <= ?::timestamptz", [self::CLE_ECHEC, now()->toIso8601String()]);
        }
        // Progression déterministe + évite un ordre non déterministe qui
        // re-brasserait le même sous-ensemble d'un run à l'autre.
        $q->orderBy('id');
        if ($dept = $this->option('department')) {
            $q->where('department_code', $dept);
        }
        if ($ws = $this->option('workspace')) {
            $q->where('workspace_id', $ws);
        }
        // --tag : restreint la sélection à un SEGMENT tagué (ex. une campagne
        // « implantation-ro ») — sans lui, --count prend les plus anciennes
        // fiches non enrichies de toute la base, jamais une campagne précise.
        if ($tag = $this->option('tag')) {
            $q->whereExists(function ($sub) use ($tag) {
                $sub->selectRaw('1')
                    ->from('company_tag')
                    ->join('tags', 'tags.id', '=', 'company_tag.tag_id')
                    ->whereColumn('company_tag.company_id', 'companies.id')
                    ->where('tags.slug', $tag);
            });
        }
        // --with-website : restreint aux entreprises ayant déjà un site VIVANT
        // (website non vide + statut != 'dead'). Priorise les ~801k fiches avec site
        // (ROI email maximal). Sans le flag → sélection inchangée.
        if ($this->option('with-website')) {
            $q->whereNotNull('website')
                ->where('website', '<>', '')
                ->where('website_status', '<>', 'dead');
        }
        // Sharding : ne conserve que les id de cette partition (appliqué au MÊME $q,
        // donc valable aussi pour la sélection --refresh-incomplete et le fallback).
        if ($shards !== null) {
            $q->whereRaw('id % ? = ?', [$shards, $shard]);
        }
        // Priorité aux entreprises avec des salariés (plus susceptibles d'avoir un site).
        // `clone` obligatoire : le builder est mutable, donc sans lui les contraintes
        // `effectif_range` resteraient posées sur $q et le fallback ci-dessous rejouerait
        // la même requête restreinte — il ne s'élargirait jamais aux NN/00/01.
        $companies = (clone $q)->whereNotNull('effectif_range')
            ->whereNotIn('effectif_range', ['NN', '00', '01'])
            ->limit($count)->get();
        if ($companies->isEmpty()) {
            $companies = $q->limit($count)->get();
        }

        $this->info("Enrichissement de {$companies->count()} entreprises…");
        $site = 0;
        $tel = 0;
        $mail = 0;
        $dir = 0;
        $echecs = 0;
        $panne = false;

        foreach ($companies as $c) {
            try {
                $orch->enrich($c);
            } catch (\Throwable $e) {
                if (GardeCoordonnees::sansReponse($e)) {
                    // Panne générale, pas celle de cette fiche : le lot s'arrête, aucune fiche n'est repoussée.
                    $this->error('Oppositions illisibles, lot arrêté : ' . mb_substr($e->getMessage(), 0, 120));
                    Log::error('prospection:enrich : oppositions illisibles, lot arrêté', ['erreur' => $e::class, 'message' => $e->getMessage()]);
                    $panne = true;

                    break;
                }
                $this->warn("  {$c->siren} ERREUR: " . mb_substr($e->getMessage(), 0, 120));
                $this->noterEchec($c);
                $echecs++;

                continue;
            }
            if (isset($c->metadata[self::CLE_ECHEC])) {
                DB::update('UPDATE companies SET metadata = metadata - ? WHERE id = ? AND workspace_id = ?', [self::CLE_ECHEC, $c->id, $c->workspace_id]);
            }
            $c->refresh();
            $nbDir = DB::table('contacts')->where('company_id', $c->id)->count();
            $email = $c->email_generic
                ?: DB::table('contacts')->where('company_id', $c->id)->whereNotNull('email')->value('email');
            if ($c->website) {
                $site++;
            }
            if ($c->phone) {
                $tel++;
            }
            if ($email) {
                $mail++;
            }
            if ($nbDir > 0) {
                $dir++;
            }

            $this->line(sprintf(
                '  • %-28s | site:%-3s tel:%-3s mail:%-24s dirigeants:%d',
                mb_substr((string) ($c->denomination ?? $c->siren), 0, 28),
                $c->website ? 'OUI' : '—',
                $c->phone ? 'OUI' : '—',
                $email ? mb_substr((string) $email, 0, 24) : '—',
                $nbDir,
            ));
        }

        $n = max(1, $companies->count());
        $this->info(sprintf(
            'RÉSUMÉ : site %d/%d · tél %d/%d · email %d/%d · dirigeants %d/%d',
            $site,
            $n,
            $tel,
            $n,
            $mail,
            $n,
            $dir,
            $n,
        ));
        if ($echecs > 0) {
            $this->error(sprintf('%d fiche%s en échec : non enrichie%2$s, reprise%2$s plus tard.', $echecs, $echecs > 1 ? 's' : ''));
            Log::warning('prospection:enrich : fiches en échec', ['echecs' => $echecs, 'fiches' => $companies->count()]);
        }

        return $panne ? self::FAILURE : self::SUCCESS;
    }

    private function noterEchec(Company $c): void
    {
        $essais = min(self::ECHECS_COMPTES_MAX, (int) ($c->metadata[self::CLE_ECHEC]['essais'] ?? 0) + 1);
        DB::update(
            "UPDATE companies SET metadata = CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE '{}'::jsonb END || jsonb_build_object(?::text, ?::jsonb)
              WHERE id = ? AND workspace_id = ?",
            [self::CLE_ECHEC, json_encode(['essais' => $essais, 'reprise' => now()->addDays(2 ** ($essais - 1))->toIso8601String()], JSON_THROW_ON_ERROR), $c->id, $c->workspace_id],
        );
    }
}
