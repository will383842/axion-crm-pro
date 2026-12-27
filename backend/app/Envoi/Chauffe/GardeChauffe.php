<?php

namespace App\Envoi\Chauffe;

use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\ReculRefuse;
use App\Envoi\JourEnvoi;
use App\Envoi\Temoins\MesureFamilles;
use App\Socle\Alertes\Alerte;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Chauffe + freins, branchés sur la passerelle locale (appelés SOUS son verrou du jour).
 * `refus()` ne fait que LIRE ; `noter()` compte l'envoi accepté ; `evaluer()` (commande
 * planifiée) décide et ouvre les pauses. Les alertes passent par Socle/Alertes
 * (alertes INTERNES seulement) : jamais depuis une boîte de prospection.
 *
 * Les freins ouvrent des pauses GLOBALES (tout l'espace), sauf ceux qui visent un fournisseur
 * précis (indésirable chez un témoin, baisse du taux de réponse). La pause globale est la plus
 * stricte : on la garde plutôt que de la restreindre au fournisseur d'où vient le signal.
 */
final class GardeChauffe
{
    public const QUOTA_ATTEINT = 'quota_de_chauffe_atteint';

    public const QUOTA_DOMAINE_ATTEINT = 'quota_du_domaine_atteint';

    public const EXPEDITEUR_INCONNU = 'expediteur_inconnu';

    /** X6-B : domaine sur un vrai serveur sans IP d'inventaire (échec fermé : report). */
    public const IP_INCONNUE = 'ip_inconnue';

    public const QUOTA_IP_ATTEINT = 'quota_ip_atteint';

    public const HORS_FENETRE = 'hors_fenetre_envoi';

    /** Famille du destinataire non mesurée par les témoins : calculé à chaque message, jamais écrit comme une pause. */
    public const TEMOINS_TROP_ANCIENS = 'temoins_trop_anciens';

    /** Durée de la mémoire courte du journal du palier : une lecture par passage, pas une par envoi. */
    private const MEMOIRE_PALIER_SECONDES = 60;

    /** @var array<string, array{lu: int, releve: ?DateTimeImmutable}> */
    private array $releves = [];

    public function __construct(
        private readonly DepotChauffe $depot,
        private readonly DepotSocle $socle,
        private readonly ResolveurFournisseur $resolveur,
        private readonly ?Alerte $alerte = null,
        private readonly LecteurReports $reports = new AucunReportConnu,
        private readonly ?int $palierMax = null,
        private readonly ?DepotIps $ips = null,
        private readonly ?MesureFamilles $mesure = null,
    ) {}

    /** Adresse expéditeur normalisée (casse, espaces) pour la retrouver dans `envoi_boites`. */
    public static function boite(string $expediteur): string
    {
        return mb_strtolower(trim($expediteur));
    }

    /**
     * Résout le fournisseur du destinataire UNE SEULE FOIS, AVANT le verrou de la passerelle (le DNS ne tourne
     * jamais sous verrou) ; la valeur est ensuite réutilisée par `refus()` et `noter()`.
     * Échec DNS = {@see Fournisseur::INCONNU} : bloqué par toute pause de fournisseur (fail-closed).
     */
    public function preparer(MessageAEnvoyer $m): string
    {
        return $this->resolveur->fournisseurDe($m->destinataire, $m->workspaceId);
    }

    /** Homme mort INF-025 : la passerelle note chaque appel à sante() qui répond OK. */
    public function battre(DateTimeImmutable $maintenant): void
    {
        $this->depot->noterBattement($maintenant);
    }

    /**
     * Motif de report, ou null si l'envoi peut partir. Ordre : fenêtre d'envoi, homme mort (toujours, dans la
     * fenêtre), pauses, frein humain, expéditeur connu, quota de la boîte, quota du domaine.
     *
     * @param  ?string  $fournisseur  valeur déjà résolue par `preparer()` ; null = résolu ici (hors passerelle)
     * @param  array{boite: int, domaine: int, ip?: int}  $enCours  réservations de la passerelle dont l'envoi n'est pas encore noté
     *                                                              (en vol ou issue incertaine) : elles comptent dans les quotas, sinon deux workers dépasseraient le budget
     */
    public function refus(MessageAEnvoyer $m, DateTimeImmutable $jour, DateTimeImmutable $maintenant, ?string $fournisseur = null, array $enCours = ['boite' => 0, 'domaine' => 0]): ?string
    {
        $portes = $this->controler($m, $maintenant, $fournisseur);
        if (is_string($portes)) {
            return $portes;
        }
        ['ws' => $ws, 'boite' => $boite, 'humain' => $humain, 's' => $s] = $portes;
        $domaine = Fournisseur::domaine($m->expediteur);
        // X6-B : l'IP vient de l'inventaire (domaine -> ip_id), jamais du transport. Domaine sur un vrai serveur sans IP = report.
        $ip = $this->depotIps()->ipDuDomaine($ws, $domaine);
        if ($ip === null && ! in_array($this->depot->adaptateurDuDomaine($ws, $domaine), [null, 'faux'], true)) {
            return self::IP_INCONNUE;
        }
        ['boite' => $limiteBoite, 'domaine' => $limiteDomaine] = $this->limites($ws, $boite, $m->expediteur, $jour, $humain, $s['jour_effectif_part']);
        if ($this->depot->envoyesBoite($ws, $boite, $jour) + $enCours['boite'] >= $limiteBoite) {
            return self::QUOTA_ATTEINT;
        }
        if ($this->depot->envoyesDomaine($ws, $domaine, $jour) + $enCours['domaine'] >= $limiteDomaine) {
            return self::QUOTA_DOMAINE_ATTEINT;
        }
        // Reculs d'IP : plafond cumulé de TOUS les domaines qui partagent l'IP ; jamais une montée (ce n'est qu'une porte de plus).
        $plafondIp = $ip === null ? null : $this->limiteIp($ws, $ip, $jour, $s['jour_effectif_part']);
        if ($ip !== null && $plafondIp !== null && $this->depot->envoyesIp($ws, $ip, $jour) + ($enCours['ip'] ?? 0) >= $plafondIp) {
            return self::QUOTA_IP_ATTEINT;
        }

        return null;
    }

    /**
     * Vrai quand un palier au-dessus de 3 s'applique à cet espace (courbes hautes, plafond d'IP permanent) : réglage
     * serveur au-dessus de 3 ET relèvement journalisé.
     */
    public function auDessusDuDefaut(string $ws, DateTimeImmutable $jour): bool
    {
        return $this->montee($ws, $jour)['palier'] > Seuils::PALIER_MAX;
    }

    /**
     * Plafonds du jour d'une boîte et de son domaine, tels que la porte les applique (sans les envois déjà faits).
     * Sert à la porte ET aux écrans. Jusqu'au palier 3 : boîte = sa courbe, domaine = 3 × boîte, baissés par les reculs.
     * Au-dessus, passé P3 pour le domaine : domaine = sa courbe haute ; la boîte = la plus petite de sa propre courbe,
     * de 150 et de sa part de ce budget (jamais plus de la moitié). Palier au-dessus de 3 mais domaine encore en P3
     * ou avant : la boîte reste aussi bornée par sa part du budget P4.
     *
     * @return array{boite: int, domaine: int}
     */
    public function limites(string $ws, string $boite, string $expediteur, DateTimeImmutable $jour, int $humain, float $part, int $avance = 0): array
    {
        $memoire = [];

        return $this->limitesSurJours($ws, $boite, $expediteur, $jour, $humain, $part, [$avance], $memoire)[0];
    }

    /**
     * {@see self::limites()} pour plusieurs avances à la fois : les faits (chauffe, reculs, boîtes actives) sont lus UNE fois par boîte, et
     * une fois par domaine pour toutes ses boîtes quand l'appelant repasse la même mémoire. Seul le calcul se répète par jour estimé.
     *
     * @param  non-empty-list<int>  $avances
     * @param  array<string, array{jour: ?int, actives: int, plafond: ?int}>  $memoire  domaine => faits déjà lus
     * @return non-empty-list<array{boite: int, domaine: int}>
     */
    public function limitesSurJours(string $ws, string $boite, string $expediteur, DateTimeImmutable $jour, int $humain, float $part, array $avances, array &$memoire = []): array
    {
        $domaine = Fournisseur::domaine($expediteur);
        $montee = $this->montee($ws, $jour);
        $jourLu = $this->jourDeChauffe($ws, $boite, $expediteur, $jour, $part, $montee);
        if (! isset($memoire[$domaine])) {
            $haut = $montee['palier'] > Seuils::PALIER_MAX;
            $jourDomaine = $haut ? $this->jourHaut($ws, BudgetChauffe::RESSOURCE_DOMAINE, $domaine, $jour, $part, $montee) : null;
            // Budget haut : les reculs sont déjà comptés dans le jour de chauffe, le plafond des reculs ne s'applique pas.
            $sansBudget = $jourDomaine === null || $jourDomaine <= (int) CourbeChauffe::PALIERS_ETENDUS[Seuils::PALIER_MAX - 1]['jusqua'];
            $memoire[$domaine] = [
                'jour' => $jourDomaine,
                'actives' => $haut ? $this->depot->boitesActives($ws, $domaine) : 0,
                // Reculs posés à l'écran sur ce domaine : ils ne font jamais MONTER la limite (min), seulement la baisser.
                'plafond' => $sansBudget ? $this->plafondDomaineAvecReculs($ws, $domaine, $jour, $part) : null,
            ];
        }
        $faits = $memoire[$domaine];

        return array_map(function (int $avance) use ($montee, $jourLu, $humain, $faits): array {
            // `$avance` (estimation d'écran seulement) : jours d'envoi supposés faits d'ici là ; la porte ne le passe jamais.
            $quota = CourbeChauffe::quotaBoiteEtendu($this->borner($jourLu + $avance, $montee['palier']));
            $budget = null;
            $partP4 = null;
            if ($faits['jour'] !== null) {
                $finP3 = (int) CourbeChauffe::PALIERS_ETENDUS[Seuils::PALIER_MAX - 1]['jusqua'];
                if ($faits['jour'] > $finP3) {
                    $budget = CourbeChauffe::quotaDomaineHaut($faits['jour'], PlafondsChauffe::DOMAINE_MAX);
                    $partage = intdiv($budget, max(2, $faits['actives']));
                    $quota = min($quota, CourbeChauffe::PLAFOND_BOITE_JOUR, $partage);
                } else {
                    $quota = min($quota, CourbeChauffe::quotaBoiteEtendu($finP3));
                    // Un recul vers P3 ne fait jamais monter une boîte : sa part du budget P4 reste une borne.
                    $p4 = CourbeChauffe::quotaDomaineHaut($finP3 + 1, PlafondsChauffe::DOMAINE_MAX);
                    $partP4 = intdiv($p4, max(2, $faits['actives']));
                }
            }
            if ($humain === Freins::RALENTI) {
                $quota = (int) floor($quota * Seuils::HUMAIN_FACTEUR_RALENTI);
                $budget = $budget === null ? null : (int) floor($budget * Seuils::HUMAIN_FACTEUR_RALENTI);
                $partP4 = $partP4 === null ? null : (int) floor($partP4 * Seuils::HUMAIN_FACTEUR_RALENTI);
            }
            if ($budget !== null) {
                return ['boite' => $quota, 'domaine' => $budget];
            }
            $plafond = $faits['plafond'];
            // Quota du DOMAINE d'envoi : créer des boîtes sur le même domaine ne multiplie pas la montée de chauffe.
            $limiteDomaine = Seuils::DOMAINE_FACTEUR * $quota;
            // La borne P4 ne vaut que pour la boîte : la limite du domaine reste celle d'avant.
            $quotaBoite = $partP4 === null ? $quota : min($quota, $partP4);

            return [
                'boite' => $plafond === null ? $quotaBoite : min($quotaBoite, $plafond),
                'domaine' => $plafond === null ? $limiteDomaine : min($limiteDomaine, $plafond),
            ];
        }, $avances);
    }

    /**
     * Plafond du jour d'une IP (cumul de ses domaines). Jusqu'au palier 3 : seulement si elle a un recul (sinon null).
     * Au-dessus : TOUJOURS sa courbe propre, même sans recul.
     */
    public function limiteIp(string $ws, string $ip, DateTimeImmutable $jour, float $part): ?int
    {
        $montee = $this->montee($ws, $jour);
        if ($montee['palier'] <= Seuils::PALIER_MAX) {
            return $this->plafondIpAvecReculs($ws, $ip, $jour, $part);
        }

        return CourbeChauffe::quotaIpHaut($this->jourHaut($ws, BudgetChauffe::RESSOURCE_IP, $ip, $jour, $part, $montee), PlafondsChauffe::IP_MAX);
    }

    /**
     * Frein humain et part du jour effectif en vigueur, pour que les écrans appliquent les mêmes que la porte.
     *
     * @return array{humain: int, part: float}
     */
    public function freinsDesLimites(string $ws, DateTimeImmutable $maintenant): array
    {
        $s = $this->seuils($ws);

        return ['humain' => $this->freinHumain($ws, $s, $maintenant), 'part' => $s['jour_effectif_part']];
    }

    /** Valeur du réglage serveur (pas forcément appliquée : voir {@see self::montee()}). */
    private function palierRegle(): int
    {
        return $this->palierMax ?? Seuils::PALIER_MAX;
    }

    /**
     * Palier qui s'applique à l'espace ce jour-là et jour du relèvement d'où part la montée. Sans preuve au journal :
     * palier 3 (volumes d'origine). Au réglage 3, le journal n'est pas lu.
     *
     * @return array{palier: int, releve: ?DateTimeImmutable}
     */
    private function montee(string $ws, DateTimeImmutable $jour): array
    {
        $regle = $this->palierRegle();
        if ($regle <= Seuils::PALIER_MAX) {
            return ['palier' => min($regle, Seuils::PALIER_MAX), 'releve' => null];
        }
        $cle = $ws . '|' . JourEnvoi::de($jour)->format('Y-m-d');
        $maintenant = now()->getTimestamp();
        if (! isset($this->releves[$cle]) || $maintenant - $this->releves[$cle]['lu'] >= self::MEMOIRE_PALIER_SECONDES) {
            $this->releves[$cle] = ['lu' => $maintenant, 'releve' => $this->dernierRelevement($ws, $regle, $jour)];
        }
        $releve = $this->releves[$cle]['releve'];

        return ['palier' => $releve === null ? Seuils::PALIER_MAX : $regle, 'releve' => $releve];
    }

    /**
     * Jour du dernier relèvement journalisé qui mène au réglage en cours, ou null au moindre doute : journal absent,
     * illisible, hors bornes, chaîne avant/après rompue, dernière valeur différente du réglage, date dans le futur.
     */
    private function dernierRelevement(string $ws, int $regle, DateTimeImmutable $jour): ?DateTimeImmutable
    {
        $attendu = $regle;
        $auPlusTard = JourEnvoi::de($jour)->format('Y-m-d');
        $bornes = fn (?int $v): bool => $v !== null && $v >= Seuils::PALIER_MAX && $v <= PlafondsChauffe::PALIER_REGLABLE_MAX;
        foreach ($this->depot->changementsDePalier($ws) as ['avant' => $avant, 'apres' => $apres, 'jour' => $date]) {
            if (! $bornes($avant) || ! $bornes($apres) || $avant === $apres || $apres !== $attendu || $date > $auPlusTard) {
                return null;
            }
            if ($apres > $avant) {
                return new DateTimeImmutable($date, new \DateTimeZone(JourEnvoi::FUSEAU));
            }
            [$attendu, $auPlusTard] = [$avant, $date];
        }

        return null;
    }

    /**
     * Jour de chauffe d'un domaine ou d'une IP au-dessus du palier 3 : courbe haute, reculs, borne du palier maximal,
     * palier tenu tant qu'une plainte est dans la fenêtre. Toujours le plus petit du compteur libre et du compteur tenu.
     *
     * @param  array{palier: int, releve: ?DateTimeImmutable}  $montee
     */
    private function jourHaut(string $ws, string $type, string $ressource, DateTimeImmutable $jour, float $part, array $montee): int
    {
        $estIp = $type === BudgetChauffe::RESSOURCE_IP;
        $suite = $estIp ? CourbeChauffe::PALIERS_IP_HAUTS : CourbeChauffe::PALIERS_DOMAINE_HAUTS;
        $max = CourbeChauffe::dernierJourDuPalier(min($montee['palier'], PlafondsChauffe::PALIER_REGLABLE_MAX), $suite);
        $total = fn (int $j): int => $estIp
            ? CourbeChauffe::quotaIpHaut($j, PlafondsChauffe::IP_MAX)
            : CourbeChauffe::quotaDomaineHaut($j, PlafondsChauffe::DOMAINE_MAX);
        $reculs = $this->depot->reculsDe($ws, $type, $ressource, $jour);
        $volumes = $this->depot->volumesRessource($ws, $type, $ressource, $jour);
        $effectifs = CourbeChauffe::joursEffectifsHauts($volumes, $part, $reculs, $total, $max, $montee['releve']);
        $jc = CourbeChauffe::jourDeChauffeAvecReculs($effectifs, $reculs, $jour, $max, $montee['releve']);
        // Fin de blocage sans saut : le compteur tenu, rejoué avec toutes les plaintes. Il ne sert qu'à baisser.
        $plaintes = $this->depot->joursPlainte($ws, $jour);
        if ($plaintes !== []) {
            $tenus = CourbeChauffe::joursEffectifsHauts($volumes, $part, $reculs, $total, $max, $montee['releve'], $plaintes, $suite);
            $jc = min($jc, CourbeChauffe::jourDeChauffeAvecReculs($tenus, $reculs, $jour, $max, $montee['releve'], $plaintes, $suite));
        }
        $plainte = $this->depot->dernierJourPlainte($ws, $jour);
        if ($plainte === null) {
            return $jc;
        }
        $jourPlainte = CourbeChauffe::jourDeChauffeAvecReculs($effectifs, $reculs, $plainte, $max, $montee['releve']);
        for ($palier = 1; $palier < PlafondsChauffe::PALIER_REGLABLE_MAX; $palier++) {
            $fin = CourbeChauffe::dernierJourDuPalier($palier, $suite);
            if ($fin !== null && $jourPlainte <= $fin) {
                return min($jc, $fin);
            }
        }

        return $jc;
    }

    /** Un changement constaté du réglage est journalisé une fois ; au défaut sans passé, rien n'est écrit. */
    private function constaterPalier(string $ws, DateTimeImmutable $jour): void
    {
        $avant = $this->depot->dernierPalierJournalise($ws) ?? Seuils::PALIER_MAX;
        if ($avant !== $this->palierRegle()) {
            $this->socle->journaliser($ws, 'chauffe_palier_max', 'reglage_serveur', ['avant' => $avant, 'apres' => $this->palierRegle()], $jour);
            $this->releves = [];
        }
    }

    private function depotIps(): DepotIps
    {
        return $this->ips ?? new DepotIps;
    }

    /**
     * Budget total de l'IP d'après ses reculs (table P1-P8, borné au palier maximal), ou null s'il n'a AUCUN recul daté
     * d'au plus $jour (comportement strictement inchangé).
     */
    private function plafondIpAvecReculs(string $ws, string $ip, DateTimeImmutable $jour, float $part): ?int
    {
        $reculs = $this->depot->reculsDe($ws, BudgetChauffe::RESSOURCE_IP, $ip, $jour);
        if ($reculs === []) {
            return null;
        }
        $effectifs = BudgetChauffe::joursEffectifs($this->depot->volumesRessource($ws, BudgetChauffe::RESSOURCE_IP, $ip, $jour), $part, $reculs);

        return CourbeChauffe::quotaRessourceEtendu($this->borner(CourbeChauffe::jourDeChauffeAvecReculs($effectifs, $reculs, $jour), Seuils::PALIER_MAX));
    }

    /**
     * Budget total du domaine d'après ses reculs (table P1-P8), ou null s'il n'a AUCUN recul daté d'au plus $jour
     * (comportement strictement inchangé). Le recul d'un domaine porte sur toutes ses boîtes.
     */
    private function plafondDomaineAvecReculs(string $ws, string $domaine, DateTimeImmutable $jour, float $part): ?int
    {
        $reculs = $this->depot->reculsDe($ws, BudgetChauffe::RESSOURCE_DOMAINE, $domaine, $jour);
        if ($reculs === []) {
            return null;
        }
        $effectifs = BudgetChauffe::joursEffectifs($this->depot->volumesRessource($ws, BudgetChauffe::RESSOURCE_DOMAINE, $domaine, $jour), $part, $reculs);

        return CourbeChauffe::quotaRessourceEtendu(CourbeChauffe::jourDeChauffeAvecReculs($effectifs, $reculs, $jour));
    }

    /**
     * Les portes SANS les quotas : fenêtre 8 h-19 h, homme mort, pauses, frein humain, expéditeur connu. Sert au rejeu
     * d'une clé déjà réservée (sa place est déjà comptée : rien à recompter), pour que le renvoi ne contourne aucune pause.
     * Motif de report, ou null si les portes sont ouvertes.
     */
    public function portes(MessageAEnvoyer $m, DateTimeImmutable $maintenant, ?string $fournisseur = null): ?string
    {
        $portes = $this->controler($m, $maintenant, $fournisseur);

        return is_string($portes) ? $portes : null;
    }

    /**
     * Ordre : fenêtre d'envoi, homme mort (toujours, dans la fenêtre), pauses, frein humain, expéditeur connu.
     *
     * @return string|array{ws: string, boite: string, humain: int, s: array<string, float>} motif de refus, ou les valeurs lues pour les quotas
     */
    private function controler(MessageAEnvoyer $m, DateTimeImmutable $maintenant, ?string $fournisseur): string|array
    {
        // Jamais d'envoi hors de la fenêtre [08:00, 19:00[ (Paris) : sans cela, l'homme mort ne jouerait pas.
        if (! Freins::dansFenetreEnvoi($maintenant)) {
            return self::HORS_FENETRE;
        }
        // INF-025 : sans appel à sante() OK depuis 15 minutes, TOUTES les files sont en pause (en permanence, dans la fenêtre).
        if (Freins::santeSilencieuse($this->depot->dernierBattement(), $maintenant)) {
            return 'pause:' . DecisionFrein::SANTE_SILENCIEUSE;
        }
        $ws = $m->workspaceId;
        $fournisseur ??= $this->resolveur->fournisseurDe($m->destinataire, $m->workspaceId);
        foreach ($this->depot->pausesActives($ws, $maintenant) as $p) {
            // Fournisseur INCONNU (DNS en échec) : toute pause de fournisseur le bloque (fail-closed).
            if ($p->portee === 'global' || $fournisseur === Fournisseur::INCONNU || $p->fournisseur === $fournisseur) {
                return 'pause:' . $p->motif;
            }
        }
        // ENV-FREINS : le domaine d'envoi de CE message est-il en pause ? Lui seul est bloqué ; les autres domaines continuent.
        $motifDomaine = $this->depot->domaineEnPause($ws, Fournisseur::domaine($m->expediteur));
        if ($motifDomaine !== null) {
            return 'pause:' . $motifDomaine;
        }
        // Après l'ouverture : seule la famille non mesurée attend. Ni l'essai aux témoins, ni les réponses écrites à la main.
        if ($this->mesure !== null && ! $m->essaiTemoin && ! $m->reponseManuelle && ! $this->socle->modeTemoins($ws) && $this->mesure->retient($ws, $fournisseur, $maintenant)) {
            return 'pause:' . self::TEMOINS_TROP_ANCIENS;
        }
        $s = $this->seuils($ws);
        $humain = $this->freinHumain($ws, $s, $maintenant);
        if ($humain === Freins::PAUSE) {
            return 'pause:' . DecisionFrein::REPONSES_NON_TRAITEES;
        }
        // Le quota se compte par boîte RÉELLE (`envoi_boites`), jamais par une chaîne libre : expéditeur inconnu = refus.
        $boite = $this->depot->boiteId($ws, $m->expediteur);
        if ($boite === null) {
            return self::EXPEDITEUR_INCONNU;
        }

        return ['ws' => $ws, 'boite' => $boite, 'humain' => $humain, 's' => $s];
    }

    /**
     * Boîte réelle et domaine d'envoi du message : conservés avec la réservation pour la compter dans les quotas.
     *
     * @return array{boite?: ?string, domaine?: ?string}
     */
    public function ressources(MessageAEnvoyer $m): array
    {
        return ['boite' => $this->depot->boiteId($m->workspaceId, $m->expediteur), 'domaine' => Fournisseur::domaine($m->expediteur)];
    }

    public function noter(MessageAEnvoyer $m, DateTimeImmutable $jour, ?string $fournisseur = null): void
    {
        $boite = $this->depot->boiteId($m->workspaceId, $m->expediteur)
            ?? throw new \LogicException('envoi accepté pour un expéditeur qui n\'est pas une boîte d\'envoi');
        $f = $fournisseur ?? $this->resolveur->fournisseurDe($m->destinataire, $m->workspaceId);
        $ip = $this->depotIps()->ipDuDomaine($m->workspaceId, Fournisseur::domaine($m->expediteur));
        // Boîte et IP dans la MÊME transaction : jamais l'un sans l'autre.
        DB::transaction(function () use ($m, $boite, $jour, $f, $ip): void {
            $this->depot->incrementer($m->workspaceId, $boite, $jour, $f, 'envoyes');
            if ($ip !== null) {
                $this->depot->incrementer($m->workspaceId, $ip, $jour, $f, 'envoyes', 1, BudgetChauffe::RESSOURCE_IP);
            }
        });
    }

    /** Un message est arrivé en indésirables chez un témoin : pause vers CE fournisseur seulement. */
    public function indesirableChezTemoin(string $ws, string $adresseTemoin, ?DateTimeImmutable $maintenant = null, ?string $auteur = null): bool
    {
        $f = $this->resolveur->fournisseurDe($adresseTemoin, $ws);
        // Témoin dont le fournisseur est introuvable : on ne peut pas cibler, donc pause GLOBALE (la plus stricte).
        $d = $f === Fournisseur::INCONNU ? new DecisionFrein(DecisionFrein::INDESIRABLE_TEMOIN) : Freins::indesirableTemoin($f);

        return $this->declarer($ws, $d, $maintenant ?? now()->toDateTimeImmutable(), $auteur);
    }

    /**
     * R17 : un constat de réputation « mauvaise » ouvre une pause vers CE fournisseur et l'alerte. Ne lève jamais rien.
     *
     * @return bool vrai si une pause neuve a été ouverte (false : une pause identique est déjà active)
     */
    public function reputationMauvaise(string $ws, string $fournisseur, ?DateTimeImmutable $maintenant = null, ?string $auteur = null): bool
    {
        $d = Freins::reputationMauvaise('mauvaise', $fournisseur);

        return $d !== null && $this->declarer($ws, $d, $maintenant ?? now()->toDateTimeImmutable(), $auteur);
    }

    /**
     * Évalue tous les freins mesurables pour la journée de $maintenant et ouvre les pauses.
     *
     * @return list<DecisionFrein> les freins qui ont ouvert une pause neuve
     */
    public function evaluer(string $ws, DateTimeImmutable $maintenant): array
    {
        $jour = JourEnvoi::de($maintenant);
        $s = $this->seuils($ws);
        $sept = $this->depot->totaux7Jours($ws, $jour, BudgetChauffe::RESSOURCE_DOMAINE);
        $decisions = array_filter([
            Freins::rebondsDurs($sept['envoyes'], $sept['rebonds_durs'], $this->depot->totauxDuJour($ws, $jour, BudgetChauffe::RESSOURCE_DOMAINE)['rebonds_durs'], $s['rebonds_durs_taux_max'], (int) $s['rebonds_durs_jour_max']),
        ]);

        // Plaintes : on ne recompte pas celles qu'un arrêt de 48 h a déjà consommées.
        $plainte = Freins::plaintes($this->depot->plaintes7Jours($ws, $jour, $this->depot->derniereOuverture($ws, DecisionFrein::PLAINTES_ARRET)));
        if ($plainte?->motif === DecisionFrein::PLAINTES_ARRET) {
            $decisions[] = $plainte;
        } elseif ($plainte !== null) {
            $this->alerterUneFoisParJour($ws, 'plainte_relecture', $jour, 'Plainte reçue : relecture demandée' . self::espaceCourt($ws), 'Une plainte est arrivée sur les 7 derniers jours : le palier de chauffe est tenu. Relire le contenu et la cible avant de poursuivre.');
        }
        if ($this->freinHumain($ws, $s, $maintenant) === Freins::PAUSE) {
            $decisions[] = new DecisionFrein(DecisionFrein::REPONSES_NON_TRAITEES);
        }
        foreach (Fournisseur::TOUS as $f) {
            // Fenêtres COMPLÈTES seulement (jours révolus) : la dernière fournée complète contre les 3 d'avant.
            // Limite documentée : un événement de retour ne porte pas la date d'envoi du message d'origine, donc
            // une réponse est comptée le jour où elle est traitée (pas sur la fournée qui l'a provoquée).
            $fournees = $this->depot->fourneesPrecedentes($ws, $f, $jour, Seuils::REPONSE_FOURNEES_COMPAREES + 1);
            $d = Freins::reponsesEnBaisse(
                $f,
                $fournees[0] ?? ['envoyes' => 0, 'reponses' => 0],
                array_slice($fournees, 1),
                $s['reponse_ratio_min'],
            );
            if ($d !== null) {
                $decisions[] = $d;
            }
        }
        // Reports > 20 % sur 1 h : pause de CE fournisseur seulement (la source des reports est une dette, voir LecteurReports).
        foreach (Fournisseur::TOUS as $f) {
            $r = $this->reports->sur1Heure($ws, $f, $maintenant);
            $d = Freins::reportsEnHausse($f, $r['envoyes'], $r['reports']);
            if ($d !== null) {
                $decisions[] = $d;
            }
        }
        // Tableau de bord non validé : ALERTE seulement (l'arrêt, lui, vient de l'homme mort INF-025).
        if (Freins::hommeMort($this->depot->derniereValidation($ws), $maintenant, (int) $s['homme_mort_jours']) !== null) {
            $this->alerterUneFoisParJour($ws, 'tableau_non_valide_alerte', $jour, 'Tableau de bord d’envoi non validé' . self::espaceCourt($ws), 'Le tableau de bord n’a pas été validé depuis ' . (int) $s['homme_mort_jours'] . ' jours (ou jamais). L’envoi n’est pas arrêté : valider par envoi:valider-tableau.');
        }

        $this->evaluerDomaines($ws, $maintenant);
        $ouvertes = array_values(array_filter($decisions, fn (DecisionFrein $d): bool => $this->declarer($ws, $d, $maintenant)));
        // Le journal du palier en dernier et à part : s'il échoue, les freins sont déjà posés (le palier reste à 3).
        try {
            $this->constaterPalier($ws, $jour);
        } catch (\Throwable $e) {
            Log::error('[ENVOI] journal du palier de chauffe non écrit.', ['workspace' => $ws, 'exception' => $e::class]);
        }

        $this->alerterMesure($ws, $maintenant);

        return $ouvertes;
    }

    /**
     * ENV-FREINS : freins PAR DOMAINE, en taux, en plus du frein global (qui reste actif, inchangé). Un domaine fautif passe en
     * pause seul ; la décision est prise sur ses propres chiffres, jamais sur ceux des autres.
     *
     * @return list<string> domaines mis en pause par cette évaluation
     */
    public function evaluerDomaines(string $ws, DateTimeImmutable $maintenant): array
    {
        $jour = JourEnvoi::de($maintenant);
        $pauses = [];
        foreach (array_keys($this->depot->domainesDeLEspace($ws, $jour)) as $domaine) {
            $motif = FreinsDomaine::decider($this->depot->mesuresDomaine($ws, $domaine, $jour));
            if ($motif !== null && $this->pauserDomaine($ws, $domaine, $motif, 'freins', $maintenant)) {
                $pauses[] = $domaine;
            }
        }

        return $pauses;
    }

    /** Un message est arrivé en indésirables chez un témoin du DOMAINE d'envoi : ce domaine seul en pause. */
    public function indesirableTemoinDomaine(string $ws, string $domaine, ?DateTimeImmutable $maintenant = null, ?string $auteur = null): bool
    {
        return $this->pauserDomaine($ws, $domaine, DecisionFrein::DOMAINE_TEMOIN, $auteur ?? 'freins', $maintenant ?? now()->toDateTimeImmutable());
    }

    /**
     * Relève des témoins : NOTRE message (identifié par son injection) est en indésirables. Le domaine d'envoi réservé pour cette
     * injection (journal) est mis en pause seul. Injection sans domaine connu : aucune pause de domaine (la pause du fournisseur,
     * posée par {@see self::indesirableChezTemoin}, reste le seul effet).
     */
    public function indesirableTemoinParInjection(string $ws, string $idInjection, ?DateTimeImmutable $maintenant = null, ?string $auteur = null): bool
    {
        $domaine = $this->depot->domaineDeLInjection($ws, $idInjection);

        return $domaine !== null && $this->indesirableTemoinDomaine($ws, $domaine, $maintenant, $auteur);
    }

    private function pauserDomaine(string $ws, string $domaine, string $motif, string $auteur, DateTimeImmutable $maintenant): bool
    {
        if (! $this->depot->pauseDomaine($ws, $domaine, $motif, $auteur, JourEnvoi::de($maintenant))) {
            return false;
        }
        $this->alerte?->envoyer("Envoi en pause pour le domaine {$domaine} : {$motif}" . self::espaceCourt($ws), 'Un frein automatique a mis CE domaine en pause ; les autres continuent. Traiter la cause (textes, liste, réputation), puis lever par envoi:domaine-lever-pause.', 'envoi', 'critique');
        $this->reculerDomaine($ws, strtolower($domaine), $motif, $maintenant);

        return true;
    }

    /**
     * Réglage au-dessus du palier 3 : le domaine qu'un frein vient de mettre en pause recule aussi d'un palier, une fois
     * par jour. Le réglage suffit, même sans relèvement journalisé (un recul ne fait jamais monter). En P1, rien à faire.
     * La pause est déjà posée : un échec ici ne la retire pas et n'empêche pas d'évaluer les autres domaines.
     */
    private function reculerDomaine(string $ws, string $domaine, string $motif, DateTimeImmutable $maintenant): void
    {
        if ($this->palierRegle() <= Seuils::PALIER_MAX) {
            return;
        }
        $jour = JourEnvoi::de($maintenant);
        try {
            // Ensemble : jamais un recul sans sa ligne au journal.
            DB::transaction(function () use ($ws, $domaine, $motif, $jour): void {
                if ($this->depot->reculer($ws, BudgetChauffe::RESSOURCE_DOMAINE, $domaine, $motif, 'automatique', $jour)) {
                    $this->socle->journaliser($ws, 'chauffe_recul_auto', 'automatique', ['domaine' => $domaine, 'motif' => $motif], $jour);
                }
            });
        } catch (ReculRefuse) {
            // Déjà au palier le plus bas : la pause suffit.
        } catch (\Throwable $e) {
            Log::error('[ENVOI] recul automatique non écrit.', ['workspace' => $ws, 'exception' => $e::class]);
        }
    }

    /**
     * Jour de chauffe EFFECTIF de la boîte, par la table étendue P1-P8 AVEC les reculs de son domaine, puis borné au
     * dernier jour du palier {@see Seuils::PALIER_MAX} (ou du constructeur). « Palier tenu » tant qu'une plainte
     * récente (7 jours) est dans la fenêtre, appliqué au même jour borné.
     *
     * @param  array{palier: int, releve: ?DateTimeImmutable}  $montee
     */
    private function jourDeChauffe(string $ws, string $boite, string $expediteur, DateTimeImmutable $jour, float $part, array $montee): int
    {
        $reculs = $this->depot->reculsDe($ws, BudgetChauffe::RESSOURCE_DOMAINE, Fournisseur::domaine($expediteur), $jour);
        ['palier' => $palier, 'releve' => $releve] = $montee;
        $volumes = $this->depot->volumesParJour($ws, $boite, $jour, BudgetChauffe::RESSOURCE_DOMAINE);
        $jours = CourbeChauffe::joursEffectifs($volumes, $part, false, $reculs, $releve);
        $jc = $this->borner(CourbeChauffe::jourDeChauffeAvecReculs($jours, $reculs, $jour, null, $releve), $palier);
        // Fin de blocage sans saut, au-dessus du palier 3 seulement (au défaut : rien ne change). Ne sert qu'à baisser.
        $plaintes = $palier > Seuils::PALIER_MAX ? $this->depot->joursPlainte($ws, $jour) : [];
        if ($plaintes !== []) {
            $tenus = CourbeChauffe::joursEffectifs($volumes, $part, false, $reculs, $releve, $plaintes);
            $jc = min($jc, $this->borner(CourbeChauffe::jourDeChauffeAvecReculs($tenus, $reculs, $jour, null, $releve, $plaintes), $palier));
        }
        $plainte = $this->depot->dernierJourPlainte($ws, $jour);
        if ($plainte === null) {
            return $jc;
        }
        $fin = $this->finDuPalierEtendu(CourbeChauffe::jourDeChauffeAvecReculs($jours, $reculs, $plainte, null, $releve));

        return $fin === null ? $jc : min($jc, $fin);
    }

    /** Borne le jour au dernier jour du palier maximal autorisé ; palier max sans fin = pas de borne. */
    private function borner(int $jour, int $palier): int
    {
        $max = max(1, min($palier, count(CourbeChauffe::PALIERS_ETENDUS)));
        $fin = CourbeChauffe::PALIERS_ETENDUS[$max - 1]['jusqua'];

        return $fin === null ? $jour : min($jour, $fin);
    }

    private function finDuPalierEtendu(int $jour): ?int
    {
        foreach (CourbeChauffe::PALIERS_ETENDUS as $ligne) {
            if ($ligne['jusqua'] === null || $jour <= $ligne['jusqua']) {
                return $ligne['jusqua'];
            }
        }

        return null;
    }

    private function declarer(string $ws, DecisionFrein $d, DateTimeImmutable $maintenant, ?string $auteur = null): bool
    {
        $manuelle = $this->depot->derniereLeveeManuelle($ws, $d->motif, $d->fournisseur);
        if (! $this->depot->ouvrirPause($ws, $d->motif, $d->fournisseur, $maintenant, $d->dureeHeures)) {
            return false;
        }
        $details = ['motif' => $d->motif, 'fournisseur' => $d->fournisseur, 'duree_heures' => $d->dureeHeures];
        if ($d->motif === DecisionFrein::PLAINTES_ARRET) {
            // Plaintes du jour à l'instant de l'arrêt : celles d'après ne seront pas ignorées au recomptage.
            $details['plaintes_jour'] = $this->depot->totauxDuJour($ws, JourEnvoi::de($maintenant), BudgetChauffe::RESSOURCE_DOMAINE)['plaintes'];
        }
        if ($manuelle !== null) {
            $details['rouvert_apres_levee_par'] = $manuelle['par'];
        }
        $this->socle->journaliser($ws, 'pause_auto', $auteur !== null && $auteur !== '' ? $auteur : 'freins', $details, JourEnvoi::de($maintenant));
        $corps = $d->dureeHeures !== null
            ? "Un frein automatique a mis l’envoi en pause pour {$d->dureeHeures} h (elle expire d’elle-même). Vérifier le tableau de bord."
            : 'Un frein automatique a mis l’envoi en pause. Vérifier le tableau de bord, puis lever la pause par envoi:lever-pause.';
        if ($manuelle !== null) {
            $corps .= " Ce frein avait été levé à la main (par {$manuelle['par']}, le {$manuelle['le']}) et se rouvre : la cause n’a pas disparu. Ne pas relever la pause sans l’avoir traitée.";
        }
        $this->alerte?->envoyer(
            'Envoi en pause' . ($d->fournisseur !== null ? ' vers ' . $d->fournisseur : '') . ' : ' . $d->motif . ($manuelle !== null ? ' (frein levé à la main, rouvert)' : '') . self::espaceCourt($ws),
            $corps,
            'envoi',
            'critique',
        );

        return true;
    }

    /** Sans alerte, l'arrêt d'une famille serait silencieux : le dernier jour valable, puis à l'arrêt, une par jour et par famille. */
    private function alerterMesure(string $ws, DateTimeImmutable $maintenant): void
    {
        // Dans la fenêtre seulement : à minuit, la relève du jour n'a pas encore écrit ses preuves.
        if ($this->mesure === null || ! Freins::dansFenetreEnvoi($maintenant) || $this->socle->modeTemoins($ws)) {
            return;
        }
        $jour = JourEnvoi::de($maintenant);
        $geste = ' Envoyer l’essai (envoi:temoins-envoyer), regarder les boîtes, saisir le constat (envoi:temoins-journee).';
        $ou = self::espaceCourt($ws);
        foreach ($this->mesure->dernierJourValable($ws, $maintenant) as $famille => $dernier) {
            $nom = ['gmail' => 'Google', 'microsoft' => 'Microsoft', 'autre' => 'Yahoo, Orange et les autres messageries'][$famille];
            if ($dernier === null) {
                $this->alerterUneFoisParJour($ws, 'temoins_alerte_arret_' . $famille, $jour, 'Témoins : envois arrêtés vers ' . $nom . $ou, 'La mesure est trop ancienne : les envois vers ' . $nom . ' attendent.' . $geste);
            } elseif ($dernier === $jour->format('Y-m-d')) {
                $this->alerterUneFoisParJour($ws, 'temoins_alerte_dernier_jour_' . $famille, $jour, 'Témoins : dernier jour valable pour ' . $nom . $ou, 'Sans nouvelle mesure, les envois vers ' . $nom . ' s’arrêtent demain.' . $geste);
            }
        }
    }

    /** Identifiant court d'espace à mettre dans le TITRE : le regroupement des alertes ne compare pas le corps. */
    private static function espaceCourt(string $ws): string
    {
        return ' (espace ' . substr($ws, 0, 8) . ')';
    }

    private function alerterUneFoisParJour(string $ws, string $commande, DateTimeImmutable $jour, string $titre, string $corps): void
    {
        if ($this->depot->dejaJournaliseLe($ws, $commande, $jour)) {
            return;
        }
        $this->socle->journaliser($ws, $commande, 'freins', [], $jour);
        $this->alerte?->envoyer($titre, $corps, 'envoi', 'critique');
    }

    /**
     * Frein humain aux seuils proportionnels au volume d'envois des 7 derniers jours (jamais plus lâche que la table fixe).
     *
     * @param  array<string, float>  $s
     */
    private function freinHumain(string $ws, array $s, DateTimeImmutable $maintenant): int
    {
        $envoyes = $this->depot->totaux7Jours($ws, JourEnvoi::de($maintenant), BudgetChauffe::RESSOURCE_DOMAINE)['envoyes'];
        $seuils = Freins::seuilsHumains($envoyes, (int) $s['humain_pause_a']);

        return Freins::freinHumain($this->depot->reponsesEnAttente($ws), $seuils['pause'], $seuils['ralentir']);
    }

    /** @return array{rebonds_durs_taux_max: float, rebonds_durs_jour_max: float, homme_mort_jours: float, humain_pause_a: float, reponse_ratio_min: float, jour_effectif_part: float} */
    private function seuils(string $ws): array
    {
        return [
            'rebonds_durs_taux_max' => Seuils::resserre('rebonds_durs_taux_max', Seuils::REBONDS_DURS_TAUX_MAX, $this->depot->seuil($ws, 'rebonds_durs_taux_max')),
            'rebonds_durs_jour_max' => Seuils::resserre('rebonds_durs_jour_max', Seuils::REBONDS_DURS_JOUR_MAX, $this->depot->seuil($ws, 'rebonds_durs_jour_max')),
            'homme_mort_jours' => Seuils::resserre('homme_mort_jours', Seuils::HOMME_MORT_JOURS, $this->depot->seuil($ws, 'homme_mort_jours')),
            'humain_pause_a' => Seuils::resserre('humain_pause_a', Seuils::HUMAIN_PAUSE_A, $this->depot->seuil($ws, 'humain_pause_a')),
            'reponse_ratio_min' => Seuils::resserre('reponse_ratio_min', Seuils::REPONSE_RATIO_MIN, $this->depot->seuil($ws, 'reponse_ratio_min')),
            'jour_effectif_part' => Seuils::resserre('jour_effectif_part', Seuils::JOUR_EFFECTIF_PART, $this->depot->seuil($ws, 'jour_effectif_part')),
        ];
    }
}
