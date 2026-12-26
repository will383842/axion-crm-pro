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
 * la notice publique (route `notice.collecte`) ou la mention au registre des traitements est absente (V2-12), le site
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
 * Aucune prise de contact (D9), aucune suppression : seuls des ajouts et la clôture du passage.
 *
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

    public int $tries = 1;

    /** Sous le `retry_after` de la file (`config/queue.php`) : sinon la file relance un passage encore en cours (copie en double). */
    public int $timeout = 590;

    /** Budget de lecture (secondes) : au-delà, arrêt propre « duree_max » (issue `pause`), le passage reprend au suivant. */
    public const DUREE_MAX = 540;

    /** Re-passage hebdomadaire : la semaine est revérifiée au moment de lire. Hors constructeur : un job déjà en file garde `false`. */
    public bool $repassage = false;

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
                $r = LecturesDuJour::sous($this->siteId, function (Closure $avantRequete) use ($espace, $passage, $site, $definition, $reference, $accepter, &$faites, &$ingere, &$interrompu): array {
                    $r = self::passer(
                        (string) $site->domaine,
                        $definition,
                        EssaiRecetteJob::reglagesDuRythme($site),
                        $reference,
                        max(1, (int) ($site->tranche_casse ?? self::TRANCHE_DEFAUT)),
                        (int) $site->plafond_passage,
                        LecturesDuJour::faits($espace, $this->siteId),
                        $accepter,
                        null,
                        null,
                        (bool) $site->clic_autorise,
                        $faites,
                        self::DUREE_MAX,
                        function () use ($espace, $passage, $avantRequete, &$interrompu): ?string {
                            $interrompu = $interrompu || self::interrompu($espace, $passage);

                            return $interrompu ? self::INTERRUPTION : $avantRequete();
                        },
                    );
                    $r['compteurs'] += $ingere;

                    return $this->presence($espace, $passage, $r); // sous le verrou du site : aucun autre passage ne revoit une fiche entre-temps
                }, $passage);
                if ($interrompu) {
                    $this->apresInterruption($espace, $passage, $r['compteurs']);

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
                    $this->clore($espace, $passage, ['issue' => 'echec', 'arret' => 'erreur_passage', 'compteurs' => ['requetes' => $faites, 'erreur_classe' => 1]], (int) $recette->version);
                }
            }
        });
    }

    /**
     * V3-10 — disparitions, seulement après un passage complet. Un passage déjà clos (rejeu) ne marque rien.
     *
     * @param  array{issue: string, arret: ?string, compteurs: array<string, int>, incomplet: ?string, pages_lues: list<string>, relire: Relecture|null}  $r
     * @return array{issue: string, arret: ?string, compteurs: array<string, int>}
     */
    private function presence(string $espace, string $passage, array $r): array
    {
        ['issue' => $issue, 'arret' => $arret, 'compteurs' => $compteurs] = $r;
        $motif = $r['incomplet'] ?? ($compteurs['rejetes'] > 0 ? 'fiches_rejetees' : null);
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
        if ($arret === null && $motif !== null) {
            $arret = 'disparitions_non_marquees:' . $motif;
        }

        return ['issue' => $issue, 'arret' => $arret, 'compteurs' => $compteurs];
    }

    /** La file a tué le job : le passage ouvert est clos en échec, jamais laissé « en cours », et le site est libre tout de suite. */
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
                    $this->clore($espace, (string) $id, ['issue' => 'echec', 'arret' => 'erreur_passage', 'compteurs' => []]);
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
     * @return array{issue: string, arret: ?string, compteurs: array<string, int>, incomplet: ?string, pages_lues: list<string>, relire: Relecture|null}
     */
    public static function passer(string $domaine, array $recette, array $reglages, ?array $reference, int $tranche, int $plafondPassage, int $faitsAujourdhui, Closure $accepter, ?Closure $dormir = null, ?Closure $garde = null, bool $clicAutorise = false, ?int &$faites = null, int $dureeMax = self::DUREE_MAX, ?Closure $avantRequete = null): array
    {
        $debut = microtime(true);
        $faites = 0;
        $c = ['requetes' => 0, 'pages' => 0, 'fiches' => 0, 'tranches' => 0, 'fiches_gardees' => 0, 'refus' => 0];
        // Par référence : un `fn` figerait `$c` à sa valeur initiale (compteurs toujours à zéro).
        $incomplet = null;
        $lues = [];
        $supprimees = [];
        $relire = null;
        $fin = static function (string $issue, ?string $arret) use (&$c, &$incomplet, &$lues, &$relire): array {
            return ['issue' => $issue, 'arret' => $arret, 'compteurs' => $c, 'incomplet' => $incomplet, 'pages_lues' => $lues, 'relire' => $relire];
        };
        if (($recette['moteur'] ?? null) === 'navigateur') {
            return $fin('arrete_recette_cassee', 'moteur_navigateur');
        }
        if ((new ValidateurRecette)->valider($recette, $domaine, $clicAutorise) !== []) {
            return $fin('arrete_recette_cassee', 'recette_invalide');
        }
        $transport = new Transport($domaine, 180, 10, null, $garde);
        $rythme = new Rythme(['plafond_passage' => $plafondPassage] + $reglages, $faitsAujourdhui, $dormir, $avantRequete);
        // V3-10 : même rythme, mêmes plafonds et même budget que le passage.
        $relire = static function (array $fiches) use ($rythme, $transport, &$supprimees, &$faites): array {
            return self::relire($rythme, $transport, $fiches, $supprimees, $faites);
        };
        $d = (array) $recette['decouverte'];
        $trouve = (new Decouverte($transport, $rythme, $domaine))->decouvrir($d);
        $c['requetes'] = $faites = $trouve['pages'];
        $arret = $trouve['arret'];
        $incomplet = $manque = $trouve['incomplet'];
        $sources = ($d['mode'] ?? null) === 'api_json' ? $trouve['elements'] : $trouve['urls'];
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

        foreach ($sources as $source) {
            if ($arret === null && microtime(true) - $debut > $dureeMax) {
                $arret = 'duree_max';
            }
            if ($arret !== null) {
                break;
            }
            $url = null;
            if (is_array($source)) {
                $brut = (new Extraction('', $source))->extraire($champs);
            } else {
                $lu = $rythme->lire($transport, (string) $source, 'html');
                $c['requetes'] = $faites = $c['requetes'] + 1;
                $arret = $rythme->etat()['arret'];
                if ($lu['refus'] !== null || $lu['code'] < 200 || $lu['code'] >= 300) {
                    // V2-16 : page refusée par le site (403, 429, défi, robots) ; une requête non faite (arrêt) n'en est pas une.
                    if (! str_starts_with((string) $lu['refus'], 'arret:') && ($lu['refus'] !== null || in_array($lu['code'], [403, 429], true))) {
                        $c['refus']++;
                    }
                    $arret ??= str_starts_with((string) $lu['refus'], 'arret:') ? substr((string) $lu['refus'], 6) : null;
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

        if ($arret === null && $c['fiches'] === 0) {
            $arret = self::causeEchec($c['pages'], $manque, $transport);
        }

        return $fin(match (true) {
            in_array($arret, self::CAUSES_ECHEC, true) => 'echec',
            $arret === 'plafond_jour' => 'arrete_plafond_jour',
            $arret === 'plafond_passage' => 'arrete_plafond_passage',
            in_array($arret, self::REFUS_SITE, true) => 'arrete_refus_site',
            in_array($arret, ['duree_max', LecturesDuJour::VERROU_PERDU], true) => 'pause',
            $arret !== null && $c['fiches'] === 0 => 'pause',
            $c['fiches'] > 0 => 'reussi',
            default => 'echec',
        }, $arret);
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
     *
     * @param  array<string, int>  $compteurs
     */
    private function apresInterruption(string $espace, string $passage, array $compteurs): void
    {
        $q = DB::table('collecte_passages')->where('workspace_id', $espace)->where('id', $passage);
        (clone $q)->update(['compteurs' => self::sqlCompteurs(array_diff_key($compteurs, ['requetes' => 1]))]); // `requetes` : déjà notées une par une
        if ($q->where('issue', 'en_cours')->exists()) {
            dispatch((new self($this->siteId, $passage, 'ecran'))->pourEspace($espace));
        }
    }

    /**
     * Ajoute ces compteurs à ceux du passage.
     *
     * @param  array<string, mixed>  $compteurs
     */
    private static function sqlCompteurs(array $compteurs): Expression
    {
        return DB::raw("'{\"requetes\": 0}'::jsonb || compteurs || '" . json_encode(array_filter($compteurs, 'is_int'), JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR) . "'::jsonb");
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
            'compteurs' => self::sqlCompteurs($r['compteurs']),
            'motif_arret' => isset($r['arret']) ? mb_substr(str_replace('@', '', (string) $r['arret']), 0, 300) : null,
        ] + ($rendreCle ? ['dedup_key' => null] : []));
        (new AlertesCollecte)->apresPassage($espace, $passage); // V2-16 : jamais bloquant
    }
}
