<?php

namespace App\Envoi\Sequence;

use App\Crm\Campagnes\EligibiliteAdresse;
use App\Crm\Campagnes\Segments;
use App\Crm\Rgpd\ApporteursDuDemandeur;
use App\Envoi\AlerteGrave;
use App\Envoi\Campagnes\AppartenanceCible;
use App\Envoi\Campagnes\RepliGenerique;
use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Envoi\Conformite\InformationDonnee;
use App\Envoi\Contrat\ConsultationAcceptation;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\NatureReport;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Creation\DateDepart;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\InjectionIncertaine;
use App\Envoi\Exceptions\RefusDefinitifServeur;
use App\Envoi\Gardes\DemandeEnvoi;
use App\Envoi\Gardes\EnvoiAutorise;
use App\Envoi\Gardes\RefusIllisibles;
use App\Envoi\Gardes\RessembleAUnRefus;
use App\Envoi\Information\AttenteInformation;
use App\Envoi\Information\EligibiliteInformation;
use App\Envoi\Information\MessageInformation;
use App\Envoi\Liens\AlerteLiens;
use App\Envoi\Liens\DepotHotesLiens;
use App\Envoi\Liens\GardeLiens;
use App\Envoi\Liens\MotifLien;
use App\Envoi\Liens\RefusContenu;
use App\Envoi\Message\ComposeurMessage;
use App\Envoi\Message\LecteurVariables;
use App\Envoi\Message\LecteurVariablesDb;
use App\Envoi\Message\MessageRefuse;
use App\Envoi\Message\SignatureDkim;
use App\Envoi\Message\ValeursVariables;
use App\Envoi\Message\VariablesMessage;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Registre\GardeDepart;
use App\Envoi\Reponses\ValidationsExpediteur;
use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Restauration\JournalOccupe;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Envoi\Smtp\EnvoiSmtpRefuse;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\EligibiliteCampagne;
use App\Support\ListeSuppression;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Séquenceur (envoi P0, lot L1). Pour une inscription échue :
 *   1. verrou de ligne (SELECT … FOR UPDATE) : une seule exécution à la fois par inscription ;
 *   2. arrêt par ENTREPRISE (une autre personne a répondu / s'est opposée) et par ADRESSE
 *      (STOP, opposition ou rebond dur sur une autre inscription de la même adresse) ;
 *   3. fenêtre horaire Europe/Paris, jours ouvrés français : sinon l'échéance est reportée ;
 *   4. réservation (inscription, étape) : unicité en base (ON CONFLICT DO NOTHING) ;
 *   5. fiche relue EN BASE, puis `EnvoiAutorise::verifier` ;
 *   6. composition (relance dans le MÊME fil : In-Reply-To / References) ;
 *   7. `$serveur` (la PasserelleLocale), hors transaction ; puis conclusion.
 * DETTES I2 ET I3 SOLDÉES (L8-F14a, « réserver, injecter, conclure ») : `traiter` se découpe en trois temps. A : transaction
 * courte (réservation d'étape et portes) validée par un COMMIT ; l'appel à la passerelle a lieu HORS de toute
 * transaction (donc réservation déjà validée avant l'appel : un échec de COMMIT ne défait plus un message parti — I2 —
 * et ni le verrou de ligne ni le verrou par jour de la passerelle ne sont tenus pendant le réseau — I3) ; C : transaction
 * courte qui conclut (l'étape n'avance qu'une fois, la bascule est idempotente). Avec Kumo ou l'adaptateur SMTP, la garde
 * « aucune transaction englobante » est ainsi respectée. Une réservation restée « reserve » après une issue incertaine
 * ne repart JAMAIS toute seule (perdre un message plutôt que l'envoyer deux fois).
 * REGISTRE ANTI-DOUBLON (PR-8) : `GardeDepart` AVANT toute réservation ; temps A : départ `en_cours` ; temps C : `parti`, contenu
 * chiffré, registre, dans cet ordre et sous un seul point de sauvegarde. Un départ ne devient `abandonne` que sur un refus CERTAIN
 * avant envoi, à la toute première tentative : ni un arrêt, ni un report, ni une issue incertaine, ni un 5xx ne l'abandonnent.
 * La version du message est celle FIGÉE à l'inscription. Aucune mesure d'ouverture.
 * Aucun effacement : un message refusé ou reporté reste en base avec son motif.
 */
final class Sequenceur
{
    public const ENVOYE = 'envoye';

    public const ARRETEE = 'arretee';

    public const DEJA = 'deja_traite';

    public const HORS_FENETRE = 'hors_fenetre';

    public const REFUSE = 'refuse';

    public const REPORTE = 'reporte';

    public const IGNORE = 'ignore';

    /** Exception technique rattrapée pour UNE inscription (voir `echec()`) : les autres continuent. */
    public const ERREUR = 'erreur';

    /** Reports consécutifs (refus PASSAGERS de la porte) au-delà desquels l'inscription est arrêtée avec alerte. */
    public const REPORTS_MAX = 10;

    public const MOTIF_REPORTS_EPUISES = 'reports_epuises';

    /** B3-B : jours calendaires sans verdict avant l'alerte (aucun arrêt). */
    public const VERDICT_ABSENT_ALERTE_JOURS = 7;

    /**
     * Une ligne « reserve » sans issue depuis ce délai (horloge injectée) est REPRISE par le chemin de rejeu (même clé,
     * même Message-ID) : plantage entre la réservation et l'appel, ou entre l'appel et la conclusion. La passerelle dit
     * ce qui s'est passé : acceptée => conclure sans renvoyer ; jamais réservée => injecter ; incertaine => arrêt + alerte.
     */
    public const RESERVATION_REPRISE_HEURES = 1;

    /** Exception du serveur d'envoi après réservation : le message est peut-être parti, il ne repart jamais. */
    public const MOTIF_ISSUE_INCERTAINE = 'issue_incertaine';

    /** Le registre dit que la personne a déjà reçu ce message : arrêt définitif, rien n'est réservé. */
    public const MOTIF_DEJA_RECU = 'garde:deja_recu';

    /** Un AUTRE départ du même message vers la même personne est `en_cours` : on ne double pas, report plafonné. */
    public const MOTIF_DEPART_EN_COURS = 'depart_deja_en_cours';

    /** Nombre d'échecs techniques d'une même inscription avant l'alerte (puis tous les N échecs). */
    public const ECHECS_AVANT_ALERTE = 5;

    /** ENV-L5B : nouvel essai après un refus de contenu (quelqu'un doit corriger) ou une attente (l'hôte d'un lien doit être contrôlé). */
    private const REPORT_CONTENU_HEURES = 24;

    private const REPORT_ATTENTE_LIEN_HEURES = 2;

    /** La sonde passe chaque heure et dure dix minutes au plus ; les listes, toutes les 15 minutes. */
    private const DELAI_PREMIER_PASSAGE_MINUTES = 90;

    /** P-B : refus qui disent « le domaine choisi n'est pas disponible » : il attend sans compteur, sans jamais passer à un autre domaine. */
    private const REFUS_DU_DOMAINE_CHOISI = [
        EnvoiAutorise::DOMAINE_DNS_NON_VERIFIE, EnvoiAutorise::DOMAINE_LISTE_NOIRE, EnvoiAutorise::DOMAINE_TROP_JEUNE,
        EnvoiAutorise::DOMAINE_INCONNU, EnvoiAutorise::DOMAINE_AUTRE_FLUX,
    ];

    private const ACTION_CONTENU_REFUSE = 'envoi.campagne.contenu_refuse';

    private const ACTION_HOTE_INJOIGNABLE = 'envoi.campagne.hote_injoignable';

    /** @var list<string> inscriptions du cycle en cours */
    private array $aServir = [];

    private ?RessembleAUnRefus $semblables = null;

    public function __construct(
        private readonly ServeurEnvoi $serveur,
        private readonly LecteurFiche $fiches,
        private readonly ComposeurSequence $composeur,
        private readonly ParametresExpedition $expedition,
        private readonly RegistreInjectionsSequence $registre = new RegistreInjectionsSequence,
        private ?LecteurVariables $variables = null,
        private ?RelationAvancee $relation = null,
        private readonly ?ChoixBoite $choixBoite = null,
        private readonly GardeLiens $liens = new GardeLiens,
    ) {}

    /** @var list<array{0: string, 1: array<string, mixed>}> alertes critiques en attente du COMMIT de la transaction en cours */
    private array $alertes = [];

    /** @var array<string, true> séquences déjà signalées « cible indisponible » pendant le cycle en cours */
    private array $ciblesSignalees = [];

    /** @var list<string> hôtes sans contrôle récent, pour TOUS les messages retenus du cycle en cours */
    private array $hotesEnPanne = [];

    /**
     * Traite toutes les inscriptions échues de l'espace courant.
     *
     * @return array<string, int> compte par résultat
     */
    public function executer(string $ws, DateTimeImmutable $maintenant, int $limite = 100): array
    {
        [$this->hotesEnPanne, $this->ciblesSignalees] = [[], []];
        AttenteInformation::reprendre($ws, $maintenant);
        try {
            return $this->cycle($ws, $maintenant, $limite);
        } finally {
            [$this->semblables, $this->aServir] = [null, []];
            $this->alerterSurveillanceEnPanne($ws); // même si le cycle s'interrompt : les messages déjà retenus attendent deux heures
        }
    }

    /** @return array<string, int> */
    private function cycle(string $ws, DateTimeImmutable $maintenant, int $limite): array
    {
        // Une séquence EN PAUSE (dernier geste de `envoi_sequences_gestes`, D6) est sautée ici : ses inscriptions ne sont pas
        // traitées, donc leur compteur de reports ne bouge pas. Le geste est lu AVANT le traitement, puis RELU avant chaque inscription (une pause posée en plein cycle arrête les suivantes) : le stop gagne toujours.
        // ÉQUITÉ ENTRE SÉQUENCES (E1b) : chaque séquence non en pause présente ses `$limite` plus anciennes échéances ; on prend la 1re de
        // chacune, puis la 2e de chacune, etc. Une séquence bloquée ne prend donc que sa part. Une seule séquence échue : l'ordre reste celui des
        // échéances. Lecture bornée par l'index `idx_envoi_inscriptions_sequence_echeance` (son prédicat est repris EN LITTÉRAL).
        $ids = DB::table('envoi_sequences AS s')
            ->joinLateral(
                fn (Builder $q) => $q->from('envoi_inscriptions AS i')
                    ->selectRaw('i.id, i.prochaine_echeance, ROW_NUMBER() OVER (ORDER BY i.prochaine_echeance, i.id) AS rang')
                    ->whereColumn('i.workspace_id', 's.workspace_id')->whereColumn('i.sequence_id', 's.id')
                    ->whereRaw("i.statut = 'active' AND i.population = 'entreprises'") // flux prospection : les autres populations ne prennent aucune place dans la limite
                    ->where('i.prochaine_echeance', '<=', $maintenant->format('c'))
                    // Un filtre anti-spam retient le message précédent : on n'insiste pas. OFFSET 0 : une recherche indexée par inscription, jamais un parcours de toutes les demandes.
                    ->whereNotExists(fn (Builder $v) => ValidationsExpediteur::attenteDe('i.id')($v)->offset(0))
                    ->orderBy('i.prochaine_echeance')->orderBy('i.id')->limit($limite),
                'e',
            )
            ->where('s.workspace_id', $ws)
            ->whereRaw("COALESCE((SELECT g.geste FROM envoi_sequences_gestes g WHERE g.workspace_id = s.workspace_id AND g.sequence_id = s.id ORDER BY g.cree_le DESC, g.id DESC LIMIT 1), 'reprise') <> 'pause'")
            ->orderBy('e.rang')->orderBy('e.prochaine_echeance')->orderBy('e.id')->limit($limite)->pluck('e.id')->all();
        $this->aServir = array_values(array_map(strval(...), $ids));
        $bilan = [];
        foreach ($ids as $id) {
            // Le filtre ci-dessus ne voit que l'état au début du cycle : une pause posée PENDANT le cycle (jusqu'à `$limite`
            // inscriptions) doit arrêter les suivantes. On relit donc le dernier geste de la séquence de l'inscription (même
            // sous-requête indexée) avant chaque traitement ; en pause, on saute sans toucher à `reports`.
            if ($this->sequenceEnPause($ws, (string) $id)) {
                continue;
            }
            $arret = false;
            try {
                $r = $this->traiterOuIsoler($ws, (string) $id, $maintenant);
            } catch (RefusContenu $e) {
                $r = $this->reporterContenu($ws, (string) $id, $e, $maintenant);
            } catch (Throwable $e) {
                // Exception technique de `traiter` (temps A ou C défait, passerelle en échec AVANT sa réservation, refus
                // définitif repris ailleurs) : aucune issue incertaine ici (celle-ci arrête l'inscription sans exception).
                // La ligne « reserve » éventuelle est reprise plus tard par le rejeu. On note l'échec HORS de toute transaction.
                $r = $this->echec($ws, (string) $id, $e, $maintenant);
                $arret = $e instanceof JournalOccupe || ($e instanceof RefusIllisibles && ! $e->propreAUneInscription);
                if ($e instanceof RefusIllisibles) {
                    $this->alerterRefusIllisibles($ws, (string) $id, $e);
                }
            }
            $bilan[$r] = ($bilan[$r] ?? 0) + 1;
            if ($arret) {
                break; // chaque inscription suivante attendrait le même verrou, ou la même lecture en panne, pour rien : elles restent échues, le prochain cycle les reprend
            }
        }

        return $bilan;
    }

    /**
     * {@see self::traiter()} ; si les refus des autres fiches ne se lisent pas, on cherche pourquoi. Une panne ({@see RessembleAUnRefus::sonder()}) remonte
     * telle quelle : le cycle s'arrête. Sinon une seule personne du lot fait échouer la lecture commune : la suite du cycle est lue une par une, et seule
     * celle-là échoue. Dans tous les cas, rien ne part sans que ses refus aient été lus.
     */
    private function traiterOuIsoler(string $ws, string $id, DateTimeImmutable $maintenant): string
    {
        try {
            return $this->traiter($ws, $id, $maintenant);
        } catch (RefusIllisibles $e) {
            try {
                DB::transaction(static fn () => RessembleAUnRefus::sonder($ws)); // lecture seule ; un point de reprise si une transaction est déjà ouverte
            } catch (Throwable) {
                throw $e;
            }
        }
        $this->aServir = [];
        try {
            return $this->traiter($ws, $id, $maintenant);
        } catch (RefusIllisibles $e) {
            throw new RefusIllisibles($e->getPrevious() ?? $e, true);
        }
    }

    /** Tout de suite : une seule inscription note l'échec par cycle, l'alerte de son 5e échec viendrait trop tard. Identifiants techniques seulement. */
    private function alerterRefusIllisibles(string $ws, string $inscriptionId, RefusIllisibles $e): void
    {
        $contexte = ['workspace_id' => $ws, 'inscription_id' => $inscriptionId, 'erreur' => ($e->getPrevious() ?? $e)::class];
        $e->propreAUneInscription
            ? AlerteLiens::critique('refus_illisibles:' . $inscriptionId, 'envoi.refus_illisibles_une_inscription : les refus de cette personne ne se lisent pas. Son message est retenu, les autres partent. Inscription à vérifier.', $contexte)
            : AlerteLiens::critique('refus_illisibles:' . $ws, 'envoi.refus_illisibles : les refus des autres fiches ne se lisent plus, aucun message ne part. Intervention requise.', $contexte);
    }

    /** Une fois le cycle fini : l'alerte est limitée à une par heure, elle doit donc citer d'un coup les hôtes de tous les messages. */
    private function alerterSurveillanceEnPanne(string $ws): void
    {
        $hotes = array_values(array_unique($this->hotesEnPanne));
        $this->hotesEnPanne = [];
        if ($hotes !== []) {
            sort($hotes);
            AlerteLiens::critique('attente:' . $ws, 'envoi.liens_surveillance_en_panne : des messages attendent, leurs liens n\'ont plus de contrôle favorable récent. Vérifier envoi:liens:listes et envoi:liens:sonde ; un hôte suspendu ne peut être repris que listes allumées (ENVOI_LIENS_SURVEILLANCE_ACTIVE).', ['workspace_id' => $ws, 'hotes' => $hotes]);
        }
    }

    /** Dernier geste de la séquence de l'inscription (`envoi_sequences_gestes`, D6) : `pause` => séquence en pause. */
    private function sequenceEnPause(string $ws, string $inscriptionId): bool
    {
        return DB::table('envoi_inscriptions AS i')->where('i.workspace_id', $ws)->where('i.id', $inscriptionId)
            ->whereRaw("COALESCE((SELECT g.geste FROM envoi_sequences_gestes g WHERE g.workspace_id = i.workspace_id AND g.sequence_id = i.sequence_id ORDER BY g.cree_le DESC, g.id DESC LIMIT 1), 'reprise') = 'pause'")
            ->exists();
    }

    /**
     * « Réserver, injecter, conclure » en TROIS temps (dette I2/I3 soldée) :
     *   A. transaction courte : verrou de ligne, arrêts, fenêtre, réservation (inscription, étape), porte, composition. COMMIT ;
     *   B. l'appel à la passerelle, HORS de toute transaction (aucun verrou de ligne ni de jour tenu pendant le réseau) ;
     *   C. transaction courte : conclusion, idempotente (le message passe de « reserve » à « envoye » UNE fois, et l'étape
     *      n'avance que si cette bascule a eu lieu).
     * Issue de B : refus net ou report => `reporte` (plafonné) ; refus définitif (5xx) => refus et arrêt ; issue INCERTAINE
     * (`InjectionIncertaine`, ou résultat `incertain`) => inscription arrêtée sans report, une alerte, le message ne repart
     * JAMAIS ; toute autre exception n'a rien envoyé et remonte à `executer`. Une ligne « reserve » restée sans issue est
     * reprise par le rejeu après `RESERVATION_REPRISE_HEURES`. Option la plus prudente : perdre plutôt que doubler.
     */
    public function traiter(string $ws, string $inscriptionId, DateTimeImmutable $maintenant): string
    {
        try {
            $plan = DB::transaction(fn () => $this->reserverEtPreparer($ws, $inscriptionId, $maintenant));
        } catch (Throwable $e) {
            $this->alertes = []; // la transaction est défaite : aucune alerte sur un état qui n'existe plus
            throw $e;
        }
        $this->emettreAlertes(); // APRÈS le COMMIT de A, jamais dedans
        if (is_string($plan)) {
            return $plan;
        }

        try {
            $res = $this->injecterEnNotant($plan['ins'], $plan['rang'], $plan['message']);
        } catch (EnvoiRefuse $e) {
            if ($e->getCode() === EnvoiRefuse::ISSUE_INCERTAINE) {
                // Issue d'une injection précédente incertaine : JAMAIS de report (il reboucherait chaque jour). Inscription arrêtée
                // en attente de vérification humaine, UNE alerte ; la ligne reste `a_verifier` côté passerelle.
                return $this->conclure($plan, fn (\stdClass $ins): string => $this->arreterIssueIncertaine($ins, null, $maintenant, ! $e->alerteDejaEmise), $maintenant);
            }
            if ($e->estOpposition()) {
                // Le STOP gagne : opposition validée entre la réservation et l'injection. Refus DÉFINITIF et arrêt (garde:opposition),
                // trace pour l'adresse et l'entreprise ; la place de la passerelle est déjà rendue.
                return $this->conclure($plan, function (\stdClass $ins) use ($plan, $maintenant): string {
                    if ($plan['premiereTentative']) {
                        $this->abandonnerDepart($ins, $plan['rang'], EligibiliteAdresse::OPPOSITION); // refus certain AVANT envoi
                    }

                    return $this->refuser($ins, $plan['rang'], EligibiliteAdresse::OPPOSITION, $maintenant);
                }, $maintenant);
            }
            if ($e->estAttente()) {
                // Report d'ATTENTE (envoi réel éteint, arrêt général, mode témoins) : ni compteur, ni alerte, ni limite. Le débit du
                // serveur d'envoi donne son propre délai : le message repart dès qu'il est passé, dans la fenêtre.
                $quand = $e->reessayerDansSecondes === null ? null : $plan['fenetre']->prochain($maintenant->modify("+{$e->reessayerDansSecondes} seconds"));

                return $this->conclureSiReserve($plan, fn (\stdClass $ins): string => $this->reporter($ins, $plan['rang'], $e->getMessage(), $plan['fenetre'], $maintenant, $quand), $maintenant);
            }

            return $this->conclureSiReserve($plan, fn (\stdClass $ins): string => $this->reporterAvecPlafond($ins, $plan['rang'], $e->getMessage(), $plan['fenetre'], $maintenant), $maintenant);
        } catch (RefusDefinitifServeur) {
            // Refus définitif (5xx) : refus et arrêt, pas de report quotidien.
            return $this->conclureSiReserve($plan, fn (\stdClass $ins): string => $this->refuser($ins, $plan['rang'], 'refus_definitif_du_serveur', $maintenant), $maintenant);
        } catch (EnvoiSmtpRefuse|ServeurEnvoiRefuse $e) {
            // Refus CERTAIN fait avant toute transmission (déjà libéré par la passerelle) : ni alerte « incertaine », ni arrêt ;
            // report soumis au plafond.
            return $this->conclureSiReserve($plan, fn (\stdClass $ins): string => $this->reporterAvecPlafond($ins, $plan['rang'], 'refus_avant_envoi', $plan['fenetre'], $maintenant), $maintenant);
        } catch (InjectionIncertaine $e) {
            // La passerelle a gardé la place (`a_verifier`) : le message ne repart JAMAIS, l'inscription attend une vérification humaine.
            return $this->conclure($plan, fn (\stdClass $ins): string => $this->arreterIssueIncertaine($ins, $e->getPrevious() === null ? null : $e->getPrevious()::class, $maintenant), $maintenant);
        }
        // Toute autre exception (avant la réservation de la passerelle, erreur SQL passagère) n'a rien envoyé : elle remonte
        // à `executer` (compteur d'échecs, échéance repoussée) ; la ligne « reserve » est reprise plus tard par le rejeu.
        if ($res->incertain) {
            // Issue incertaine rapportée : JAMAIS de report, arrêt en attente de vérification humaine, une alerte.
            return $this->conclure($plan, fn (\stdClass $ins): string => $this->arreterIssueIncertaine($ins, null, $maintenant), $maintenant);
        }
        if (! $res->accepte) {
            if ($res->nature === NatureReport::Attente) {
                // Plafond du jour, quota de chauffe, pause, frein, boîte occupée : attente, l'inscription reste active sans compteur.
                return $this->conclureSiReserve($plan, fn (\stdClass $ins): string => $this->reporter($ins, $plan['rang'], 'reporte_par_la_passerelle', $plan['fenetre'], $maintenant), $maintenant);
            }

            return $this->conclureSiReserve($plan, fn (\stdClass $ins): string => $this->reporterAvecPlafond($ins, $plan['rang'], 'reporte_par_la_passerelle', $plan['fenetre'], $maintenant), $maintenant);
        }

        return $this->conclure($plan, function (\stdClass $ins) use ($plan, $res, $maintenant): string {
            $rang = $plan['rang'];
            // Idempotent : seule la bascule « reserve » -> « envoye » avance l'étape, une seule fois.
            $basculees = DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)->where('statut', 'reserve')
                ->update(['statut' => 'envoye', 'refus' => null, ...$this->colonnesIdentifiants($plan['idRegistre'], $res->idInjection), 'maj_le' => $maintenant->format('c')]);
            if ($basculees !== 1) {
                return self::DEJA;
            }
            $this->enregistrerEnvoye($ins, $rang, $plan['messageId'], $plan['idRegistre'], $res->idInjection);
            if ($res->anterieur) {
                $this->consignerDepart($ins, $rang, $maintenant); // accepté lors d'un appel précédent : le texte parti n'est plus connu
            } else {
                $this->consignerDepart($ins, $rang, $maintenant, $plan['message'], $plan['corps'], $plan['variables'], $plan['domaine']);
            }
            if ($ins->statut === 'active' && (int) $ins->etape_courante === $rang) {
                $this->avancer($ins, $rang, $plan['version'], $plan['messageId'], $plan['references'], $plan['fenetre'], $maintenant);
            }

            return self::ENVOYE;
        }, $maintenant);
    }

    /**
     * Le départ est noté HORS BASE avant le réseau (une restauration l'oublierait et le message repartirait) ; impossible à noter : rien ne
     * part. Un refus CERTAIN est noté ensuite ; toute autre issue, plantage compris, laisse le message tenu pour parti.
     */
    private function injecterEnNotant(\stdClass $ins, int $rang, MessageAEnvoyer $message): ResultatInjection
    {
        $journal = app(JournalHorsBase::class);
        $tentative = $journal->noterDepart($message->workspaceId, $message->cleIdempotence, $ins, $rang);
        try {
            $res = $this->serveur->injecter($message);
        } catch (EnvoiRefuse|RefusDefinitifServeur|EnvoiSmtpRefuse|ServeurEnvoiRefuse $e) {
            if (! ($e instanceof EnvoiRefuse && $e->getCode() === EnvoiRefuse::ISSUE_INCERTAINE)) {
                $journal->noterRefus($tentative);
            }
            throw $e;
        }
        if (! $res->accepte && ! $res->incertain) {
            $journal->noterRefus($tentative);
        }

        return $res;
    }

    /**
     * Temps C : transaction courte, ligne d'inscription relue sous verrou, alertes émises après le COMMIT.
     *
     * @param  array{ins: \stdClass, rang: int, version: array<string, mixed>, messageId: string, references: list<string>, fenetre: FenetreHoraire, message: MessageAEnvoyer, idRegistre: ?string, domaine: string, corps: string, variables: array<string, string>, premiereTentative: bool}  $plan
     */
    private function conclure(array $plan, \Closure $f, DateTimeImmutable $maintenant): string
    {
        try {
            $r = DB::transaction(function () use ($plan, $f): string {
                $ins = DB::table('envoi_inscriptions')->where('workspace_id', $plan['ins']->workspace_id)->where('id', $plan['ins']->id)->lockForUpdate()->first();

                return $ins === null ? self::IGNORE : $f($ins);
            });
        } catch (Throwable $e) {
            $this->alertes = [];
            throw $e;
        }
        $this->emettreAlertes();

        return $r;
    }

    /**
     * Report ou refus : seulement si le message est ENCORE réservé par ce passage (`maj_le` : l'instant où il l'a pris) et l'étape inchangée.
     * Un ouvrier gelé plus d'une heure retrouve sinon un message repris, parti, et une relance déjà programmée : il n'y touche plus.
     *
     * @param  array{ins: \stdClass, rang: int, version: array<string, mixed>, messageId: string, references: list<string>, fenetre: FenetreHoraire, message: MessageAEnvoyer, idRegistre: ?string, domaine: string, corps: string, variables: array<string, string>, premiereTentative: bool}  $plan
     */
    private function conclureSiReserve(array $plan, \Closure $f, DateTimeImmutable $maintenant): string
    {
        return $this->conclure($plan, function (\stdClass $ins) use ($plan, $f, $maintenant): string {
            $aMoi = (int) $ins->etape_courante === $plan['rang'] && DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $plan['rang'])
                ->where('statut', 'reserve')->where('maj_le', $maintenant->format('c'))->exists();

            return $aMoi ? $f($ins) : self::DEJA;
        }, $maintenant);
    }

    private function emettreAlertes(): void
    {
        $alertes = $this->alertes;
        $this->alertes = [];
        foreach ($alertes as [$message, $contexte]) {
            Log::critical($message, $contexte);
        }
    }

    /**
     * Temps A (dans la transaction ouverte par `traiter`).
     *
     * @return string|array{ins: \stdClass, rang: int, version: array<string, mixed>, messageId: string, references: list<string>, fenetre: FenetreHoraire, message: MessageAEnvoyer, idRegistre: ?string, domaine: string, corps: string, variables: array<string, string>, premiereTentative: bool}
     */
    private function reserverEtPreparer(string $ws, string $inscriptionId, DateTimeImmutable $maintenant): string|array
    {
        $ins = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $inscriptionId)->lockForUpdate()->first();
        if ($ins === null || $ins->statut !== 'active' || new DateTimeImmutable((string) $ins->prochaine_echeance) > $maintenant) {
            return self::IGNORE;
        }
        if ($ins->population !== 'entreprises') {
            return self::IGNORE; // « personnes », « reseau » : rien n'est écrit (colonne NOT NULL, défaut « entreprises »)
        }
        if (ValidationsExpediteur::enAttente($ws, $inscriptionId) !== null) {
            return self::IGNORE; // relu sous le verrou : la demande a pu arriver pendant le cycle
        }
        $version = json_decode((string) $ins->version_figee, true, 512, JSON_THROW_ON_ERROR);
        $rang = (int) $ins->etape_courante;
        $repli = self::estRepli($ins);
        $contact = self::contact($ins);
        $etape = $version['etapes'][$rang - 1] ?? null;
        // L5b : un repli sur l'adresse générale n'a JAMAIS de relance. Défense en plus du CHECK « une seule étape » de la base.
        // Message d'information : UN message, jamais une relance ni un repli.
        $information = MessageInformation::estSequence($ws, (string) $ins->sequence_id);
        if ($etape === null || ($repli && $rang > 1) || ($information && ($repli || count($version['etapes']) !== 1))) {
            return $this->arreter($ins, 'etape_inconnue', $maintenant);
        }

        if ($this->entrepriseArretee($ws, (int) $ins->entreprise_id, (string) $ins->id)) {
            return $this->arreter($ins, Evenement::MOTIF_ENTREPRISE, $maintenant);
        }

        // Rendez-vous pris ou entreprise devenue cliente : AVANT la fenêtre et la réservation (rien n'est réservé).
        $this->relation ??= new RelationAvancee;
        if (($m = $this->relation->motif($ws, (int) $ins->entreprise_id, $contact, new DateTimeImmutable((string) $ins->inscrite_le))) !== null) {
            return $m === RelationAvancee::MOTIF_ADRESSE_CLIENTE ? $this->arreterAdresseCliente($ws, $ins, $rang, $repli, $information, $maintenant) : $this->arreter($ins, $m, $maintenant);
        }

        // R7 (repli) : AVANT la fenêtre et la réservation, rien n'est réservé. Arrêt définitif, jamais un report.
        if ($repli && $this->repliCaduc($ws, $ins)) {
            return $this->arreter($ins, 'repli_generique_caduc', $maintenant);
        }

        $fenetre = new FenetreHoraire((int) $version['fenetre']['debut'], (int) $version['fenetre']['fin']);
        if ($rang === 1 && ($depart = $this->departAVenir($ws, $ins, $maintenant)) !== null) { // attente datée : rien n'est réservé, aucun compteur
            $this->echeance($ins, $fenetre->prochain($depart));

            return self::REPORTE;
        }
        if (! $fenetre->contient($maintenant)) {
            $this->echeance($ins, $fenetre->prochain($maintenant));

            return self::HORS_FENETRE;
        }

        // Public non figé : retiré de la liste ou du segment après la préparation => rien ne part. Cible illisible : on retient, sans compteur.
        $appartenance = AppartenanceCible::de($ws, (string) $ins->sequence_id, (int) $ins->entreprise_id, $contact);
        if ($appartenance === AppartenanceCible::RETIREE) {
            return $this->arreter($ins, AppartenanceCible::MOTIF_RETIRE, $maintenant);
        }
        if ($appartenance === AppartenanceCible::ILLISIBLE) {
            return $this->retenirCibleIndisponible($ins, $fenetre, $maintenant);
        }
        if ($ins->derniere_erreur === AppartenanceCible::MOTIF_ILLISIBLE) { // la cible est revenue : l'écran ne doit plus la dire indisponible
            DB::table('envoi_inscriptions')->where('id', $ins->id)->update(['derniere_erreur' => null, 'derniere_erreur_le' => null]);
        }

        if ($information && ! MessageInformation::ouvert()) { // interrupteur éteint ou notice pas prête : attente, rien n'est réservé, aucun compteur
            $this->echeance($ins, $fenetre->echeance($maintenant, 1));

            return self::REPORTE;
        }

        // STOP, opposition, rebond dur : valent pour l'ADRESSE, pas pour une seule inscription.
        if ($this->adresseArretee($ws, (string) $ins->empreinte_adresse, (string) $ins->id)) {
            return $this->arreter($ins, Evenement::MOTIF_ADRESSE, $maintenant);
        }

        // Le fil : « References » = tout le fil dans l'ordre ; « In-Reply-To » = le message PRÉCÉDENT (pas le premier).
        $references = $ins->fil_references === null || trim((string) $ins->fil_references) === '' ? [] : explode(' ', trim((string) $ins->fil_references));
        $inReplyTo = $references === [] ? null : $references[array_key_last($references)];

        // X11-B : boîte du fil (rotation à la 1re étape, figée ensuite). Sans `ChoixBoite` (tests, ouvriers) : expéditeur fixe d'origine.
        $expediteur = $this->expedition->expediteur;
        // P-B : le domaine de l'inscription, calculé UNE fois ; `$domaineChoisi` : il vient d'une boîte, pas du premier domaine prêt.
        ['domaine' => $domaine, 'choisi' => $domaineChoisi] = ['domaine' => $this->expedition->domaine, 'choisi' => false];
        if ($this->choixBoite !== null) {
            try {
                ['domaine' => $domaine, 'choisi' => $domaineChoisi] = $this->choixBoite->domaine($ws, $ins, $domaine, $maintenant);
                $boite = $this->choixBoite->pour($ws, $ins, $domaine, $maintenant);
                [$ins->boite_id, $expediteur] = [$boite['id'], $boite['adresse']]; // la boîte vient d'être figée : la ligne lue est périmée
            } catch (EnvoiRefuse $e) {
                if (! $e->estAttente()) {
                    throw $e;
                }

                return $this->reporter($ins, $rang, $e->getMessage(), $fenetre, $maintenant); // rien n'est réservé, aucun compteur
            }
        }

        // Registre anti-doublon, AVANT toute réservation. La clé en cours est exclue : un départ déjà consigné sous NOTRE clé n'est
        // pas un doublon, c'est ce message (conclu plus bas sans rappeler la passerelle).
        $fiche = $this->ficheDe($ws, $ins);
        $empreinteMessage = self::empreinteMessage((string) $etape['sujet'], (string) $etape['corps']);
        $auRegistre = $this->partiAuRegistre($ws, self::cleDepart((string) $ins->id, $rang));
        if ($rang === 1 && ! $information && ! $auRegistre
            && ($m = app(GardeDepart::class)->premierContact($ws, (string) $ins->sequence_id, (string) $ins->id, (int) $ins->entreprise_id, $contact, $maintenant)) !== null) {
            if ($m === GardeDepart::EN_ROUTE) { // relu dans une heure, une fois l'issue de l'autre message connue ; ni compteur, ni réservation
                $this->echeance($ins, $maintenant->modify('+' . self::RESERVATION_REPRISE_HEURES . ' hours +1 minute'));

                return self::DEJA;
            }

            return $this->arreter($ins, 'garde:' . $m, $maintenant); // l'entreprise sera reprise par un prochain passage
        }
        if (! $auRegistre && $fiche !== null && ListeSuppression::empreinte($fiche->email) === trim((string) $ins->empreinte_adresse)) {
            try {
                app(GardeDepart::class)->verifier($ws, $fiche->email, $empreinteMessage);
            } catch (EnvoiRefuse $e) {
                if (! $e->estDejaRecu()) {
                    throw $e;
                }

                return $this->arreter($ins, self::MOTIF_DEJA_RECU, $maintenant);
            }
        }

        // Les relances passent avant les nouveaux : un premier message laisse la place aux relances dues aujourd'hui.
        if ($rang === 1 && ! $information && ! $auRegistre
            && ($quand = app(PrioriteRelances::class)->attendre($ws, (string) $ins->id, $ins->boite_id, $expediteur, $fenetre, $maintenant)) !== null) {
            return $this->reporter($ins, $rang, PrioriteRelances::MOTIF, $fenetre, $maintenant, $quand); // rien n'est réservé, aucun compteur
        }
        // Sans personne : le pied d'information d'abord. Une valeur manquante : attente, rien n'est réservé, aucun compteur.
        $composeurSansContact = null;
        if ($contact === null && $fiche !== null) {
            $base = $this->choixBoite === null || $domaine === $this->expedition->domaine ? $this->composeur : $this->choixBoite->composeur($ws, $domaine);
            $composeurSansContact = $base instanceof PiedAdresseGenerale && $fiche->sourceAdresse !== null ? $base->pourAdresseGenerale($fiche->sourceAdresse) : null;
            if ($composeurSansContact === null) {
                $this->echeance($ins, $fenetre->echeance($maintenant, 1));

                return self::REPORTE;
            }
        }

        $reservation = $this->reserver($ins, $rang, $inReplyTo, $maintenant, $domaine);
        if ($reservation === null) {
            // Ligne « reserve » récente (une autre exécution est en cours) : on REPOUSSE l'échéance au lieu d'occuper une des
            // places de `executer` à chaque passage ; les lignes anciennes sont reprises par `reserver`.
            $this->repousserApresLigneEnCours($ins, $rang, $maintenant);

            return self::DEJA;
        }
        [$messageId, $reprise] = $reservation;
        $reprise = $reprise || $auRegistre;

        if ($fiche === null || ListeSuppression::empreinte($fiche->email) !== trim((string) $ins->empreinte_adresse)) {
            return $this->refuserSaufDejaParti($ins, $rang, 'fiche_introuvable_ou_adresse_changee', $reprise, $maintenant);
        }
        if ($fiche->exclusion !== null) {
            return $this->refuserSaufDejaParti($ins, $rang, $fiche->exclusion, $reprise, $maintenant);
        }
        $source = '';
        if ($information) {
            $examen = app(EligibiliteInformation::class)->examiner($ws, $fiche, $maintenant, (string) $ins->id);
            if ($examen['motif'] !== null || $examen['source'] === null) {
                return $this->refuserSaufDejaParti($ins, $rang, $examen['motif'] ?? EligibiliteInformation::SOURCE_INCONNUE, $reprise, $maintenant);
            }
            $source = $examen['source'];
        }
        $demande = $this->demande($ws, $fiche, $rang, (string) $ins->empreinte_adresse, $repli, $information, $domaine);
        $verdict = EnvoiAutorise::verifier($demande, $maintenant);
        if (! $verdict->autorise()) {
            $motif = (string) $verdict->refus;
            // Un espace tiers n'apprend pas qu'une personne est apporteur, pas même par le code gardé en base. Pas « opposition » : ce
            // motif-là fermerait aussi l'entreprise.
            if ($motif === EligibiliteAdresse::HORS_PROSPECTION && ! ApporteursDuDemandeur::lisibleDepuis($ws)) {
                $motif = RefusSequenceur::ECARTEE;
            }
            $empreinte = trim((string) $ins->empreinte_adresse);
            // Informée en retard, délai pas encore passé : attente datée, traitée comme l'adresse pas encore vérifiée (plus bas), sans compteur.
            // De même pour un domaine réservé aux clients : l'inscription attend le réglage, elle n'est jamais brûlée.
            // Segment « entreprises » fermé : même attente. Les autres segments fermés gardent leur report plafonné.
            $delai = in_array($motif, RefusSequenceur::SANS_COMPTEUR, true)
                || ($motif === EnvoiAutorise::SEGMENT_FERME && $fiche->segment === Segments::ENTREPRISES)
                || ($domaineChoisi && in_array($motif, self::REFUS_DU_DOMAINE_CHOISI, true));
            // Refus PASSAGER (DNS du jour non vérifié, verdict d'adresse périmé) : on reporte, on n'arrête pas.
            if (! $delai && $this->passager($ws, $motif, $empreinte)) {
                $parti = $reprise ? $this->dejaParti($ins, $rang, $maintenant) : false;

                return $parti ? $this->avancerSiActive($ins, $rang, $version, $messageId, $references, $fenetre, $maintenant) : $this->reporterAvecPlafond($ins, $rang, $motif, $fenetre, $maintenant);
            }
            // B3-B : adresse PAS ENCORE vérifiée (aucun verdict, ou « inconnu ») : l'opposition prime (arrêt définitif) ; sinon
            // report SANS compteur, le rafraîchissement des verdicts finit par la vérifier. Rien ne part sans verdict « valide ».
            if ($delai || ($motif === EnvoiAutorise::VERDICT_ABSENT && $this->pasEncoreVerifiee($ws, $empreinte))) {
                $opposition = EnvoiAutorise::oppositionSeule($demande);
                if ($opposition !== null) {
                    return $this->refuserSaufDejaParti($ins, $rang, $opposition, $reprise, $maintenant);
                }
                if ($reprise && $this->dejaParti($ins, $rang, $maintenant)) {
                    return $this->avancerSiActive($ins, $rang, $version, $messageId, $references, $fenetre, $maintenant);
                }
                if (! $delai) {
                    $this->alerterVerdictAbsentPersistant($ins, $rang, $maintenant);
                }

                return $this->reporter($ins, $rang, $motif, $fenetre, $maintenant);
            }

            return $this->refuserSaufDejaParti($ins, $rang, $motif, $reprise, $maintenant);
        }

        // Doute d'identité avec une personne qui a refusé : retenu, sans trace d'opposition (ni l'adresse ni les collègues ne sont fermés).
        if ($fiche->contactId !== null && $this->ressembleAUnRefus($ws, $fiche->contactId)) {
            return $this->refuserSaufDejaParti($ins, $rang, RessembleAUnRefus::MOTIF, $reprise, $maintenant);
        }

        if ($auRegistre && $this->dejaParti($ins, $rang, $maintenant)) {
            return $this->avancerSiActive($ins, $rang, $version, $messageId, $references, $fenetre, $maintenant);
        }

        // C1 : identifiant STABLE choisi par le CRM avant le réseau (même clé => même UUID), dans la transaction du temps A.
        $cle = self::cleDepart((string) $ins->id, $rang);
        $neuf = self::reserverDepart($ins, $rang, EmpreinteRegistre::calculer($ws, $fiche->email), $empreinteMessage, $maintenant);
        if ($neuf === null) {
            return $this->reporterAvecPlafond($ins, $rang, self::MOTIF_DEPART_EN_COURS, $fenetre, $maintenant);
        }
        $inj = $this->registre->reserver($ws, $cle, $domaine);
        $this->alertes = [...$this->alertes, ...$this->registre->alertes];
        $this->registre->alertes = [];

        $sujet = ($rang > 1 && stripos((string) $etape['sujet'], 're:') !== 0) ? 'Re: ' . $etape['sujet'] : (string) $etape['sujet'];
        $corps = (string) $etape['corps'];
        $composeur = $composeurSansContact ?? ($this->choixBoite === null || $domaine === $this->expedition->domaine ? $this->composeur : $this->choixBoite->composeur($ws, $domaine));
        $mention = $composeur instanceof MentionAttendue ? $composeur->mentionAttendue() : null;
        if ($information) { // le texte du code, jamais celui de l'étape ; c'est lui, en entier, qui informe
            [$sujet, $corps] = [MessageInformation::OBJET, MessageInformation::texte($source)];
            [$composeur, $mention] = [MessageInformation::composeur($domaine), $corps];
        }
        $variables = $this->variablesDe($ws, $fiche->contactId, $fiche->entrepriseId, $sujet, $corps);
        $brut = $composeur->composer(new DemandeComposition(
            $ws,
            $fiche->email,
            $expediteur,
            $sujet,
            $corps,
            $messageId,
            $inReplyTo,
            $references,
            $variables,
        ));
        // ENV-L5B : sur le message FINAL, à chaque départ. Refus = transaction défaite, inscription reportée, jamais écartée.
        $this->liens->exiger($ws, $ins, $rang, $brut, $domaine, $variables);
        // Art. 14 : le message final porte-t-il la mention ? Relu à la livraison pour dater `first_info_at`.
        if ($mention !== null) {
            InformationDonnee::noterDepart($ws, $cle, $fiche->email, $brut, $mention, $maintenant);
        }

        return [
            'ins' => $ins, 'rang' => $rang, 'version' => $version, 'messageId' => $messageId, 'references' => $references, 'fenetre' => $fenetre,
            'message' => new MessageAEnvoyer($ws, $fiche->email, $expediteur, $sujet, $brut, $cle, $inj['id'] ?? null, $inj['cheminRetour'] ?? null),
            'idRegistre' => $inj['id'] ?? null, 'domaine' => $domaine, 'corps' => $corps, 'variables' => $variables,
            'premiereTentative' => $neuf && ! $reprise,
        ];
    }

    /**
     * Date de départ de la campagne si elle n'est pas encore venue : aucun premier message ne part avant la date affichée, quelle que soit
     * l'échéance écrite. null aussi pour un message déjà réservé ou parti : son issue doit être conclue, elle ne dépend plus de la date.
     */
    private function departAVenir(string $ws, \stdClass $ins, DateTimeImmutable $maintenant): ?DateTimeImmutable
    {
        $c = DB::table('envoi_sequences AS s')->join('envoi_campagnes AS c', fn ($j) => $j->on('c.id', '=', 's.campagne_id')->on('c.workspace_id', '=', 's.workspace_id'))
            ->where('s.workspace_id', $ws)->where('s.id', $ins->sequence_id)->first(['c.envoi_prevu_le', 'c.saisie']);
        $le = $c === null ? null : DateDepart::deCampagne($c);
        if ($le === null || $le <= $maintenant) {
            return null;
        }

        return DB::table('envoi_messages')->where('workspace_id', $ws)->where('inscription_id', $ins->id)->where('etape', 1)->where('statut', '<>', 'reporte')->exists() ? null : $le;
    }

    /**
     * F2a : valeurs nettoyées des champs de fusion du destinataire. Gabarit sans variable : AUCUNE lecture. Un nom hors
     * liste fermée n'est pas lu (il prendra son repli).
     *
     * @return array<string, string>
     */
    private function variablesDe(string $ws, ?int $contactId, int $entrepriseId, string $sujet, string $corps): array
    {
        $noms = array_values(array_intersect(VariablesMessage::utilisees($sujet, $corps), VariablesMessage::noms()));
        if ($noms === []) {
            return [];
        }
        $this->variables ??= new LecteurVariablesDb;

        $valeurs = $contactId === null ? (new LecteurVariablesDb)->pourEntreprise($ws, $entrepriseId, $noms) : ($this->variables->pourContacts($ws, [$contactId], $noms)[$contactId] ?? []);

        return ValeursVariables::nettoyer($valeurs)['valeurs'];
    }

    /**
     * Une AUTRE personne de l'entreprise a répondu ou s'est opposée : soit son inscription est arrêtée pour ce motif
     * (y compris l'opposition constatée par la porte : `garde:opposition`), soit la TRACE de l'événement existe
     * (même si son inscription est « terminee » : le statut ne dit plus rien).
     */
    private function entrepriseArretee(string $ws, int $entrepriseId, string $inscriptionId): bool
    {
        $famille = MemeEntreprise::de($ws, $entrepriseId); // fiches fusionnées comprises

        $arretee = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->whereIn('entreprise_id', $famille)
            ->where('id', '<>', $inscriptionId)->where('statut', 'arretee')
            ->whereIn('motif_arret', [Evenement::REPONSE, Evenement::OPPOSITION, Evenement::MOTIF_GARDE_OPPOSITION, Evenement::MOTIF_ENTREPRISE])->exists();

        return $arretee || DB::table('envoi_inscriptions_evenements')->where('workspace_id', $ws)->whereIn('entreprise_id', $famille)
            ->where('inscription_id', '<>', $inscriptionId)->whereIn('evenement', Evenement::PROPAGENT_A_L_ENTREPRISE)->exists();
    }

    /**
     * Les autres fiches des personnes du cycle sont cherchées une fois, au premier départ ; leurs refus sont relus à CHAQUE départ.
     *
     * @throws RefusIllisibles
     */
    private function ressembleAUnRefus(string $ws, int $contact): bool
    {
        try {
            return $this->lireRessemblance($ws, $contact);
        } catch (Throwable $e) {
            throw new RefusIllisibles($e);
        }
    }

    private function lireRessemblance(string $ws, int $contact): bool
    {
        if ($this->aServir === [] || $this->semblables?->connait($contact) !== true) {
            $duCycle = $this->aServir === [] ? [] : DB::table('envoi_inscriptions')->where('workspace_id', $ws)->whereIn('id', $this->aServir)->whereNotNull('contact_id')->pluck('contact_id')->all();
            $this->semblables = RessembleAUnRefus::lire($ws, array_values(array_unique([$contact, ...array_map(intval(...), $duCycle)])));
        }

        return $this->semblables->retenus([$contact]) !== [];
    }

    private function adresseArretee(string $ws, string $empreinte, string $inscriptionId): bool
    {
        $arretee = DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('empreinte_adresse', $empreinte)
            ->where('id', '<>', $inscriptionId)->where('statut', 'arretee')
            ->whereIn('motif_arret', [...Evenement::VALENT_POUR_L_ADRESSE, Evenement::MOTIF_GARDE_OPPOSITION, Evenement::MOTIF_ADRESSE])->exists();

        return $arretee || DB::table('envoi_inscriptions_evenements')->where('workspace_id', $ws)->where('empreinte_adresse', $empreinte)
            ->where('inscription_id', '<>', $inscriptionId)->whereIn('evenement', Evenement::VALENT_POUR_L_ADRESSE)->exists();
    }

    /**
     * Exception technique sur UNE inscription : compteur, dernière erreur (classe et motifs, jamais d'adresse), échéance
     * repoussée (1 h par échec, 24 h au plus) ; alerte au 5ᵉ échec puis tous les 5. L'inscription reste active.
     */
    private function echec(string $ws, string $inscriptionId, Throwable $e, DateTimeImmutable $maintenant): string
    {
        try {
            $detail = $e::class . ($e instanceof MessageRefuse ? ' : ' . implode(' ; ', $e->motifs) : '');
            $echecs = (int) DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $inscriptionId)->where('statut', 'active')->value('echecs') + 1;
            // Échéance déjà déplacée par un autre passage (ouvrier gelé, puis connexion perdue) : elle ne recule pas.
            DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $inscriptionId)->where('statut', 'active')->where('prochaine_echeance', '<=', $maintenant->format('c'))->update([
                'echecs' => $echecs,
                'derniere_erreur' => mb_substr($detail, 0, 500),
                'derniere_erreur_le' => $maintenant->format('c'),
                'prochaine_echeance' => $maintenant->modify('+' . min(24, $echecs) . ' hours')->format('c'),
            ]);
            if ($echecs % self::ECHECS_AVANT_ALERTE === 0) {
                Log::critical('envoi.sequenceur_inscription_en_erreur : intervention requise.', ['workspace_id' => $ws, 'inscription_id' => $inscriptionId, 'echecs' => $echecs, 'erreur' => $e::class]);
            }
        } catch (Throwable $autre) {
            Log::error('envoi.sequenceur_echec_non_note', ['workspace_id' => $ws, 'inscription_id' => $inscriptionId, 'erreur' => $autre::class]);
        }

        return self::ERREUR;
    }

    /**
     * ENV-L5B : le contenu, ou l'état d'un lien, retient le message. Ni compteur d'échecs ni compteur de reports, inscription toujours
     * active. UNE alerte par campagne et nature de refus (jamais par destinataire). Un hôte suspendu ou muet a déjà son alerte
     * (`DepotHotesLiens`), complétée UNE fois par campagne qui attend un hôte muet. Une surveillance qui ne contrôle plus alerte en fin
     * de cycle, car la tâche en panne ne le peut pas.
     */
    private function reporterContenu(string $ws, string $inscriptionId, RefusContenu $e, DateTimeImmutable $maintenant): string
    {
        try {
            array_push($this->hotesEnPanne, ...$e->hotesEnPanne); // dite en fin de cycle
            // Un premier constat peut suivre l'allumage de la surveillance ; s'il dure plus d'un passage de chaque tâche, c'est une panne.
            foreach ($e->hotesSansPassage as $repere => $hote) {
                if (AlerteLiens::dure($ws . '|' . $repere, self::DELAI_PREMIER_PASSAGE_MINUTES)) {
                    $this->hotesEnPanne[] = $hote;
                }
            }
            $heures = $e->attente ? self::REPORT_ATTENTE_LIEN_HEURES : self::REPORT_CONTENU_HEURES;
            DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('id', $inscriptionId)->where('statut', 'active')->update([
                'derniere_erreur' => mb_substr(MotifLien::PREFIXE . implode(MotifLien::SEPARATEUR, $e->motifs), 0, 500),
                'derniere_erreur_le' => $maintenant->format('c'),
                'prochaine_echeance' => $maintenant->modify("+{$heures} hours")->format('c'),
            ]);
            (new DepotHotesLiens)->enregistrer($ws, $e->hotesAVerifier); // la transaction du départ est défaite : c'est ici qu'on l'écrit
            if (! $e->attente) {
                $this->alerterContenuUneFois($ws, $inscriptionId, $e);
            } else {
                $this->alerterHotesInjoignables($ws, $inscriptionId, $e->hotesInjoignables);
            }
        } catch (Throwable $autre) {
            Log::error('envoi.sequenceur_refus_contenu_non_note', ['workspace_id' => $ws, 'inscription_id' => $inscriptionId, 'erreur' => $autre::class]);
        }

        return self::REPORTE;
    }

    /**
     * La mémoire est le journal métier (ajout seul), par nature des motifs et sans leurs valeurs (un hôte bâti sur une variable donnerait
     * une alerte par destinataire) : un refus d'une autre nature alerte donc de nouveau. Le contenu d'une campagne lancée est figé ; le
     * corriger crée une autre campagne, qui a sa propre alerte. Sans campagne : par séquence.
     */
    private function alerterContenuUneFois(string $ws, string $inscriptionId, RefusContenu $e): void
    {
        $natures = array_values(array_unique(array_map(fn (string $m) => (string) preg_replace('/« .*? »/u', '« »', $m), $e->motifs)));
        sort($natures);
        if ($this->alerterCampagneUneFois(
            $ws,
            $inscriptionId,
            self::ACTION_CONTENU_REFUSE,
            hash('sha256', implode("\n", $natures)),
            'envoi.campagne_contenu_refuse : le contenu bloque les départs, correction requise.',
            ['motifs' => $e->motifs],
        )) {
            AlerteGrave::contenuRefuse();
        }
    }

    /**
     * L'alerte de la sonde part une fois par panne : une campagne qui se met à attendre plus tard passerait inaperçue. Une par campagne et
     * par hôte, jamais une par essai.
     *
     * @param  list<string>  $hotes
     */
    private function alerterHotesInjoignables(string $ws, string $inscriptionId, array $hotes): void
    {
        foreach ($hotes as $hote) {
            $this->alerterCampagneUneFois(
                $ws,
                $inscriptionId,
                self::ACTION_HOTE_INJOIGNABLE,
                $hote,
                'envoi.campagne_hote_injoignable : les messages de la campagne attendent un hôte de lien qui ne répond pas.',
                ['hote' => $hote],
            );
        }
    }

    /**
     * Mémoire : le journal métier, écrit APRÈS l'alerte (une alerte en double plutôt que perdue).
     *
     * @param  array<string, mixed>  $contexte
     * @return bool vrai si l'alerte vient d'être émise (faux : déjà dite, ou inscription introuvable)
     */
    private function alerterCampagneUneFois(string $ws, string $inscriptionId, string $action, string $repere, string $message, array $contexte): bool
    {
        $s = DB::table('envoi_inscriptions AS i')->join('envoi_sequences AS s', fn ($j) => $j->on('s.id', 'i.sequence_id')->on('s.workspace_id', 'i.workspace_id'))
            ->where('i.workspace_id', $ws)->where('i.id', $inscriptionId)->first(['s.id', 's.campagne_id']);
        if ($s === null) {
            return false;
        }
        [$type, $id] = $s->campagne_id === null ? ['envoi_sequence', (string) $s->id] : ['envoi_campagne', (string) $s->campagne_id];
        if (DB::table('business_events')->where('workspace_id', $ws)->where('resource_type', $type)->where('resource_id', $id)->where('action', $action)
            ->where('context->repere', $repere)->exists()) {
            return false;
        }
        Log::critical($message, ['workspace_id' => $ws, $type => $id] + $contexte);
        AuditLogger::log($action, ['workspace_id' => $ws, 'resource_type' => $type, 'resource_id' => $id, 'repere' => $repere] + $contexte);

        return true;
    }

    /**
     * Refus qui se lève sans qu'une personne ait rien décidé, ou réglage d'espace : voir `RefusSequenceur` (table
     * explicite). Cas particulier : `VERDICT_ABSENT` n'est reporté AVEC plafond que si le DERNIER verdict de l'adresse est
     * « valide » (donc périmé ou daté du futur) ; un verdict « invalide » ou « risque » est DÉFINITIF ; l'absence de verdict
     * (ou « inconnu ») est reportée sans compteur par `pasEncoreVerifiee` (B3-B).
     */
    private function passager(string $ws, string $motif, string $empreinte): bool
    {
        if (RefusSequenceur::temporaire($motif)) {
            return true;
        }

        return $motif === EnvoiAutorise::VERDICT_ABSENT && $this->dernierVerdict($ws, $empreinte) === 'valide';
    }

    /** Aucun verdict pour cette adresse dans CET espace, ou le dernier est « inconnu » (vérification pas encore concluante). */
    private function pasEncoreVerifiee(string $ws, string $empreinte): bool
    {
        return in_array($this->dernierVerdict($ws, $empreinte), [null, 'inconnu'], true);
    }

    private function dernierVerdict(string $ws, string $empreinte): ?string
    {
        $dernier = DB::table('envoi_verdicts_adresse')->where('workspace_id', $ws)
            ->where('empreinte_adresse', $empreinte)
            ->orderByDesc('verifie_le')->value('verdict');

        return $dernier === null ? null : (string) $dernier;
    }

    /** Alerte bornée : message « reporté » faute de verdict depuis 7 jours ou plus. Journal sans adresse ; aucun arrêt. */
    private function alerterVerdictAbsentPersistant(\stdClass $ins, int $rang, DateTimeImmutable $maintenant): void
    {
        $cree = DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)->value('cree_le');
        if ($cree !== null && $maintenant->getTimestamp() - (new DateTimeImmutable((string) $cree))->getTimestamp() >= self::VERDICT_ABSENT_ALERTE_JOURS * 86400) {
            Log::warning('envoi.verdict_absent_persistant', ['workspace_id' => $ins->workspace_id, 'inscription_id' => $ins->id]);
        }
    }

    /** Une ligne « reserve » ou autre non reprenable : l'inscription n'est pas retraitée avant une heure. */
    private function repousserApresLigneEnCours(\stdClass $ins, int $rang, DateTimeImmutable $maintenant): void
    {
        $ligne = DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)->first(['statut', 'maj_le']);
        $base = $ligne !== null && $ligne->statut === 'reserve' ? new DateTimeImmutable((string) $ligne->maj_le) : $maintenant;
        $quand = $base->modify('+' . self::RESERVATION_REPRISE_HEURES . ' hours +1 minute');
        $this->echeance($ins, $quand > $maintenant ? $quand : $maintenant->modify('+1 hour'));
    }

    /**
     * Reprise après plantage : si le REGISTRE porte ce départ, ou si la passerelle a DÉJÀ accepté ce message, il est parti. Il se conclut « envoyé » (jamais
     * « refusé »). Retourne vrai si c'est le cas.
     */
    private function dejaParti(\stdClass $ins, int $rang, DateTimeImmutable $maintenant): bool
    {
        $cle = self::cleDepart((string) $ins->id, $rang);
        $auRegistre = $this->partiAuRegistre((string) $ins->workspace_id, $cle);
        $res = $this->serveur instanceof ConsultationAcceptation ? $this->serveur->dejaAccepte((string) $ins->workspace_id, $cle) : null;
        if (! $auRegistre && $res === null) {
            return false;
        }
        // Même identifiant qu'au premier passage : relu (jamais retiré au sort) dans le registre, sous le domaine de la boîte figée.
        $domaine = $this->choixBoite?->domaineFige((string) $ins->workspace_id, $ins) ?? $this->expedition->domaine;
        $idRegistre = $this->registre->reserver((string) $ins->workspace_id, $cle, $domaine)['id'] ?? null;
        $this->alertes = [...$this->alertes, ...$this->registre->alertes];
        $this->registre->alertes = [];
        DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)->where('statut', 'reserve')
            ->update(['statut' => 'envoye', 'refus' => null, ...$this->colonnesIdentifiants($idRegistre, $res?->idInjection), 'maj_le' => $maintenant->format('c')]);
        $messageId = DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)->value('message_id');
        if (is_string($messageId)) {
            $this->enregistrerEnvoye($ins, $rang, $messageId, $idRegistre, $res?->idInjection);
        }
        if (! $auRegistre) {
            $this->consignerDepart($ins, $rang, $maintenant); // le texte envoyé n'est plus connu : registre sans contenu
        }

        return true;
    }

    /** Clé d'un départ de séquence : la même que la clé d'idempotence de l'injection. */
    public static function cleDepart(string $inscriptionId, int $rang): string
    {
        return 'seq-' . $inscriptionId . '-' . $rang;
    }

    /** « CE message » au sens du registre : le gabarit figé (objet et corps), avant fusion des variables. Calcul figé (table en ajout seul). */
    public static function empreinteMessage(string $sujet, string $corps): string
    {
        return hash('sha256', 'sequence|' . strlen($sujet) . '|' . $sujet . '|' . $corps);
    }

    private function partiAuRegistre(string $ws, string $cle): bool
    {
        return DB::table('envoi_registre_envois as r')
            ->join('envoi_departs as d', fn ($j) => $j->on('d.workspace_id', 'r.workspace_id')->on('d.id', 'r.depart_id'))
            ->where('d.workspace_id', $ws)->where('d.cle_depart', $cle)->exists();
    }

    /**
     * Départ `en_cours` de cette clé : vrai s'il vient d'être créé, faux s'il existait déjà (tentative précédente), null si la place est
     * prise par un AUTRE départ du même message vers la même personne (index unique partiel) ou si le nôtre est déjà abandonné.
     */
    public static function reserverDepart(\stdClass $ins, int $rang, string $empreinteDestinataire, string $empreinteMessage, DateTimeImmutable $maintenant): ?bool
    {
        $ws = (string) $ins->workspace_id;
        $cle = self::cleDepart((string) $ins->id, $rang);
        $cree = DB::table('envoi_departs')->insertOrIgnore([
            'workspace_id' => $ws, 'user_id' => self::auteur($ws), 'cle_depart' => $cle, 'etape' => $rang, 'cree_le' => $maintenant->format('c'),
            'empreinte_destinataire' => $empreinteDestinataire, 'empreinte_message' => $empreinteMessage,
        ]);
        if ($cree === 1) {
            return true;
        }

        return DB::table('envoi_departs')->where('workspace_id', $ws)->where('cle_depart', $cle)->where('issue', '<>', 'abandonne')->exists() ? false : null;
    }

    /**
     * Une séquence n'a pas d'auteur : le départ est porté par le propriétaire de CET espace, jamais d'un autre (attribution
     * définitive, cloisonnement). Aucun propriétaire : refus fermé, rien ne part.
     */
    private static function auteur(string $ws): string
    {
        $id = DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')->join('users as u', 'u.id', '=', 'm.model_id')
            ->where('r.name', 'owner')->where('m.model_type', User::class)->where('m.team_id', $ws)->whereNull('u.deleted_at')
            ->orderBy('u.created_at')->orderBy('u.id')->value('u.id');

        return is_string($id) ? $id : throw new RuntimeException('Registre des départs : aucun propriétaire dans l\'espace pour porter le départ, rien ne part.');
    }

    private function abandonnerDepart(\stdClass $ins, int $rang, string $motif): void
    {
        DB::table('envoi_departs')->where('workspace_id', $ins->workspace_id)->where('cle_depart', self::cleDepart((string) $ins->id, $rang))
            ->where('issue', 'en_cours')->update(['issue' => 'abandonne', 'motif_abandon' => $motif]);
    }

    /**
     * Message parti : 1. départ `parti` ; 2. contenu chiffré (s'il est connu) ; 3. ligne du registre. Point de sauvegarde unique : tout ou
     * rien. Comme `enregistrerEnvoye`, une panne ne défait PAS la conclusion d'un message parti : alerte, le départ reste `en_cours`
     * (donc jamais doublé) et `envoi:registre-rattraper` complète.
     *
     * @param  array<string, string>  $variables
     */
    private function consignerDepart(\stdClass $ins, int $rang, DateTimeImmutable $maintenant, ?MessageAEnvoyer $message = null, string $corps = '', array $variables = [], string $domaine = ''): void
    {
        try {
            DB::transaction(function () use ($ins, $rang, $maintenant, $message, $corps, $variables, $domaine): void {
                $contenu = null;
                if ($message !== null) {
                    // Le texte lisible (variables fusionnées), pas le MIME brut : ni lien de désinscription, ni en-tête.
                    $rendu = new ComposeurMessage($domaine, null, SignatureDkim::Serveur);
                    // Les valeurs retenues par le composeur : une valeur gênante y a laissé sa place au repli.
                    $variables = $rendu->valeursSures([$message->sujet, $corps], $variables);
                    $contenu = [$message->destinataire, $rendu->rendre($message->sujet, $variables), $rendu->rendre($corps, $variables)];
                }
                self::inscrireAuRegistre($ins, $rang, $maintenant->format('c'), $contenu);
            });
        } catch (Throwable $e) {
            $this->alertes[] = ['envoi.registre_depart_echoue : message parti mais absent du registre des départs, lancer envoi:registre-rattraper.', ['workspace_id' => $ins->workspace_id, 'inscription_id' => $ins->id, 'etape' => $rang, 'erreur' => $e::class]];
        }
    }

    /**
     * À appeler DANS une transaction. Lève si le départ manque ou est abandonné.
     *
     * @param  array{0: string, 1: string, 2: string}|null  $contenu  [personne, objet, texte] en clair, chiffrés ici ; null = registre sans texte
     */
    public static function inscrireAuRegistre(\stdClass $ins, int $rang, string $partiLe, ?array $contenu = null): void
    {
        $ws = (string) $ins->workspace_id;
        $campagne = DB::table('envoi_sequences')->where('workspace_id', $ws)->where('id', $ins->sequence_id)->value('campagne_id');
        self::inscrireDepart($ws, self::cleDepart((string) $ins->id, $rang), $partiLe, [
            'origine' => $campagne === null ? 'sequence' : 'campagne', 'contact_id' => $ins->contact_id, 'entreprise_id' => $ins->entreprise_id,
            'campagne_id' => $campagne, 'sequence_id' => $ins->sequence_id, 'inscription_id' => $ins->id, 'etape' => $rang,
        ], $contenu);
    }

    /**
     * Seule écriture du texte chiffré, pour tout départ (séquence, réponse écrite par une personne). Mêmes règles que {@see self::inscrireAuRegistre()}.
     *
     * @param  array<string, mixed>  $origine  origine et rattachements de la ligne du registre
     * @param  array{0: string, 1: string, 2: string}|null  $contenu
     */
    public static function inscrireDepart(string $ws, string $cle, string $partiLe, array $origine, ?array $contenu): void
    {
        $depart = DB::table('envoi_departs')->where('workspace_id', $ws)->where('cle_depart', $cle)->first(['id', 'issue', 'empreinte_destinataire']);
        if ($depart === null || $depart->issue === 'abandonne') {
            throw new RuntimeException('Registre des départs : départ introuvable ou abandonné.');
        }
        DB::table('envoi_departs')->where('workspace_id', $ws)->where('id', $depart->id)->where('issue', 'en_cours')->update(['issue' => 'parti']);
        $contenuId = null;
        if ($contenu !== null) {
            $contenuId = self::deposerContenu($ws, (string) $depart->id, $contenu[0], $contenu[1], $contenu[2]);
        }
        DB::table('envoi_registre_envois')->insert($origine + [
            'workspace_id' => $ws, 'depart_id' => $depart->id, 'empreinte_destinataire' => $depart->empreinte_destinataire, 'parti_le' => $partiLe,
            'contenu_id' => $contenuId,
        ]);
    }

    /** SEULE écriture d'un contenu envoyé : objet et texte chiffrés par la clé de la personne. À appeler dans la transaction du départ. */
    public static function deposerContenu(string $ws, string $departId, string $personne, string $objet, string $texte): string
    {
        $coffre = app(CoffreClesPersonnes::class);
        $contenuId = (string) Str::uuid();
        DB::table('envoi_contenus_envoyes')->insert([
            'id' => $contenuId, 'workspace_id' => $ws, 'depart_id' => $departId,
            'objet_chiffre' => $coffre->chiffrer($ws, $personne, $objet), 'texte_chiffre' => $coffre->chiffrer($ws, $personne, $texte),
        ]);

        return $contenuId;
    }

    /**
     * Les deux colonnes d'identifiant de `envoi_messages` (C1) : `id_injection` = identifiant du REGISTRE quand il existe (celui
     * que la relève et le VERP rendent), sinon celui du serveur (smtp, domaine inconnu : chemin d'avant) ;
     * `id_injection_serveur` = identifiant rendu par le serveur seulement s'il diffère de celui du registre.
     *
     * @return array{id_injection: ?string, id_injection_serveur: ?string}
     */
    private function colonnesIdentifiants(?string $idRegistre, ?string $idServeur): array
    {
        return [
            'id_injection' => $idRegistre ?? $idServeur,
            'id_injection_serveur' => $idRegistre !== null && $idServeur !== null && $idServeur !== $idRegistre ? $idServeur : null,
        ];
    }

    /**
     * Registre des messages envoyés (L8-COMPO), dans la transaction de conclusion, une fois par message accepté : le Message-ID
     * (empreinte) et l'empreinte du destinataire, sans adresse ni corps, pour que la relève retrouve le message. Depuis C1,
     * l'identifiant du registre est choisi par le CRM avant l'envoi (`RegistreInjectionsSequence`) : il est écrit tel quel, aussi
     * dans `envoi_messages.id_injection` (plus de devinette « sim- => faux »). Sans identifiant de registre (domaine sur smtp ou
     * inconnu de l'espace), le chemin d'avant s'applique : UUID de `envoi_injections_smtp` ou UUID local. Écriture sous point de
     * sauvegarde : une panne du registre NE DÉFAIT PAS la conclusion d'un message réellement parti, mais elle n'est jamais
     * silencieuse (alerte critique après le COMMIT).
     */
    private function enregistrerEnvoye(\stdClass $ins, int $rang, string $messageId, ?string $idRegistre, ?string $idServeur): void
    {
        try {
            DB::transaction(function () use ($ins, $rang, $messageId, $idRegistre, $idServeur): void {
                $ws = (string) $ins->workspace_id;
                $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
                $id = $idRegistre;
                if ($id === null && $idServeur !== null && preg_match($uuid, $idServeur) === 1
                    && DB::table('envoi_injections_smtp')->where('workspace_id', $ws)->where('id_injection', $idServeur)->exists()) {
                    $id = $idServeur;
                }
                if ($id === null) {
                    $cle = 'seq-' . $ins->id . '-' . $rang;
                    DB::table('envoi_injections_locales')->insertOrIgnore([
                        'workspace_id' => $ws, 'cle_idempotence' => $cle,
                        'adaptateur' => $idServeur !== null && str_starts_with($idServeur, 'sim-') ? 'faux' : 'kumo',
                    ]);
                    $id = (string) DB::table('envoi_injections_locales')->where('workspace_id', $ws)->where('cle_idempotence', $cle)->value('id_injection');
                }
                DB::table('envoi_messages_envoyes')->insertOrIgnore([
                    'workspace_id' => $ws,
                    'message_id_empreinte' => hash('sha256', 'mid:' . trim($messageId, " \t\r\n<>")),
                    'id_injection' => $id,
                    'empreinte_destinataire' => trim((string) $ins->empreinte_adresse),
                ]);
            });
        } catch (Throwable $e) {
            $this->alertes[] = ['envoi.registre_ecriture_echouee : message parti mais absent du registre, intervention requise.', ['workspace_id' => $ins->workspace_id, 'inscription_id' => $ins->id, 'etape' => $rang, 'erreur' => $e::class]];
        }
    }

    /**
     * Refus DÉFINITIF d'une garde ; sauf si la passerelle avait déjà accepté le message (reprise) : alors « envoyé », puis
     * l'inscription est arrêtée (la garde le demande) au lieu de passer la ligne « refuse ».
     */
    private function refuserSaufDejaParti(\stdClass $ins, int $rang, string $motif, bool $reprise, DateTimeImmutable $maintenant): string
    {
        if ($reprise && $this->dejaParti($ins, $rang, $maintenant)) {
            $this->arreter($ins, 'garde:' . $motif, $maintenant);
            if ($motif === EligibiliteAdresse::OPPOSITION) {
                Inscriptions::tracer((string) $ins->workspace_id, $ins, Evenement::OPPOSITION, $maintenant);
            }

            return self::ARRETEE;
        }

        return $this->refuser($ins, $rang, $motif, $maintenant);
    }

    /**
     * @param  array<string, mixed>  $version
     * @param  list<string>  $references
     */
    private function avancerSiActive(\stdClass $ins, int $rang, array $version, string $messageId, array $references, FenetreHoraire $fenetre, DateTimeImmutable $maintenant): string
    {
        $this->avancer($ins, $rang, $version, $messageId, $references, $fenetre, $maintenant);

        return self::ENVOYE;
    }

    /**
     * Réserve (inscription, étape). null = déjà réservé/envoyé/refusé par une autre exécution. Sinon [Message-ID, reprise] :
     * reprise vrai si une ligne « reserve » ancienne a été reprise (plantage avant la conclusion).
     *
     * @return array{0: string, 1: bool}|null
     */
    private function reserver(\stdClass $ins, int $rang, ?string $inReplyTo, DateTimeImmutable $maintenant, ?string $domaine = null): ?array
    {
        $messageId = '<' . Str::uuid() . '@' . ($domaine ?? $this->expedition->domaine) . '>';
        $lignes = DB::table('envoi_messages')->insertOrIgnore([
            'workspace_id' => $ins->workspace_id,
            'inscription_id' => $ins->id,
            'etape' => $rang,
            'statut' => 'reserve',
            'message_id' => $messageId,
            'in_reply_to' => $inReplyTo,
            // L'instant du traitement, jamais l'horloge de la base (M3).
            'cree_le' => $maintenant->format('c'),
            'maj_le' => $maintenant->format('c'),
        ]);
        if ($lignes === 1) {
            return [$messageId, false];
        }
        // Une ligne « reporte » (passerelle pleine) peut être reprise ; toute autre est définitive.
        $repris = DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)->where('statut', 'reporte')
            ->update(['statut' => 'reserve', 'message_id' => $messageId, 'in_reply_to' => $inReplyTo, 'maj_le' => $maintenant->format('c')]);

        if ($repris === 1) {
            return [$messageId, false];
        }
        // Ligne « reserve » ancienne : reprise (on réclame la ligne en avançant `maj_le`, une seule exécution gagne) avec le MÊME Message-ID.
        $reprise = DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)->where('statut', 'reserve')
            ->where('maj_le', '<', $maintenant->modify('-' . (self::RESERVATION_REPRISE_HEURES * 60 + 1) . ' minutes')->format('c'))
            ->update(['maj_le' => $maintenant->format('c')]);
        if ($reprise === 1) {
            Log::warning('envoi.sequenceur_reprise_reservation : étape « reserve » reprise par le chemin de rejeu.', ['workspace_id' => $ins->workspace_id, 'inscription_id' => $ins->id, 'etape' => $rang]);

            return [(string) DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)->value('message_id'), true];
        }

        return null;
    }

    private function demande(string $ws, Fiche $f, int $rang, string $empreinte, bool $repli = false, bool $information = false, ?string $domaine = null): DemandeEnvoi
    {
        // Le message d'information n'est pas un premier contact : il ne lève aucune règle pour le suivant.
        $dejaEnvoye = DB::table('envoi_messages as m')->join('envoi_inscriptions as i', 'i.id', '=', 'm.inscription_id')
            ->where('m.workspace_id', $ws)->where('i.sequence_id', '<>', MessageInformation::sequence($ws))->where('i.empreinte_adresse', $empreinte)->where('m.statut', 'envoye')->exists();

        return new DemandeEnvoi(
            $ws,
            $f->email,
            $f->occurrences,
            $f->pays,
            $f->siren,
            $domaine ?? $this->expedition->domaine,
            $this->expedition->entiteLegale,
            $f->collecteeLe,
            $f->premiereInfoLe,
            $f->segment,
            $rang === 1 && ! $dejaEnvoye,
            false,
            $repli, // L5b : la porte n'admet `risque/generique` que pour un repli (L5a)
            information: $information,
            sansContact: $f->contactId === null,
        );
    }

    /** Le contact de l'inscription ; null pour l'adresse générale sans personne (jamais 0). */
    private static function contact(\stdClass $ins): ?int
    {
        return $ins->contact_id === null ? null : (int) $ins->contact_id;
    }

    private function ficheDe(string $ws, \stdClass $ins): ?Fiche
    {
        $contact = self::contact($ins);

        if ($contact !== null) {
            return $this->fiches->lire($ws, $contact);
        }

        // Un lecteur qui ne sait pas lire une entreprise : aucune fiche, rien ne part.
        return $this->fiches instanceof LecteurAdresseGenerale ? $this->fiches->lireEntreprise($ws, (int) $ins->entreprise_id) : null;
    }

    private static function estRepli(\stdClass $ins): bool
    {
        return in_array($ins->repli_generique ?? false, [true, 't', 'true', 1, '1'], true);
    }

    /**
     * R7 : le repli n'a plus lieu d'être si l'interrupteur de l'espace n'est plus « true » (absent, illisible = éteint), ou si
     * la règle de la préparation ne le donnerait plus ({@see RepliCaduc}). Toute erreur de lecture remonte :
     * la transaction de réservation est défaite et rien ne part.
     */
    private function repliCaduc(string $ws, \stdClass $ins): bool
    {
        return ! RepliGenerique::ouvert($ws) || RepliCaduc::caduc($ws, $ins);
    }

    private function refuser(\stdClass $ins, int $rang, string $motif, DateTimeImmutable $maintenant): string
    {
        DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)->where('statut', '<>', 'envoye')
            ->update(['statut' => 'refuse', 'refus' => $motif, 'maj_le' => $maintenant->format('c')]);
        $this->arreter($ins, 'garde:' . $motif, $maintenant);
        if ($motif === EligibiliteAdresse::OPPOSITION) {
            // Opposition constatée par la porte (liste de suppression) : elle vaut comme l'événement « opposition »
            // (adresse ET entreprise), et sa trace ne dépend pas du statut de l'inscription.
            Inscriptions::tracer((string) $ins->workspace_id, $ins, Evenement::OPPOSITION, $maintenant);
        }

        return self::REFUSE;
    }

    /** Report d'un refus PASSAGER, plafonné : au plafond, refus définitif + arrêt + alerte (une cause « passagère » qui dure demande un humain). */
    private function reporterAvecPlafond(\stdClass $ins, int $rang, string $motif, FenetreHoraire $fenetre, DateTimeImmutable $maintenant): string
    {
        $reports = (int) $ins->reports + 1; // la ligne est verrouillée par `traiter` : pas de course
        if ($reports >= self::REPORTS_MAX) {
            DB::table('envoi_inscriptions')->where('id', $ins->id)->update(['reports' => $reports]);
            $this->alertes[] = ['envoi.sequenceur_reports_epuises : inscription arrêtée, intervention requise.', ['workspace_id' => $ins->workspace_id, 'inscription_id' => $ins->id, 'reports' => $reports, 'dernier_motif' => $motif]];
            DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)
                ->update(['statut' => 'refuse', 'refus' => $motif, 'maj_le' => $maintenant->format('c')]);

            $this->arreter($ins, self::MOTIF_REPORTS_EPUISES, $maintenant);

            return self::REFUSE;
        }
        DB::table('envoi_inscriptions')->where('id', $ins->id)->update(['reports' => $reports]);

        return $this->reporter($ins, $rang, $motif, $fenetre, $maintenant);
    }

    /**
     * L'adresse est celle d'un client, l'entreprise de l'inscription non : une opposition doit garder SON motif et sa trace, qui arrêtent aussi
     * l'adresse et les collègues ; « client » n'arrête que cette inscription.
     */
    private function arreterAdresseCliente(string $ws, \stdClass $ins, int $rang, bool $repli, bool $information, DateTimeImmutable $maintenant): string
    {
        if ($this->adresseArretee($ws, (string) $ins->empreinte_adresse, (string) $ins->id)) {
            return $this->arreter($ins, Evenement::MOTIF_ADRESSE, $maintenant);
        }
        $fiche = $this->ficheDe($ws, $ins);
        $opposition = $fiche === null ? null : (EligibiliteCampagne::peutRecevoir($fiche->email, 'business') === false ? EligibiliteAdresse::OPPOSITION
            : EnvoiAutorise::oppositionSeule($this->demande($ws, $fiche, $rang, (string) $ins->empreinte_adresse, $repli, $information)));

        return $opposition === null ? $this->arreter($ins, RelationAvancee::MOTIF_CLIENT, $maintenant) : $this->refuserSaufDejaParti($ins, $rang, $opposition, true, $maintenant);
    }

    /** Issue incertaine : inscription arrêtée (jamais reportée) et UNE alerte critique. */
    private function arreterIssueIncertaine(\stdClass $ins, ?string $erreur, DateTimeImmutable $maintenant, bool $alerter = true): string
    {
        if ($alerter) { // pas de seconde alerte si la passerelle vient d'en émettre une pour le même incident (réservation périmée)
            $this->alertes[] = ['envoi.sequenceur_issue_incertaine : inscription arrêtée, intervention requise.', ['workspace_id' => $ins->workspace_id, 'inscription_id' => $ins->id, 'erreur' => $erreur]];
        }

        return $this->arreter($ins, self::MOTIF_ISSUE_INCERTAINE, $maintenant);
    }

    private function reporter(\stdClass $ins, int $rang, string $motif, FenetreHoraire $fenetre, DateTimeImmutable $maintenant, ?DateTimeImmutable $quand = null): string
    {
        // Jamais une ligne partie, ni réservée par un AUTRE passage : son départ est en route.
        DB::table('envoi_messages')->where('inscription_id', $ins->id)->where('etape', $rang)
            ->where(fn (Builder $q) => $q->where('statut', 'reporte')->orWhere(fn (Builder $q) => $q->where('statut', 'reserve')->where('maj_le', $maintenant->format('c'))))
            ->update(['statut' => 'reporte', 'refus' => $motif, 'maj_le' => $maintenant->format('c')]);
        $this->echeance($ins, $quand ?? $fenetre->echeance($maintenant, 1));

        return self::REPORTE;
    }

    /** Retenue sans arrêt ni compteur, jusqu'au jour ouvré suivant ; notée pour l'écran (`RaisonBlocage`). Un avertissement par campagne et par cycle. */
    private function retenirCibleIndisponible(\stdClass $ins, FenetreHoraire $fenetre, DateTimeImmutable $maintenant): string
    {
        DB::table('envoi_inscriptions')->where('id', $ins->id)->update(['derniere_erreur' => AppartenanceCible::MOTIF_ILLISIBLE, 'derniere_erreur_le' => $maintenant->format('c')]);
        $this->echeance($ins, $fenetre->echeance($maintenant, 1));
        $sequence = (string) $ins->sequence_id;
        if (! isset($this->ciblesSignalees[$sequence])) {
            $this->ciblesSignalees[$sequence] = true;
            Log::warning('envoi.sequenceur_cible_indisponible', ['workspace_id' => $ins->workspace_id, 'motif' => AppartenanceCible::MOTIF_ILLISIBLE,
                'campagne_id' => DB::table('envoi_sequences')->where('workspace_id', $ins->workspace_id)->where('id', $sequence)->value('campagne_id')]);
        }

        return self::REPORTE;
    }

    private function arreter(\stdClass $ins, string $motif, DateTimeImmutable $maintenant): string
    {
        DB::table('envoi_inscriptions')->where('id', $ins->id)->update([
            'statut' => 'arretee', 'motif_arret' => $motif, 'arretee_le' => $maintenant->format('c'),
        ]);

        return self::ARRETEE;
    }

    private function echeance(\stdClass $ins, DateTimeImmutable $quand): void
    {
        DB::table('envoi_inscriptions')->where('id', $ins->id)->update(['prochaine_echeance' => $quand->format('c')]);
    }

    /**
     * @param  array<string, mixed>  $version
     * @param  list<string>  $references
     */
    private function avancer(\stdClass $ins, int $rang, array $version, string $messageId, array $references, FenetreHoraire $fenetre, DateTimeImmutable $maintenant): void
    {
        $fil = $ins->fil_message_id ?? $messageId;
        $refs = trim(implode(' ', [...$references, $messageId]));
        $maj = ['fil_message_id' => $fil, 'fil_references' => $refs, 'reports' => 0];
        if ($rang >= count($version['etapes'])) {
            $maj += ['statut' => 'terminee'];
        } else {
            $maj += [
                'etape_courante' => $rang + 1,
                'prochaine_echeance' => $fenetre->echeance($maintenant, (int) $version['etapes'][$rang]['delai_jours_ouvres'])->format('c'),
            ];
        }
        DB::table('envoi_inscriptions')->where('id', $ins->id)->update($maj);
    }
}
