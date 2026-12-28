<?php

namespace App\Jobs;

use App\Crm\Collecte\AlertesCollecte;
use App\Crm\Collecte\IngestionCommerciauxCollectes;
use App\Crm\Collecte\Moteur\Decouverte;
use App\Crm\Collecte\Moteur\Extraction;
use App\Crm\Collecte\Moteur\LecturesDuJour;
use App\Crm\Collecte\Moteur\NormaliseFiche;
use App\Crm\Collecte\Moteur\PresenceSurSite;
use App\Crm\Collecte\Moteur\Rythme;
use App\Crm\Collecte\Moteur\Transport;
use App\Crm\Collecte\NoticeCollecte;
use App\Crm\Collecte\Recette\RecetteCourante;
use App\Crm\Collecte\Recette\ValidateurRecette;
use App\Crm\Collecte\ReglagesSite;
use App\Jobs\Concerns\RunsInWorkspace;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Throwable;

/**
 * V2-15 — PASSAGE RÉEL d'une recette sur un site (mode `reel`), gardé de bout en bout.
 *
 * Refusé AVANT toute lecture (aucune requête vers le site) si : l'interrupteur `COLLECTE_SITES_REEL_ENABLED` est fermé,
 * la notice publique (route `notice.collecte`) ou la mention au registre des traitements est absente (V2-12), la notice est incomplète, le site
 * n'est pas `actif`, ou la recette est absente ou invalide.
 *
 * - Plafond PAR SITE : `plafond_passage` (ce passage) et `plafond_jour` (compte du jour, via `Rythme`).
 * - Reprise idempotente : le passage se reprend par son identifiant ; une clé de dédoublonnage (site, jour de Paris) empêche
 *   un second passage planifié le même jour ; l'ingestion ne crée jamais deux fois la même page. Un lancement planifié hors de la
 *   plage du site n'ouvre rien : il ne consomme pas la clé, le lancement suivant peut servir le site. Site déjà en lecture : la clé est rendue.
 * - Une seule lecture à la fois par site : le verrou est repoussé avant chaque requête (`LecturesDuJour`) ; perdu, le passage s'arrête en `pause`.
 * - Détection de casse PAR TRANCHE de N fiches (réglage du site `tranche_casse`, défaut 50) : le remplissage de chaque
 *   champ de la tranche est comparé à `remplissage_reference` ; en dessous de la moitié de la référence, arrêt
 *   « recette_a_reparer » et la tranche n'est PAS ingérée (données douteuses).
 * - V3-10 : après un passage COMPLET (réussi, sans arrêt, toutes les pages lues, aucune fiche rejetée), la page de chaque fiche
 *   non revue est RELUE au rythme du site : 404 ou 410, elle est datée « plus sur le site » ; 200, elle ne l'est pas ; toute autre
 *   issue rend le passage incomplet. Passage incomplet : personne n'est daté, `motif_arret` / `presence_complete` le disent.
 * - V2-15b : pause ou arrêt demandé à l'écran, vu avant CHAQUE requête : le site n'est plus lu après la page en cours, et les fiches déjà lues
 *   sont ingérées. L'état écrit par l'écran reste tel quel.
 * - REPRISE d'un gros site : temps de lecture épuisé, plage fermée ou plafond du jour = `pause`, jamais `reussi`. Le passage garde dans ses compteurs combien de
 *   pages de fiches sont traitées (`reprise_position`, exploitables ou non) et l'empreinte de la dernière (`reprise_ancre`) ; la reprise les saute.
 *   La liste trouvée est gardée 7 jours en cache : perdue, elle est relue, sans relire une fiche. Recette modifiée : lecture depuis le début.
 *   Compteurs et plafond du passage s'additionnent. Arrêt brutal pendant une reprise : `pause` aussi, au dernier repère.
 * - Arrêt du serveur : le passage se met en pause avant sa requête suivante, la planification horaire le relance. Elle reprend aussi
 *   seule un passage planifié arrêté faute de temps.
 * Aucune prise de contact (D9), aucune suppression : seuls des ajouts et la clôture du passage.
 *
 * @phpstan-import-type EtatListe from Decouverte
 *
 * @phpstan-type Reprise array{position: int, ancre: int, total: int, elements: int, fiches: int, incomplet: bool, liste: EtatListe|null}
 * @phpstan-type Suite array{position: int, ancre: int, total: int, elements: int, incomplet: bool, liste: EtatListe|null}
 * @phpstan-type Relecture Closure(array<string, list<string>>): array{presentes: list<string>, supprimees: list<string>, motif: ?string, requetes: int, refus: int}
 */
class PassageRecetteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace, SerializesModels;

    public const TRANCHE_DEFAUT = 50;

    /** Une tranche est cassée si un champ rempli à la référence tombe sous cette part de la référence. */
    public const SEUIL_CASSE = 0.5;

    private const CHAMPS = ['nom', 'prenom', 'telephone', 'email', 'code_postal', 'ville', 'departement', 'region', 'secteur'];

    /** Pourquoi une lecture menée au bout n'a donné aucune fiche (`motif_arret`, mis en phrase par l'écran). */
    public const CAUSES_ECHEC = ['robots_interdit', 'site_en_panne', 'aucune_fiche'];

    private const REFUS_SITE = ['http_403', 'http_429', 'defi', 'robots_acces', 'robots_delai'];

    /** Motif d'arrêt interne : pause ou arrêt demandé à l'écran. Jamais écrit en base (l'écran a déjà posé le sien). */
    private const INTERRUPTION = 'interruption_demandee';

    /** Le conteneur s'arrête (SIGTERM reçu par l'exécuteur) : pause avec repère, reprise par la planification. */
    private const ARRET_SERVEUR = 'arret_serveur';

    public int $tries = 1;

    /** Sous le `retry_after` de la file (`config/queue.php`) : sinon la file relance un passage encore en cours (copie en double). */
    public int $timeout = 590;

    /** Budget de lecture (secondes) : au-delà, arrêt propre « duree_max » (issue `pause`), le passage reprend au suivant. */
    public const DUREE_MAX = 540;

    /** Plancher du budget du transport (secondes). */
    private const BUDGET_MIN = 30;

    /** Durée de garde de la liste trouvée, pour la reprise (secondes). */
    private const LISTE_GARDEE = 7 * 86400;

    /** Où en est un passage en pause ; retirés à sa fin. */
    private const CLES_REPRISE = ['reprise_elements', 'reprise_position', 'reprise_ancre', 'reprise_total', 'reprise_version', 'reprise_incomplet'];

    /** Re-passage hebdomadaire : la semaine est revérifiée au moment de lire. Hors constructeur : un job déjà en file garde `false`. */
    public bool $repassage = false;

    /** @var array<string, int> compteurs des lectures précédentes du même passage (vide : première lecture) */
    private array $avant = [];

    public function __construct(public readonly string $siteId, public readonly ?string $passageId = null, public readonly string $declencheur = 'planifie') {}

    public function commeRepassage(): static
    {
        $this->repassage = true;

        return $this;
    }

    /** Ce qui manque à l'application pour tout passage réel, quel que soit le site (V2-12), ou null. */
    public static function prealable(): ?string
    {
        return match (true) {
            ! Route::has('notice.collecte') => 'notice_absente',
            ! is_file(base_path('../docs/crm/registre-traitements-collecte.md')) => 'registre_absent',
            NoticeCollecte::manques() !== [] => 'notice_incomplete',
            default => null,
        };
    }

    /** Motif de refus, ou null si le passage peut partir. Pas d'accès base. */
    public static function refus(?\stdClass $site): ?string
    {
        return match (true) {
            config('collecte.sites_reel_enabled') !== true => 'interrupteur_ferme',
            self::prealable() !== null => self::prealable(),
            $site === null => 'site_inconnu',
            $site->statut !== 'actif' => 'site_non_actif',
            default => null,
        };
    }

    /** Le site est-il ouvert maintenant (jours et plage horaire seulement ; les plafonds se jugent pendant le passage) ? */
    public static function ouvert(\stdClass $site): bool
    {
        return (new Rythme(EssaiRecetteJob::reglagesDuRythme($site)))->peutDemander();
    }

    /** Pourquoi ce site ne se lit pas maintenant (jours, plage horaire), en clair, ou null. Même raison à l'essai et à l'analyse. */
    public static function refusHoraire(\stdClass $site): ?string
    {
        return self::ouvert($site) ? null : 'ce site ne se lit que dans sa plage horaire (' . $site->plage_horaire . ', heure de Paris) et ses jours autorisés';
    }

    /**
     * Sites actifs à lancer maintenant : ouverts, et sans passage planifié aujourd'hui.
     * `$repassage` : seulement les sites déjà collectés, et sans passage planifié depuis lundi.
     *
     * @return list<string>
     */
    public static function aServir(string $espace, bool $repassage = false): array
    {
        $sites = DB::table('collecte_sites')->where('workspace_id', $espace)->where('statut', 'actif')
            ->when($repassage, fn ($q) => $q->whereIn('id', DB::table('commerciaux_collectes_sources')->where('workspace_id', $espace)->select('site_id')))
            ->orderBy('id')->get()->each(self::avertirPlageJamaisServie(...))->filter(self::ouvert(...));
        $cles = $sites->flatMap(fn (\stdClass $site): array => self::cles((string) $site->id, $repassage))->all();
        $servis = DB::table('collecte_passages')->where('workspace_id', $espace)->whereIn('dedup_key', $cles)->pluck('site_id')->all();

        return array_values(array_diff($sites->pluck('id')->map(strval(...))->all(), $servis));
    }

    /**
     * Relance les passages mis en pause par l'arrêt du serveur, et les passages planifiés arrêtés faute de temps (budget, durée, plage,
     * plafond du jour), sur les sites encore actifs, ouverts et sous leur plafond du jour. Un refus du site ou une pause demandée ne
     * repart jamais seul.
     *
     * @return list<string> les sites relancés ou dont la reprise attend déjà
     */
    public static function reprendreApresArret(string $espace): array
    {
        // Reprise déjà demandée et pas encore finie : pas de second lancement sur le même site.
        $relances = DB::table('collecte_passages')->where('workspace_id', $espace)->where('mode', 'reel')->where('issue', 'en_cours')
            ->where('motif_arret', 'reprise_demandee')->whereNotNull('site_id')->pluck('site_id')->map(strval(...))->all();
        $pauses = static fn () => DB::table('collecte_passages')->where('workspace_id', $espace)->where('mode', 'reel')
            ->where('issue', 'pause')
            ->where(fn ($q) => $q->where('motif_arret', self::ARRET_SERVEUR)
                ->orWhere(fn ($q2) => $q2->where('declencheur', 'planifie')->whereIn('motif_arret', ['budget', 'duree_max', 'hors_plage', 'plafond_jour', 'planification_eteinte'])));
        foreach ($pauses()->whereNotNull('site_id')->orderBy('debut_le')->get(['id', 'site_id']) as $p) {
            $site = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $p->site_id)->first();
            if (self::refus($site) !== null || $site === null || ! self::ouvert($site)) {
                continue;
            }
            if (in_array((string) $p->site_id, $relances, true)) {
                continue;
            }
            // Plafond du jour déjà atteint (sans réglage : 1000, comme le rythme) : rien à lire avant demain.
            if (LecturesDuJour::faits($espace, (string) $p->site_id) >= (int) ($site->plafond_jour ?? 1000)) {
                $relances[] = (string) $p->site_id;

                continue;
            }
            if ($pauses()->where('id', $p->id)->update(['issue' => 'en_cours', 'motif_arret' => 'reprise_demandee', 'fin_le' => null]) === 1) {
                dispatch((new self((string) $p->site_id, (string) $p->id))->pourEspace($espace)->onQueue('scrape:sites'));
                $relances[] = (string) $p->site_id;
            }
        }

        return array_values($relances);
    }

    /** Plage enregistrée avant le refus de `ReglagesSite` et sans aucune heure pile : jamais servie, dit au journal une fois par jour. */
    private static function avertirPlageJamaisServie(\stdClass $site): void
    {
        if (! ReglagesSite::contientHeurePile((string) $site->plage_horaire)
            && Cache::add('collecte:plage-jamais-servie:' . $site->id . ':' . CarbonImmutable::now(LecturesDuJour::FUSEAU)->format('Ymd'), 1, 2 * 86400)) {
            Log::warning('Collecte : la plage horaire de ce site ne contient aucune heure pile, le planificateur ne le lira jamais. Corriger la plage dans ses réglages.', ['site_id' => $site->id, 'plage_horaire' => $site->plage_horaire]);
        }
    }

    /**
     * Clés des passages planifiés qui comptent déjà : celle du jour, ou celles depuis lundi pour le re-passage.
     *
     * @return list<string>
     */
    private static function cles(string $site, bool $semaine): array
    {
        $aujourdhui = CarbonImmutable::now(LecturesDuJour::FUSEAU);
        $cles = [];
        for ($i = $semaine ? $aujourdhui->dayOfWeekIso - 1 : 0; $i >= 0; $i--) {
            $cles[] = self::cle($site, $aujourdhui->subDays($i));
        }

        return $cles;
    }

    /** Le jour est celui de Paris, comme la plage des sites : en UTC, une plage qui commence à minuit donnerait deux passages. */
    private static function cle(string $site, CarbonImmutable $jour, string $prefixe = 'passage'): string
    {
        return $prefixe . ':' . $site . ':' . $jour->format('Ymd');
    }

    public function handle(): void
    {
        $this->inWorkspace($this->espaceDuJob(), function (): void {
            $espace = (string) $this->espaceDuJob();
            $site = DB::table('collecte_sites')->where('workspace_id', $espace)->where('id', $this->siteId)->first();
            $recette = $site === null ? null : RecetteCourante::requete($espace, $this->siteId)->orderByDesc('version')->first();
            $motif = self::refus($site) ?? ($recette === null ? 'recette_absente' : null);
            if ($motif === null && $site !== null && $this->passageId === null && $this->declencheur === 'planifie' && ! self::ouvert($site)) {
                Log::info('Collecte : passage planifié arrivé hors de la plage du site, rien n\'est ouvert.', ['site_id' => $this->siteId]);

                return;
            }
            // Resté en file alors que la planification a été éteinte : rien ne démarre. Sans passage ouvert, la clé du jour reste libre ;
            // un passage repris retourne en pause, repères gardés.
            if ($motif === null && $this->queue === 'scrape:sites' && $this->declencheur === 'planifie'
                && config($this->repassage ? 'collecte.repassage_planifie' : 'collecte.sites_planifiee') !== true) {
                if ($this->passageId === null) {
                    return;
                }
                $misEnPause = DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $this->passageId)->where('site_id', $this->siteId)
                    ->where('declencheur', 'planifie')->where('issue', 'en_cours')
                    ->update(['issue' => 'pause', 'motif_arret' => 'planification_eteinte', 'fin_le' => DB::raw('GREATEST(now(), debut_le)')]);
                if ($misEnPause === 1) {
                    return;
                }
            }
            // La file a pu prendre du retard : un passage planifié a pu servir le site depuis lundi, un autre jour que celui de la clé.
            if ($motif === null && $this->repassage && DB::table('collecte_passages')->where('workspace_id', $espace)->whereIn('dedup_key', self::cles($this->siteId, true))->exists()) {
                return;
            }
            $passage = $this->ouvrirPassage($espace, $recette?->version, $motif !== null);
            if ($passage === null) {
                return; // déjà passé aujourd'hui (clé de dédoublonnage) : rien à faire
            }
            if ($motif !== null || $site === null || $recette === null) {
                $motif ??= 'recette_absente';
                $this->clore($espace, $passage, ['issue' => $motif === 'recette_absente' ? 'arrete_recette_cassee' : 'arrete_manuel', 'arret' => $motif, 'compteurs' => []], $recette?->version);

                return;
            }
            $faites = 0;
            $interrompu = false;
            $ingere = ['crees' => 0, 'mis_a_jour' => 0, 'rattaches' => 0, 'rejetes' => 0, 'opposes' => 0, 'conflits' => 0, 'fusions_proposees' => 0];
            try {
                $definition = json_decode((string) $recette->definition, true) ?: [];
                $reference = is_string($site->remplissage_reference) ? (json_decode($site->remplissage_reference, true) ?: null) : null;
                $accepter = function (array $lot) use ($espace, $passage, &$ingere): void {
                    // `_champs` (fiche normalisée, pour le contrôle de casse) ne part jamais vers l'ingestion.
                    $lignes = array_map(static fn (array $l): array => array_diff_key($l, ['_champs' => 1]) + ['passage_id' => $passage], $lot);
                    foreach ((new IngestionCommerciauxCollectes)->recevoir($espace, $this->siteId, array_values($lignes)) as $k => $n) {
                        $ingere[$k] += $n;
                    }
                    LecturesDuJour::prolonger($this->siteId, $passage); // une grosse tranche peut être longue à écrire
                };
                $cleListe = 'collecte:liste-du-passage:' . $passage . ':' . $recette->version;
                $r = LecturesDuJour::sous($this->siteId, function (Closure $avantRequete) use ($espace, $passage, $site, $recette, $definition, $reference, $accepter, $cleListe, &$faites, &$ingere, &$interrompu): array {
                    $reprise = $this->reprise($espace, $passage, $cleListe, (int) $recette->version); // sous le verrou : le job précédent a fini d'écrire
                    $r = self::passer(
                        (string) $site->domaine,
                        $definition,
                        EssaiRecetteJob::reglagesDuRythme($site),
                        $reference,
                        max(1, (int) ($site->tranche_casse ?? self::TRANCHE_DEFAUT)),
                        min(10_000, (int) $site->plafond_passage) - self::dejaDemandees($this->avant),
                        LecturesDuJour::faits($espace, $this->siteId),
                        $accepter,
                        null,
                        null,
                        (bool) $site->clic_autorise,
                        $faites,
                        self::DUREE_MAX,
                        function () use ($espace, $passage, $avantRequete, &$interrompu): ?string {
                            $interrompu = $interrompu || self::interrompu($espace, $passage);

                            // Jugé après l'attente du rythme, que SIGTERM écourte : la requête suivante ne part pas.
                            // File dédiée seulement : ailleurs, `shouldQuit` vient aussi d'une réduction du nombre d'exécuteurs.
                            return match (true) {
                                $interrompu => self::INTERRUPTION,
                                $this->queue === 'scrape:sites' && (bool) app('queue.worker')->shouldQuit => self::ARRET_SERVEUR,
                                default => $avantRequete(),
                            };
                        },
                        $reprise,
                    );
                    $suite = $r['suite'];
                    $r['compteurs'] += $ingere;
                    $r = $this->presence($espace, $passage, $r); // sous le verrou du site : aucun autre passage ne revoit une fiche entre-temps
                    $r['compteurs'] = $this->cumuler($r['compteurs']);
                    if (! $interrompu && $r['issue'] !== 'pause') {
                        Cache::forget($cleListe);

                        return $r;
                    }
                    $suite['liste'] === null || Cache::put($cleListe, $suite['liste'], self::LISTE_GARDEE);
                    $r['compteurs'] += ['reprise_position' => $suite['position'], 'reprise_ancre' => $suite['ancre'], 'reprise_total' => $suite['total'], 'reprise_elements' => $suite['elements'],
                        'reprise_version' => (int) $recette->version, 'reprise_incomplet' => (int) $suite['incomplet']];
                    if ($interrompu) { // l'état écrit par l'écran reste ; `requetes` : déjà notées une par une
                        DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)
                            ->update(['compteurs' => self::sqlCompteurs(array_diff_key($r['compteurs'], ['requetes' => 1]))]);
                    }

                    return $r;
                }, $passage);
                if ($interrompu) {
                    $this->apresInterruption($espace, $passage);

                    return;
                }
                // Notre jeton est effacé en sortant : s'il en reste un pour ce passage, un autre job l'a repris (verrou perdu). À lui de le clore.
                if (! LecturesDuJour::tenuPar($this->siteId, $passage)) {
                    $this->clore($espace, $passage, $r, (int) $recette->version);
                }
            } catch (LockTimeoutException) {
                // Pause puis reprise rapide : le premier job lit encore ce MÊME passage (il ne voit la pause qu'à sa requête suivante) et tient
                // le verrou. Ce second job s'efface : écrire « pause » ici laisserait le passage en pause alors que tout est lu.
                if ($this->repriseEnCoursSansAutrePassage($espace, $passage)) {
                    return;
                }
                // Passage planifié ouvert par ce job : rien n'a été lu. Clos (une « pause » refuserait le lancement manuel) et clé rendue :
                // le départ de l'heure suivante sert le site. La ligne reste au journal.
                if ($this->passageId === null && $this->declencheur === 'planifie') {
                    $this->clore($espace, $passage, ['issue' => 'arrete_manuel', 'arret' => 'lecture_en_cours', 'compteurs' => []], (int) $recette->version, true);

                    return;
                }
                $this->clore($espace, $passage, ['issue' => 'pause', 'arret' => 'lecture_en_cours', 'compteurs' => []], (int) $recette->version);
            } catch (Throwable $e) {
                if (! LecturesDuJour::tenuPar($this->siteId, $passage)) {
                    $this->clore($espace, $passage, ['issue' => self::issueApresArretBrutal($espace, $passage), 'arret' => 'erreur_passage', 'compteurs' => $this->cumuler(['requetes' => (int) $faites, 'erreur_classe' => 1])], (int) $recette->version);
                }
            }
        });
    }

    /**
     * Où reprendre ce passage, ou null s'il n'a jamais été mis en pause (première lecture, ou rejeu d'un passage fini).
     *
     * @return Reprise|null
     */
    private function reprise(string $espace, string $passage, string $cleListe, int $version): ?array
    {
        $c = json_decode((string) DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)->value('compteurs'), true);
        if (! is_array($c) || ! isset($c['reprise_position'])) {
            // Sans repère (processus tué pendant la première lecture), tout est relu, mais les requêtes déjà notées comptent au plafond.
            $this->avant = array_filter(is_array($c) ? $c : [], static fn (mixed $n, string $cle): bool => is_int($n) && ($cle === 'requetes' || str_starts_with($cle, 'jour_')), ARRAY_FILTER_USE_BOTH);

            return null;
        }
        $this->avant = array_filter($c, 'is_int');
        if (($c['reprise_version'] ?? null) !== $version) {
            // Recette modifiée pendant la pause : l'ancienne position ne vaut rien dans la nouvelle liste. Tout est relu ; compteurs et plafonds restent.
            return ['position' => 0, 'ancre' => 0, 'total' => 0, 'elements' => 0, 'fiches' => 0, 'incomplet' => false, 'liste' => null];
        }
        /** @var EtatListe|null $liste */
        $liste = Cache::get($cleListe);

        return ['position' => (int) $c['reprise_position'], 'ancre' => (int) ($c['reprise_ancre'] ?? 0), 'total' => (int) ($c['reprise_total'] ?? 0), 'elements' => (int) ($c['reprise_elements'] ?? 0), 'fiches' => $this->avant['fiches'] ?? 0,
            'incomplet' => ($c['reprise_incomplet'] ?? 0) > 0, 'liste' => $liste];
    }

    /** Arrêt brutal : un passage déjà mis en pause une fois garde son dernier repère, il se reprend de là ; sinon, échec. */
    private static function issueApresArretBrutal(string $espace, string $passage): string
    {
        return DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)
            ->whereRaw("compteurs->>'reprise_position' IS NOT NULL")->exists() ? 'pause' : 'echec';
    }

    /**
     * Requêtes déjà faites par ce passage, tous jours confondus (`LecturesDuJour` les note une par une).
     *
     * @param  array<string, int>  $avant
     */
    private static function dejaDemandees(array $avant): int
    {
        return array_sum(array_filter($avant, static fn (string $cle): bool => str_starts_with($cle, 'jour_'), ARRAY_FILTER_USE_KEY));
    }

    /**
     * Ajoute ce que les lectures précédentes du même passage ont déjà compté.
     *
     * @param  array<string, int>  $compteurs
     * @return array<string, int>
     */
    private function cumuler(array $compteurs): array
    {
        foreach ($compteurs as $cle => $n) {
            $compteurs[$cle] = $n + ($this->avant[$cle] ?? 0);
        }

        return $compteurs;
    }

    /**
     * V3-10 — disparitions, seulement après un passage complet. Un passage déjà clos (rejeu) ne marque rien.
     *
     * @param  array{issue: string, arret: ?string, compteurs: array<string, int>, incomplet: ?string, pages_lues: list<string>, relire: Relecture|null, suite: Suite}  $r
     * @return array{issue: string, arret: ?string, compteurs: array<string, int>}
     */
    private function presence(string $espace, string $passage, array $r): array
    {
        ['issue' => $issue, 'arret' => $arret, 'compteurs' => $compteurs] = $r;
        $motif = $r['incomplet'] ?? ($compteurs['rejetes'] + ($this->avant['rejetes'] ?? 0) > 0 ? 'fiches_rejetees' : null);
        $complet = $issue === 'reussi' && $arret === null && $motif === null && $r['relire'] !== null
            && DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)->where('issue', 'en_cours')->exists();
        if ($complet) {
            $pages = array_values(array_filter(array_map(IngestionCommerciauxCollectes::url(...), $r['pages_lues'])));
            $m = PresenceSurSite::manquantes($espace, $this->siteId, $passage, $pages);
            // Une liste coupée ressemble à une liste plus courte : chaque page manquante est relue (nombre borné par la chute anormale).
            $relu = ($r['relire'])($m['chute'] ? [] : $m['fiches']);
            foreach (['requetes', 'refus'] as $k) {
                $compteurs[$k] += $relu[$k];
            }
            $compteurs['relues'] = $relu['requetes'];
            $motif = $relu['motif'];
            $complet = $motif === null && ! self::interrompu($espace, $passage); // pause ou arrêt demandé à l'écran pendant la relecture
            if ($complet) {
                $compteurs += PresenceSurSite::marquer($espace, $this->siteId, $passage, array_merge($pages, $relu['presentes']), $relu['supprimees']) + ['chute_anormale' => (int) $m['chute']];
                $motif = $m['chute'] ? 'chute_anormale' : null;
            }
        }
        $compteurs['presence_complete'] = (int) $complet;
        // Temps épuisé pendant la relecture : la reprise, qui n'a plus que cela à faire, la recommence. Si même là le temps manque, le
        // passage finit sans dater personne (toutes les fiches sont lues) : il ne tourne pas en rond.
        if ($motif === 'relecture_budget' && $compteurs['pages'] > 0) {
            return ['issue' => 'pause', 'arret' => 'budget', 'compteurs' => $compteurs];
        }
        if ($motif === 'relecture_' . self::ARRET_SERVEUR) {
            return ['issue' => 'pause', 'arret' => self::ARRET_SERVEUR, 'compteurs' => $compteurs];
        }
        if ($arret === null && $motif !== null) {
            $arret = 'disparitions_non_marquees:' . $motif;
        }

        return ['issue' => $issue, 'arret' => $arret, 'compteurs' => $compteurs];
    }

    /** La file a tué le job : le passage ouvert est clos en échec (en pause s'il a déjà un repère de reprise), jamais laissé « en cours », et le site est libre tout de suite. */
    public function failed(?Throwable $e = null): void
    {
        $this->inWorkspace($this->espaceDuJob(), function (): void {
            $espace = (string) $this->espaceDuJob();
            // Verrou perdu avant l'arrêt : un passage repris par un autre job n'est pas à clore ici.
            $perdu = LecturesDuJour::liberer($this->siteId);
            $q = DB::table('collecte_passages')->where('workspace_id', $espace)->where('site_id', $this->siteId)
                ->where('mode', 'reel')->where('issue', 'en_cours')->whereNull('fin_le');
            // Constaté après coup par un autre processus, sans passage nommé : le site a pu être rouvert entre-temps, on ne clôt pas ce qu'un autre lit.
            foreach (($this->passageId !== null ? $q->where('id', $this->passageId) : $q)->pluck('id') as $id) {
                if ((! $perdu && $this->passageId !== null) || ! LecturesDuJour::tenuPar($this->siteId, (string) $id)) {
                    $this->clore($espace, (string) $id, ['issue' => self::issueApresArretBrutal($espace, (string) $id), 'arret' => 'erreur_passage', 'compteurs' => []]);
                }
            }
        });
    }

    /**
     * Le passage, sans base de données : `$accepter` reçoit chaque tranche saine (lot prêt pour l'ingestion).
     *
     * @param  array<string, mixed>  $recette
     * @param  array<string, mixed>  $reglages
     * @param  array<string, float>|null  $reference  `remplissage_reference` du site (null : pas de contrôle possible)
     * @param  Closure(list<array<string, mixed>>): void  $accepter
     * @param  (Closure(): ?string)|null  $avantRequete  contrôle du verrou, voir `LecturesDuJour::sous`
     * @param  Reprise|null  $reprise  où la lecture précédente du même passage s'est arrêtée ; `suite` rend le nouvel arrêt
     * @return array{issue: string, arret: ?string, compteurs: array<string, int>, incomplet: ?string, pages_lues: list<string>, relire: Relecture|null, suite: Suite}
     */
    public static function passer(string $domaine, array $recette, array $reglages, ?array $reference, int $tranche, int $plafondPassage, int $faitsAujourdhui, Closure $accepter, ?Closure $dormir = null, ?Closure $garde = null, bool $clicAutorise = false, ?int &$faites = null, int $dureeMax = self::DUREE_MAX, ?Closure $avantRequete = null, ?array $reprise = null): array
    {
        $horloge = static fn (): float => (float) CarbonImmutable::now()->format('U.u');
        $debut = $horloge();
        $faites = 0;
        $c = ['requetes' => 0, 'pages' => 0, 'fiches' => 0, 'tranches' => 0, 'fiches_gardees' => 0, 'refus' => 0];
        // Par référence : un `fn` figerait `$c` à sa valeur initiale (compteurs toujours à zéro).
        $incomplet = ($reprise['incomplet'] ?? false) ? 'lecture_precedente' : null;
        $position = $reprise['position'] ?? 0;
        $ancre = $reprise['ancre'] ?? 0;
        $total = $reprise['total'] ?? 0;
        $liste = $reprise['liste'] ?? null;
        $elements = $reprise['elements'] ?? 0; // API : éléments déjà traités à partir de la page `position`
        $lues = [];
        $supprimees = [];
        $relire = null;
        $fin = static function (string $issue, ?string $arret) use (&$c, &$incomplet, &$lues, &$relire, &$position, &$ancre, &$total, &$liste, &$elements): array {
            return ['issue' => $issue, 'arret' => $arret, 'compteurs' => $c, 'incomplet' => $incomplet, 'pages_lues' => $lues, 'relire' => $relire,
                'suite' => ['position' => $position, 'ancre' => $ancre, 'total' => $total, 'elements' => $elements, 'incomplet' => $incomplet !== null, 'liste' => $liste]];
        };
        if (($recette['moteur'] ?? null) === 'navigateur') {
            return $fin('arrete_recette_cassee', 'moteur_navigateur');
        }
        if ((new ValidateurRecette)->valider($recette, $domaine, $clicAutorise) !== []) {
            return $fin('arrete_recette_cassee', 'recette_invalide');
        }
        if ($plafondPassage < 1) {
            return $fin('arrete_plafond_passage', 'plafond_passage'); // atteint par les lectures précédentes : aucune requête
        }
        $d = (array) $recette['decouverte'];
        $api = ($d['mode'] ?? null) === 'api_json';
        // Le temps qui reste à CE passage, sous le `timeout` de la file. API : la moitié pour lire, le reste pour enregistrer ce qui est lu.
        $budget = max(self::BUDGET_MIN, $dureeMax);
        $transport = new Transport($domaine, $api ? intdiv($budget, 2) : $budget, 10, $horloge, $garde);
        $rythme = new Rythme(['plafond_passage' => $plafondPassage] + $reglages, $faitsAujourdhui, $dormir, $avantRequete);
        // V3-10 : même rythme, mêmes plafonds et même budget que le passage.
        $relire = static function (array $fiches) use ($rythme, $transport, &$supprimees, &$faites): array {
            return self::relire($rythme, $transport, $fiches, $supprimees, $faites);
        };
        // API : une page de liste EST la lecture des fiches, la position est son numéro. Ses éléments ne sont jamais mis en cache.
        $etat = $api ? ['urls' => [], 'file' => [], 'position' => $position, 'incomplet' => null, 'fini' => false] : $liste;
        $trouve = (new Decouverte($transport, $rythme, $domaine))->decouvrir($d, $etat);
        $c['requetes'] = $faites = $trouve['pages'];
        $arret = $trouve['arret'];
        $manque = $trouve['incomplet'];
        $incomplet ??= $manque;
        $arretListe = null;
        if ($api) {
            $sources = array_slice($trouve['elements'], $elements);
            // Temps épuisé, plage fermée ou plafond du jour : les éléments déjà reçus sont enregistrés, la reprise lira la page suivante.
            [$arretListe, $arret] = in_array($arret, ['budget', 'hors_plage', 'plafond_jour'], true) ? [$arret, null] : [null, $arret];
        } else {
            $liste = $trouve['etat'];
            if ($arret === null) {
                ['position' => $position, 'change' => $change] = self::dejaTraitees($trouve['urls'], $position, $ancre, $total);
                $total = count($trouve['urls']);
                $incomplet ??= $change ? 'liste_changee' : null;
            }
            $sources = array_slice($trouve['urls'], $position);
        }
        $champs = (array) ($recette['fiche']['champs'] ?? []);
        $norme = new NormaliseFiche(null, false); // aucun géocodeur : pas de sortie vers un service tiers
        /** @var list<array<string, mixed>> $lot */
        $lot = [];

        $clore = function () use (&$lot, &$c, $reference, $accepter): ?string {
            if ($lot === []) {
                return null;
            }
            $c['tranches']++;
            if ($reference !== null && self::trancheCassee($lot, $reference)) {
                $lot = [];

                return 'recette_a_reparer';
            }
            $accepter($lot);
            $c['fiches_gardees'] += count($lot);
            $lot = [];

            return null;
        };

        $traites = 0;
        foreach ($sources as $source) {
            if ($arret === null && $horloge() - $debut > $dureeMax) {
                $arret = 'duree_max';
            }
            if ($arret !== null) {
                break;
            }
            $url = null;
            if (is_array($source)) {
                $traites++;
                $brut = (new Extraction('', $source))->extraire($champs);
            } else {
                $lu = $rythme->lire($transport, (string) $source, 'html');
                $arret = $rythme->etat()['arret'];
                if ($lu['refus'] === 'budget' || str_starts_with((string) $lu['refus'], 'arret:')) {
                    $arret ??= $lu['refus'] === 'budget' ? 'budget' : substr((string) $lu['refus'], 6);

                    continue; // page non lue : la reprise repart d'elle
                }
                $c['requetes'] = $faites = $c['requetes'] + 1;
                $position++;
                $ancre = self::ancre((string) $source);
                if ($lu['refus'] !== null || $lu['code'] < 200 || $lu['code'] >= 300) {
                    // V2-16 : page refusée par le site (403, 429, défi, robots).
                    if ($lu['refus'] !== null || in_array($lu['code'], [403, 429], true)) {
                        $c['refus']++;
                    }
                    // Une page supprimée (404, 410) est une vraie disparition ; tout autre échec laisse un doute.
                    if ($lu['refus'] !== null || ! in_array($lu['code'], [404, 410], true)) {
                        $manque = $lu['refus'] === 'robots' ? 'robots' : 'page_illisible';
                        $incomplet ??= $manque;
                    } elseif (self::memePage((string) $source, $lu['finale'])) {
                        $supprimees[] = (string) IngestionCommerciauxCollectes::url($source);
                    }

                    continue;
                }
                $brut = (new Extraction($lu['corps']))->extraire($champs);
                $url = (string) $source;
                $lues[] = $url;
            }
            $c['pages']++;
            $fiche = $norme->normaliser($brut);
            if ($fiche === null) {
                continue;
            }
            $c['fiches']++;
            $lot[] = ['url' => $url, 'nom' => $fiche['nom'], 'telephone' => $fiche['telephone'], 'code_postal' => $fiche['code_postal'], 'moteur' => 'http', '_champs' => $fiche];
            if (count($lot) >= $tranche && ($casse = $clore()) !== null) {
                return $fin('arrete_recette_cassee', $casse);
            }
        }
        // Dernière tranche, incomplète : pas de contrôle de casse (trop peu de fiches pour conclure), ingérée telle quelle.
        if ($lot !== []) {
            $c['tranches']++;
            $accepter($lot);
            $c['fiches_gardees'] += count($lot);
        }

        if ($api && $arret === null) {
            $position = $trouve['etat']['position'];
            $elements = max(0, $elements - count($trouve['elements'])); // moins de pages reçues qu'à la lecture précédente : le reste attend
            $arret = $arretListe;
        } elseif ($api) {
            $elements += $traites; // la page `position` sera relue : ses éléments déjà traités seront sautés
        }
        if ($arret === null && $c['fiches'] + ($reprise['fiches'] ?? 0) === 0) {
            $arret = self::causeEchec($c['pages'], $manque, $transport);
        }

        return $fin(match (true) {
            in_array($arret, self::CAUSES_ECHEC, true) => 'echec',
            $arret === 'plafond_passage' => 'arrete_plafond_passage',
            in_array($arret, self::REFUS_SITE, true) => 'arrete_refus_site',
            $arret !== null => 'pause', // budget, duree_max, hors_plage, plafond_jour, verrou perdu : tout n'est pas lu, la reprise continue
            default => 'reussi',
        }, $arret);
    }

    /**
     * Combien de pages de la liste sont déjà traitées. La dernière traitée n'est plus à sa place : liste relue et différente. On
     * repart juste après elle ; si elle a disparu, on recule d'autant que la liste a raccourci : mieux vaut relire une page qu'en sauter une.
     * `change` interdit de conclure à une disparition.
     *
     * @param  list<string>  $urls
     * @return array{position: int, change: bool}
     */
    private static function dejaTraitees(array $urls, int $position, int $ancre, int $total): array
    {
        if ($position === 0 || self::ancre($urls[$position - 1] ?? '') === $ancre) {
            return ['position' => $position, 'change' => false];
        }
        $rang = array_search($ancre, array_map(self::ancre(...), $urls), true);

        return ['position' => $rang === false ? max(0, $position - max(0, $total - count($urls))) : $rang + 1, 'change' => true];
    }

    /** Empreinte d'une adresse, en nombre (48 bits) : les compteurs ne portent ni texte ni donnée personnelle. */
    private static function ancre(string $url): int
    {
        return (int) hexdec(substr(hash('sha256', $url), 0, 12));
    }

    /** `$pages` : pages de fiches lues ; `$manque` : pourquoi une page n'a pas été donnée (`robots`, `page_illisible`). */
    public static function causeEchec(int $pages, ?string $manque, Transport $transport): string
    {
        return match (true) {
            $pages > 0 => 'aucune_fiche',
            $manque === 'robots' => $transport->robotsIllisible() ? 'site_en_panne' : 'robots_interdit',
            $manque === 'page_illisible' => 'site_en_panne',
            default => 'aucune_fiche',
        };
    }

    /**
     * V3-10 — relit la page des fiches manquantes. 404 ou 410 : supprimée ; 200 : encore là. Toute autre réponse, une redirection vers
     * une autre page ou un budget épuisé : `motif`, et la relecture s'arrête (personne ne sera marqué).
     *
     * @param  array<string, list<string>>  $fiches  fiche => ses pages sur le site
     * @param  list<string>  $supprimees  pages déjà lues en 404 ou 410 pendant ce passage : pas relues
     * @return array{presentes: list<string>, supprimees: list<string>, motif: ?string, requetes: int, refus: int}
     */
    private static function relire(Rythme $rythme, Transport $transport, array $fiches, array $supprimees, ?int &$faites): array
    {
        $r = ['presentes' => [], 'supprimees' => $supprimees, 'motif' => null, 'requetes' => 0, 'refus' => 0];
        foreach (array_unique(array_merge(...array_values($fiches))) as $url) {
            if (in_array($url, $supprimees, true)) {
                continue;
            }
            $lu = $rythme->lire($transport, $url, 'html');
            $refus = (string) $lu['refus'];
            $arret = $rythme->etat()['arret'];
            if (! str_starts_with($refus, 'arret:')) {
                $r['requetes']++;
                $faites++;
                $r['refus'] += (int) ($refus !== '' || in_array($lu['code'], [403, 429], true));
            }
            $r['motif'] = match (true) {
                $arret !== null => 'relecture_' . $arret,
                $refus !== '' => 'relecture_' . ($refus === 'robots' ? 'robots' : 'page_illisible'),
                ! self::memePage($url, $lu['finale']) => 'relecture_redirection',
                in_array($lu['code'], [200, 404, 410], true) => null,
                default => 'relecture_page_illisible',
            };
            if ($r['motif'] !== null) {
                break;
            }
            $r[$lu['code'] === 200 ? 'presentes' : 'supprimees'][] = $url;
        }

        return $r;
    }

    /** Même page, au schéma (http, https) et à la barre finale près. */
    private static function memePage(string $demandee, string $finale): bool
    {
        $cle = static fn (string $u): string => rtrim((string) preg_replace('#^https?://#', '', (string) IngestionCommerciauxCollectes::url($u)), '/');

        return $cle($demandee) === $cle($finale);
    }

    /**
     * Vrai si un champ normalement rempli (référence > 0) tombe, sur la tranche, sous SEUIL_CASSE × référence.
     *
     * @param  list<array<string, mixed>>  $lot
     * @param  array<string, mixed>  $reference
     */
    public static function trancheCassee(array $lot, array $reference): bool
    {
        foreach (self::CHAMPS as $champ) {
            $ref = (float) ($reference[$champ] ?? 0);
            if ($ref <= 0) {
                continue;
            }
            $remplis = count(array_filter($lot, static fn (array $l): bool => ($l['_champs'][$champ] ?? null) !== null && $l['_champs'][$champ] !== ''));
            if ($remplis / count($lot) < $ref * self::SEUIL_CASSE) {
                return true;
            }
        }

        return false;
    }

    /** Vrai si l'écran a mis ce passage en pause ou l'a arrêté (V2-15b). */
    private static function interrompu(string $espace, string $passage): bool
    {
        return DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)
            ->where(fn ($q) => $q->where('issue', 'arrete_manuel')->orWhere(fn ($q2) => $q2->where('issue', 'pause')->where('motif_arret', 'pause_demandee')))
            ->exists();
    }

    /**
     * Lecture arrêtée par l'écran : les compteurs du travail fait sont gardés, l'état non. Repris entre-temps, le passage repart : le job de
     * la reprise a pu trouver le verrou encore pris et s'effacer (`repriseEnCoursSansAutrePassage`). Un job de trop s'efface de lui-même.
     */
    private function apresInterruption(string $espace, string $passage): void
    {
        if (DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)->where('issue', 'en_cours')->exists()) {
            dispatch((new self($this->siteId, $passage, 'ecran'))->pourEspace($espace));
        }
    }

    /**
     * Ajoute ces compteurs à ceux du passage.
     *
     * @param  array<string, mixed>  $compteurs
     * @param  bool  $fini  le passage ne se reprendra pas : ses repères de reprise sont retirés
     */
    private static function sqlCompteurs(array $compteurs, bool $fini = false): Expression
    {
        return DB::raw("('{\"requetes\": 0}'::jsonb || compteurs || '" . json_encode(array_filter($compteurs, 'is_int'), JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR) . "'::jsonb)"
            . ($fini ? " - '{" . implode(',', self::CLES_REPRISE) . "}'::text[]" : ''));
    }

    /** Passage repris à l'écran et aucun AUTRE passage ouvert sur le site : le verrou est tenu par le premier job de ce passage. */
    private function repriseEnCoursSansAutrePassage(string $espace, string $passage): bool
    {
        $repris = DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)
            ->where('issue', 'en_cours')->where('motif_arret', 'reprise_demandee')->exists();

        // Le verrou doit être tenu par un job de CE passage. S'il l'est par une analyse ou une création assistée (aucune ligne
        // `collecte_passages`), aucun job ne lit ce passage : on garde l'écriture « pause » plutôt que de le laisser « en cours » sans job.
        return $repris && LecturesDuJour::tenuPar($this->siteId, $passage);
    }

    /** `$refuse` : refusé avant toute lecture (interrupteur, recette absente…). Tracé une fois par jour, sans consommer la clé du passage. */
    private function ouvrirPassage(string $espace, mixed $version, bool $refuse): ?string
    {
        if ($this->passageId !== null) {
            return DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $this->passageId)->where('site_id', $this->siteId)->exists() ? $this->passageId : null;
        }
        $cle = $this->declencheur === 'planifie' ? self::cle($this->siteId, CarbonImmutable::now(LecturesDuJour::FUSEAU), $refuse ? 'refus' : 'passage') : null;
        $id = (string) Str::uuid();
        $ligne = ['id' => $id, 'workspace_id' => $espace, 'systeme' => 'sites', 'site_id' => $this->siteId, 'recette_version' => $version,
            'mode' => 'reel', 'moteur' => 'http', 'declencheur' => $this->declencheur, 'dedup_key' => $cle];

        return DB::table('collecte_passages')->insertOrIgnore($ligne) === 1 ? $id : null;
    }

    /**
     * Les compteurs s'AJOUTENT à ceux du passage : les requêtes déjà notées par jour restent, même si rien n'a été lu cette fois.
     * `$rendreCle` : la clé du jour est libérée dans la même écriture, le site peut encore être servi.
     *
     * @param  array<string, mixed>  $r
     */
    private function clore(string $espace, string $passage, array $r, ?int $version = null, bool $rendreCle = false): void
    {
        // V2-15b : seul un passage « en cours » se clôt ; une pause ou un arrêt demandé à l'écran reste tel quel.
        DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage)->where('issue', 'en_cours')->update([
            'fin_le' => DB::raw('GREATEST(now(), debut_le)'), 'issue' => $r['issue'], 'recette_version' => $version,
            'compteurs' => self::sqlCompteurs($r['compteurs'], $r['issue'] !== 'pause'),
            'motif_arret' => isset($r['arret']) ? mb_substr(str_replace('@', '', (string) $r['arret']), 0, 300) : null,
        ] + ($rendreCle ? ['dedup_key' => null] : []));
        (new AlertesCollecte)->apresPassage($espace, $passage); // V2-16 : jamais bloquant
    }
}
