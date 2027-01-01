<?php

namespace App\Envoi\FeuVert;

use App\Console\Commands\EnvoiTemoinsReleve;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Desinscription\ArretParEntreprise;
use App\Envoi\Desinscription\ArretParEntrepriseAbsent;
use App\Envoi\Desinscription\JetonDesinscription;
use App\Envoi\Desinscription\RetraitEnvoisEnFile;
use App\Envoi\Desinscription\RetraitEnvoisEnFileAbsent;
use App\Envoi\JourEnvoi;
use App\Envoi\Sante\DepotSante;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\HotesTemoins;
use App\Envoi\Temoins\MesureFamilles;
use App\Envoi\Temoins\ReleveTemoins;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feu vert : liste CALCULÉE (L8-F04). Lecture seule : elle ne signe jamais, n'écrit jamais `envoi_drapeaux`,
 * ne change aucun réglage. Points automatiques = lus dans le système ; points manuels = jamais automatiques,
 * « fait » seulement si une preuve a été déposée ET que le point n'attend pas le vrai serveur
 * (un point qui l'attend reste non fait et bloquant, sa preuve restant affichée).
 *
 * Catalogue versionné unique CatalogueManuels : `auto.*` (calculés) et `manuel.*` (spécification 26 § 8, 18 points).
 */
class ListeFeuVert
{
    public const PREMIER = CatalogueManuels::PREMIER;

    /** Point qui décrit le drapeau d'exploitation : ne bloque jamais « accorde », absent de l'empreinte (D12). */
    public const POINT_EXPLOITATION = 'auto.reel_actif_faux';

    /** EM-14 : une personne y déclare que les clés DKIM sont publiées ET en service ; le CRM ne peut pas le voir lui-même. */
    public const POINT_DKIM_POSEE = 'manuel.dkim_secours_publie';

    /** EM-14, journal des commandes : tentative notée avant l'appel au serveur ; la même, notée de nouveau, quand il l'a refusée. */
    public const DKIM_DEMANDEE = 'dkim_demandee';

    public const DKIM_REFUSEE = 'dkim_refusee';

    /** X5-C : âge maximal des contrôles DNS et listes pour accorder (15 minutes). */
    public const BATTERIE_FRAICHEUR_SECONDES = 900;

    /**
     * Points exigés pour ACCORDER seulement : ils décrivent le moment de l'accord et redeviennent rouges d'eux-mêmes ensuite (sortie des
     * témoins, 15 minutes, saisie quotidienne des six témoins). Pour CONTINUER, {@see self::conditionsPropresAContinuer()} les remplace.
     * Liste d'EXCLUSION, volontairement : tout point ajouté au catalogue vaut d'office pour accorder ET pour continuer.
     */
    public const POUR_ACCORDER_SEULEMENT = ['auto.mode_temoins_vrai', 'auto.signature_absente', 'auto.temoins_3_jours', 'auto.batterie_fraiche'];

    /**
     * Points que seuls des messages reçus par les témoins peuvent prouver : trois journées, arrivée en boîte, bouton et POST d'une vraie
     * messagerie, rapports DMARC ; textes et délais des rebonds (aucun rebond sans message parti) ; homme mort et « Tout arrêter » en production
     * (le CRM n'interroge le vrai serveur que lorsque les conditions de l'essai sont vertes). Ils n'empêchent pas l'essai aux témoins ; ils
     * bloquent toujours le feu vert, donc tout envoi à de vraies personnes. Liste d'EXCLUSION, volontairement courte : tout point ajouté au
     * catalogue bloque d'office l'essai.
     */
    public const PROUVES_PAR_LES_TEMOINS = [
        'auto.temoins_3_jours', 'manuel.arrivee_boite', 'manuel.bouton_desabonner', 'manuel.rapports_dmarc',
        'manuel.textes_rebonds', 'manuel.delais_rebonds', 'manuel.homme_mort',
    ];

    /** Continuer : âge maximal du contrôle DNS, planifié une fois par jour (24 h, + 1 h au passage à l'heure d'hiver, + 1 h de marge). */
    public const CONTINUER_DNS_SECONDES = 93600;

    /** Continuer : âge maximal du contrôle des listes. Contrôle chaque minute, mais un état inchangé n'est réécrit qu'une fois par heure. */
    public const CONTINUER_LISTES_SECONDES = 4500;

    /** Un essai à blanc réussi vaut une semaine. */
    public const ESSAI_A_BLANC_JOURS = 7;

    /** Espace neuf : fermé comme en mode témoins ({@see DepotSocleDb::modeTemoins()}), mais le point reste rouge tant qu'une personne ne l'a pas confirmé. */
    private const DRAPEAUX_ABSENTS = 'Espace neuf, aucun réglage enregistré : mode témoins par défaut, rien ne part vers un vrai destinataire. Le confirmer sur le serveur, en allumant le mode témoins.';

    /** Noms affichés des fournisseurs témoins : les codes restent dans les données. */
    private const NOMS_FOURNISSEURS = [
        'gmail' => 'Gmail', 'google_workspace' => 'Google Workspace', 'outlook_com' => 'Outlook.com',
        'microsoft_365' => 'Microsoft 365', 'yahoo' => 'Yahoo', 'orange' => 'Orange',
    ];

    /** Un contrôle daté du futur au-delà de cette tolérance est un état inconnu. */
    private const TOLERANCE_FUTUR_SECONDES = 300;

    public function __construct(
        private readonly DepotPreuves $preuves,
        private readonly DepotSante $sante,
        private readonly DepotAttestationServeurReel $attestations = new DepotAttestationServeurReel,
    ) {}

    /** @return list<PointFeuVert> */
    public function points(string $ws): array
    {
        $d = WorkspaceContext::run($ws, fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->first());
        $auto = static fn (string $code, bool $fait, string $ok, string $ko): PointFeuVert => self::pointAuto($code, $fait, $fait ? $ok : $ko);

        $dns = $this->sante->controlesDns($ws);
        $listes = $this->sante->controlesListes($ws);
        // Un domaine en défaut n'arrête que lui : dès qu'un domaine est bon, ces points se lisent sur les domaines bons ({@see JugementDomaines}).
        // Aucun domaine bon : tous les domaines en service doivent l'être, un seul défaut rougit le point. Une IP, elle, sert tout l'espace.
        $jugement = $this->jugement();
        $bons = $jugement->bons($ws);
        $enService = self::saufEcart($jugement->aLEcart($ws));
        $dns = array_filter($dns, static fn (array $c): bool => $enService($c['domaine']));
        $listes = array_filter($listes, static fn (array $c): bool => $c['type'] !== 'domaine' || ($bons === [] ? $enService($c['ressource']) : in_array($c['ressource'], $bons, true)));
        $dnsOk = $bons !== [] || ($dns !== [] && array_filter($dns, static fn (array $c): bool => ! $c['pret'] || $c['pause']) === []);
        $listesOk = $listes !== [] && array_filter($listes, static fn (array $c): bool => $c['statut'] !== 'non_liste' || $c['pause']) === [];
        $arretes = $bons === [] ? 0 : count(array_filter($jugement->defauts($ws)));
        $suite = $arretes === 0 ? '' : " {$arretes} domaine(s) en défaut ou à l’écart, arrêté(s) seul(s) : voir Santé des envois.";

        $dkim = $this->clesDkim($ws);
        $points = [
            $auto('auto.reel_actif_faux', config('envoi.reel_actif') === false, 'Le réglage d’envoi réel est éteint.', 'L’envoi réel est actif.'),
            $auto('auto.mode_temoins_vrai', $d !== null && (bool) $d->mode_temoins, 'Le mode témoins est actif.', $d === null ? self::DRAPEAUX_ABSENTS : 'Mode témoins inactif.'),
            $auto('auto.signature_absente', $d !== null && $d->feu_vert_signature === null, 'Aucune signature posée.', $d === null ? self::DRAPEAUX_ABSENTS : 'Une signature existe déjà.'),
            $this->temoins($ws),
            $this->troisJours($ws),
            // X5 : signaux STRUCTURELS en lecture seule (aucune exécution réelle ne peut servir de preuve avant l'ouverture).
            $this->freinTemoinsBranche($ws),
            $this->freinReponsesBaisse($ws),
            $this->separation($ws, $bons),
            $auto('auto.arret_entreprise', ! self::estAbsent(app(ArretParEntreprise::class), ArretParEntrepriseAbsent::class), 'Implémentation réelle liée.', 'Implémentation « absente » liée.'),
            $auto('auto.retrait_file', ! self::estAbsent(app(RetraitEnvoisEnFile::class), RetraitEnvoisEnFileAbsent::class), 'Implémentation réelle liée.', 'Implémentation « absente » liée.'),
            // Mêmes règles que la vraie garde (JetonDesinscription) : jamais une copie.
            $auto('auto.cle_desinscription', JetonDesinscription::cleConfigureeValide(), 'Clé posée, longueur suffisante.', 'Clé absente ou trop courte.'),
            $auto('auto.hotes_desinscription', JetonDesinscription::hotesConfiguresValides(), 'Hôte (app ou api) et deux adresses valides posés.', 'Hôte inconnu, ou adresse app/api absente ou invalide.'),
            $auto('auto.releve_imap', config('envoi.releve_actif', false) === true, 'Interrupteur de relève actif.', 'Interrupteur de relève éteint ou absent.'),
            $auto('auto.domaines_prets', $dnsOk, $arretes === 0 ? 'Tous les domaines contrôlés sont prêts.' : count($bons) . ' domaine(s) prêt(s).' . $suite, 'Aucun domaine prêt : aucun contrôle, ou un domaine pas prêt / en pause.'),
            $auto('auto.listes_noires', $listesOk, 'Aucune ressource listée.' . $suite, 'Aucun contrôle, ou une ressource listée / non fiable / en pause.'),
            $auto('auto.supervision_k15', config('envoi.sante.actif') === true, 'Supervision active.', 'Supervision éteinte.'),
            $this->essaiABlancRecent($ws, $dkim),
            $this->buteeEnBase(),
            $this->adaptateursDomaines($ws, $bons),
            $this->batterieFraiche($ws, $bons),
        ];

        $preuves = $this->preuves->dernieres($ws);
        // X5-A : attestation humaine « serveur réel ». Toute erreur de lecture remonte (échec fermé : jamais « fait » par défaut).
        $attestee = $this->attestations->active($ws);
        $apres = $attestee ? array_flip($this->attestations->codesProuvesApres($ws)) : [];
        foreach (CatalogueManuels::codesManuels() as $code) {
            $p = $preuves[$code] ?? null;
            $depose = $p !== null && $p['fait'];
            $c = CatalogueManuels::POINTS[$code];
            // Aucun signal « K17 fait » n'existe encore dans le code : par prudence, un point qui exige le vrai serveur attend toujours.
            // Règle : `fait` = (`etat` == « fait »). Un point qui attend le vrai serveur n'est PAS fait (donc bloquant),
            // même avec une preuve déposée, qui reste affichée.
            $attend = $c['serveur_reel'] && ! $attestee;
            // Avec attestation active, un point « serveur réel » n'est fait que si sa preuve est postérieure à l'attestation.
            $fait = $c['serveur_reel'] && $attestee ? isset($apres[$code]) : $depose;
            $revalider = $c['serveur_reel'] && $attestee && $depose && ! $fait;
            // EM-14 : la mise en service déclarée ne vaut que pour les clés DKIM reçues avant elle.
            $anterieure = $code === self::POINT_DKIM_POSEE && $fait && $dkim['cle'] !== null && $dkim['posee'] === null;
            $fait = $fait && ! $anterieure;
            $etat = $attend ? PointFeuVert::ETAT_ATTEND_SERVEUR : ($fait ? PointFeuVert::ETAT_FAIT : PointFeuVert::ETAT_A_FAIRE);
            $points[] = new PointFeuVert(
                $code,
                $c['libelle'],
                false,
                $etat === PointFeuVert::ETAT_FAIT,
                match (true) {
                    $anterieure => 'Preuve antérieure à la dernière demande de clé DKIM : à revalider.',
                    $revalider => 'Preuve antérieure à l’attestation : à revalider.',
                    default => self::detailManuel($attend, $depose),
                },
                $c['source'],
                $c['groupe'],
                $etat,
                $depose ? $p['preuve'] : null,
                $depose ? $p['par'] : null,
                $depose ? $p['le'] : null,
            );
        }

        return $points;
    }

    private function jugement(): JugementDomaines
    {
        return new JugementDomaines($this->sante);
    }

    /**
     * Ce qui arrête CE domaine, lui seul ; vide : rien. Un domaine inconnu de l'espace est arrêté.
     *
     * @return list<string>
     */
    public function motifsDuDomaine(string $ws, string $domaine): array
    {
        return $this->jugement()->defauts($ws)[$domaine] ?? ['domaine_inconnu'];
    }

    /**
     * @param  list<string>  $ecart
     * @return \Closure(string): bool vrai : le domaine n'est pas mis à l'écart
     */
    private static function saufEcart(array $ecart): \Closure
    {
        return static fn (string $domaine): bool => ! in_array(mb_strtolower($domaine), $ecart, true);
    }

    /** « Vrai serveur » seulement si le point attend le serveur réel (dépend de `$attend`). */
    private static function detailManuel(bool $attend, bool $fait): string
    {
        if ($attend) {
            return $fait ? 'Preuve déposée, à revalider avec le vrai serveur.' : 'Vérifiable seulement avec le vrai serveur.';
        }

        return $fait ? 'Preuve déposée.' : 'Preuve humaine à déposer.';
    }

    /**
     * Verrous en LECTURE SEULE (contrat VerrousFeuVert) : aucune écriture, aucune valeur secrète.
     *
     * @return array{envoi_reel_actif: bool, mode_temoins: bool, signature_presente: bool, signature_date: ?string, fournisseurs_temoins_couverts: int, fournisseurs_temoins_requis: int}
     */
    public function verrous(string $ws): array
    {
        $d = WorkspaceContext::run($ws, fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->first());
        $requis = DepotSocleDb::FOURNISSEURS_TEMOINS;
        $presents = Schema::hasColumn('envoi_temoins', 'fournisseur')
            ? WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins')->where('workspace_id', $ws)->distinct()->pluck('fournisseur')->all())
            : [];

        return [
            'envoi_reel_actif' => config('envoi.reel_actif') !== false,
            'mode_temoins' => $d === null || (bool) $d->mode_temoins, // comme la passerelle : sans ligne, le mode témoins est allumé
            'signature_presente' => $d !== null && $d->feu_vert_signature !== null,
            'signature_date' => $d !== null && $d->feu_vert_date !== null ? substr((string) $d->feu_vert_date, 0, 10) : null,
            'fournisseurs_temoins_couverts' => count(array_intersect($requis, array_map('strval', $presents))),
            'fournisseurs_temoins_requis' => count($requis),
        ];
    }

    /**
     * Dernière décision de feu vert de l'espace (la plus grande `id` fait foi), ou null.
     *
     * @return array{id: int, decision: string, motif: string, le: string}|null
     */
    public function derniereDecision(string $ws): ?array
    {
        $l = WorkspaceContext::run($ws, fn () => DB::selectOne('SELECT id, decision, motif, cree_le FROM envoi_feu_vert_decisions WHERE workspace_id = ? ORDER BY id DESC LIMIT 1', [$ws]));

        return $l === null ? null : ['id' => (int) $l->id, 'decision' => (string) $l->decision, 'motif' => (string) $l->motif, 'le' => CarbonImmutable::parse((string) $l->cree_le)->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * CONTINUER à envoyer (chef d'orchestre et aiguilleur, à chaque cycle et à chaque message) : codes des motifs d'arrêt, vide = on continue.
     * Distinct d'ACCORDER ({@see DecisionFeuVert}, inchangé). Une lecture impossible lève : l'appelant n'envoie pas.
     *
     * @return list<string>
     */
    public function motifsDeNePasContinuer(string $ws): array
    {
        $decision = $this->derniereDecision($ws);
        if ($decision === null || $decision['decision'] !== 'accorde') {
            return ['feu_vert_non_accorde'];
        }
        $motifs = [...$this->conditionsPropresAContinuer($ws, $decision['id']), ...($this->accordAvantLaCleDkim($ws, $decision['id']) ? ['feu_vert_anterieur_a_la_cle_dkim'] : [])];
        foreach ($this->points($ws) as $p) {
            if ($p->bloquant && $p->code !== self::POINT_EXPLOITATION && ! in_array($p->code, self::POUR_ACCORDER_SEULEMENT, true)) {
                $motifs[] = $p->code;
            }
        }

        return $motifs;
    }

    /**
     * ÉCRIRE AUX TÉMOINS avant le feu vert : codes des motifs de refus, vide = permis. Mode témoins confirmé en base (`auto.mode_temoins_vrai`),
     * aucun arrêt général, et tous les points verts sauf {@see self::PROUVES_PAR_LES_TEMOINS} et l'interrupteur d'exploitation. La décision de feu
     * vert n'est pas lue. Une lecture impossible lève : l'appelant n'envoie pas.
     *
     * @return list<string>
     */
    public function motifsDeNePasEcrireAuxTemoins(string $ws): array
    {
        $arret = WorkspaceContext::run($ws, fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->value('tout_arreter'));
        $motifs = (bool) $arret ? ['arret_general'] : [];
        foreach ($this->points($ws) as $p) {
            if ($p->bloquant && $p->code !== self::POINT_EXPLOITATION && ! in_array($p->code, self::PROUVES_PAR_LES_TEMOINS, true)) {
                $motifs[] = $p->code;
            }
        }

        return $motifs;
    }

    /**
     * ENVOYER L'ESSAI AUX TÉMOINS, avant comme après l'ouverture : codes des motifs de refus, vide = permis. Mode témoins allumé (ou drapeaux
     * absents) : {@see self::motifsDeNePasEcrireAuxTemoins}. Mode éteint : {@see self::motifsDeNePasContinuer} en entier, sans aucune exception.
     * Une lecture impossible lève : l'appelant n'envoie pas.
     *
     * @return list<string>
     */
    public function motifsDeNePasEssayer(string $ws): array
    {
        $mode = WorkspaceContext::run($ws, fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->value('mode_temoins'));

        return $mode === null || (bool) $mode ? $this->motifsDeNePasEcrireAuxTemoins($ws) : $this->motifsDeNePasContinuer($ws);
    }

    /**
     * SORTIR du mode témoins (`envoi:temoins-off`, sous le verrou des décisions) : codes des motifs de refus, vide = sortie permise.
     * L'accord peut dater : les points des témoins (tout le groupe « temoins » du catalogue) doivent être ENCORE verts. Un feu vert déjà
     * en vigueur lors du dernier retour aux témoins ne vaut plus : en accorder un nouveau revérifie toutes les conditions.
     *
     * @return list<string>
     */
    public function motifsDeNePasSortirDesTemoins(string $ws): array
    {
        $decision = $this->derniereDecision($ws);
        if ($decision === null || $decision['decision'] !== 'accorde') {
            return ['feu_vert_non_accorde'];
        }
        $retour = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'temoins_on')->orderByDesc('id')->value('details'));
        $motifs = $retour !== null && (json_decode((string) $retour, true)['decision'] ?? null) === $decision['id'] ? ['feu_vert_anterieur_au_retour'] : [];
        foreach ($this->points($ws) as $p) {
            if ($p->groupe === 'temoins' && $p->bloquant) {
                $motifs[] = $p->code;
            }
        }

        return $motifs;
    }

    /**
     * Aucun arrêt général ; témoins encore actifs, ou éteints par la commande locale SOUS la décision en vigueur (journal `temoins_off`) ;
     * chaque IP déclarée de l'espace a un contrôle de listes assez récent ; de même chaque domaine en service, si aucun n'est bon (l'âge des
     * contrôles fait partie du jugement d'un domaine bon).
     *
     * @return list<string>
     */
    protected function conditionsPropresAContinuer(string $ws, int $decision): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $decision): array {
            $d = DB::table('envoi_drapeaux')->where('workspace_id', $ws)->first();
            if ($d === null) {
                return ['drapeaux_absents'];
            }
            $motifs = (bool) $d->tout_arreter ? ['arret_general'] : [];
            if (! (bool) $d->mode_temoins) {
                $details = json_decode((string) DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'temoins_off')->orderByDesc('id')->value('details'), true);
                if (! is_array($details) || ($details['decision'] ?? null) !== $decision) {
                    $motifs[] = 'temoins_eteints_sans_feu_vert';
                }
            }
            $jugement = $this->jugement();
            $domaines = $jugement->bons($ws) ?: array_values(array_filter(
                DB::table('envoi_domaines')->where('workspace_id', $ws)->pluck('nom')->map(fn ($n): string => (string) $n)->all(),
                self::saufEcart($jugement->aLEcart($ws)),
            ));
            $dns = [];
            foreach ($this->sante->controlesDns($ws) as $c) {
                $dns[$c['domaine']] = $c['controle_le'];
            }
            if (! self::tousRecents($domaines, $dns, self::CONTINUER_DNS_SECONDES)) {
                $motifs[] = 'controles_dns_anciens';
            }
            $listes = [];
            foreach (DB::select('SELECT DISTINCT ON (type, ressource) type, ressource, controle_le FROM envoi_controles_listes WHERE workspace_id = ? ORDER BY type, ressource, id DESC', [$ws]) as $l) {
                $listes[$l->type . ':' . $l->ressource] = (string) $l->controle_le;
            }
            $attendues = array_map(static fn (string $n): string => 'domaine:' . $n, $domaines);
            foreach ((array) config('envoi.listes_noires.ips', []) as $entree) {
                [$ip, $espace] = array_pad(explode('@', (string) $entree, 2), 2, '');
                if (strcasecmp(trim($espace), $ws) === 0 && trim($ip) !== '') {
                    $attendues[] = 'ip:' . trim($ip);
                }
            }
            if (! self::tousRecents($attendues, $listes, self::CONTINUER_LISTES_SECONDES)) {
                $motifs[] = 'controles_listes_anciens';
            }

            return $motifs;
        });
    }

    /**
     * Au moins une ressource attendue, et chacune a un dernier contrôle ni trop vieux ni daté du futur. Horloge de PHP : c'est elle qui date les contrôles.
     *
     * @param  array<int, string>  $attendues
     * @param  array<string, string>  $controles  ressource => date du dernier contrôle
     */
    private static function tousRecents(array $attendues, array $controles, int $maxSecondes): bool
    {
        foreach ($attendues as $r) {
            if (! isset($controles[$r]) || ! self::recent($controles[$r], $maxSecondes)) {
                return false;
            }
        }

        return $attendues !== [];
    }

    /** Ni trop vieux, ni daté du futur. */
    public static function recent(string $date, int $maxSecondes): bool
    {
        $age = CarbonImmutable::now()->getTimestamp() - CarbonImmutable::parse($date)->getTimestamp();

        return $age <= $maxSecondes && $age >= -self::TOLERANCE_FUTUR_SECONDES;
    }

    /**
     * Empreinte de l'état exact affiché (D12) : points (code, fait, état, date de la preuve) + identifiant de la dernière décision (ou « aucune »).
     * Sans `auto.reel_actif_faux` (drapeau d'exploitation que le feu vert ne touche jamais) et sans aucun horodatage de calcul.
     *
     * @param  list<PointFeuVert>  $points
     */
    public function empreinte(string $ws, array $points): string
    {
        $lignes = [];
        foreach ($points as $p) {
            if ($p->code !== self::POINT_EXPLOITATION) {
                $lignes[] = $p->code . '|' . ($p->fait ? '1' : '0') . '|' . $p->etat . '|' . ($p->preuveLe ?? '');
            }
        }
        sort($lignes);

        return hash('sha256', implode("\n", $lignes) . "\ndecision=" . ($this->derniereDecision($ws)['id'] ?? 'aucune'));
    }

    /**
     * X5 : le frein « réponses en baisse » est évalué pour de bon. Vrai SEULEMENT si (a) `envoi:evaluer-freins` est planifiée au plus
     * toutes les 5 minutes, sans condition qui l'éteigne, ET (b) l'espace a un battement `evaluation_freins` d'aujourd'hui ou d'hier
     * (Paris), journalisé par la commande après une évaluation sans exception. Lecture seule : le feu vert reste une décision humaine.
     */
    private function freinReponsesBaisse(string $ws): PointFeuVert
    {
        $code = 'auto.frein_reponses_baisse';
        if (! $this->planifieeSansExtinction('envoi:evaluer-freins', 300)) {
            return self::pointAuto($code, false, 'L’évaluation des freins n’est pas planifiée au moins toutes les 5 minutes, ou une condition l’éteint.');
        }
        $aujourdhui = JourEnvoi::de();
        $jours = [$aujourdhui->format('Y-m-d'), $aujourdhui->modify('-1 day')->format('Y-m-d')];
        $battement = WorkspaceContext::run($ws, fn (): bool => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $ws)->where('commande', 'evaluation_freins')->whereIn('jour', $jours)->exists());
        if (! $battement) {
            return self::pointAuto($code, false, 'Évaluation planifiée, mais aucune évaluation des freins journalisée aujourd’hui ou hier pour cet espace.');
        }

        return self::pointAuto($code, true, 'Évaluation des freins planifiée (5 minutes) et battement récent journalisé.');
    }

    /**
     * X5 : le frein « témoins » est branché. Vrai SEULEMENT si (a) l'interrupteur `envoi.temoins_releve_actif` est vrai (lu, jamais écrit),
     * (b) la relève `envoi:temoins-releve` est planifiée, (c) pour chacun des 6 fournisseurs de {@see HotesTemoins}, la boîte du témoin INSCRIT
     * a un accès déposé et lisible (adresse seule en lecture humaine), ET (d) chaque accès en lecture automatique a une preuve de
     * lecture ({@see ReleveTemoins::PREUVE}) d'aujourd'hui ou d'hier (Paris), dans cet espace. (d) n'est exigé qu'en mode témoins.
     */
    private function freinTemoinsBranche(string $ws): PointFeuVert
    {
        $code = 'auto.frein_temoins_branche';
        $suite = ' — lecture prouvée exigée (aujourd’hui ou hier) ; l’arrivée se constate par le point « ' . CatalogueManuels::POINTS['manuel.arrivee_boite']['libelle'] . ' ».'
            . ' Microsoft : aucune lecture automatique, constat humain obligatoire.';
        if (config('envoi.temoins_releve_actif') !== true) {
            return self::pointAuto($code, false, 'Interrupteur de relève des témoins éteint.' . $suite);
        }
        if (! $this->evenementsPlanifies(EnvoiTemoinsReleve::SIGNATURE_PLANIFIEE)) {
            return self::pointAuto($code, false, 'Relève des témoins non planifiée.' . $suite);
        }
        $r = app(DepotAccesTemoins::class)->listerAvecPannes($ws, inscritsSeulement: true);
        $retenus = [];
        foreach ($r['acces'] as $a) {
            $retenus[$a->fournisseur] = $a;
        }
        $manquants = array_values(array_diff(array_keys(HotesTemoins::LISTE), array_keys($retenus)));
        if ($manquants !== [] || $r['illisibles'] > 0) {
            return self::pointAuto($code, false, count($manquants) . ' fournisseur(s) sans accès lisible sur la boîte du témoin inscrit (' . self::nommer($manquants) . '), ' . $r['illisibles'] . ' accès illisible(s).' . $suite);
        }
        $aujourdhui = JourEnvoi::de();
        $jours = [$aujourdhui->format('Y-m-d'), $aujourdhui->modify('-1 day')->format('Y-m-d')];
        $prouves = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $ws)->where('commande', ReleveTemoins::PREUVE)->whereIn('jour', $jours)
            ->selectRaw("details::jsonb ->> 'acces' AS acces")->pluck('acces')->all());
        $sansPreuve = [];
        // Mode témoins éteint : la preuve est exigée par FAMILLE, à chaque message ({@see MesureFamilles}), pas par tout l'envoi.
        foreach (app(DepotSocle::class)->modeTemoins($ws) ? $retenus : [] as $f => $a) {
            if (! HotesTemoins::lectureHumaine($f) && ! in_array((string) $a->numero, $prouves, true)) {
                $sansPreuve[] = $f;
            }
        }
        if ($sansPreuve !== []) {
            return self::pointAuto($code, false, 'Aucune lecture réussie aujourd’hui ou hier avec l’accès actuel : ' . self::nommer($sansPreuve) . '.' . $suite);
        }

        return self::pointAuto($code, true, 'Relève liée, planifiée, témoins des 6 fournisseurs lisibles (lecture prouvée exigée en mode témoins).' . $suite);
    }

    /** @return list<Event> événements planifiés dont la commande est exactement `$commande` (planificateur chargé même hors console). */
    private function evenementsPlanifies(string $commande): array
    {
        app(ConsoleKernel::class)->bootstrap(); // idempotent : charge routes/console.php si la requête n'est pas passée par la console
        $trouves = [];
        foreach (app(Schedule::class)->events() as $e) {
            if (is_string($e->command) && preg_match('/(^|[\s\'"])' . preg_quote($commande, '/') . '([\s\'"]|$)/', $e->command) === 1) {
                $trouves[] = $e;
            }
        }

        return $trouves;
    }

    /**
     * Planifiée au moins un événement, tous sans condition qui l'éteint (`when`, `skip`, environnements ; `withoutOverlapping` seul toléré),
     * avec un écart maximal de `$ecartMaxSecondes` entre deux passages sur les 8 prochains jours.
     */
    private function planifieeSansExtinction(string $commande, int $ecartMaxSecondes): bool
    {
        foreach ($this->evenementsPlanifies($commande) as $e) {
            $filtres = self::proprieteDe($e, 'filters');
            $rejets = self::proprieteDe($e, 'rejects');
            $environnements = self::proprieteDe($e, 'environments');
            if (! is_array($filtres) || ! is_array($rejets) || ! is_array($environnements)) {
                continue; // structure inattendue : prudence, rien ne libère
            }
            if ($filtres !== [] || $environnements !== [] || count($rejets) > ($e->withoutOverlapping === true ? 1 : 0)) {
                continue;
            }
            if (self::ecartMax($e->expression, $ecartMaxSecondes)) {
                return true;
            }
        }

        return false;
    }

    private static function proprieteDe(Event $e, string $nom): mixed
    {
        try {
            return (new \ReflectionProperty(Event::class, $nom))->getValue($e);
        } catch (\ReflectionException) {
            return null;
        }
    }

    /** Aucun trou de plus de `$max` secondes entre deux passages sur 8 jours (au plus 2 400 passages examinés). */
    private static function ecartMax(string $expression, int $max): bool
    {
        if (! CronExpression::isValidExpression($expression)) {
            return false;
        }
        $cron = new CronExpression($expression);
        $depart = new \DateTimeImmutable('now');
        $limite = $depart->modify('+8 days');
        $precedent = $depart;
        for ($i = 0; $i < 2400; $i++) {
            $prochain = \DateTimeImmutable::createFromInterface($cron->getNextRunDate($precedent));
            if ($prochain > $limite) {
                return $prochain->getTimestamp() - $precedent->getTimestamp() <= $max;
            }
            if ($prochain->getTimestamp() - $precedent->getTimestamp() > $max) {
                return false;
            }
            $precedent = $prochain;
        }

        return true;
    }

    /**
     * Essai à blanc (D10) réussi, terminé depuis moins de 7 jours : un essai par semaine, voulu. EM-14 : dès qu'une clé DKIM a été demandée
     * depuis la console, il doit avoir commencé APRÈS que sa mise en service a été déclarée.
     *
     * @param  array{cle: ?string, posee: ?string}  $dkim
     */
    private function essaiABlancRecent(string $ws, array $dkim): PointFeuVert
    {
        $code = 'auto.essai_a_blanc_recent';
        if ($dkim['cle'] !== null && $dkim['posee'] === null) {
            return self::pointAuto($code, false, 'Une clé DKIM a été demandée : déclarer sa mise en service (« ' . CatalogueManuels::POINTS[self::POINT_DKIM_POSEE]['libelle'] . ' »), puis refaire un essai à blanc.');
        }
        $fin = $this->finDernierEssai($ws, $dkim['posee']);
        $maintenant = CarbonImmutable::now();
        $ok = $fin !== null && CarbonImmutable::parse((string) $fin)->greaterThanOrEqualTo($maintenant->subDays(self::ESSAI_A_BLANC_JOURS)) && CarbonImmutable::parse((string) $fin)->lessThanOrEqualTo($maintenant);

        return self::pointAuto($code, $ok, $ok ? 'Un essai à blanc réussi date de moins de 7 jours.' : 'Aucun essai à blanc réussi depuis moins de 7 jours' . ($dkim['cle'] === null ? '.' : ' et depuis la mise en service de la dernière clé DKIM.'));
    }

    /** Fin du dernier essai à blanc réussi, commencé après `$depuis` s'il est donné. */
    private function finDernierEssai(string $ws, ?string $depuis): ?string
    {
        $fin = WorkspaceContext::run($ws, fn () => DB::table('envoi_essais_blanc')->where('workspace_id', $ws)->where('reussi', true)
            ->when($depuis !== null, fn ($q) => $q->where('debut', '>', $depuis))->max('fin'));

        return $fin === null ? null : (string) $fin;
    }

    /**
     * Instant où `auto.essai_a_blanc_recent` devient (ou est devenu) rouge ; null : aucun essai réussi, donc rien qui expire. Un essai rendu caduc
     * par une clé DKIM plus récente est déjà expiré : l'instant de cette clé.
     */
    public function expirationEssaiABlanc(string $ws): ?CarbonImmutable
    {
        $connu = $this->finDernierEssai($ws, null);
        if ($connu === null) {
            return null;
        }
        $dkim = $this->clesDkim($ws);
        $valable = $dkim['cle'] !== null && $dkim['posee'] === null ? null : $this->finDernierEssai($ws, $dkim['posee']);

        return $valable === null ? CarbonImmutable::parse((string) $dkim['cle']) : CarbonImmutable::parse($valable)->addDays(self::ESSAI_A_BLANC_JOURS);
    }

    /**
     * EM-14 — `cle` : date de la dernière clé DKIM reçue, ou demandée sans refus certain (elle existe peut-être sur le serveur) ; null si
     * aucune. `posee` : date de la déclaration de mise en service, seulement si elle est toujours valable et postérieure à `cle`.
     * Le CRM ne voit pas la pose (faite par root sur le serveur d'envoi) : sans déclaration, on considère qu'elle n'a pas eu lieu.
     *
     * @return array{cle: ?string, posee: ?string}
     */
    private function clesDkim(string $ws): array
    {
        $l = WorkspaceContext::run($ws, fn () => DB::selectOne(
            'SELECT c.le AS cle, p.cree_le AS posee
             FROM (SELECT greatest(
                 (SELECT max(k.recue_le) FROM envoi_dkim_publiques k WHERE k.workspace_id = ?),
                 (SELECT max(d.cree_le) FROM envoi_journal_commandes d WHERE d.workspace_id = ? AND d.commande = ? AND NOT EXISTS (
                     SELECT 1 FROM envoi_journal_commandes r WHERE r.workspace_id = d.workspace_id AND r.commande = ? AND r.details = d.details))
             ) AS le) c
             LEFT JOIN LATERAL (SELECT cree_le, fait FROM envoi_feu_vert_preuves WHERE workspace_id = ? AND code = ? ORDER BY id DESC LIMIT 1) p
                 ON p.fait AND p.cree_le > c.le',
            [$ws, $ws, self::DKIM_DEMANDEE, self::DKIM_REFUSEE, $ws, self::POINT_DKIM_POSEE],
        ));

        return ['cle' => $l?->cle === null ? null : (string) $l->cle, 'posee' => $l?->posee === null ? null : (string) $l->posee];
    }

    /**
     * EM-14 — l'accord date-t-il d'avant la dernière clé DKIM ? Une clé reçue, ou restée sans réponse, le retire ; mais si le CRM tombe avant de l'écrire, il
     * reste « accorde » : la mise en service déclarée ensuite ne le fait pas revaloir. Une demande refusée par le serveur ne compte pas.
     */
    private function accordAvantLaCleDkim(string $ws, int $decision): bool
    {
        $cle = $this->clesDkim($ws)['cle'];

        return $cle !== null && WorkspaceContext::run($ws, fn (): bool => DB::table('envoi_feu_vert_decisions')->where('workspace_id', $ws)->where('id', $decision)->where('cree_le', '<=', $cle)->exists());
    }

    /** La butée de plafond par espace existe en base (fonction de la migration S1-A) : lecture du catalogue, aucune écriture. */
    private function buteeEnBase(): PointFeuVert
    {
        $presente = DB::selectOne("SELECT to_regprocedure('public.envoi_compteur_espace_reserver(uuid,date,integer)') IS NOT NULL AS p");
        $ok = $presente !== null && (bool) $presente->p;

        return self::pointAuto('auto.plafond_butee_base', $ok, $ok ? 'La butée de plafond est présente en base.' : 'La butée de plafond est absente de la base.');
    }

    /**
     * X5-C : la batterie (dernier contrôle RÉUSSI de chaque domaine et de chaque ressource de liste : un échec ne rafraîchit rien) doit dater de moins de
     * 15 minutes, horloge de la BASE (`now()`), jamais celle de PHP. Au moins une ligne de chaque table, sinon rouge. Lecture seule,
     * aucun appel réseau. Échec fermé : toute erreur de lecture rend le point faux.
     *
     * @param  list<string>  $bons  seuls ces domaines sont regardés ; vide : tous ceux en service
     */
    private function batterieFraiche(string $ws, array $bons): PointFeuVert
    {
        $code = 'auto.batterie_fraiche';
        try {
            [$domaines, $listes] = $this->ressourcesConfigurees($ws, $bons);
            // Rien de configuré (ni domaine ni IP) : aucun filtre, comme avant (la batterie vide reste rouge).
            $filtrer = $domaines !== [] || $listes !== [];
            $r = WorkspaceContext::run($ws, fn () => DB::selectOne(
                'SELECT (d.dns > x.limite AND l.listes > x.limite) AS frais FROM
                    (SELECT now() - make_interval(secs => ?) AS limite) x,
                    (SELECT min(d.le) AS dns FROM (SELECT COALESCE(max(controle_le) FILTER (WHERE pret), \'-infinity\') AS le FROM envoi_controles_dns WHERE workspace_id = ? AND (? = false OR domaine IN (SELECT jsonb_array_elements_text(?::jsonb))) GROUP BY domaine) d) d,
                    (SELECT min(l.le) AS listes FROM (SELECT COALESCE(max(controle_le) FILTER (WHERE statut <> \'non_fiable\'), \'-infinity\') AS le FROM envoi_controles_listes WHERE workspace_id = ? AND (? = false OR (type || \':\' || ressource) IN (SELECT jsonb_array_elements_text(?::jsonb))) GROUP BY type, ressource) l) l',
                [self::BATTERIE_FRAICHEUR_SECONDES, $ws, $filtrer ? 'true' : 'false', json_encode($domaines, JSON_THROW_ON_ERROR), $ws, $filtrer ? 'true' : 'false', json_encode($listes, JSON_THROW_ON_ERROR)],
            ));
        } catch (\Throwable) {
            return self::pointAuto($code, false, 'Lecture des contrôles impossible : relancer les contrôles DNS et listes (moins de 15 min) avant d’accorder.');
        }
        $fait = $r !== null && $r->frais === true; // NULL (aucune ligne) ⇒ faux

        return self::pointAuto($code, $fait, $fait ? 'Contrôles DNS et listes de moins de 15 minutes.' : 'Relancer les contrôles DNS et listes (moins de 15 min) avant d’accorder.');
    }

    /**
     * Domaines et ressources de listes ENCORE configurés pour l'espace : domaines de `envoi.dns.domaines` et de la table
     * `envoi_domaines`, sauf ceux mis à l'écart (ou les seuls domaines `$bons`), IP de `envoi.listes_noires.ips` (« ip@espace », cet espace seulement).
     *
     * @param  list<string>  $bons
     * @return array{0: list<string>, 1: list<string>} [domaines pour le DNS, « type:ressource » pour les listes]
     */
    private function ressourcesConfigurees(string $ws, array $bons): array
    {
        $domaines = array_map('strval', array_keys((array) config('envoi.dns.domaines', [])));
        $table = WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->pluck('nom')->map(fn ($n): string => (string) $n)->all());
        $domaines = $bons ?: array_values(array_filter(array_unique([...$domaines, ...$table]), self::saufEcart($this->jugement()->aLEcart($ws))));
        $listes = array_map(static fn (string $d): string => 'domaine:' . $d, $domaines);
        foreach ((array) config('envoi.listes_noires.ips', []) as $entree) {
            [$ip, $espace] = array_pad(explode('@', (string) $entree, 2), 2, '');
            if (trim($espace) === $ws && trim($ip) !== '') {
                $listes[] = 'ip:' . trim($ip);
            }
        }

        return [$domaines, array_values(array_unique($listes))];
    }

    /**
     * Chaque domaine en service dont l'adaptateur n'est pas `faux` (D11) a un dernier contrôle DNS prêt, hors pause, daté d'aujourd'hui.
     *
     * @param  list<string>  $bons  domaines bons : ils remplissent déjà cette règle, et les autres n'envoient pas
     */
    private function adaptateursDomaines(string $ws, array $bons): PointFeuVert
    {
        $code = 'auto.adaptateurs_domaines';
        if ($bons !== []) {
            return self::pointAuto($code, true, 'Chaque domaine réel qui envoie a un contrôle DNS vert du jour.');
        }
        $reels = WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->where('adaptateur', '<>', 'faux')->pluck('nom')->map(fn ($n): string => (string) $n)->all());
        $reels = array_filter($reels, self::saufEcart($this->jugement()->aLEcart($ws)));
        if ($reels === []) {
            return self::pointAuto($code, true, 'Aucun domaine n’utilise un adaptateur réel.');
        }
        $aujourdhui = JourEnvoi::de()->format('Y-m-d');
        $vert = [];
        foreach ($this->sante->controlesDns($ws) as $c) {
            $jour = JourEnvoi::de(CarbonImmutable::parse($c['controle_le'])->toDateTimeImmutable())->format('Y-m-d');
            if ($c['pret'] && ! $c['pause'] && $jour === $aujourdhui) {
                $vert[$c['domaine']] = true;
            }
        }
        $sans = count(array_filter($reels, static fn (string $d): bool => ! isset($vert[$d])));

        return self::pointAuto($code, $sans === 0, $sans === 0 ? 'Chaque domaine réel a un contrôle DNS vert du jour.' : $sans . ' domaine(s) à adaptateur réel sans contrôle DNS vert du jour.');
    }

    private static function pointAuto(string $code, bool $fait, string $detail): PointFeuVert
    {
        $c = CatalogueManuels::POINTS[$code];

        return new PointFeuVert($code, $c['libelle'], true, $fait, $detail, $c['source'], $c['groupe'], $fait ? PointFeuVert::ETAT_FAIT : PointFeuVert::ETAT_A_FAIRE);
    }

    /** @param list<string> $codes */
    private static function nommer(array $codes): string
    {
        return implode(', ', array_map(static fn (string $c): string => self::NOMS_FOURNISSEURS[$c] ?? $c, $codes));
    }

    /** @param class-string $absent */
    private static function estAbsent(object $liaison, string $absent): bool
    {
        return is_a($liaison, $absent);
    }

    private function temoins(string $ws): PointFeuVert
    {
        $code = 'auto.temoins_fournisseurs';
        if (! Schema::hasColumn('envoi_temoins', 'fournisseur')) {
            return self::pointAuto($code, false, 'Les fournisseurs des témoins ne sont pas encore enregistrables : la base n’est pas à jour.');
        }
        $presents = WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins')->where('workspace_id', $ws)->distinct()->pluck('fournisseur')->all());
        $manquants = array_values(array_diff(DepotSocleDb::FOURNISSEURS_TEMOINS, array_map('strval', $presents)));

        return self::pointAuto($code, $manquants === [], $manquants === [] ? 'Tous les fournisseurs témoins sont couverts.' : count($manquants) . ' fournisseur(s) sans témoin : ' . self::nommer($manquants) . '.');
    }

    /**
     * F15 : les 6 fournisseurs verts le même jour (réception inbox, authentification alignée, bouton vu, POST effectif)
     * pendant 3 jours CONSÉCUTIFS se terminant aujourd'hui ou hier. La dernière ligne par jour et fournisseur fait foi, SAUF qu'un constat `releve_auto` « indesirables » rougit la journée
     * pour de bon (aucune saisie postérieure ne la reverdit) et qu'une ligne `releve_auto` ne verdit jamais rien ;
     * un jour rouge, incomplet ou manquant remet le compteur à zéro. Lecture seule.
     */
    private function troisJours(string $ws): PointFeuVert
    {
        $code = 'auto.temoins_3_jours';
        if (! Schema::hasTable('envoi_temoins_journees')) {
            return self::pointAuto($code, false, 'Les journées des témoins ne sont pas encore enregistrables : la base n’est pas à jour.');
        }
        $aujourdhui = JourEnvoi::de();
        $depuis = $aujourdhui->modify('-4 days')->format('Y-m-d');
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins_journees')
            ->where('workspace_id', $ws)->where('jour', '>=', $depuis)
            ->orderBy('id')->get(['jour', 'fournisseur', 'reception', 'auth_alignee', 'bouton_vu', 'post_effectif', 'auteur']));
        $derniere = [];
        $rouges = []; // jours où la relève automatique a constaté un message en indésirables : rouges quoi qu'il arrive ensuite
        foreach ($lignes as $l) {
            if ((string) $l->auteur === ReleveTemoins::AUTEUR) {
                // Un constat automatique peut FREINER, jamais libérer : il rougit la journée et ne la verdit jamais.
                if ($l->reception === 'indesirables') {
                    $rouges[(string) $l->jour] = true;
                }

                continue;
            }
            $derniere[(string) $l->jour][(string) $l->fournisseur] = $l; // ordre croissant d'id : la dernière écrase
        }
        $vert = static function (string $jour) use ($derniere, $rouges): bool {
            if (isset($rouges[$jour])) {
                return false;
            }
            foreach (DepotSocleDb::FOURNISSEURS_TEMOINS as $f) {
                $l = $derniere[$jour][$f] ?? null;
                if ($l === null || $l->reception !== 'inbox' || ! $l->auth_alignee || ! $l->bouton_vu || ! $l->post_effectif) {
                    return false;
                }
            }

            return true;
        };
        $jour = $aujourdhui;
        // Aujourd'hui sans aucune ligne : on compte depuis hier. Aujourd'hui avec des lignes : il doit être vert.
        if (! isset($derniere[$jour->format('Y-m-d')]) && ! isset($rouges[$jour->format('Y-m-d')])) {
            $jour = $jour->modify('-1 day');
        }
        $suite = 0;
        while ($suite < 3 && $vert($jour->format('Y-m-d'))) {
            $suite++;
            $jour = $jour->modify('-1 day');
        }

        return self::pointAuto($code, $suite >= 3, $suite >= 3 ? 'Les 6 témoins sont verts depuis 3 jours consécutifs.' : $suite . ' jour(s) vert(s) consécutif(s) sur 3 requis.');
    }

    /**
     * A12 : lettre et prospection ne partagent ni domaine ni adresse IP. Vert seulement si : (a) colonne `flux` présente et
     * aucun domaine sans flux ; (b) au moins un domaine et CHAQUE domaine relié à une IP non retirée (`ip_id`, inventaire
     * `envoi_ips`) ; (c) aucune IP reliée à des domaines de deux flux (la base l'interdit déjà : revérifié ici) ;
     * (d) au moins une IP par flux utilisé. Sinon rouge avec la raison. Lecture seule, aucun réseau.
     * (a), (b) et (d) sont lus sur les domaines qui envoient ; (c) sur tous, même arrêtés ou à l'écart.
     *
     * @param  list<string>  $bons  vide : tous les domaines en service
     */
    private function separation(string $ws, array $bons): PointFeuVert
    {
        $code = 'auto.separation_lettre_prospection';
        if (! Schema::hasColumn('envoi_domaines', 'flux')) {
            return self::pointAuto($code, false, 'Le flux des domaines n’est pas encore enregistrable : la base n’est pas à jour.');
        }
        if (! Schema::hasTable('envoi_ips') || ! Schema::hasColumn('envoi_domaines', 'ip_id')) {
            return self::pointAuto($code, false, 'Inventaire des IP absent (migration pas posée).');
        }

        return WorkspaceContext::run($ws, function () use ($ws, $code, $bons): PointFeuVert {
            $enService = self::saufEcart($this->jugement()->aLEcart($ws));
            $domaines = DB::table('envoi_domaines')->where('workspace_id', $ws)->get(['nom', 'flux', 'ip_id'])
                ->filter(static fn (\stdClass $d): bool => $bons === [] ? $enService((string) $d->nom) : in_array($d->nom, $bons, true));
            if ($domaines->isEmpty()) {
                return self::pointAuto($code, false, 'Aucun domaine d’envoi inscrit : rien à séparer, rien à prouver.');
            }
            $sans = $domaines->whereNull('flux')->count();
            if ($sans > 0) {
                return self::pointAuto($code, false, $sans . ' domaine(s) sans flux étiqueté (prospection ou lettre).');
            }
            $sansIp = $domaines->whereNull('ip_id')->count();
            if ($sansIp > 0) {
                return self::pointAuto($code, false, $sansIp . ' domaine(s) sans IP d’envoi reliée.');
            }
            $retirees = DB::table('envoi_domaines as d')
                ->join('envoi_ips as i', fn ($j) => $j->on('i.id', '=', 'd.ip_id')->on('i.workspace_id', '=', 'd.workspace_id'))
                ->where('d.workspace_id', $ws)->whereIn('d.nom', $domaines->pluck('nom'))->whereNotNull('i.retiree_le')->count();
            if ($retirees > 0) {
                return self::pointAuto($code, false, $retirees . ' domaine(s) relié(s) à une IP retirée.');
            }
            $partagees = DB::query()->fromSub(
                DB::table('envoi_domaines')->where('workspace_id', $ws)->whereNotNull('ip_id')
                    ->groupBy('ip_id')->havingRaw('count(distinct flux) > 1')->select('ip_id'),
                'p',
            )->count();
            if ($partagees > 0) {
                return self::pointAuto($code, false, $partagees . ' IP partagée(s) entre deux flux (lettre et prospection).');
            }
            // (d) : chaque flux utilisé a au moins une IP active de ce flux, reliée à un domaine.
            foreach ($domaines->pluck('flux')->unique() as $flux) {
                $ok = DB::table('envoi_ips')->where('workspace_id', $ws)->where('flux', $flux)->whereNull('retiree_le')->exists();
                if (! $ok) {
                    return self::pointAuto($code, false, 'Aucune IP active pour le flux ' . $flux . '.');
                }
            }

            return self::pointAuto($code, true, 'Chaque domaine a son IP ; aucune IP n’est partagée entre lettre et prospection.');
        });
    }
}
