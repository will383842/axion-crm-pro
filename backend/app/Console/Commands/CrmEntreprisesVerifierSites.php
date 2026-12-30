<?php

namespace App\Console\Commands;

use App\Console\Concerns\ArretSurSignal;
use App\Crm\Collecte\JournaliseLaCommande;
use App\Crm\Joignabilite\RecalculCible;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Presse\SiteMedia;
use App\Crm\Sites\CurseurTraitement;
use App\Crm\Sites\DemandeContinue;
use App\Crm\Sites\FiltreMetier;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sites\SiteFiable;
use App\Crm\Sites\VerificationSite;
use App\Services\Audiences\SuiviCalcul;
use App\Services\Domain\DomainFinderService;
use App\Support\WorkspaceContext;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * VÉRIFIER LES SITES DEVINÉS, PAR LOTS (lot N6, 03/10/2026).
 *
 * ≈ 824 000 fiches portent un site DEVINÉ, tenu pour « non vérifié » depuis
 * #305 (`SiteFiable`). Cette commande cherche, pour chacune, une preuve FORTE
 * — le SIREN de l'entreprise sur la page d'accueil ou la page de mentions
 * légales — et pose le marqueur `metadata.site_entreprise` que `SiteFiable`
 * lit déjà : `verifie`, `non-conforme`, `injoignable` ou `robots-interdit`
 * (règles : `VerificationSite`). Sans SIREN sur la page, le site reste NON
 * VÉRIFIÉ : il n'est jamais effacé, aucune ligne n'est supprimée, aucune
 * autre colonne n'est écrite (ni `updated_at`).
 *
 * ── PRUDENCE (serveur à 2 CPU, sites de tiers) ───────────────────────────
 *
 *   - par paquets (`--paquet`) ; aucune file Horizon ;
 *   - lecture par `LecturePageAccueil` : robots.txt respecté (lu une fois par
 *     origine), garde SSRF (`SsrfGuard`, IP épinglée, chaque redirection
 *     revérifiée), ports 80/443, corps ≤ 1,5 Mo coupé en cours de transfert,
 *     concurrence bornée (`--concurrence`), UNE requête à la fois par site
 *     et deux par adresse de serveur, délai par domaine
 *     (`--delai-domaine-ms`, 1 500), délai d'expiration court (`--timeout`, 5 s) ;
 *   - une page partagée par des milliers de fiches (france.fr) n'est lue
 *     qu'une fois : seuls quelques SIREN en sont gardés, jamais le texte ;
 *   - refus de démarrer hors fenêtre (tous les jours, 08:00-19:00, heure de
 *     Paris) sauf `--forcer` ; arrêt propre
 *     entre deux paquets à `--jusqua` (19:00 au plus sans `--forcer`) ;
 *   - curseur PERSISTANT (`curseurs_traitements`) écrit dans la transaction
 *     du paquet : la reprise est exacte ; un par périmètre (`--audience`) ;
 *   - une seule exécution à la fois (verrou consultatif Postgres) ;
 *   - `--dry-run` : les sites sont lus, AUCUNE écriture n'est exécutée — ni
 *     UPDATE annulé, ni transaction d'écriture, ni curseur : chaque marqueur
 *     est remplacé par un `SELECT count(*)` au même WHERE (#314, R3) ;
 *   - une page n'est une preuve que si son adresse d'ARRIVÉE est sur le
 *     même domaine enregistrable que le site deviné (#314, R1) ;
 *   - un marqueur au même statut, motif, adresse et version n'est pas
 *     réécrit (moins d'écritures, de WAL et de versions mortes ; #314, R6) ;
 *   - rapport : des COMPTEURS seulement (ni domaine, ni SIREN, ni nom) et
 *     le comptage avant = après des fiches de la plage parcourue (celles qui
 *     existaient au lancement, après le curseur de départ ; #314, R5).
 *
 * ── MODE CONTINU (`--continu`) ───────────────────────────────────────────
 *
 * Sans fenêtre ni heure d'arrêt, jusqu'au bout du parcours. La demande vit en
 * base (`DemandeContinue`) : coupé par une mise en ligne, le passage est repris
 * au curseur par `crm:entreprises:verification-continue-reprendre`. Une fiche
 * déjà jugée (même version, même adresse) n'est pas relue, sauf « injoignable »
 * de plus de 30 jours. Un paquet refusé pour un verrou est rejoué entier.
 *
 * ── DÉBIT ET FREIN ───────────────────────────────────────────────────────
 *
 * Après chaque paquet : si la charge de la machine par cœur ou la part des
 * requêtes au délai dépassé passe son seuil, le nombre de requêtes à la fois
 * descend d'un palier (24 → 16 → 8 → 6) ; après `PAQUETS_CALMES` paquets
 * calmes il remonte d'un palier, jamais au-dessus de la demande ; s'il doit
 * freiner de nouveau après être remonté, il attend deux fois plus la fois
 * d'après. En continu, le débit par heure (`FENETRE_DEBIT` derniers paquets) et
 * la fin estimée sont notés dans la demande (`etat`).
 *
 * Aller vite ne change aucun classement : au-delà de 6 à la fois, un délai
 * dépassé est relu au calme avant d'être jugé (`LecturePageAccueil::CALME`).
 *
 * Cette commande ne figure pas elle-même au calendrier : un premier lancement
 * est toujours demandé à la main ; seule la REPRISE d'un passage continu
 * demandé y est inscrite.
 */
class CrmEntreprisesVerifierSites extends Command
{
    use ArretSurSignal;
    use JournaliseLaCommande;

    protected $signature = 'crm:entreprises:verifier-sites
                            {--dry-run : Essai à blanc : les sites sont lus, rien n\'est écrit (ni marqueur, ni curseur)}
                            {--metier= : Seulement les fiches de ce métier (clé, ex. experts-comptables) ; curseur propre au métier}
                            {--limite= : Ne traiter que N fiches au plus}
                            {--audience= : Seulement les fiches de l\'audience N (priorité : 1)}
                            {--jusqua= : Arrêt propre à HH:MM, heure de Paris (19:00 au plus sans --forcer)}
                            {--forcer : Passer outre la fenêtre de lancement (essai)}
                            {--continu : Jour et nuit jusqu\'au bout, repris seul après une coupure (sans --dry-run, --limite, --jusqua, --forcer)}
                            {--reprise : Réservé à la reprise planifiée d\'un passage continu demandé}
                            {--depuis-debut : Repartir du début (le curseur de ce périmètre revient à 0)}
                            {--paquet= : Fiches par paquet et par transaction (1 à 200 ; 40, ou 8 par requête à la fois en continu)}
                            {--concurrence= : Requêtes HTTP simultanées au plus (1 à 24 ; 3, ou 16 en continu)}
                            {--delai-domaine-ms=1500 : Attente minimale entre deux requêtes d\'un même domaine (1000 à 60000)}
                            {--timeout=5 : Délai d\'attente d\'une requête, en secondes (1 à 10)}';

    protected $description = 'Vérifie les sites devinés par le SIREN (accueil ou mentions légales), par lots, avec reprise au curseur. Ne supprime rien.';

    /**
     * Adresses lues gardées en mémoire (statut, quelques SIREN, lien de
     * mentions) au plus ; `crm.verifier_sites.cache_max` la réduit en test.
     */
    private const CACHE_MAX = 20000;

    /** Requêtes à la fois : plafond, et défaut en continu. */
    private const CONCURRENCE_MAX = 24;

    private const CONCURRENCE_CONTINU = 16;

    /** Fiches par paquet et par requête à la fois, en continu : chaque paquet attend son site le plus lent. */
    private const FICHES_PAR_REQUETE = 8;

    /** Paliers du frein ; 6 est le plancher (le régime d'avant). */
    private const PALIERS = [24, 16, 8, 6];

    /** Frein : charge moyenne sur une minute, par cœur (`crm.verifier_sites.charge_max_par_coeur`). */
    private const CHARGE_MAX_PAR_COEUR = 2.0;

    /** Frein : part des requêtes au délai dépassé (`crm.verifier_sites.delais_max`). */
    private const DELAIS_MAX = 0.4;

    /** Frein : requêtes au moins pour juger cette part (`crm.verifier_sites.delais_min_requetes`). */
    private const DELAIS_MIN_REQUETES = 40;

    /** Paquets calmes avant de remonter d'un palier (`crm.verifier_sites.paquets_calmes`). */
    private const PAQUETS_CALMES = 10;

    /** Rechutes comptées au plus : l'attente double à chacune (10, 20… 160 paquets calmes). */
    private const RECHUTES_MAX = 4;

    /** Paquets sur lesquels le débit est mesuré : il suit le frein et la nature des fiches. */
    private const FENETRE_DEBIT = 30;

    /** Marque des demandes écrites depuis le plafond à 24 : avant elle, « 6 » était le défaut. */
    private const REGLAGE = 2;

    /** Plancher du délai par domaine : jamais deux requêtes d'un même site sans pause (#314). */
    private const DELAI_MIN_MS = 1000;

    private const STATUT_ERREUR = 'erreur';

    /** Continu : une fiche « injoignable » est relue au-delà de ce nombre de jours. */
    private const INJOIGNABLE_RELU_JOURS = 30;

    /** Continu : attentes (secondes) avant de rejouer un paquet refusé pour un verrou. */
    private const PAUSES_BLOCAGE = [2, 5, 15, 30, 60];

    /** Continu : minutes d'attente au plus d'un segment en cours de calcul. */
    private const ATTENTES_SEGMENT_MAX = 120;

    /** Libellés du rapport, dans l'ordre d'affichage. */
    private const LIBELLES = [
        'verifies' => 'vérifiés',
        'verifies_accueil' => '  dont SIREN sur l\'accueil',
        'verifies_mentions' => '  dont SIREN dans les mentions légales',
        'non_conformes' => 'non conformes (SIREN absent, restent non vérifiés)',
        'injoignables' => 'injoignables',
        'ignores_robots' => 'ignorés (robots.txt)',
        'inchanges' => 'inchangés (même marqueur et même version : non réécrits)',
        'erreurs' => 'erreurs (non marquées)',
        'deja_vues' => 'déjà vues (mode continu : non relues)',
        'ecartes' => 'écartés (fiche modifiée pendant la lecture, ou site remplacé qui libérerait d\'anciennes adresses)',
        'fiches_lues' => 'fiches lues',
        'paquets' => 'paquets validés',
        'requetes' => 'requêtes envoyées',
        'delais_depasses' => '  dont délai dépassé',
        'relues' => '  dont relues au calme (délai dépassé à la première lecture)',
        'freins' => 'paliers descendus (frein : charge ou délais dépassés)',
        'concurrence_courante' => 'requêtes à la fois en fin de passage',
    ];

    /** @var array<string, int> */
    private array $bilan = [];

    /** @var array<string, array{statut: string, sirens: list<string>, mentions: ?string, finale: string}> */
    private array $cache = [];

    private string $workspaceId = '';

    /** Requêtes à la fois demandées, puis courantes (le frein). */
    private int $demandees = 1;

    private int $courantes = 1;

    private int $calmes = 0;

    /** Le frein est-il remonté depuis sa dernière descente ; combien de fois a-t-il alors rechuté. */
    private bool $remonte = false;

    private int $rechutes = 0;

    /** @var list<array{int, float}> fiches vues et heure, à la fin de chacun des derniers paquets */
    private array $debit = [];

    /** Numéro de la demande continue que ce passage sert ; null hors mode continu. */
    private ?string $demande = null;

    public function handle(DomainFinderService $finder): int
    {
        $metier = $this->option('metier');
        if (! FiltreMetier::valide($metier)) {
            $this->error(FiltreMetier::REFUS);

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        $forcer = (bool) $this->option('forcer');
        $limite = $this->entier('limite', 1, PHP_INT_MAX);
        $audience = $this->entier('audience', 1, PHP_INT_MAX);
        $paquet = $this->entier('paquet', 1, 200);
        $concurrence = $this->entier('concurrence', 1, self::CONCURRENCE_MAX);
        $delai = $this->entier('delai-domaine-ms', self::DELAI_MIN_MS, 60000);
        $timeout = $this->entier('timeout', 1, 10);
        $jusqua = $this->option('jusqua');
        $continu = (bool) $this->option('continu');
        $reprise = (bool) $this->option('reprise');
        $this->demande = null;
        $this->courantes = 0;
        if (($reprise && ! $continu) || ($continu && ($dryRun || $forcer || $limite !== null || $jusqua !== null))) {
            $this->error('--continu s\'emploie sans --dry-run, --forcer, --limite ni --jusqua ; --reprise demande --continu.');

            return self::FAILURE;
        }
        $concurrence ??= $continu ? self::CONCURRENCE_CONTINU : 3;
        $paquet ??= $continu && is_int($concurrence) ? min(200, max(40, $concurrence * self::FICHES_PAR_REQUETE)) : 40;
        if ($limite === false || $audience === false || $paquet === false || $concurrence === false
            || $delai === false || $delai === null || $timeout === false || $timeout === null
            || ($jusqua !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $jusqua) !== 1)) {
            $this->error('Options invalides (--limite ≥ 1, --paquet 1 à 200, --concurrence 1 à 24, --delai-domaine-ms 1000 à 60000, --timeout 1 à 10, --jusqua HH:MM).');

            return self::FAILURE;
        }

        $maintenant = Carbon::now(VerificationSite::FUSEAU);
        if (! $forcer && ! $continu && ($raison = VerificationSite::horsFenetre($maintenant)) !== null) {
            $this->error("Refus de démarrer : hors fenêtre ({$raison}). --forcer pour un essai.");

            return self::FAILURE;
        }
        $fin = $continu ? null : $this->heureDArret($maintenant, $jusqua, $forcer);

        $slug = (string) config('crm.ingest.business_workspace', 'axion-ia');
        $workspaceId = DB::table('workspaces')->where('slug', $slug)->whereNull('deleted_at')->value('id');
        if ($workspaceId === null) {
            $this->error('Espace business introuvable.');

            return self::FAILURE;
        }
        $this->workspaceId = (string) $workspaceId;

        return WorkspaceContext::run($this->workspaceId, function () use ($finder, $dryRun, $limite, $audience, $paquet, $concurrence, $delai, $timeout, $fin, $continu, $reprise): int {
            if ($audience !== null && ! DB::table('email_audiences')->where('id', $audience)
                ->where('workspace_id', $this->workspaceId)->whereNull('deleted_at')->exists()) {
                $this->error("Audience {$audience} introuvable dans l'espace business.");

                return self::FAILURE;
            }
            $verrou = DemandeContinue::verrou($this->workspaceId);
            if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS ok', [$verrou])->ok) {
                $this->error('Une autre exécution est en cours : refus.');

                return self::FAILURE;
            }
            $this->ecouterArret();
            try {
                if ($continu) {
                    $options = ['audience' => $audience, 'metier' => $this->option('metier'), 'paquet' => $paquet,
                        'concurrence' => $concurrence, 'delai' => $delai, 'timeout' => $timeout, 'reglage' => self::REGLAGE];
                    $issue = $this->servirLaDemande($reprise, $options);
                    if ($issue !== null) {
                        return $issue;
                    }
                }
                $dormir = static function (int $ms): void {
                    if ($ms > 0) {
                        Sleep::usleep($ms * 1000);
                    }
                };

                $code = $this->parcourir($finder, $dryRun, $limite, $audience, $paquet, $concurrence, new LecturePageAccueil($concurrence, $timeout, $delai, $dormir), $fin);
                if ($this->demande !== null && $code !== self::SUCCESS
                    && (int) (DemandeContinue::lire($this->workspaceId)['echecs'] ?? 0) >= DemandeContinue::ESSAIS_MAX) {
                    DemandeContinue::abandonner($this->workspaceId);
                }

                return $code;
            } finally {
                $this->rendreSignaux();
                DB::select('SELECT pg_advisory_unlock(hashtext(?))', [$verrou]);
            }
        });
    }

    /**
     * Ouvre (ou retrouve, à la reprise) la demande continue, verrou tenu.
     * Null : le parcours peut partir ; sinon le code de sortie.
     *
     * @param  array<string, mixed>  $options
     */
    private function servirLaDemande(bool $reprise, array $options): ?int
    {
        if (! $reprise) {
            // Ici et pas seulement au parcours : une pause immédiate ne doit pas perdre `--depuis-debut`.
            if ((bool) $this->option('depuis-debut')) {
                $metier = $this->option('metier');
                CurseurTraitement::remettreAZero($this->workspaceId, VerificationSite::cleCurseur(
                    is_int($options['audience']) ? $options['audience'] : null,
                    is_string($metier) ? $metier : null,
                ));
            }
            /** @var array<string, int|string|null> $options */
            DemandeContinue::enregistrer($this->workspaceId, $options);
        }
        $demande = DemandeContinue::lire($this->workspaceId);
        if ($demande === null || ($demande['active'] ?? false) !== true) {
            $this->line('Aucun passage continu demandé.');

            return self::SUCCESS;
        }
        if (DemandeContinue::doitCeder($this->workspaceId, Carbon::now())) {
            $this->line('Mode continu : reprise automatique après le traitement lourd du jour.');

            return self::SUCCESS;
        }
        $echecs = (int) ($demande['echecs'] ?? 0);
        if ($echecs >= DemandeContinue::ESSAIS_MAX) {
            DemandeContinue::abandonner($this->workspaceId);

            return self::FAILURE;
        }
        // Compté AVANT de partir : un processus tué net ne passe par aucun gestionnaire.
        $this->demande = (string) $demande['numero'];
        // Repris après une coupure : le palier atteint par le frein est gardé.
        $this->courantes = (int) ($demande['concurrence_courante'] ?? 0);
        DemandeContinue::noter($this->workspaceId, $this->demande, ['echecs' => $echecs + 1]);

        return null;
    }

    private function parcourir(DomainFinderService $finder, bool $dryRun, ?int $limite, ?int $audience, int $paquet, int $concurrence, LecturePageAccueil $lecteur, ?CarbonInterface $fin): int
    {
        $metier = $this->option('metier');
        $cle = VerificationSite::cleCurseur($audience, $metier);
        $this->bilan = array_fill_keys(array_keys(self::LIBELLES), 0);
        $this->cache = [];
        $this->demandees = $concurrence;
        $this->courantes = $this->courantes > 0 ? min($this->courantes, $concurrence) : $concurrence;
        $this->calmes = 0;
        $this->remonte = false;
        $this->rechutes = 0;
        $this->debit = [[0, (float) Carbon::now()->getPreciseTimestamp(3) / 1000]];
        $lecteur->regler($this->courantes);

        if ((bool) $this->option('depuis-debut') && ! $dryRun) {
            CurseurTraitement::remettreAZero($this->workspaceId, $cle);
        }
        // À la reprise, l'option n'est jamais gardée : le curseur avance.
        $depart = (bool) $this->option('depuis-debut') ? 0 : (CurseurTraitement::lire($this->workspaceId, $cle) ?? 0);
        // La plage comptée : les fiches qui existent au lancement, après le
        // curseur de départ. Une fiche créée pendant le lancement (saisie,
        // import) n'en fait pas partie : pas de fausse alerte (#314, R5).
        // Corbeille comprise, exprès : la plage couvre toutes les lignes.
        // En continu, pas de comptage : il lirait toute la table à chaque reprise.
        $compter = $this->demande === null;
        $plafond = $compter ? (int) (DB::selectOne('SELECT max(id) AS m FROM companies WHERE workspace_id = ?', [$this->workspaceId])->m ?? 0) : 0;
        $avant = $compter ? $this->compterFiches($depart, $plafond) : ['toutes' => 0, 'vivantes' => 0];
        $curseur = $depart;
        $arretHeure = false;
        $termine = false;
        $interruption = null;
        $arretDeLaDemande = false;
        $pause = false;
        $attentes = 0;
        if ($this->demande !== null) {
            [$sql, $liaisons] = VerificationSite::selectionSql($this->workspaceId, $depart, PHP_INT_MAX, $audience, $metier);
            $restantes = (int) (DB::selectOne("SELECT count(*) AS n FROM ({$sql}) AS restantes", $liaisons)->n ?? 0);
            DemandeContinue::noter($this->workspaceId, $this->demande, ['restantes' => $restantes]);
        }
        try {
            while (! $this->arretDemande) {
                if ($fin !== null && Carbon::now(VerificationSite::FUSEAU)->greaterThanOrEqualTo($fin)) {
                    $arretHeure = true;
                    break;
                }
                $numero = $this->demande;
                if ($numero !== null) {
                    $this->exigerLeVerrou();
                    if (! DemandeContinue::active($this->workspaceId, $numero)) {
                        $arretDeLaDemande = true;
                        break;
                    }
                    if (DemandeContinue::doitCeder($this->workspaceId, Carbon::now())) {
                        $pause = true;
                        break;
                    }
                }
                $combien = $limite === null ? $paquet : min($paquet, $limite - $this->bilan['fiches_lues']);
                if ($combien <= 0) {
                    break;
                }
                [$sql, $liaisons] = VerificationSite::selectionSql($this->workspaceId, $curseur, $combien, $audience, $metier);
                $fiches = DB::select($sql, $liaisons);
                // Lu APRÈS le paquet : un segment vidé par un calcul ferait croire le parcours fini, et ses fiches seraient sautées.
                if ($audience !== null && ($incomplet = SuiviCalcul::incomplets($this->workspaceId, [$audience])) !== []) {
                    // Continu : le calcul d'un segment prend du temps, on l'attend.
                    if ($this->demande !== null && $attentes < self::ATTENTES_SEGMENT_MAX) {
                        $attentes++;
                        Sleep::sleep(60);

                        continue;
                    }
                    $this->error($incomplet[$audience]);
                    throw new RuntimeException('segment incomplet');
                }
                if ($fiches === []) {
                    // Une connexion rouverte a perdu le verrou et l'espace : « rien à lire » ne prouverait rien.
                    if ($this->demande !== null) {
                        $this->exigerLeVerrou();
                    }
                    $termine = true;
                    break;
                }
                $mesures = $lecteur->mesures();
                $this->traiterAvecRejeu(array_values($fiches), $finder, $lecteur, $cle, $dryRun);
                $this->suivreLeDebit(count($fiches), $mesures, $lecteur);
                $attentes = 0;
                $curseur = (int) $fiches[count($fiches) - 1]->id;
            }
        } catch (Throwable $e) {
            $interruption = $e;
        }
        if (($this->arretDemande || $arretDeLaDemande) && ! $termine) {
            $this->noterArretSurSignal();
        }
        // Une coupure (signal) laisse la demande active : la reprise planifiée la sert.
        if ($this->demande !== null && $interruption === null) {
            if ($termine) {
                DemandeContinue::clore($this->workspaceId, 'termine');
            } else {
                DemandeContinue::noter($this->workspaceId, $this->demande, ['echecs' => 0]);
            }
        }
        $apres = $compter ? $this->compterFiches($depart, $plafond) : $avant;

        $this->bilan['concurrence_courante'] = $this->courantes;
        Log::info('crm.entreprises.verifier_sites', $this->bilan + [
            'secondes_noms' => (int) round($lecteur->mesures()['secondes_noms']),
            'secondes_reseau' => (int) round($lecteur->mesures()['secondes_reseau']),
            'dry_run' => $dryRun, 'audience' => $audience, 'metier' => $metier, 'curseur' => $curseur,
        ] + ($compter ? [
            'lignes_avant' => $avant['toutes'], 'lignes_apres' => $apres['toutes'],
            'vivantes_avant' => $avant['vivantes'], 'vivantes_apres' => $apres['vivantes'],
        ] : []));
        $this->info($dryRun ? '[À BLANC] les sites ont été lus, rien n\'a été écrit (ni marqueur, ni curseur).' : 'Vérification appliquée.');
        $lignes = [];
        foreach (self::LIBELLES as $k => $libelle) {
            $lignes[] = [$libelle, $this->bilan[$k]];
        }
        if ($compter) {
            $lignes[] = ['lignes avant (plage parcourue, corbeille comprise)', $avant['toutes']];
            $lignes[] = ['lignes après (plage parcourue, corbeille comprise)', $apres['toutes']];
            $lignes[] = ['fiches vivantes avant', $avant['vivantes']];
            $lignes[] = ['fiches vivantes après', $apres['vivantes']];
        }
        $this->table(['compteur', 'nombre'], $lignes);
        $this->line("Curseur : fiche {$depart} → fiche {$curseur}" . ($audience !== null ? " (audience {$audience})" : '') . ($metier !== null ? " (métier {$metier})" : '') . '.');
        if ($arretDeLaDemande) {
            $this->warn('Mode continu arrêté à la demande : le curseur est gardé.');
        } elseif ($pause) {
            $this->warn('Mode continu : reprise automatique après le traitement lourd du jour.');
        } elseif ($this->arretDemande) {
            $this->warn("Arrêt demandé : le paquet en cours est fini, reprise au curseur (fiche {$curseur}).");
        } elseif ($arretHeure && $fin !== null) {
            $this->warn('Arrêt à ' . $fin->format('H:i') . " (heure de Paris) : {$this->bilan['paquets']} paquet(s) validé(s), reprise au curseur au prochain lancement.");
        } elseif ($termine) {
            $this->line('Parcours terminé pour ce périmètre (--depuis-debut pour le reprendre).');
        }

        if ($avant !== $apres) {
            $this->error("Comptage des fiches DIFFÉRENT : {$avant['toutes']} avant, {$apres['toutes']} après ({$avant['vivantes']} → {$apres['vivantes']} vivantes). Ce traitement ne crée, ne supprime ni ne met à la corbeille rien : à examiner.");

            return self::FAILURE;
        }
        if ($compter) {
            $this->line("Comptage des fiches : identique ({$avant['toutes']} avant, {$apres['toutes']} après ; {$apres['vivantes']} vivantes).");
        }

        if ($interruption !== null) {
            $this->error('INTERROMPU : ' . $interruption::class . ". Les paquets validés restent ; reprise au curseur (fiche {$curseur}).");
            // La classe seulement : le message d'une `QueryException` porte le
            // SQL et ses valeurs (sites, identifiants).
            Log::error('crm:entreprises:verifier-sites interrompu', ['exception' => $interruption::class, 'curseur' => $curseur]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Après un paquet : compter, freiner ou relâcher, et noter le débit dans la demande continue.
     *
     * @param  array{requetes: int, delais_depasses: int, relues: int, secondes_noms: float, secondes_reseau: float}  $avant
     */
    private function suivreLeDebit(int $fiches, array $avant, LecturePageAccueil $lecteur): void
    {
        $apres = $lecteur->mesures();
        $requetes = $apres['requetes'] - $avant['requetes'];
        $depasses = $apres['delais_depasses'] - $avant['delais_depasses'];
        $this->bilan['requetes'] += $requetes;
        $this->bilan['delais_depasses'] += $depasses;
        // Les relectures au calme ne disent rien de la vitesse : hors du calcul du frein.
        $relues = $apres['relues'] - $avant['relues'];
        $this->bilan['relues'] += $relues;
        $requetes -= $relues;

        $charge = (float) (sys_getloadavg()[0] ?? 0.0) / self::coeurs();
        $trop = $charge > (float) config('crm.verifier_sites.charge_max_par_coeur', self::CHARGE_MAX_PAR_COEUR)
            || ($requetes >= (int) config('crm.verifier_sites.delais_min_requetes', self::DELAIS_MIN_REQUETES)
                && $depasses > $requetes * (float) config('crm.verifier_sites.delais_max', self::DELAIS_MAX));
        $this->calmes = $trop ? 0 : $this->calmes + 1;
        if ($trop) {
            $plusBas = array_values(array_filter(self::PALIERS, fn (int $p): bool => $p < $this->courantes));
            if ($plusBas !== []) {
                $this->courantes = $plusBas[0];
                $this->bilan['freins']++;
                $this->rechutes = min(self::RECHUTES_MAX, $this->rechutes + ($this->remonte ? 1 : 0));
                $this->remonte = false;
            }
        } elseif ($this->calmes >= (int) config('crm.verifier_sites.paquets_calmes', self::PAQUETS_CALMES) * 2 ** $this->rechutes && $this->courantes < $this->demandees) {
            $plusHaut = array_filter(self::PALIERS, fn (int $p): bool => $p > $this->courantes && $p < $this->demandees);
            $this->courantes = $plusHaut === [] ? $this->demandees : min($plusHaut);
            $this->calmes = 0;
            $this->remonte = true;
        }
        $lecteur->regler($this->courantes);

        if ($this->demande === null) {
            return;
        }
        // Débit des derniers paquets (pauses comprises) et fin à ce rythme.
        $this->debit[] = [$this->debit[count($this->debit) - 1][0] + $fiches, (float) Carbon::now()->getPreciseTimestamp(3) / 1000];
        $this->debit = array_slice($this->debit, -(self::FENETRE_DEBIT + 1));
        [$vuesAvant, $depuis] = $this->debit[0];
        [$vues, $jusqua] = $this->debit[count($this->debit) - 1];
        $parHeure = (int) round(($vues - $vuesAvant) * 3600 / max(1.0, $jusqua - $depuis));
        $restantes = (int) (DemandeContinue::lire($this->workspaceId)['restantes'] ?? 0);
        DemandeContinue::noter($this->workspaceId, $this->demande, [
            'concurrence_courante' => $this->courantes,
            'freins' => $this->bilan['freins'],
            'delais_depasses' => $this->bilan['delais_depasses'],
            'debit_heure' => $parHeure,
            'fin_estimee' => $parHeure > 0
                ? Carbon::now(VerificationSite::FUSEAU)->addSeconds((int) ceil($restantes * 3600 / $parHeure))->format('Y-m-d H:i')
                : null,
        ]);
    }

    /** Cœurs de la machine (la charge lue est celle de l'hôte). */
    private static function coeurs(): int
    {
        static $coeurs = null;

        return $coeurs ??= max(1, substr_count((string) @file_get_contents('/proc/cpuinfo'), "\nprocessor") + 1);
    }

    private function exigerLeVerrou(): void
    {
        if (! DemandeContinue::verrouTenu($this->workspaceId, true)) {
            throw new RuntimeException('verrou perdu');
        }
    }

    /**
     * Un paquet ; en continu, refusé pour un verrou, il est rejoué ENTIER (la
     * transaction est annulée, les pages lues restent en mémoire).
     *
     * @param  list<stdClass>  $fiches
     */
    private function traiterAvecRejeu(array $fiches, DomainFinderService $finder, LecturePageAccueil $lecteur, string $cle, bool $dryRun): void
    {
        $essai = 0;
        while (true) {
            try {
                $this->traiterPaquet($fiches, $finder, $lecteur, $cle, $dryRun);

                return;
            } catch (Throwable $e) {
                if ($this->demande === null || ! self::estUnBlocage($e) || $essai >= count(self::PAUSES_BLOCAGE)) {
                    throw $e;
                }
                Log::info('crm:entreprises:verifier-sites paquet rejoué après un verrou', ['essai' => $essai + 1]);
                Sleep::sleep(self::PAUSES_BLOCAGE[$essai]);
                $essai++;
            }
        }
    }

    /** Verrou indisponible, interblocage ou conflit d'écriture (codes PostgreSQL). */
    private static function estUnBlocage(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (in_array((string) $cause->getCode(), ['55P03', '40P01', '40001'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Continu : la fiche porte déjà un marqueur de cette version pour cette
     * adresse ; « injoignable » depuis plus de 30 jours, elle est relue.
     */
    private static function dejaVue(stdClass $f): bool
    {
        if ($f->statut_avant === null || (string) $f->v_avant !== (string) VerificationSite::VERSION
            || $f->url_avant !== LecturePageAccueil::cible((string) $f->website)) {
            return false;
        }

        return $f->statut_avant !== SiteMedia::INJOIGNABLE
            || (string) $f->le_avant >= Carbon::now(VerificationSite::FUSEAU)->subDays(self::INJOIGNABLE_RELU_JOURS)->toDateString();
    }

    /**
     * L'heure d'arrêt du jour (Paris) : `--jusqua`, plafonnée à la fin de
     * fenêtre sans `--forcer` ; aucune avec `--forcer` sans `--jusqua`. Avec
     * `--forcer`, une heure déjà passée est celle du LENDEMAIN (22:00 →
     * `--jusqua=01:00` : arrêt à 01:00 le lendemain).
     */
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

    /**
     * Les fiches de la plage parcourue — celles qui existaient au lancement,
     * après le curseur de départ (`$depart` < id ≤ `$plafond`) : TOUTES,
     * corbeille comprise (rien ne doit disparaître), et les vivantes (rien ne
     * doit partir à la corbeille). Une fiche créée pendant un lancement de
     * 11 h n'en fait pas partie : pas de fausse alerte (#314, R5).
     *
     * @return array{toutes: int, vivantes: int}
     */
    private function compterFiches(int $depart, int $plafond): array
    {
        $n = DB::table('companies')->where('workspace_id', $this->workspaceId)
            ->where('id', '>', $depart)->where('id', '<=', $plafond)
            ->selectRaw('count(*) AS toutes, count(*) FILTER (WHERE deleted_at IS NULL) AS vivantes')
            ->first();

        return ['toutes' => (int) ($n->toutes ?? 0), 'vivantes' => (int) ($n->vivantes ?? 0)];
    }

    /** @param  list<stdClass>  $fiches */
    private function traiterPaquet(array $fiches, DomainFinderService $finder, LecturePageAccueil $lecteur, string $cle, bool $dryRun): void
    {
        $delta = [];
        $verifiees = [];

        // 1. La page d'accueil (réseau HORS transaction).
        $aLire = [];
        foreach ($fiches as $f) {
            $this->compter($delta, 'fiches_lues');
            $f->siren = (string) preg_replace('/\D/', '', (string) $f->siren);
            $f->deja = $this->demande !== null && self::dejaVue($f);
            $f->cible = $f->deja ? null : LecturePageAccueil::cible((string) $f->website);
            $f->decision = null;
            $f->mentions = null;
            if ($f->deja) {
                continue;
            }
            if ($f->cible === null) {
                $f->decision = [SiteMedia::INJOIGNABLE, null, null, VerificationSite::MOTIF_ADRESSE];
            } else {
                $aLire[] = $f->cible;
            }
        }
        $this->lire($aLire, $lecteur, $finder);

        $aLire = [];
        foreach ($fiches as $f) {
            if ($f->decision !== null || $f->cible === null) {
                continue;
            }
            $lu = $this->cache[$f->cible] ?? ['statut' => self::STATUT_ERREUR, 'sirens' => [], 'mentions' => null, 'finale' => $f->cible];
            // Arrivée sur un AUTRE domaine (parking, revente, annuaire) : la
            // page n'est pas celle du site deviné, rien n'y prouve (#314, R1).
            $motif = $lu['statut'] === LecturePageAccueil::STATUT_LU ? VerificationSite::motifArrivee($f->cible, $lu['finale']) : null;
            $f->decision = $motif !== null ? [SiteMedia::NON_CONFORME, $f->cible, null, $motif] : match ($lu['statut']) {
                LecturePageAccueil::STATUT_LU => in_array($f->siren, $lu['sirens'], true)
                    ? [SiteMedia::VERIFIE, $f->cible, VerificationSite::PREUVE_ACCUEIL, null] : null,
                LecturePageAccueil::STATUT_ROBOTS => [SiteMedia::ROBOTS_INTERDIT, $f->cible, null, null],
                LecturePageAccueil::STATUT_ILLISIBLE => [SiteMedia::INJOIGNABLE, $f->cible, null, VerificationSite::MOTIF_ILLISIBLE],
                self::STATUT_ERREUR => false,
                default => [SiteMedia::INJOIGNABLE, $f->cible, null, null],
            };
            if ($f->decision === null) {
                // 2. Accueil lu sans le SIREN : les mentions légales.
                $base = VerificationSite::memeSite($lu['finale'], $f->cible) ? $lu['finale'] : $f->cible;
                $f->mentions = $lu['mentions'] ?? VerificationSite::mentionsParDefaut($base);
                if ($f->mentions === null) {
                    $f->decision = [SiteMedia::NON_CONFORME, $f->cible, null, null];
                } else {
                    $aLire[] = $f->mentions;
                }
            }
        }
        $this->lire($aLire, $lecteur, $finder);
        foreach ($fiches as $f) {
            if ($f->decision === null && $f->mentions !== null) {
                $lu = $this->cache[$f->mentions] ?? null;
                $motif = null;
                $prouve = false;
                if ($lu !== null && $lu['statut'] === LecturePageAccueil::STATUT_LU) {
                    // Mentions redirigées vers un autre domaine : jamais une preuve (R1).
                    $motif = VerificationSite::motifArrivee($f->cible, $lu['finale']);
                    $prouve = $motif === null && in_array($f->siren, $lu['sirens'], true);
                }
                $f->decision = $prouve
                    ? [SiteMedia::VERIFIE, $f->cible, VerificationSite::PREUVE_MENTIONS, null]
                    : [SiteMedia::NON_CONFORME, $f->cible, null, $motif];
            }
        }

        // 3. Écrire, dans UNE transaction par paquet, avec le curseur. À blanc :
        // AUCUNE écriture, ni transaction — un `SELECT count(*)` au même WHERE
        // dit si l'écriture aurait eu lieu (#314, R3).
        if (! $dryRun) {
            DB::beginTransaction();
        }
        try {
            if (! $dryRun) {
                DB::statement("SET LOCAL app.conserver_updated_at = 'on'");
                if ($this->demande !== null) {
                    // Ne pas retenir les travaux de nuit : attente courte, paquet rejoué.
                    DB::statement("SET LOCAL lock_timeout = '3s'");
                }
            }
            foreach ($fiches as $f) {
                if ($f->deja) {
                    $this->compter($delta, 'deja_vues');

                    continue;
                }
                if (! is_array($f->decision)) {
                    $this->compter($delta, 'erreurs');

                    continue;
                }
                if ($this->inchange($f)) {
                    $this->compter($delta, 'inchanges');

                    continue;
                }
                try {
                    $n = $dryRun ? $this->compterEligibles($f) : DB::transaction(fn (): int => $this->ecrire($f));
                } catch (Throwable $e) {
                    if ($this->demande !== null && self::estUnBlocage($e)) {
                        throw $e; // le paquet entier sera rejoué : aucune fiche sautée
                    }
                    Log::warning('crm:entreprises:verifier-sites écriture en erreur', ['fiche' => (int) $f->id, 'exception' => $e::class]);
                    $this->compter($delta, 'erreurs');

                    continue;
                }
                if ($n === 0) {
                    $this->compter($delta, 'ecartes');

                    continue;
                }
                [$statut, , $preuve] = $f->decision;
                // Le seul verdict qui change ici : la fiche, douteuse, devient vérifiée.
                if ($statut === SiteMedia::VERIFIE && ! $dryRun) {
                    $verifiees[] = (int) $f->id;
                }
                match ($statut) {
                    SiteMedia::VERIFIE => $this->compter($delta, $preuve === VerificationSite::PREUVE_MENTIONS ? 'verifies_mentions' : 'verifies_accueil'),
                    SiteMedia::NON_CONFORME => $this->compter($delta, 'non_conformes'),
                    SiteMedia::ROBOTS_INTERDIT => $this->compter($delta, 'ignores_robots'),
                    default => $this->compter($delta, 'injoignables'),
                };
            }
            if (! $dryRun) {
                CurseurTraitement::ecrire($this->workspaceId, $cle, (int) $fiches[count($fiches) - 1]->id);
                if ($this->demande !== null) {
                    DemandeContinue::avancer($this->workspaceId, $this->demande, count($fiches));
                }
                DB::commit();
                RecalculCible::fiches($verifiees, $this->workspaceId);
            }
        } catch (Throwable $e) {
            if (! $dryRun) {
                DB::rollBack();
            }

            throw $e;
        }
        $delta['verifies'] = ($delta['verifies_accueil'] ?? 0) + ($delta['verifies_mentions'] ?? 0);
        foreach ($delta as $k => $n) {
            $this->bilan[$k] = ($this->bilan[$k] ?? 0) + $n;
        }
        $this->bilan['paquets']++;
    }

    /**
     * Pose le marqueur — et RIEN d'autre : seule la clé `site_entreprise` de
     * `metadata` change. Seulement si la fiche est toujours vivante, au même
     * site, et toujours « non vérifiée » (jamais d'écrasement d'un `verifie`).
     */
    private function ecrire(stdClass $f): int
    {
        if ($this->libererait($f)) {
            return 0;
        }
        [$statut, $url, $preuve, $motif] = $f->decision;
        $valeur = ['statut' => $statut, 'url' => $url]
            + ($preuve !== null ? ['preuve' => $preuve] : [])
            + ($motif !== null ? ['motif' => $motif] : [])
            + ['le' => Carbon::now(VerificationSite::FUSEAU)->toDateString(), 'v' => VerificationSite::VERSION];

        return DB::update(
            "UPDATE companies
                SET metadata = COALESCE(metadata, '{}'::jsonb) || jsonb_build_object(?::text, ?::jsonb)
              WHERE " . self::gardeEcritureSql(),
            [SiteFiable::CLE, json_encode($valeur, JSON_THROW_ON_ERROR), ...$this->gardeEcritureLiaisons($f)],
        );
    }

    /** À blanc : la fiche serait-elle écrite ? Même WHERE que `ecrire`, rien d'écrit. */
    private function compterEligibles(stdClass $f): int
    {
        return $this->libererait($f) ? 0 : (int) DB::selectOne(
            'SELECT count(*) AS n FROM companies WHERE ' . self::gardeEcritureSql(),
            $this->gardeEcritureLiaisons($f),
        )->n;
    }

    /**
     * Le site a été remplacé ou saisi (`field_origins.website`) : ce n'est plus la devinette d'origine. Le vérifier sortirait de quarantaine
     * les personnes relevées sur l'ANCIEN site : refusé tant qu'une adresse n'est pas sur le domaine de celui-ci.
     */
    private function libererait(stdClass $f): bool
    {
        return $f->decision[0] === SiteMedia::VERIFIE
            && DB::table('companies')->where('id', (int) $f->id)->whereNull('deleted_at')->whereRaw("jsonb_exists(COALESCE(field_origins, '{}'::jsonb), 'website')")->exists()
            && QuarantaineSite::siteLibererait((int) $f->id, (string) $f->website);
    }

    /** La fiche est toujours vivante, au même site, et toujours « non vérifiée ». */
    private static function gardeEcritureSql(): string
    {
        return 'id = ? AND workspace_id = ? AND deleted_at IS NULL AND website = ? AND ' . SiteFiable::nonVerifieSql('companies');
    }

    /** @return list<int|string> */
    private function gardeEcritureLiaisons(stdClass $f): array
    {
        return [(int) $f->id, $this->workspaceId, (string) $f->website];
    }

    /**
     * Le marqueur en place porte déjà ce statut, ce motif, cette adresse et
     * cette version : le réécrire ne changerait que sa date, au prix d'une
     * version de ligne et d'entrées dans chaque index (#314, R6).
     */
    private function inchange(stdClass $f): bool
    {
        [$statut, $url, , $motif] = $f->decision;

        return $statut !== SiteMedia::VERIFIE
            && $f->statut_avant === $statut
            && $f->url_avant === $url
            && $f->motif_avant === $motif
            && (string) $f->v_avant === (string) VerificationSite::VERSION;
    }

    /**
     * Lit les adresses pas encore en mémoire, et n'en garde que le statut,
     * les SIREN prouvés et le lien de mentions légales. Une lecture groupée
     * qui lève est refaite adresse par adresse ; celle qui lève encore est
     * `erreur` (fiche comptée, non marquée).
     *
     * @param  list<string>  $cibles
     */
    private function lire(array $cibles, LecturePageAccueil $lecteur, DomainFinderService $finder): void
    {
        // Purger AVANT de choisir les adresses à lire : une purge après ce
        // choix effaçait des adresses déjà en mémoire que le paquet en cours
        // allait lire (#314, R2). Après la purge, toutes les adresses du
        // paquet sont relues : elles sont toutes en mémoire au retour.
        $cibles = array_values(array_unique($cibles));
        if (count($this->cache) + count($cibles) > max(1, (int) config('crm.verifier_sites.cache_max', self::CACHE_MAX))) {
            $this->cache = [];
        }
        $nouvelles = array_values(array_filter($cibles, fn (string $c): bool => ! isset($this->cache[$c])));
        if ($nouvelles === []) {
            return;
        }
        // Chaque page est réduite dès son arrivée : un paquet de grosses pages ne tient jamais entier en mémoire.
        $reduire = static fn (string $corps, string $finale): array => [
            'sirens' => $finder->sirensDansPage($corps),
            'mentions' => VerificationSite::lienMentions(DomainFinderService::tronquer($corps), $finale),
        ];
        try {
            $lus = $lecteur->lire($nouvelles, true, reduire: $reduire);
        } catch (Throwable $e) {
            Log::warning('crm:entreprises:verifier-sites lecture groupée en erreur, relecture une à une', ['exception' => $e::class]);
            $lus = [];
            foreach ($nouvelles as $cible) {
                try {
                    $lus += $lecteur->lire([$cible], true, reduire: $reduire);
                } catch (Throwable $e) {
                    Log::warning('crm:entreprises:verifier-sites adresse en erreur', ['exception' => $e::class]);
                }
            }
        }
        foreach ($nouvelles as $cible) {
            $lu = $lus[$cible] ?? null;
            if ($lu === null) {
                $this->cache[$cible] = ['statut' => self::STATUT_ERREUR, 'sirens' => [], 'mentions' => null, 'finale' => $cible];

                continue;
            }
            /** @var array{sirens?: list<string>, mentions?: ?string} $reduit */
            $reduit = $lu['reduit'] ?? [];
            $this->cache[$cible] = [
                'statut' => $lu['statut'],
                'sirens' => $reduit['sirens'] ?? [],
                'mentions' => $reduit['mentions'] ?? null,
                'finale' => $lu['finale'] ?? $cible,
            ];
        }
    }

    /** @param  array<string, int>  $delta */
    private function compter(array &$delta, string $cle): void
    {
        $delta[$cle] = ($delta[$cle] ?? 0) + 1;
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
