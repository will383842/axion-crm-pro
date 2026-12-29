<?php

namespace App\Console\Commands;

use App\Crm\Collecte\JournaliseLePassage;
use App\Crm\Journal\JournalActions;
use App\Crm\Medias\EcritureMediasRegion;
use App\Crm\Medias\ExistenceDomaine;
use App\Crm\Medias\MediasOpposes;
use App\Crm\Medias\MediasRegion;
use App\Crm\Medias\OppositionsMedia;
use App\Crm\Medias\RechercheMediaRegion;
use App\Crm\Opposition\StatutOpposition;
use App\Crm\Pharmacies\SelectionEnrichissement;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Propositions\Propositions;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Referentiels\Classement;
use App\Crm\Scraping\EmailMxValidator;
use App\Crm\Sites\CurseurTraitement;
use App\Crm\Sites\GardeDisque;
use App\Crm\Sites\TelephoneSiteVerifie;
use App\Crm\Sites\VerificationSite;
use App\Services\Domain\DomainFinderService;
use App\Support\WorkspaceContext;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * MÉDIAS PAR RÉGION (V3-19), PARTIE GRATUITE : le site, l'e-mail de rédaction et
 * le téléphone des médias d'une région qui n'ont ni site ni e-mail. Périmètre et
 * traces : `MediasRegion` ; preuve : `RechercheMediaRegion` ; oppositions :
 * `OppositionsMedia` ; écriture et retour arrière : `EcritureMediasRegion`.
 *
 * Le téléphone n'est relevé que si l'éditeur est une société connue : sans
 * fiche, entreprise individuelle ou forme inconnue, il peut être celui d'une
 * personne (règle de `crm:entreprises:telephone-site-verifie`). Aucun journaliste
 * n'est créé, aucune adresse nominative n'est écrite. Aucun appel payant.
 *
 * Prudence : même verrou, même fenêtre et même garde disque (code 4) que les
 * commandes de sites ; curseur persistant par région ; une transaction par
 * paquet. `--dry-run` : sites lus, AUCUNE écriture. Rapport : des nombres.
 *
 * PANNE ≠ « aucun site » : si aucun site n'est prouvé et qu'un candidat n'a pas
 * répondu, le média n'est pas marqué ; il est repris au passage suivant, après
 * les médias jamais lus. Un média écarté pour une opposition est repris de même,
 * dès qu'elle est levée. `PANNES_SUITE_MAX` médias de suite sans AUCUNE réponse :
 * c'est notre réseau, le lot s'arrête et le curseur reste avant eux.
 *
 * Un passage RÉEL est journalisé dans `collecte_passages`, système « presse » ;
 * un essai à blanc, un refus ou une annulation n'y écrivent rien.
 *
 * Interrupteur `CRM_MEDIAS_ENRICHIR_ACTIF` (éteint par défaut) : sans lui, seuls
 * `--dry-run` et `--annuler` sont possibles.
 *
 * `--plafond-usd` : garde-fou demandé par l'atelier. Rien n'est payant ici, la
 * dépense est donc toujours nulle ; la valeur est seulement vérifiée et redite.
 * Une étape payante ajoutée un jour devra la faire respecter.
 *
 * SIGTERM / SIGINT : le paquet en cours est validé, puis le passage sort ;
 * reprise au curseur.
 *
 * ⛔ Pas au calendrier : lancement à la main.
 */
class CrmMediasEnrichirRegion extends Command
{
    use JournaliseLePassage;

    protected $signature = 'crm:medias:enrichir-region
                            {--region= : Région, obligatoire : code INSEE, nom ou sigle (84, AURA…)}
                            {--types= : Seulement ces types de média, séparés par des virgules}
                            {--dry-run : Essai à blanc : sites lus, rien n\'est écrit}
                            {--limite= : Ne traiter que N médias au plus}
                            {--plafond-usd= : Plafond de dépense en dollars (aucun service payant : dépense toujours nulle)}
                            {--jusqua= : Arrêt propre à HH:MM, heure de Paris (19:00 au plus sans --forcer)}
                            {--forcer : Passer outre la fenêtre de lancement (essai)}
                            {--depuis-debut : Repartir du début de la région (les médias déjà passés restent écartés)}
                            {--annuler= : Défaire un lot (identifiant donné à la fin du passage) ; sans --region}
                            {--paquet=20 : Médias par paquet et par transaction (1 à 200)}
                            {--delai-domaine-ms=1500 : Attente entre deux requêtes d\'un même domaine (1000 à 60000)}
                            {--timeout=5 : Délai d\'attente d\'une requête, en secondes (1 à 10)}';

    protected $description = 'Médias d\'une région sans site ni e-mail : cherche le site (prouvé), l\'e-mail de rédaction et le téléphone. Gratuit, n\'écrase rien.';

    /** Le verrou de `crm:entreprises:verifier-sites` : un seul traitement de sites à la fois. */
    private const VERROU = 'crm:entreprises:verifier-sites:';

    /** Médias de suite dont aucun candidat n'a répondu avant d'arrêter le lot (comme `crm:entreprises:chercher-site-sans-site`). */
    public const PANNES_SUITE_MAX = 10;

    private const LIBELLES = [
        'lus' => 'médias lus',
        'website_ecrits' => 'sites prouvés et écrits',
        'email_ecrits' => 'e-mails de rédaction écrits',
        'phone_ecrits' => 'téléphones écrits',
        'sans_site' => 'médias sans site prouvé',
        'pannes' => 'médias NON marqués : un site possible n\'a pas répondu (repris au passage suivant)',
        'autre_siren' => 'sites au bon nom écartés (mentions légales au SIREN d\'un autre)',
        'propositions' => 'propositions ouvertes (fiche protégée, valeur saisie ou déjà présente)',
        'deja_proposes' => 'déjà proposés, ou identiques à la fiche',
        'conflits_sans_file' => 'conflits non proposables (sans fiche, ou fiche de plusieurs médias)',
        'email_identiques' => 'e-mails identiques',
        'phone_identiques' => 'téléphones identiques',
        'nominatives' => 'adresses nominatives vues, jamais écrites',
        'rejet_opposition' => 'sites, adresses et numéros refusés (opposition, ou numéro d\'une personne)',
        'rejet_mx' => 'adresses refusées (domaine sans courrier)',
        'rejet_mobile' => 'mobiles vus hors des mentions légales, jamais écrits',
        'contacts_non_lus' => 'sites trouvés dont une page de contact n\'a pas répondu',
        'telephone_personne' => 'téléphones non relevés (éditeur inconnu ou personne physique)',
        'ecartes' => 'écartés (média ou fiche modifiés pendant la lecture)',
        'erreurs' => 'erreurs (non marquées)',
        'paquets' => 'paquets validés',
    ];

    /** @var array<string, int> */
    private array $bilan = [];

    private string $workspaceId = '';

    private bool $aBlanc = false;

    private bool $arretDemande = false;

    /** Médias de suite sans aucune réponse, et l'identifiant juste avant le premier. */
    private int $suite = 0;

    private int $avantSuite = 0;

    private RechercheMediaRegion $recherche;

    private OppositionsMedia $oppositions;

    private EcritureMediasRegion $ecriture;

    private EmailMxValidator $mx;

    public function handle(DomainFinderService $finder, EmailMxValidator $mx, Propositions $propositions, StatutOpposition $statut, JournalActions $journal): int
    {
        $this->mx = $mx;
        $this->aBlanc = (bool) $this->option('dry-run');
        $annuler = $this->option('annuler');
        $region = is_string($this->option('region')) ? Classement::region($this->option('region')) : null;
        $types = MediasRegion::typesDemandes($this->option('types'));
        $limite = $this->entier('limite', 1, PHP_INT_MAX);
        $paquet = $this->entier('paquet', 1, 200);
        $delai = $this->entier('delai-domaine-ms', 1000, 60000);
        $timeout = $this->entier('timeout', 1, 10);
        $jusqua = $this->option('jusqua');
        $plafondUsd = $this->entier('plafond-usd', 1, PHP_INT_MAX);
        if ($plafondUsd === false) {
            return $this->refus('--plafond-usd attend un nombre entier de dollars, au moins 1.');
        }
        if ($annuler !== null && ! Str::isUuid($annuler)) {
            return $this->refus('--annuler attend l\'identifiant du lot, donné à la fin du passage.');
        }
        if ($annuler === null && $region === null) {
            return $this->refus('--region est obligatoire : code INSEE, nom ou sigle d\'une région française.');
        }
        if ($types === false) {
            return $this->refus('--types : valeurs admises : ' . implode(', ', MediasRegion::types()) . '.');
        }
        if ($limite === false || ! is_int($paquet) || ! is_int($delai) || ! is_int($timeout)
            || ($jusqua !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $jusqua) !== 1)) {
            return $this->refus('Options invalides (--limite ≥ 1, --paquet 1 à 200, --delai-domaine-ms 1000 à 60000, --timeout 1 à 10, --jusqua HH:MM).');
        }
        if ($annuler === null && ! $this->aBlanc && ! (bool) config('crm.enrichissement.medias_region_actif', false)) {
            return $this->refus('Refus d\'écrire : interrupteur éteint (CRM_MEDIAS_ENRICHIR_ACTIF=false). Seuls --dry-run et --annuler sont possibles.');
        }
        $maintenant = Carbon::now(VerificationSite::FUSEAU);
        $forcer = (bool) $this->option('forcer');
        if ($annuler === null) {
            try {
                EmpreinteTelephone::exigerCle();
            } catch (Throwable $e) {
                return $this->refus('Refus de démarrer, oppositions illisibles. ' . $e->getMessage());
            }
            if (! $forcer && ($raison = VerificationSite::horsFenetre($maintenant)) !== null) {
                return $this->refus("Refus de démarrer : hors fenêtre ({$raison}). --forcer pour un essai.");
            }
        }
        $workspaceId = DB::table('workspaces')->where('slug', (string) config('crm.ingest.business_workspace', 'axion-ia'))->whereNull('deleted_at')->value('id');
        if ($workspaceId === null) {
            return $this->refus('Espace business introuvable.');
        }
        $this->workspaceId = (string) $workspaceId;
        $lot = $annuler ?? (string) Str::uuid();
        $this->oppositions = new OppositionsMedia($statut, $this->workspaceId);
        $this->ecriture = new EcritureMediasRegion($propositions, $journal, $this->oppositions, $this->workspaceId, $annuler === null ? (string) $region : '', $lot, $this->aBlanc);

        if ($plafondUsd !== null) {
            $this->line("Dépense : 0 dollar (aucun service payant). Plafond demandé : {$plafondUsd} dollars.");
        }
        $this->arretDemande = false;
        $avantSignaux = $annuler === null ? $this->ecouterSignaux() : [];
        try {
            return WorkspaceContext::run($this->workspaceId, function () use ($annuler, $region, $types, $limite, $paquet, $delai, $timeout, $finder, $maintenant, $jusqua, $forcer, $lot): int {
                $verrou = self::VERROU . $this->workspaceId;
                if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS ok', [$verrou])->ok) {
                    return $this->refus('Un autre traitement des sites est en cours : refus.');
                }
                try {
                    if ($annuler !== null) {
                        return $this->annuler();
                    }
                    $lecteur = new LecturePageAccueil(1, $timeout, $delai, static function (int $ms): void {
                        if ($ms > 0) {
                            Sleep::usleep($ms * 1000);
                        }
                    });
                    $this->recherche = new RechercheMediaRegion($lecteur, $finder, app(ExistenceDomaine::class), $this->workspaceId);

                    $fin = $this->heureDArret($maintenant, $jusqua === null ? null : (string) $jusqua, $forcer);
                    $parcourir = fn (): int => $this->parcourir((string) $region, $types, $limite, $paquet, $fin, $lot);
                    if ($this->aBlanc || self::disque()->doitArreter()) { // disque plein : rien n'est écrit, pas même au journal
                        return $parcourir();
                    }
                    $code = self::FAILURE;
                    $this->journaliserLePassage($this->workspaceId, 'presse', 'reel', 'commande', function (array &$compteurs) use ($parcourir, &$code): void {
                        $code = $parcourir();
                        $compteurs = $this->bilan + ['code_sortie' => $code];
                    });

                    return $code;
                } finally {
                    DB::select('SELECT pg_advisory_unlock(hashtext(?))', [$verrou]);
                }
            });
        } finally {
            foreach ($avantSignaux as $numero => $gestion) {
                pcntl_signal($numero, $gestion);
            }
        }
    }

    /**
     * Pas `trap()` : Laravel l'éteint sous essais.
     *
     * @return array<int, callable|int> gestion précédente, à remettre
     */
    private function ecouterSignaux(): array
    {
        if (! extension_loaded('pcntl')) {
            return [];
        }
        pcntl_async_signals(true);
        $avant = [];
        foreach ([SIGTERM, SIGINT] as $numero) {
            $avant[$numero] = pcntl_signal_get_handler($numero);
            pcntl_signal($numero, function (): void {
                $this->arretDemande = true;
            });
        }

        return $avant;
    }

    private static function disque(): GardeDisque
    {
        return app()->bound(GardeDisque::class) ? app(GardeDisque::class) : GardeDisque::depuisConfig();
    }

    /** @param  list<string>|null  $types */
    private function parcourir(string $region, ?array $types, ?int $limite, int $paquet, ?CarbonInterface $fin, string $lot): int
    {
        $cle = MediasRegion::cleCurseur($region, $types);
        $disque = self::disque();
        $this->bilan = array_fill_keys(array_keys(self::LIBELLES), 0);
        $curseur = (bool) $this->option('depuis-debut') ? 0 : (CurseurTraitement::lire($this->workspaceId, $cle) ?? 0);
        $depart = $curseur;
        $reprises = null; // les médias en panne d'un passage précédent, une fois les nouveaux épuisés
        $this->suite = 0;
        $plafond = (int) (DB::selectOne('SELECT max(id) AS m FROM media WHERE workspace_id = ?', [$this->workspaceId])->m ?? 0);
        $avant = $this->compterMedias($region, $plafond);
        $code = self::SUCCESS;
        try {
            while (true) {
                if ($this->arretDemande) {
                    $this->warn('Arrêt demandé : reprise au curseur au prochain lancement.');
                    break;
                }
                if ($fin !== null && Carbon::now(VerificationSite::FUSEAU)->greaterThanOrEqualTo($fin)) {
                    $this->warn('Arrêt à l\'heure demandée : reprise au curseur au prochain lancement.');
                    break;
                }
                if ($disque->doitArreter()) {
                    $this->error('Arrêt : disque utilisé à plus de ' . GardeDisque::SEUIL_POURCENT . ' % (ou illisible).');
                    Log::warning('crm:medias:enrichir-region arrêt disque');
                    $code = GardeDisque::CODE_SORTIE;
                    break;
                }
                $combien = $limite === null ? $paquet : min($paquet, $limite - $this->bilan['lus']);
                $medias = [];
                if ($reprises === null) {
                    [$sql, $liaisons] = MediasRegion::selectionSql($this->workspaceId, $region, $types, $curseur, max(0, $combien));
                    $medias = array_values(DB::select($sql, $liaisons));
                    $curseur = $medias === [] ? $curseur : (int) $medias[count($medias) - 1]->id;
                }
                $nouveaux = $medias !== [];
                if (! $nouveaux) {
                    if ($reprises === null) {
                        [$sql, $liaisons] = MediasRegion::repriseSql($this->workspaceId, $region, $types, $depart, $limite === null ? PHP_INT_MAX : max(0, $limite - $this->bilan['lus']), $this->oppositionsLevees($region, $types, $depart));
                        $reprises = array_values(DB::select($sql, $liaisons));
                    }
                    $medias = array_splice($reprises, 0, max(0, $combien));
                }
                if ($medias === []) {
                    break;
                }
                $this->traiterPaquet($medias, $cle, $nouveaux ? $curseur : null);
                if ($this->suite >= self::PANNES_SUITE_MAX) {
                    $this->error('Arrêt : ' . self::PANNES_SUITE_MAX . ' médias de suite sans aucune réponse du réseau. Aucun n\'est marqué, le curseur reste avant eux.');
                    Log::warning('crm:medias:enrichir-region arrêt pannes en série');
                    $code = self::FAILURE;
                    break;
                }
            }
        } catch (Throwable $e) {
            $this->error('INTERROMPU : ' . $e::class . '. Les paquets validés restent ; reprise au curseur.');
            Log::error('crm:medias:enrichir-region interrompu', ['exception' => $e::class]);
            $code = self::FAILURE;
        }
        $apres = $this->compterMedias($region, $plafond);

        Log::info('crm.medias.enrichir_region', $this->bilan + ['region' => $region, 'dry_run' => $this->aBlanc, 'lot' => $lot, 'avant' => $avant, 'apres' => $apres]);
        $this->info($this->aBlanc ? '[À BLANC] les sites ont été lus, rien n\'a été écrit : les compteurs disent ce qui l\'aurait été.' : 'Enrichissement appliqué.');
        $this->table(['compteur', 'nombre'], array_map(fn (string $k, string $l): array => [$l, $this->bilan[$k]], array_keys(self::LIBELLES), self::LIBELLES));
        $this->table(['médias de la région', 'avant', 'après'], array_map(static fn (string $k): array => [$k, $avant[$k], $apres[$k]], array_keys($avant)));
        if (! $this->aBlanc) {
            $this->line("Lot : {$lot} (pour revenir en arrière : --annuler={$lot}).");
        }
        if ($avant['tous, corbeille comprise'] !== $apres['tous, corbeille comprise'] || $avant['vivants'] !== $apres['vivants']) {
            $this->error('Comptage des médias DIFFÉRENT. Ce traitement n\'en crée ni n\'en supprime : à examiner.');

            return self::FAILURE;
        }

        return $code;
    }

    /**
     * Les médias écartés pour une opposition qui ne tient plus : même lecture qu'à l'écriture, sans réseau, donc jamais de boucle.
     *
     * @param  list<string>|null  $types
     * @return list<int>
     */
    private function oppositionsLevees(string $region, ?array $types, int $jusqua): array
    {
        [$sql, $liaisons] = MediasRegion::opposesSql($this->workspaceId, $region, $types, $jusqua);
        $levees = [];
        foreach (array_chunk(array_map('intval', array_column(DB::select($sql, $liaisons), 'id')), 500) as $lot) {
            array_push($levees, ...array_diff($lot, MediasOpposes::parmi($this->workspaceId, 'm.id', MediasOpposes::MEDIA_ET_FICHE, MediasOpposes::DE_MEDIA_ET_FICHE, $lot)));
        }

        return $levees;
    }

    /**
     * @param  list<stdClass>  $medias
     * @param  int|null  $curseur  null : des médias repris, le curseur ne bouge pas
     */
    private function traiterPaquet(array $medias, string $cle, ?int $curseur): void
    {
        $delta = ['paquets' => 1];
        // 1. Réseau et oppositions HORS transaction.
        $trouves = $sans = $reprendre = [];
        foreach ($medias as $m) {
            $this->compter($delta, 'lus');
            try {
                $r = $this->recherche->site($m);
                $this->compter($delta, 'autre_siren', $r['autres_siren']);
                $this->suivrePannes((int) $m->id, $r['reponses'], $r['pannes']);
                if ($r['site'] !== null) {
                    $trouves[(int) $m->id] = [$m, $r['site'], ...$this->contacts($m, $r['site'], $delta)];
                } elseif ($r['pannes'] === 0) {
                    $sans[(int) $m->id] = $m;
                } else {
                    $reprendre[(int) $m->id] = 'panne';
                    $this->compter($delta, 'pannes');
                    if ($this->suite >= self::PANNES_SUITE_MAX) {
                        break; // la suite du paquet n'est pas lue
                    }
                }
            } catch (Throwable $e) {
                $this->erreur($delta, (int) $m->id, $e);
                $reprendre[(int) $m->id] = 'erreur';
            }
        }

        // 2. Une transaction par paquet, curseur compris. À blanc : ni écriture ni transaction.
        $ecrire = function () use ($trouves, $sans, $reprendre, $cle, $curseur, &$delta): void {
            foreach ($trouves + $sans as $id => $trouve) {
                $un = fn (): array => $trouve instanceof stdClass ? [$this->ecriture->sansSite($trouve)] : $this->ecriture->ecrire(...$trouve);
                try {
                    foreach ($this->aBlanc ? $un() : DB::transaction($un) as $compteur) {
                        $this->compter($delta, $compteur);
                    }
                } catch (Throwable $e) {
                    $this->erreur($delta, $id, $e);
                    $reprendre[$id] = 'erreur';
                }
            }
            foreach ($reprendre as $id => $raison) {
                $this->ecriture->aReprendre($id, $raison);
            }
            if (! $this->aBlanc && $curseur !== null) {
                CurseurTraitement::ecrire($this->workspaceId, $cle, $this->suite > 0 ? $this->avantSuite : $curseur);
            }
        };
        $this->aBlanc ? $ecrire() : DB::transaction($ecrire);
        foreach ($delta as $k => $n) {
            $this->bilan[$k] += $n;
        }
    }

    /** Un candidat qui a répondu, même « non », prouve que notre réseau marche. */
    private function suivrePannes(int $id, int $reponses, int $pannes): void
    {
        if ($reponses > 0) {
            $this->suite = 0;
        } elseif ($pannes > 0) {
            $this->avantSuite = $this->suite === 0 ? $id - 1 : $this->avantSuite;
            $this->suite++;
        }
    }

    /**
     * L'e-mail de rédaction et le téléphone qu'on a le droit d'écrire, et si une page de contact était en panne.
     * `EcritureMediasRegion` rejoue les oppositions au moment d'écrire.
     *
     * @param  array{url: string, preuve: string, methode: string, corps: string, finale: string}  $site
     * @param  array<string, int>  $delta
     * @return array{0: array{email?: array{0: string, 1: string}, phone?: array{0: string, 1: string}}, 1: bool}
     */
    private function contacts(stdClass $m, array $site, array &$delta): array
    {
        $companyId = $m->company_id === null ? null : (int) $m->company_id;
        $lus = $this->recherche->coordonnees($site);
        [$adresses, $nominatives] = MediasRegion::adressesRetenues(array_keys($lus['adresses']), $site['url']);
        $this->compter($delta, 'nominatives', $nominatives);
        $this->compter($delta, 'rejet_mobile', $lus['mobiles']);
        $numeros = array_map('strval', array_keys($lus['numeros']));

        $fiche = $companyId === null ? null : DB::table('companies')->where('workspace_id', $this->workspaceId)->where('id', $companyId)->whereNull('deleted_at')
            ->first(['siren', 'legal_form', 'metadata', 'email_generic', 'phone']);
        $media = DB::table('media')->where('workspace_id', $this->workspaceId)->where('id', $m->id)->whereNull('deleted_at')->first(['siren', 'email', 'phone']);
        if ($media === null) {
            return [[], $lus['panne']]; // corbeille : `ecrire` l'écartera
        }
        if ($this->oppositions->refuse($media, $fiche)) {
            $this->compter($delta, 'rejet_opposition', count($adresses) + count($numeros));

            return [[], $lus['panne']];
        }

        $contacts = [];
        foreach ($adresses as $adresse) {
            $rejet = $this->oppositions->adresseRefusee($adresse, $companyId) ? 'rejet_opposition' : ($this->mx->isDeliverable($adresse) ? null : 'rejet_mx');
            if ($rejet === null) {
                $contacts['email'] = [$adresse, $lus['adresses'][$adresse]];
                break;
            }
            $this->compter($delta, $rejet);
        }
        if ($numeros !== [] && SelectionEnrichissement::estPersonnePhysique($fiche?->metadata, $fiche?->legal_form)) {
            $this->compter($delta, 'telephone_personne');
            $numeros = [];
        }
        $refuses = $this->oppositions->numerosRefuses($numeros, $companyId);
        $this->compter($delta, 'rejet_opposition', count($refuses));
        $libres = TelephoneSiteVerifie::parPreference(array_values(array_diff($numeros, $refuses)));
        if ($libres !== []) {
            $contacts['phone'] = [$libres[0], $lus['numeros'][$libres[0]]];
        }

        return [$contacts, $lus['panne']];
    }

    private function annuler(): int
    {
        $bilan = $this->aBlanc ? $this->ecriture->annuler() : DB::transaction(fn (): ?array => $this->ecriture->annuler());
        if ($bilan === null) {
            return $this->refus('Lot inconnu dans cet espace : rien à annuler.');
        }
        Log::info('crm.medias.enrichir_region.annuler', $bilan + ['dry_run' => $this->aBlanc]);
        $this->info(($this->aBlanc ? '[À BLANC] ' : '') . "Lot annulé : {$bilan['medias']} médias, {$bilan['champs']} valeurs retirées, {$bilan['gardes']} gardées (changées depuis), {$bilan['corbeille']} médias à la corbeille sautés.");
        $this->line('Ces médias ne sont pas repris d\'eux-mêmes : pour les chercher de nouveau, relancer la région avec --depuis-debut.');

        return self::SUCCESS;
    }

    /**
     * Les médias de la région (jusqu'à `$plafond`) : le nombre de lignes ne doit pas bouger.
     *
     * @return array<string, int>
     */
    private function compterMedias(string $region, int $plafond): array
    {
        [$dansLaRegion, $liaisons] = MediasRegion::regionSql($region);
        $rempli = static fn (string $c): string => "count(*) FILTER (WHERE m.deleted_at IS NULL AND COALESCE(btrim(m.{$c}::text), '') <> '')";
        $n = DB::selectOne(
            "SELECT count(*) AS tous, count(*) FILTER (WHERE m.deleted_at IS NULL) AS vivants, {$rempli('website')} AS site, {$rempli('email')} AS email, {$rempli('phone')} AS telephone
               FROM media m WHERE m.workspace_id = ? AND m.id <= ? AND {$dansLaRegion}",
            [$this->workspaceId, $plafond, ...$liaisons],
        );

        return [
            'tous, corbeille comprise' => (int) $n->tous, 'vivants' => (int) $n->vivants,
            'avec un site' => (int) $n->site, 'avec un e-mail' => (int) $n->email, 'avec un téléphone' => (int) $n->telephone,
        ];
    }

    /** @param  array<string, int>  $delta */
    private function erreur(array &$delta, int $id, Throwable $e): void
    {
        Log::warning('crm:medias:enrichir-region média en erreur', ['media' => $id, 'exception' => $e::class]);
        $this->compter($delta, 'erreurs');
    }

    /** @param  array<string, int>  $delta */
    private function compter(array &$delta, string $cle, int $n = 1): void
    {
        $delta[$cle] = ($delta[$cle] ?? 0) + $n;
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

    private function refus(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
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
