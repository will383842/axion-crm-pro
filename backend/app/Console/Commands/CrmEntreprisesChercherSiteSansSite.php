<?php

namespace App\Console\Commands;

use App\Crm\FichesProtegees;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Presse\SiteMedia;
use App\Crm\Propositions\ValeurOpposee;
use App\Crm\Sites\CandidatsSite;
use App\Crm\Sites\EssaisFiche;
use App\Crm\Sites\FicheEnvoyable;
use App\Crm\Sites\GardeDisque;
use App\Crm\Sites\PerimetreEnrichissement;
use App\Crm\Sites\PreuveSiren;
use App\Crm\Sites\SiteFiable;
use App\Crm\Sites\VerificationSite;
use App\Crm\Taxonomy;
use App\Services\Domain\DomainFinderService;
use App\Support\WorkspaceContext;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use stdClass;
use Throwable;

/**
 * SITE POUR UNE FICHE SANS SITE (V3-13, V3-14) — gratuit, sans waterfall.
 *
 * Fiches d'un lot (`PerimetreEnrichissement`, 1 à 7) : domaines candidats tirés
 * de la dénomination, de l'enseigne et du sigle (`CandidatsSite::domaines`),
 * retenus SEULEMENT par la preuve du SIREN (`PreuveSiren`).
 *
 *   - prouvé : `website`, `website_method` = `candidat-prouve` (jamais `guess`),
 *     `field_origins` / `field_origins_at` (`website`), marqueurs
 *     `site_entreprise` et `recherche_site` ; `enriched_at` et `updated_at`
 *     ne bougent pas ;
 *   - aucun : marqueur `recherche_site` {etape: candidats, resultat: aucun} ;
 *     la fiche n'est plus reprise ;
 *   - PAS LU (DNS, délai, 5xx, robots.txt illisible : `PreuveSiren::pasLu`) :
 *     aucun résultat n'est écrit, la fiche sera reprise. Le jour de panne est
 *     compté (`EssaisFiche::POSTE_GRATUIT`, une fois par jour) : après trois
 *     jours différents, elle passe après les autres, pour qu'un petit
 *     `--limite` avance ;
 *     `PANNES_MAX` fiches de suite dont aucun candidat n'a pu être lu : le
 *     réseau est en cause, le lot s'arrête. Une fiche déjà connue en panne ne
 *     compte pas dans la série : elle bloquerait chaque lancement ;
 *   - OPPOSÉE (`FicheEnvoyable::opposees`, `ValeurOpposee::organisation`),
 *     avant la lecture ou pendant : ni écrite, ni marquée ; avant, ni lue,
 *     sans prendre une place de `--limite` ;
 *   - sans SIREN : rien ne pourrait être prouvé ; ni lue, ni marquée ;
 *   - site vidé à la main (origine `manual` ou `declared`) : ni lue, ni
 *     marquée, sans prendre une place de `--limite` ;
 *   - fiche devenue protégée ou dotée d'un site entre la lecture et
 *     l'écriture : écartée (même WHERE que la lecture).
 *
 * Prudence : même verrou que `verifier-sites` et `chercher-site-prouve`, même
 * fenêtre de lancement, `GardeDisque` avant chaque paquet (code 4), paquets de
 * 40 fiches, une transaction par paquet. `--dry-run` : sites lus, AUCUNE
 * écriture (un `SELECT count(*)` au même WHERE). Rapport chiffré, sans domaine
 * ni SIREN.
 *
 * Interrupteur `CRM_RECHERCHE_SITE_ACTIVE` (éteint par défaut) : sans lui, la
 * commande refuse d'écrire ; seul `--dry-run` reste possible.
 *
 * ⛔ Pas au calendrier : lancement à la main.
 */
class CrmEntreprisesChercherSiteSansSite extends Command
{
    protected $signature = 'crm:entreprises:chercher-site-sans-site
                            {--lot= : Lot 1 à 7 (obligatoire)}
                            {--dry-run : Essai à blanc : sites lus, rien n\'est écrit}
                            {--limite= : Ne traiter que N fiches au plus}
                            {--jusqua= : Arrêt propre à HH:MM, heure de Paris}
                            {--fiches= : Seulement ces fiches du lot, identifiants séparés par des virgules (200 au plus ; pour crm:enrichissement:avancer)}
                            {--forcer : Passer outre la fenêtre de lancement (essai)}
                            {--paquet=40 : Fiches par paquet et par transaction (1 à 200)}
                            {--delai-domaine-ms=1500 : Attente entre deux requêtes d\'un même domaine (1000 à 60000)}
                            {--timeout=5 : Délai d\'attente d\'une requête, en secondes (1 à 10)}';

    protected $description = 'Fiches sans site d\'un lot : cherche le site par domaines candidats prouvés par le SIREN. Gratuit, ne supprime rien.';

    /** Le verrou de `crm:entreprises:verifier-sites` : jamais deux traitements de sites à la fois. */
    private const VERROU = 'crm:entreprises:verifier-sites:';

    private const METHODE = 'candidat-prouve';

    private const ORIGINE_CHAMP = 'candidat';

    /** Fiches de suite entièrement en panne avant l'arrêt du lot. */
    private const PANNES_MAX = 10;

    private const LIBELLES = [
        'fiches_lues' => 'fiches lues',
        'prouvees' => 'sites prouvés par le SIREN',
        'sans_site' => 'toujours sans site (aucun candidat prouvé)',
        'pas_lues' => 'pas lues (panne du réseau ou du site) : non marquées, à reprendre',
        'sans_siren' => 'ignorées (fiche sans SIREN) : ni lues, ni marquées',
        'opposees' => 'opposées (coordonnée, personne ou organisation opposée) : ni écrites, ni marquées',
        'ecartees' => 'écartées (site vidé à la main, fiche protégée ou site rempli pendant la lecture)',
        'erreurs' => 'erreurs (non marquées)',
        'paquets' => 'paquets validés',
    ];

    /** @var array<string, int> */
    private array $bilan = [];

    /** @var array<int, true> fiches traitées mais NON marquées : la sélection les rend encore, on les saute */
    private array $nonMarquees = [];

    private int $pannesDeSuite = 0;

    private string $workspaceId = '';

    private string $aujourdhui = '';

    public function handle(DomainFinderService $finder): int
    {
        $lot = $this->entier('lot', 1, 7);
        $limite = $this->entier('limite', 1, PHP_INT_MAX);
        $paquet = $this->entier('paquet', 1, 200);
        $delai = $this->entier('delai-domaine-ms', 1000, 60000);
        $timeout = $this->entier('timeout', 1, 10);
        $jusqua = $this->option('jusqua');
        if (! is_int($lot) || $limite === false || ! is_int($paquet) || ! is_int($delai) || ! is_int($timeout)
            || ($jusqua !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $jusqua) !== 1)) {
            $this->error('Options invalides (--lot 1 à 7 obligatoire, --limite ≥ 1, --paquet 1 à 200, --delai-domaine-ms 1000 à 60000, --timeout 1 à 10, --jusqua HH:MM).');

            return self::FAILURE;
        }
        if ($this->option('fiches') !== null && preg_match('/^\d{1,18}(,\d{1,18}){0,199}$/', (string) $this->option('fiches')) !== 1) {
            $this->error('Option invalide : --fiches (identifiants séparés par des virgules, 200 au plus).');

            return self::FAILURE;
        }
        if (! (bool) $this->option('dry-run') && ! (bool) config('crm.enrichissement.recherche_site_active', false)) {
            $this->error('Refus d\'écrire : interrupteur éteint (CRM_RECHERCHE_SITE_ACTIVE=false). Seul --dry-run est possible.');

            return self::FAILURE;
        }
        $forcer = (bool) $this->option('forcer');
        $maintenant = Carbon::now(VerificationSite::FUSEAU);
        if (! $forcer && ($raison = VerificationSite::horsFenetre($maintenant)) !== null) {
            $this->error("Refus de démarrer : hors fenêtre ({$raison}). --forcer pour un essai.");

            return self::FAILURE;
        }
        $this->aujourdhui = $maintenant->toDateString();
        $workspaceId = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace', 'axion-ia'))
            ->whereNull('deleted_at')->value('id');
        if ($workspaceId === null) {
            $this->error('Espace business introuvable.');

            return self::FAILURE;
        }
        $this->workspaceId = (string) $workspaceId;
        $fin = $this->heureDArret($maintenant, $jusqua === null ? null : (string) $jusqua, $forcer);

        return WorkspaceContext::run($this->workspaceId, function () use ($finder, $lot, $limite, $paquet, $delai, $timeout, $fin): int {
            $verrou = self::VERROU . $this->workspaceId;
            if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS ok', [$verrou])->ok) {
                $this->error('Une autre exécution (vérification ou recherche de sites) est en cours : refus.');

                return self::FAILURE;
            }
            try {
                $lecteur = new LecturePageAccueil(1, $timeout, $delai, static function (int $ms): void {
                    if ($ms > 0) {
                        Sleep::usleep($ms * 1000);
                    }
                });

                return $this->parcourir($lot, $limite, $paquet, new PreuveSiren($lecteur, $finder), $fin);
            } finally {
                DB::select('SELECT pg_advisory_unlock(hashtext(?))', [$verrou]);
            }
        });
    }

    private function parcourir(int $lot, ?int $limite, int $paquet, PreuveSiren $preuve, ?CarbonInterface $fin): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $disque = app()->bound(GardeDisque::class) ? app(GardeDisque::class) : GardeDisque::depuisConfig();
        $this->bilan = array_fill_keys(array_keys(self::LIBELLES), 0);
        $avant = $this->compterFiches();
        $this->nonMarquees = [];
        $this->pannesDeSuite = 0;
        $code = self::SUCCESS;
        $seulement = $this->option('fiches') === null ? null : array_map('intval', explode(',', (string) $this->option('fiches')));
        try {
            while (true) {
                if ($fin !== null && Carbon::now(VerificationSite::FUSEAU)->greaterThanOrEqualTo($fin)) {
                    $this->warn('Arrêt à l\'heure demandée : reprise au prochain lancement.');
                    break;
                }
                if ($disque->doitArreter()) {
                    $this->error('Arrêt : disque utilisé à plus de ' . GardeDisque::SEUIL_POURCENT . ' % (ou illisible).');
                    Log::warning('crm:entreprises:chercher-site-sans-site arrêt disque');
                    $code = GardeDisque::CODE_SORTIE;
                    break;
                }
                $combien = $limite === null ? $paquet : min($paquet, $limite - $this->bilan['fiches_lues']);
                if ($combien <= 0) {
                    break;
                }
                $fiches = $this->selectionner($lot, $combien, $seulement) ?: $this->selectionner($lot, $combien, $seulement, true);
                if ($fiches === []) {
                    break;
                }
                $this->traiterPaquet($fiches, $lot, $preuve, $dryRun);
                if ($this->pannesDeSuite >= self::PANNES_MAX) {
                    $this->error('Arrêt, pannes en série : ' . self::PANNES_MAX . ' fiches de suite non lues, le réseau est en cause. Aucune n\'est marquée : relancer plus tard.');
                    Log::warning('crm:entreprises:chercher-site-sans-site arrêt : pannes en série');
                    $code = self::FAILURE;
                    break;
                }
            }
        } catch (Throwable $e) {
            $this->error('INTERROMPU : ' . $e::class . '. Les paquets validés restent.');
            Log::error('crm:entreprises:chercher-site-sans-site interrompu', ['exception' => $e::class]);
            $code = self::FAILURE;
        }
        $apres = $this->compterFiches();
        Log::info('crm.entreprises.chercher_site_sans_site', $this->bilan + ['lot' => $lot, 'dry_run' => $dryRun, 'lignes_avant' => $avant, 'lignes_apres' => $apres]);
        $this->info($dryRun ? '[À BLANC] les sites ont été lus, rien n\'a été écrit.' : 'Recherche appliquée.');
        $this->table(['compteur', 'nombre'], array_map(fn (string $k, string $l): array => [$l, $this->bilan[$k]], array_keys(self::LIBELLES), self::LIBELLES));
        if ($avant !== $apres) {
            $this->error("Comptage des fiches DIFFÉRENT : {$avant} avant, {$apres} après. À examiner.");

            return self::FAILURE;
        }
        $this->line("Comptage des fiches : identique ({$avant} avant, {$apres} après).");

        return $code;
    }

    /**
     * @param  list<int>|null  $seulement  `--fiches`
     * @return list<stdClass>
     */
    private function selectionner(int $lot, int $combien, ?array $seulement, bool $enPanne = false): array
    {
        [$sql, $liaisons] = PerimetreEnrichissement::selectionSql($this->workspaceId, $lot, count($this->nonMarquees) + $combien, $enPanne, $seulement);
        $fiches = array_values(array_filter(DB::select($sql, $liaisons), fn (stdClass $f): bool => ! isset($this->nonMarquees[(int) $f->id])));

        return array_slice($fiches, 0, $combien);
    }

    /** @param  list<stdClass>  $fiches */
    private function traiterPaquet(array $fiches, int $lot, PreuveSiren $preuve, bool $dryRun): void
    {
        $infos = DB::table('companies')->where('workspace_id', $this->workspaceId)->whereNull('deleted_at')
            ->whereIn('id', array_map(static fn (stdClass $f): int => (int) $f->id, $fiches))
            ->selectRaw("id, metadata ->> 'sigle' AS sigle, field_origins ->> 'website' AS origine")->get()->keyBy('id');
        $connues = DB::table('companies AS c')->where('c.workspace_id', $this->workspaceId)->whereNull('c.deleted_at')
            ->whereIn('c.id', array_map(static fn (stdClass $f): int => (int) $f->id, $fiches))
            ->whereRaw(EssaisFiche::nombreSql(EssaisFiche::POSTE_GRATUIT) . ' > 0')->pluck('c.id', 'c.id');
        $trouves = $sirens = $enPanne = [];
        $opposees = $this->ecarterOpposees(array_map(static fn (stdClass $f): int => (int) $f->id, $fiches));
        foreach ($fiches as $f) {
            if (in_array((int) $f->id, $opposees, true)) {
                continue;
            }
            $siren = (string) preg_replace('/\D/', '', (string) $f->siren);
            $ignoree = match (true) {
                strlen($siren) !== 9 => 'sans_siren',
                in_array($infos[$f->id]->origine ?? null, Taxonomy::FIELD_ORIGINS_PROTEGEES, true) => 'ecartees',
                ValeurOpposee::organisation($this->workspaceId, $siren) => 'opposees',
                default => null,
            };
            if ($ignoree !== null) {
                $this->bilan[$ignoree]++;
                $this->nonMarquees[(int) $f->id] = true;

                continue;
            }
            $this->bilan['fiches_lues']++;
            $trouve = null;
            $lus = $pannes = 0;
            foreach (CandidatsSite::domaines($f->denomination, $f->enseigne, $infos[$f->id]->sigle ?? null, null) as $hote) {
                $url = 'https://' . $hote . '/';
                if (($p = $preuve->prouver($siren, $url)) !== null) {
                    $trouve = [$url, $p];
                    break;
                }
                $preuve->pasLu() ? $pannes++ : $lus++;
            }
            $this->pannesDeSuite = $trouve === null && $pannes > 0 && $lus === 0 ? $this->pannesDeSuite + (int) ! isset($connues[$f->id]) : 0;
            if ($trouve === null && $pannes > 0) {
                // Un candidat au moins n'a pas été lu : on ne sait pas, la fiche reste à chercher.
                $this->bilan['pas_lues']++;
                $enPanne[(int) $f->id] = true;
                $this->nonMarquees[(int) $f->id] = true;
                if ($this->pannesDeSuite >= self::PANNES_MAX) {
                    break;
                }

                continue;
            }
            $trouves[(int) $f->id] = $trouve;
            $sirens[(int) $f->id] = $siren;
        }
        $ecrits = [];
        // Une transaction par paquet ; à blanc : aucune écriture, un count au même WHERE.
        if (! $dryRun) {
            DB::beginTransaction();
            DB::statement("SET LOCAL app.conserver_updated_at = 'on'");
        }
        try {
            // Une opposition a pu arriver pendant la lecture des sites.
            $trouves = array_diff_key($trouves, array_flip($this->ecarterOpposees(array_keys($trouves), ! $dryRun)));
            if (! $dryRun) {
                $this->compterPannes(array_keys(array_diff_key($enPanne, array_flip($this->ecarterOpposees(array_keys($enPanne), true)))));
            }
            foreach ($trouves as $id => $trouve) {
                // Relue juste avant d'écrire : la lecture d'un paquet dure plusieurs minutes.
                if ($trouve !== null && ValeurOpposee::organisation($this->workspaceId, $sirens[$id])) {
                    $this->bilan['opposees']++;
                    $this->nonMarquees[$id] = true;

                    continue;
                }
                try {
                    $n = $dryRun ? $this->compterEligibles($id) : DB::transaction(fn (): int => $this->ecrire($id, $lot, $trouve));
                } catch (Throwable $e) {
                    Log::warning('crm:entreprises:chercher-site-sans-site écriture en erreur', ['fiche' => $id, 'exception' => $e::class]);
                    $this->bilan['erreurs']++;
                    $this->nonMarquees[$id] = true;

                    continue;
                }
                if ($dryRun || $n === 0) {
                    $this->nonMarquees[$id] = true;
                } elseif ($trouve !== null) {
                    $ecrits[] = (int) $id;
                }
                $this->bilan[$n === 0 ? 'ecartees' : ($trouve === null ? 'sans_site' : 'prouvees')]++;
            }
            if (! $dryRun) {
                DB::commit();
                RecalculCible::fiches($ecrits, $this->workspaceId);
            }
        } catch (Throwable $e) {
            if (! $dryRun) {
                DB::rollBack();
            }

            throw $e;
        }
        $this->bilan['paquets']++;
    }

    /**
     * Écrit (5.8) : prouvé → `website` et ses marqueurs ; sinon le seul
     * marqueur d'échec. Rien n'est supprimé, `enriched_at` n'est pas touché.
     *
     * @param  array{0: string, 1: string}|null  $trouve  [adresse, preuve]
     */
    private function ecrire(int $id, int $lot, ?array $trouve): int
    {
        $recherche = ['etape' => 'candidats', 'resultat' => $trouve === null ? 'aucun' : 'prouve', 'lot' => $lot, 'le' => $this->aujourdhui, 'v' => CandidatsSite::VERSION];
        if ($trouve === null) {
            return DB::update(
                'UPDATE companies SET metadata = ' . self::sansEssaisSql() . ' || jsonb_build_object(?::text, ?::jsonb) WHERE ' . self::gardeSql(),
                [PerimetreEnrichissement::MARQUEUR, json_encode($recherche, JSON_THROW_ON_ERROR), ...$this->gardeLiaisons($id)],
            );
        }
        $site = ['statut' => SiteMedia::TROUVE_VERIFIE, 'url' => $trouve[0], 'preuve' => $trouve[1], 'origine' => CandidatsSite::ORIGINE, 'le' => $this->aujourdhui, 'v' => VerificationSite::VERSION];

        return DB::update(
            'UPDATE companies
                SET website = ?, website_method = ?,
                    field_origins = ' . self::objetSql('field_origins') . " || jsonb_build_object('website', ?::text),
                    field_origins_at = " . self::objetSql('field_origins_at') . " || jsonb_build_object('website', ?::text),
                    metadata = " . self::sansEssaisSql() . ' || jsonb_build_object(?::text, ?::jsonb, ?::text, ?::jsonb)
              WHERE ' . self::gardeSql(),
            [
                $trouve[0], self::METHODE, self::ORIGINE_CHAMP, Carbon::now('UTC')->toIso8601String(),
                SiteFiable::CLE, json_encode($site, JSON_THROW_ON_ERROR), PerimetreEnrichissement::MARQUEUR, json_encode($recherche, JSON_THROW_ON_ERROR),
                ...$this->gardeLiaisons($id),
            ],
        );
    }

    /**
     * @param  list<int>  $ids
     * @return list<int> les fiches opposées, comptées et sautées
     */
    private function ecarterOpposees(array $ids, bool $verrouiller = false): array
    {
        $opposees = app(FicheEnvoyable::class)->opposees($this->workspaceId, $ids, $verrouiller);
        $this->bilan['opposees'] += count($opposees);
        $this->nonMarquees += array_fill_keys($opposees, true);

        return $opposees;
    }

    /**
     * Les pannes du paquet, seulement pour les fiches restées éligibles (lignes déjà verrouillées par `ecarterOpposees`).
     *
     * @param  list<int>  $ids
     */
    private function compterPannes(array $ids): void
    {
        foreach ($ids as $id) {
            try {
                DB::transaction(function () use ($id): void {
                    if ($this->compterEligibles($id) > 0) {
                        EssaisFiche::compterPannesGratuites($this->workspaceId, [$id]);
                    }
                });
            } catch (Throwable $e) {
                // Un compte manqué ne fait pas perdre les sites trouvés du paquet.
                Log::warning('crm:entreprises:chercher-site-sans-site panne non comptée', ['fiche' => $id, 'exception' => $e::class]);
            }
        }
    }

    private function compterEligibles(int $id): int
    {
        return (int) DB::selectOne('SELECT count(*) AS n FROM companies WHERE ' . self::gardeSql(), $this->gardeLiaisons($id))->n;
    }

    /** `metadata` sans le compteur de pannes : la fiche est finie. */
    private static function sansEssaisSql(): string
    {
        return '(' . self::objetSql('metadata') . " - '" . EssaisFiche::cle(EssaisFiche::POSTE_GRATUIT) . "')";
    }

    /** Une colonne JSON qui n'est pas un objet (« [] ») ne garderait pas la clé ajoutée. */
    private static function objetSql(string $colonne): string
    {
        return "CASE WHEN jsonb_typeof({$colonne}) = 'object' THEN {$colonne} ELSE '{}'::jsonb END";
    }

    /** Fiche vivante, ouverte, diffusible, jamais passée au waterfall, toujours sans site ni origine déclarée, pas encore cherchée, non protégée. */
    private static function gardeSql(): string
    {
        return "id = ? AND workspace_id = ? AND deleted_at IS NULL AND enriched_at IS NULL
                AND insee_ferme_le IS NULL AND insee_non_diffusible_le IS NULL
                AND COALESCE(field_origins ->> 'website', '') NOT IN ('declared', 'manual')
                AND (website IS NULL OR btrim(website) = '')
                AND (metadata -> '" . PerimetreEnrichissement::MARQUEUR . "') IS NULL
                AND " . FichesProtegees::conditionSql('companies.id', null, 'companies.workspace_id');
    }

    /** @return list<int|string> */
    private function gardeLiaisons(int $id): array
    {
        return [$id, $this->workspaceId];
    }

    private function compterFiches(): int
    {
        return (int) DB::table('companies')->where('workspace_id', $this->workspaceId)->whereNull('deleted_at')->count();
    }

    /** L'heure d'arrêt (Paris) : celle demandée, au plus la fin de fenêtre sans --forcer. */
    private function heureDArret(CarbonInterface $maintenant, ?string $jusqua, bool $forcer): ?CarbonInterface
    {
        $finFenetre = $maintenant->copy()->setTimeFromTimeString(VerificationSite::HEURE_FIN);
        if ($jusqua === null) {
            return $forcer ? null : $finFenetre;
        }
        $demandee = $maintenant->copy()->setTimeFromTimeString($jusqua);
        if ($forcer && $demandee->lessThanOrEqualTo($maintenant)) {
            $demandee = $demandee->addDay();
        }

        return ! $forcer && $demandee->greaterThan($finFenetre) ? $finFenetre : $demandee;
    }

    /** Entier dans [$min, $max] ; null si absent ; false si invalide. */
    private function entier(string $nom, int $min, int $max): int|false|null
    {
        $valeur = $this->option($nom);
        if ($valeur === null || $valeur === '') {
            return null;
        }
        if (! is_string($valeur) || preg_match('/^\d{1,18}$/', $valeur) !== 1) {
            return false;
        }
        $n = (int) $valeur;

        return $n >= $min && $n <= $max ? $n : false;
    }
}
