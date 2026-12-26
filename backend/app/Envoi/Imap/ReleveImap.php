<?php

namespace App\Envoi\Imap;

use App\Crm\Doublons\VerrousContacts;
use App\Envoi\Depot\PreuveLecture;
use App\Envoi\Reponses\StockerReponse;
use App\Socle\Alertes\Alerte;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Closure;
use DateTimeImmutable;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Relève des réponses et rebonds d'une boîte d'envoi.
 *
 *  - IDEMPOTENTE : un événement est identifié par (boîte, UIDVALIDITY, UID) ;
 *    relire deux fois ne crée rien. Si UIDVALIDITY change, on relit TOUTE la
 *    boîte depuis l'UID 0 ; l'empreinte du Message-ID (unique par boîte)
 *    écarte ce qui était déjà enregistré : ni doublon, ni perte.
 *  - RATTACHEMENT d'un rapport d'abus ARF : jeton VERP signé SEUL (jamais le Message-ID cité).
 *  - RATTACHEMENT par In-Reply-To / References / Message-ID cité par le DSN,
 *    via le registre des messages envoyés ; une demande EXACTE d'arrêt qui ne cite rien (lien `mailto:`) se rattache au dernier
 *    envoi fait à son expéditeur. Non rattaché = « à rattacher » (revue humaine), jamais d'opposition, SAUF cette demande exacte ;
 *    tout autre mot d'arrêt suspend les relances de l'expéditeur ({@see self::sansEnvoi()}).
 *  - PANNE DU CLASSEMENT, quelle qu'elle soit : le message part en relecture humaine, relances suspendues, la relève continue.
 *  - Seuls l'empreinte, la classe et des identifiants techniques sont écrits :
 *    ni corps, ni adresse en clair. Aucune mesure d'ouverture.
 *  - Chaque message est traité dans UNE transaction : l'événement et son effet
 *    (arrêt) réussissent ensemble ou pas du tout ; en cas d'échec de l'arrêt,
 *    l'événement n'est pas noté et sera relu.
 *  - ISOLEMENT PAR MESSAGE : un message piégé (From multiple, accentué, mal
 *    formé, trop gros, illisible) ou dont l'arrêt est inapplicable
 *    (`RetourInapplicable`) devient « à rattacher » SANS effet ; la boîte
 *    continue et le curseur avance.
 *  - ERREUR PROPRE À UN MESSAGE (code non nul de `crm:campagne:retours`, exception base…) : elle ne bloque
 *    PAS la boîte. Elle est journalisée (classe technique seulement) et comptée dans `envoi_echecs_releve` ;
 *    les messages suivants sont traités ; le curseur reste AVANT le premier échec (relu au passage suivant) ;
 *    `ReleveIncomplete` est levée en fin de passage. Après MAX_TENTATIVES échecs, le message est mis à
 *    l'écart : « à rattacher » SANS effet (revue humaine) et le curseur peut passer.
 *  - Une PANNE du lecteur (réseau, IMAP) est une exception technique : rien n'est noté, le curseur n'avance pas.
 *  - Par passage : au plus LIMITE_LOT UID bruts (le reste au passage suivant ; `lotPlein` suit les UID bruts).
 *  - `RetourDetecte::cle` = empreinte du message (stable) : les freins de L7 comptent une seule fois.
 *  - La file « à rattacher » exige un circuit de REVUE HUMAINE avant mise en
 *    service (lot L8) : une opposition qui y dort n'est PAS appliquée.
 *  - La relève ne modifie jamais la boîte et n'efface rien.
 */
final class ReleveImap
{
    public const FENETRE_RATTRAPAGE_JOURS = 30;

    public const LIMITE_LOT = 200;

    /** Un message reçu depuis moins que cela n'est pas encore relevé : le registre des envoyés peut ne pas être écrit (temps C). */
    public const DELAI_GRACE_SECONDES = 180;

    /** Une date de réception plus lointaine dans le futur (horloge IMAP déréglée) n'est PAS « récente » : pas de blocage sans fin. */
    private const FUTUR_TOLERE_SECONDES = 86400;

    /** Échecs propres à un même message avant sa mise à l'écart (revue humaine). */
    public const MAX_TENTATIVES = 3;

    private const CLASSES_OPPOSITION = [ClasseRetour::Desinscription, ClasseRetour::Hostile];

    private const CLASSES_REBOND = [ClasseRetour::RebondDur, ClasseRetour::RebondMou];

    private readonly FabriqueLecteurs $lecteurs;

    /**
     * @param  ?Closure(MessageBrut, list<string>, bool=): array{classe: ClasseRetour, doute: bool, exact: bool}  $classement  défaut : `Classificateur::juger` (tests : une panne)
     * @param  LecteurBoite|FabriqueLecteurs  $lecteurs  la fabrique rend UN lecteur PAR boîte ; un lecteur seul
     *                                                   (tests, lecteur mémoire) est enveloppé dans une fabrique fixe
     */
    public function __construct(
        LecteurBoite|FabriqueLecteurs $lecteurs,
        private readonly RegistreMessagesEnvoyes $registre,
        private readonly RecepteurRetours $recepteur,
        private readonly ?Alerte $alerte = null,
        private readonly ?Closure $classement = null,
    ) {
        $this->lecteurs = $lecteurs instanceof FabriqueLecteurs ? $lecteurs : new FabriqueLecteurFixe($lecteurs);
    }

    /** Relève courante : uniquement ce qui suit le curseur. */
    public function relever(string $workspaceId, string $boite): BilanReleve
    {
        return WorkspaceContext::run($workspaceId, fn (): BilanReleve => $this->sousVerrou($workspaceId, $boite, function () use ($workspaceId, $boite): BilanReleve {
            $this->domainesEnCache = []; // un seul SELECT par relève et par espace
            $lecteur = $this->lecteurs->fabrique($boite); // un lecteur PAR boîte
            $validite = $lecteur->uidValidity($boite);
            $curseur = DB::table('envoi_curseurs_imap')->where('workspace_id', $workspaceId)->where('boite', $boite)->first();
            $bilan = new BilanReleve;
            $uidApres = 0;
            if ($curseur !== null && (int) $curseur->uid_validity === $validite) {
                $uidApres = (int) $curseur->dernier_uid;
            } elseif ($curseur !== null) {
                $bilan->uidValiditeChangee = true;
            }

            $lot = $lecteur->lire($boite, $uidApres, null, self::LIMITE_LOT);
            $bilan->lotPlein = $lot->suite;
            // Délai de grâce : les messages trop récents (et ceux qui les suivent) sont relus au passage suivant.
            $messages = $lot->messages;
            $curseurCible = $lot->dernierUid;
            $ancienReporte = false;
            $futur = false;
            foreach ($messages as $i => $m) {
                if (self::tropRecent($m->recuLe)) {
                    // Un message plus ancien resté derrière (ordre des UID) attend aussi : la boîte n'est pas lue jusqu'au bout.
                    foreach (array_slice($messages, $i) as $reporte) {
                        $ancienReporte = $ancienReporte || ! self::tropRecent($reporte->recuLe);
                        // Au-delà du délai de grâce, ce n'est plus un petit écart d'horloge : on ne sait pas quand il est arrivé.
                        $futur = $futur || (self::tropRecent($reporte->recuLe) && $reporte->recuLe->getTimestamp() > now()->getTimestamp() + self::DELAI_GRACE_SECONDES);
                    }
                    $messages = array_slice($messages, 0, $i);
                    $curseurCible = max($uidApres, $m->uid - 1);
                    break;
                }
            }
            if ($lot->suite) {
                // Il en reste : à dire AVANT de traiter ce lot, et comme à la fin (`futur`), sinon l'état change deux fois par passage.
                PreuveLecture::noter($workspaceId, PreuveLecture::RELEVE, $boite, false, $futur);
            }
            $premierEchec = $this->traiter($workspaceId, $boite, $validite, $messages, $bilan, false);
            // Le curseur ne dépasse jamais le premier message en échec : il sera relu.
            $this->poserCurseur($workspaceId, $boite, $validite, $premierEchec !== null ? max($uidApres, $premierEchec - 1) : $curseurCible);
            // Un message mis à l'écart ou sans effet compte comme un échec de CE passage ; le suivant, sans lui, prouvera la lecture.
            PreuveLecture::noter($workspaceId, PreuveLecture::RELEVE, $boite, ! $lot->suite && ! $ancienReporte && ! $futur && $premierEchec === null && $bilan->enErreur === 0, $futur);
            if ($premierEchec !== null) {
                throw new ReleveIncomplete($bilan);
            }

            return $bilan;
        }));
    }

    /** Reçu depuis moins de DELAI_GRACE_SECONDES (ou dans un futur proche) : à relire plus tard. */
    private static function tropRecent(DateTimeImmutable $recuLe): bool
    {
        $t = $recuLe->getTimestamp();
        $maintenant = now()->getTimestamp();

        return $t > $maintenant - self::DELAI_GRACE_SECONDES && $t <= $maintenant + self::FUTUR_TOLERE_SECONDES;
    }

    /**
     * Verrou de SESSION par boîte (une relève courante et un rattrapage manuel ne tournent jamais ensemble sur la même
     * boîte). Hors transaction englobante : jamais `pg_advisory_xact_lock`. Libéré dans un `finally`.
     *
     * @template T
     *
     * @param  Closure(): T  $f
     * @return T
     *
     * @throws BoiteOccupee
     */
    private function sousVerrou(string $workspaceId, string $boite, Closure $f): mixed
    {
        $cle = 'envoi:releve:' . $workspaceId . ':' . $boite;
        if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', [$cle])->ok) {
            throw new BoiteOccupee;
        }
        try {
            return $f();
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$cle]);
        }
    }

    /**
     * Rattrapage après panne : on IGNORE le curseur (peut-être plus récent que
     * la base restaurée) et on rejoue la fenêtre de 30 jours qui précède
     * l'heure de la sauvegarde restaurée, jusqu'à maintenant. Les oppositions
     * déjà rattachées sont ré-appliquées (idempotent) même si l'événement
     * existe : un arrêt ne doit jamais manquer. On PAGINE SUR LES UID BRUTS
     * jusqu'à la fin réelle de la boîte : un lot entièrement filtré par la date
     * n'arrête pas la boucle.
     */
    public function rattraper(string $workspaceId, string $boite, DateTimeImmutable $sauvegardeLe): BilanReleve
    {
        return WorkspaceContext::run($workspaceId, fn (): BilanReleve => $this->sousVerrou($workspaceId, $boite, function () use ($workspaceId, $boite, $sauvegardeLe): BilanReleve {
            $lecteur = $this->lecteurs->fabrique($boite);
            $validite = $lecteur->uidValidity($boite);
            $depuis = $sauvegardeLe->modify('-' . self::FENETRE_RATTRAPAGE_JOURS . ' days');
            $bilan = new BilanReleve;
            $apres = 0;
            $echec = false;
            do {
                $lot = $lecteur->lire($boite, $apres, $depuis, self::LIMITE_LOT);
                $echec = $this->traiter($workspaceId, $boite, $validite, $lot->messages, $bilan, true) !== null || $echec;
                $suite = $lot->suite && $lot->dernierUid > $apres; // garde-fou : la boucle avance toujours
                $apres = max($apres, $lot->dernierUid);
            } while ($suite);
            $this->poserCurseur($workspaceId, $boite, $validite, 0);
            if ($echec) {
                throw new ReleveIncomplete($bilan);
            }

            return $bilan;
        }));
    }

    /**
     * @param  list<MessageBrut>  $messages
     * @return ?int UID du premier message en échec de ce lot (null si aucun)
     */
    private function traiter(string $workspaceId, string $boite, int $validite, array $messages, BilanReleve $bilan, bool $rattrapage): ?int
    {
        $premierEchec = null;
        foreach ($messages as $m) {
            $bilan->lus++;
            try {
                try {
                    // Deux STOP qui se croisent : la base annule l'un d'eux en entier. Il est rejoué aussitôt, sans compter comme un échec.
                    $r = VerrousContacts::rejouer(fn (): array => DB::transaction(function () use ($workspaceId, $boite, $validite, $m, $rattrapage): array {
                        $r = $this->appliquer($workspaceId, $boite, $validite, $m, $rattrapage);
                        DB::select('SELECT 1'); // un interblocage avalé en route : la base validerait du vide sans rien dire, le message serait perdu

                        return $r;
                    }), VerrousContacts::STOP_PERDU);
                } catch (RetourInapplicable) {
                    // Isolé PAR MESSAGE : sans effet, à rattacher (revue humaine), la boîte continue.
                    $r = DB::transaction(function () use ($workspaceId, $boite, $validite, $m, $rattrapage): array {
                        $jugement = $this->juger($workspaceId, $m, false);
                        $r = $this->noterSansEffet($workspaceId, $boite, $validite, $m, $jugement);

                        return ['stopPerdu' => $this->sansEnvoi($workspaceId, $m, $jugement, $r['insere'], $rattrapage)] + $r;
                    });
                }
                if ($r['stopPerdu'] ?? false) {
                    $this->alerter($m, $boite, 'Un STOP, une menace ou un message à relire a été reçu sans envoi connu ni adresse d\'expéditeur lisible : il est dans la file « à rattacher », SANS effet. À traiter à la main avant tout nouvel envoi.');
                }
            } catch (Exception $e) {
                // Erreur PROPRE à ce message (le lecteur, lui, a déjà tout livré) : isoler, compter, passer au suivant.
                $empreinte = self::empreinteMessage($m);
                DB::table('envoi_echecs_releve')->insert([
                    'workspace_id' => $workspaceId, 'boite' => $boite, 'empreinte_message' => $empreinte,
                    'motif' => $e::class, 'cree_le' => now(),
                ]);
                $tentatives = DB::table('envoi_echecs_releve')->where('workspace_id', $workspaceId)->where('boite', $boite)->where('empreinte_message', $empreinte)->count();
                Log::warning('Relève IMAP : message en échec', ['boite' => $boite, 'uid' => $m->uid, 'tentative' => $tentatives, 'erreur' => $e::class]);
                if ($tentatives < self::MAX_TENTATIVES) {
                    $bilan->echecs++;
                    $premierEchec ??= $m->uid;

                    continue;
                }
                // Mis à l'écart : « à rattacher », SANS effet, pour revue humaine ; le curseur peut passer.
                Log::error('Relève IMAP : message mis à l\'écart après échecs répétés', ['boite' => $boite, 'uid' => $m->uid, 'erreur' => $e::class]);
                $jugement = $this->juger($workspaceId, $m, false);
                $r = DB::transaction(fn (): array => $this->noterSansEffet($workspaceId, $boite, $validite, $m, $jugement));
                $suspendu = $this->suspendreApresEchec($workspaceId, $m, $jugement['classe']);
                if (! $suspendu || in_array($jugement['classe'], self::CLASSES_OPPOSITION, true)) {
                    $this->alerter($m, $boite, $suspendu ? null : 'Un message a échoué ' . self::MAX_TENTATIVES . ' fois et les relances de son adresse n\'ont pas pu être suspendues : il est dans la file « à rattacher ». À traiter à la main avant tout nouvel envoi.');
                }
            }
            if ($r['enErreur']) {
                $bilan->enErreur++;
            }
            if ($r['insere']) {
                $bilan->nouveaux++;
                $bilan->parClasse[$r['classe']] = ($bilan->parClasse[$r['classe']] ?? 0) + 1;
                $r['rattache'] ? $bilan->rattaches++ : $bilan->aRattacher++;
            } else {
                $bilan->doublons++;
            }
        }

        return $premierEchec;
    }

    /**
     * Un STOP / une plainte que le CRM n'a pas pu appliquer après MAX_TENTATIVES dort dans la file « à rattacher » :
     * il faut qu'un humain le sache (jamais d'adresse ni de contenu dans l'alerte).
     */
    private function alerter(MessageBrut $m, string $boite, ?string $corps = null): void
    {
        try {
            ($this->alerte ?? app(Alerte::class))->envoyer(
                'Relève IMAP : un STOP n\'a pas pu être appliqué',
                $corps ?? 'Une opposition (STOP ou plainte) a échoué ' . self::MAX_TENTATIVES . ' fois côté CRM : elle est dans la file « à rattacher », SANS effet. À traiter à la main avant tout nouvel envoi.',
                'envoi',
                'critique',
                null,
                ['boite' => $boite, 'uid' => $m->uid],
            );
        } catch (Throwable) {
            // une alerte ne casse jamais la relève
        }
    }

    /** @return array{insere: bool, classe: string, rattache: bool, enErreur: bool, stopPerdu?: bool} */
    private function appliquer(string $workspaceId, string $boite, int $validite, MessageBrut $m, bool $rattrapage): array
    {
        if ($m->ecarte !== null) {
            return $this->noterSansEffet($workspaceId, $boite, $validite, $m, null);
        }

        $jugement = $this->juger($workspaceId, $m); // un seul par passage : une panne d'un instant ne change pas d'avis en route
        ['classe' => $classe, 'exact' => $exact, 'panne' => $panne] = $jugement;
        // RÈGLE DE FER : un rapport d'abus ARF ne se rattache QUE par un jeton VERP signé. Le Message-ID qu'il cite
        // peut être forgé ou recopié : sans VERP signé, « à rattacher », JAMAIS d'opposition automatique.
        // Les autres retours : VERP d'abord (preuve la plus forte), puis le Message-ID cité ou répondu.
        $origine = $this->parVerp($workspaceId, $m);
        if ($m->typeArf !== null && ! AnalyseArf::typeConnu($m->typeArf)) {
            // Feedback-Type illisible ou INCONNU : « à rattacher », jamais d'effet deviné. Mais si un VERP SIGNÉ valide
            // prouve que le rapport concerne bien un de nos envois, un humain doit le voir : ALERTE (sans adresse).
            if ($origine !== null) {
                Log::alert('envoi.arf_type_inconnu_verp_valide : plainte non classée portant un VERP signé, revue humaine requise (aucune opposition automatique).', [
                    'workspace_id' => $workspaceId, 'id_injection' => $origine->idInjection, 'type' => substr($m->typeArf, 0, 40),
                ]);
            }
            $origine = null;
        }
        if ($origine === null && $m->typeArf === null) {
            $origine = $this->registre->retrouver($workspaceId, self::identifiantsCandidats($m));
        }
        $expediteur = self::adresseDe($m->expediteur); // null si multiple, accentuée ou mal formée
        if ($origine === null && $expediteur !== null && ($exact || $classe === ClasseRetour::ValidationDemandee) && self::identifiantsCandidats($m) === []) {
            $origine = $this->registre->dernierEnvoiA($workspaceId, $expediteur, $boite); // lien `mailto:` : aucun Message-ID cité
        }

        if ($origine === null && $classe === ClasseRetour::ValidationDemandee) {
            // Aucun envoi reconnu : on ne saurait pas quelles relances retenir. Le message garde son classement d'avant.
            $jugement = $this->juger($workspaceId, $m, false);
            ['classe' => $classe, 'exact' => $exact, 'panne' => $panne] = $jugement;
        }

        $adresseEcrite = $panne ? $origine?->adresse : null;
        if ($panne) {
            $origine = null; // non classé : aucun effet de classe, une personne lit ; les relances de l'adresse écrite sont suspendues aussi
        }

        if ($origine !== null && in_array($classe, self::CLASSES_REBOND, true)) {
            // Un rebond dont le Final-Recipient n'est pas l'adresse à laquelle on a écrit (alias, redirection),
            // ou SANS Final-Recipient (un rebond dur ne prouve alors rien sur cette adresse), est douteux : revue humaine.
            $destinataire = $m->destinataireDsn === null ? null : mb_strtolower(trim($m->destinataireDsn));
            if ($destinataire === null ? $classe === ClasseRetour::RebondDur : $destinataire !== mb_strtolower(trim($origine->adresse))) {
                $origine = null;
            }
        }

        if ($origine !== null && $m->typeArf !== null && $m->destinataireArf !== null
            && mb_strtolower(trim($m->destinataireArf)) !== mb_strtolower(trim($origine->adresse))) {
            $origine = null; // rapport d'abus sur une autre adresse que celle écrite : revue humaine
        }

        $insere = $this->inserer($workspaceId, $boite, $validite, $m, $classe, $origine, $expediteur ?? $m->expediteur);
        if ($origine === null) {
            $this->garderTexte($workspaceId, $m, $classe, $expediteur ?? $m->expediteur);
        }

        // Effet : seulement si rattaché. Nouveau, ou opposition rejouée en rattrapage.
        $opposition = in_array($classe, self::CLASSES_OPPOSITION, true);
        $rejouer = ! $insere && $rattrapage && $opposition;
        // Un ARF « not-spam » / « auth-failure » est mémorisé mais NON transmis : ce n'est ni une plainte ni une auto-réponse.
        $sansEffetArf = $m->typeArf !== null && ! in_array($m->typeArf, AnalyseArf::TYPES_PLAINTE, true);
        if ($origine !== null && ! $sansEffetArf && ($insere || $rejouer)) {
            $this->recepteur->recevoir($workspaceId, new RetourDetecte(
                $classe,
                $origine->idInjection,
                $origine->adresse,
                $opposition && $m->typeArf === null && $expediteur !== null && mb_strtolower($expediteur) !== mb_strtolower(trim($origine->adresse)) ? $expediteur : null,
                self::empreinteMessage($m), // clé STABLE (ni UID, ni UIDVALIDITY) : un retour n'est compté qu'une fois
                $m->sujet,
                $m->corps,
                $m->statutDsn,
                $m->typeArf === null ? $expediteur : null,
                $classe === ClasseRetour::ValidationDemandee ? DemandeValidation::reconnaitre($m) : null,
            ));
        }

        $stopPerdu = $origine === null && $this->sansEnvoi($workspaceId, $m, $jugement, $insere, $rattrapage, $adresseEcrite);

        return ['insere' => $insere, 'classe' => $classe->value, 'rattache' => $origine !== null, 'enErreur' => false, 'stopPerdu' => $stopPerdu];
    }

    /**
     * Réponse sans envoi connu : une demande EXACTE d'arrêt met à l'écart l'adresse de l'expéditeur ; tout autre STOP, une menace, un doute ou une
     * panne du classement suspend ses relances. Rien d'autre n'a d'effet (ni rapport ARF ou de remise). L'expéditeur n'est pas prouvé : au
     * pire, on n'écrit plus à quelqu'un.
     *
     * @param  array{classe: ClasseRetour, doute: bool, exact: bool, panne: bool}  $jugement
     * @return bool vrai si un tel message, nouveau, n'a pu viser aucune adresse : une personne doit le savoir
     */
    private function sansEnvoi(string $workspaceId, MessageBrut $m, array $jugement, bool $insere, bool $rattrapage, ?string $adresseEcrite = null): bool
    {
        if ($m->ecarte !== null || $m->typeArf !== null || $m->statutDsn !== null || (! $insere && ! $rattrapage)) {
            return false;
        }
        ['classe' => $classe, 'doute' => $doute, 'exact' => $exact] = $jugement;
        if (! $doute && ! in_array($classe, self::CLASSES_OPPOSITION, true)) {
            return false;
        }
        $adresses = array_unique(array_filter([self::adresseDe($m->expediteur), $adresseEcrite]));
        if ($this->recepteur instanceof RecepteurSansEnvoi) {
            foreach ($adresses as $adresse) {
                $this->recepteur->recevoirSansEnvoi($workspaceId, $adresse, $exact);
            }
        }

        return $adresses === [] && $insere;
    }

    /**
     * Message mis à l'écart : les relances de l'expéditeur et de l'adresse écrite sont suspendues, sans opposer. Un échec ici n'arrête pas la relève.
     *
     * @return bool faux si rien n'a pu être suspendu alors qu'il le fallait : une personne doit le savoir
     */
    private function suspendreApresEchec(string $workspaceId, MessageBrut $m, ClasseRetour $classe): bool
    {
        $recepteur = $this->recepteur;
        if (! $recepteur instanceof RecepteurSansEnvoi || $m->typeArf !== null || $m->statutDsn !== null || $classe === ClasseRetour::AutoReponse) {
            return true;
        }
        try {
            $origine = $this->parVerp($workspaceId, $m) ?? $this->registre->retrouver($workspaceId, self::identifiantsCandidats($m));
            $adresses = array_unique(array_filter([self::adresseDe($m->expediteur), $origine?->adresse]));
            foreach ($adresses as $adresse) {
                DB::transaction(function () use ($recepteur, $workspaceId, $adresse): void {
                    $recepteur->recevoirSansEnvoi($workspaceId, $adresse, false);
                });
            }

            return $adresses !== [];
        } catch (Throwable $e) {
            Log::error('Relève IMAP : relances non suspendues après une mise à l\'écart', ['uid' => $m->uid, 'erreur' => $e::class]);

            return false;
        }
    }

    /**
     * Le classement, ISOLÉ : une panne quelconque donne « réponse humaine » avec doute, jamais un message qui bloque la boîte.
     *
     * @param  bool  $validation  faux : message sans envoi reconnu ou mis à l'écart, une demande de validation y serait perdue de vue
     * @return array{classe: ClasseRetour, doute: bool, exact: bool, panne: bool}
     */
    private function juger(string $workspaceId, MessageBrut $m, bool $validation = true): array
    {
        $domaines = $this->domainesDEnvoi($workspaceId);
        try {
            return ($this->classement ?? Classificateur::juger(...))($m, $domaines, $validation) + ['panne' => false];
        } catch (Throwable $e) {
            Log::error('Relève IMAP : classement en panne, message à relire', ['uid' => $m->uid, 'erreur' => $e::class]);

            return ['classe' => ClasseRetour::ReponseHumaine, 'doute' => true, 'exact' => false, 'panne' => true];
        }
    }

    /** @var array<string, list<string>> */
    private array $domainesEnCache = [];

    /** @return list<string> */
    private function domainesDEnvoi(string $workspaceId): array
    {
        return $this->domainesEnCache[$workspaceId] ??= array_values(DB::table('envoi_domaines')->where('workspace_id', $workspaceId)->pluck('nom')->map(fn ($n): string => (string) $n)->all());
    }

    /**
     * Événement « à rattacher » SANS aucun effet (message écarté, illisible ou arrêt inapplicable).
     *
     * @param  ?array{classe: ClasseRetour, doute: bool, exact: bool, panne: bool}  $jugement  null : message écarté, non lu
     * @return array{insere: bool, classe: string, rattache: bool, enErreur: bool}
     */
    private function noterSansEffet(string $workspaceId, string $boite, int $validite, MessageBrut $m, ?array $jugement): array
    {
        $classe = $jugement['classe'] ?? ClasseRetour::ReponseHumaine;
        $insere = $this->inserer($workspaceId, $boite, $validite, $m, $classe, null, self::adresseDe($m->expediteur) ?? $m->expediteur);
        $m->ecarte === null && $this->garderTexte($workspaceId, $m, $classe, self::adresseDe($m->expediteur) ?? $m->expediteur);

        return ['insere' => $insere, 'classe' => $classe->value, 'rattache' => false, 'enErreur' => true];
    }

    /** R12 : texte chiffré d'une réponse SANS origine (les rattachées passent par le maillon de la chaîne). Jamais bloquant pour la relève. */
    private function garderTexte(string $workspaceId, MessageBrut $m, ClasseRetour $classe, string $expediteur): void
    {
        try {
            app(StockerReponse::class)->enregistrer($workspaceId, self::empreinteMessage($m), $m->sujet, $m->corps, $expediteur, $classe->value);
        } catch (Throwable $e) {
            Log::warning('envoi.reponse_non_stockee : le texte de la réponse n\'a pas été gardé (rejouable).', ['workspace_id' => $workspaceId]);
        }
    }

    private function inserer(string $workspaceId, string $boite, int $validite, MessageBrut $m, ClasseRetour $classe, ?MessageOrigine $origine, string $expediteur): bool
    {
        return DB::table('envoi_evenements')->insertOrIgnore([
            'workspace_id' => $workspaceId,
            'boite' => $boite,
            'uid_validity' => $validite,
            'uid' => $m->uid,
            'empreinte_message' => self::empreinteMessage($m),
            'classe' => $classe->value,
            'statut' => $origine !== null ? 'rattache' : 'a_rattacher',
            'id_injection' => $origine?->idInjection,
            'empreinte_expediteur' => ListeSuppression::empreinte($expediteur),
            'empreinte_destinataire' => $origine !== null ? ListeSuppression::empreinte($origine->adresse) : null,
            'code_dsn' => $m->statutDsn,
            'recu_le' => $m->recuLe->format('c'),
            'cree_le' => now(),
        ]) > 0;
    }

    /** Le curseur ne recule jamais pour une même UIDVALIDITY ; il repart de $uid si elle change. */
    private function poserCurseur(string $workspaceId, string $boite, int $validite, int $uid): void
    {
        $existant = DB::table('envoi_curseurs_imap')->where('workspace_id', $workspaceId)->where('boite', $boite)->first();
        if ($existant === null) {
            DB::table('envoi_curseurs_imap')->insert([
                'workspace_id' => $workspaceId, 'boite' => $boite, 'uid_validity' => $validite,
                'dernier_uid' => $uid, 'maj_le' => now(),
            ]);

            return;
        }
        $nouveau = (int) $existant->uid_validity === $validite ? max((int) $existant->dernier_uid, $uid) : $uid;
        DB::table('envoi_curseurs_imap')->where('id', $existant->id)->update([
            'uid_validity' => $validite, 'dernier_uid' => $nouveau, 'maj_le' => now(),
        ]);
    }

    /** Origine d'après un VERP `rb-<jeton>@bounce.<domaine>` signé, parmi les adresses du message. */
    private function parVerp(string $workspaceId, MessageBrut $m): ?MessageOrigine
    {
        foreach ($m->adressesLocales as $adresse) {
            $id = Verp::idInjectionDepuis($adresse);
            $origine = $id === null ? null : $this->registre->retrouverParInjection($workspaceId, $id);
            if ($origine !== null) {
                return $origine;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function identifiantsCandidats(MessageBrut $m): array
    {
        $ids = [$m->inReplyTo, ...array_reverse($m->references), $m->messageIdDsn];
        $propres = [];
        foreach ($ids as $id) {
            $id = trim((string) $id, " \t\r\n<>");
            if ($id !== '') {
                $propres[$id] = true;
            }
        }

        return array_map('strval', array_keys($propres));
    }

    /**
     * Empreinte STABLE d'un message, indépendante des UID et d'UIDVALIDITY :
     *  1. son Message-ID ; 2. à défaut, le HASH DE SON CONTENU (message lu ou écarté) ;
     *  3. à défaut (lecteur sans contenu), expéditeur + INTERNALDATE + objet.
     */
    private static function empreinteMessage(MessageBrut $m): string
    {
        $id = trim((string) $m->messageId, " \t\r\n<>");
        if ($id !== '') {
            return hash('sha256', 'mid:' . $id);
        }
        if ($m->empreinteContenu !== null) {
            return hash('sha256', 'contenu:' . $m->empreinteContenu);
        }

        return hash('sha256', 'syn:' . mb_strtolower(trim($m->expediteur)) . '|' . $m->recuLe->format('c') . '|' . trim($m->sujet));
    }

    /**
     * Adresse de l'expéditeur, ou null si le champ est multiple, mal formé ou
     * non ASCII (non traitable sans risque) : jamais d'exception ici.
     */
    private static function adresseDe(string $expediteur): ?string
    {
        $expediteur = trim($expediteur);
        try {
            $chevrons = Pcre::tousLesGroupes1('/<([^<>]*)>/', $expediteur);
            if (count($chevrons) > 1) {
                return null;
            }
            if (count($chevrons) === 1) {
                $candidate = trim($chevrons[0]);
            } elseif (Pcre::correspond('/[\s,;]/', $expediteur)) {
                return null;
            } else {
                $candidate = $expediteur;
            }
        } catch (EchecAnalyse) {
            return null; // non traitable sans risque : jamais d'effet deviné
        }

        return filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false ? $candidate : null;
    }
}
