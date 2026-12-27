<?php

namespace App\Envoi\Chauffe;

use App\Envoi\Exceptions\ReculRefuse;
use App\Envoi\JourEnvoi;
use App\Envoi\Reglages\DepotReglages;
use App\Envoi\Reponses\ServiceReponses;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Lecture/écriture Postgres (RLS par espace) des compteurs, pauses et seuils. Aucune suppression de ligne. */
final class DepotChauffe
{
    public const COLONNES = ['envoyes', 'rebonds_durs', 'plaintes', 'reponses'];

    /** Un retour ne dit pas de quelle boîte il vient : il s'écrit sous cette boîte fictive (les freins comptent par espace et fournisseur). */
    public const BOITE_RETOURS = '(retours)';

    /**
     * Seul point d'entrée de lecture de `envoi_chauffe_jours` : K8 sépare la chauffe de l'IP de celle du domaine,
     * et les compteurs d'IP ne doivent jamais gonfler les totaux, les freins ni les quotas du domaine.
     */
    private function lignesChauffe(string $ressourceType): Builder
    {
        return DB::table('envoi_chauffe_jours')->where('ressource_type', $ressourceType);
    }

    /**
     * Clé `boite` sous laquelle une ressource s'écrit : les IP vivent sous `ip:<ref>`, jamais sous un identifiant de boîte.
     * L'unicité (workspace, boite, jour, fournisseur) ne peut donc pas fusionner un compteur d'IP dans une ligne domaine
     * (et un CHECK en base interdit `ip` hors de ce préfixe). Ajout seul : aucune contrainte existante n'est retirée.
     */
    public static function cleRessource(string $ressourceType, string $boite): string
    {
        return $ressourceType === BudgetChauffe::RESSOURCE_IP ? 'ip:' . $boite : $boite;
    }

    /**
     * Jours (Paris) où la boîte a réellement envoyé, STRICTEMENT avant $jour : la matière des jours EFFECTIFS.
     *
     * @return list<DateTimeImmutable>
     */
    public function joursAvecEnvoi(string $ws, string $boite, DateTimeImmutable $jour): array
    {
        $jours = WorkspaceContext::run($ws, fn () => $this->lignesChauffe(BudgetChauffe::RESSOURCE_DOMAINE)
            ->where('workspace_id', $ws)->where('boite', $boite)->where('jour', '<', $jour->format('Y-m-d'))
            ->groupBy('jour')->havingRaw('SUM(envoyes) > 0')->orderBy('jour')->pluck('jour'));

        return array_values($jours->map(fn ($j): DateTimeImmutable => new DateTimeImmutable((string) $j, new \DateTimeZone(JourEnvoi::FUSEAU)))->all());
    }

    /**
     * Messages envoyés par jour (Paris), STRICTEMENT avant $jour, avec au moins un envoi : la matière de
     * {@see CourbeChauffe::joursEffectifs()}.
     *
     * @return array<string, int>
     */
    public function volumesParJour(string $ws, string $boite, DateTimeImmutable $jour, string $ressourceType): array
    {
        $l = WorkspaceContext::run($ws, fn () => $this->lignesChauffe($ressourceType)
            ->where('workspace_id', $ws)->where('boite', self::cleRessource($ressourceType, $boite))->where('jour', '<', $jour->format('Y-m-d'))
            ->groupBy('jour')->havingRaw('SUM(envoyes) > 0')->orderBy('jour')
            ->selectRaw('jour, SUM(envoyes) AS n')->get());
        $v = [];
        foreach ($l as $r) {
            $v[(string) $r->jour] = (int) $r->n;
        }

        return $v;
    }

    /**
     * Messages envoyés par jour (Paris), STRICTEMENT avant $jour, par un NOM DE DOMAINE : somme de toutes les boîtes de
     * l'espace qui le partagent (même jointure que {@see self::envoyesDomaine()}). La pseudo-boîte des retours n'y est jamais.
     *
     * @return array<string, int>
     */
    public function volumesParJourDomaine(string $ws, string $domaine, DateTimeImmutable $jour): array
    {
        $l = WorkspaceContext::run($ws, fn () => $this->lignesDomaineParBoite($ws)->where('c.boite', '<>', self::BOITE_RETOURS)
            ->where('c.jour', '<', $jour->format('Y-m-d'))->whereRaw("split_part(lower(b.adresse), '@', 2) = ?", [strtolower($domaine)])
            ->groupBy('c.jour')->havingRaw('SUM(c.envoyes) > 0')->orderBy('c.jour')
            ->selectRaw('c.jour AS jour, SUM(c.envoyes) AS n')->get());
        $v = [];
        foreach ($l as $r) {
            $v[(string) $r->jour] = (int) $r->n;
        }

        return $v;
    }

    /**
     * Volumes par jour d'UNE ressource nommée (IP ou domaine), STRICTEMENT avant $jour : UNE SEULE source pour le recul,
     * l'écran et la garde. Pour un domaine : lignes écrites sous le nom du domaine + boîtes sommées.
     *
     * @return array<string, int>
     */
    public function volumesRessource(string $ws, string $type, string $ressource, DateTimeImmutable $jour): array
    {
        $volumes = $this->volumesParJour($ws, $ressource, $jour, $type);
        if ($type === BudgetChauffe::RESSOURCE_DOMAINE) {
            foreach ($this->volumesParJourDomaine($ws, $ressource, $jour) as $j => $n) { // nom de domaine : boîtes sommées
                $volumes[$j] = ($volumes[$j] ?? 0) + $n;
            }
        }

        return $volumes;
    }

    /**
     * Noms de domaine d'envoi de l'espace avec leurs envois du jour (une ligne par domaine, boîtes sommées).
     *
     * @return array<string, int> domaine => envoyés à $jour
     */
    public function domainesDeLEspace(string $ws, DateTimeImmutable $jour): array
    {
        $l = WorkspaceContext::run($ws, fn () => $this->lignesDomaineParBoite($ws)->where('c.boite', '<>', self::BOITE_RETOURS)
            ->whereRaw("split_part(lower(b.adresse), '@', 2) <> ''")
            ->groupByRaw("split_part(lower(b.adresse), '@', 2)")->orderByRaw("split_part(lower(b.adresse), '@', 2)")
            ->selectRaw("split_part(lower(b.adresse), '@', 2) AS domaine, COALESCE(SUM(c.envoyes) FILTER (WHERE c.jour = ?), 0) AS n", [$jour->format('Y-m-d')])->get());
        $r = [];
        foreach ($l as $x) {
            $r[(string) $x->domaine] = (int) $x->n;
        }

        return $r;
    }

    /**
     * Identifiant de la boîte d'envoi (`envoi_boites`) de cette adresse expéditeur dans cet espace, ou null
     * (expéditeur inconnu : `a+1@dom`, « Nom <a@dom> »… ne sont PAS des boîtes). Comparaison exacte, casse ignorée.
     */
    public function boiteId(string $ws, string $expediteur): ?string
    {
        $id = WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')
            ->where('workspace_id', $ws)->whereRaw('lower(adresse) = ?', [GardeChauffe::boite($expediteur)])
            ->orderBy('cree_le')->orderBy('id')->value('id'));

        return is_string($id) ? $id : null;
    }

    /** Seule jointure compteurs de domaine / boîtes (alias c = compteur, b = boîte) : filtre `ressource_type` et espace posés ici. */
    private function lignesDomaineParBoite(string $ws): Builder
    {
        return DB::table('envoi_chauffe_jours as c')
            ->join('envoi_boites as b', fn ($j) => $j->on('b.workspace_id', '=', 'c.workspace_id')->whereRaw('b.id::TEXT = c.boite'))
            ->where('c.workspace_id', $ws)->where('c.ressource_type', BudgetChauffe::RESSOURCE_DOMAINE);
    }

    /** Messages envoyés ce jour-là par TOUTES les boîtes de l'espace qui partagent ce domaine d'envoi. */
    public function envoyesDomaine(string $ws, string $domaine, DateTimeImmutable $jour): int
    {
        return (int) WorkspaceContext::run($ws, fn () => $this->lignesDomaineParBoite($ws)->where('c.jour', $jour->format('Y-m-d'))
            ->whereRaw("split_part(lower(b.adresse), '@', 2) = ?", [$domaine])->sum('c.envoyes'));
    }

    /**
     * Chiffres de chaque boîte (domaine) sur les 7 jours glissants se terminant à $jour, et du jour même : lecture seule de l'écran de santé.
     *
     * @return array<string, \stdClass> clé = identifiant de boîte ; propriétés e7, r7, a7 (7 jours : envoyés, rebonds durs, réponses) et e1 (envoyés du jour)
     */
    public function chiffresParBoite(string $ws, DateTimeImmutable $jour): array
    {
        return WorkspaceContext::run($ws, fn () => $this->lignesChauffe(BudgetChauffe::RESSOURCE_DOMAINE)->where('workspace_id', $ws)
            ->whereBetween('jour', [$this->debutFenetre($jour)->format('Y-m-d'), $jour->format('Y-m-d')])->groupBy('boite')
            ->selectRaw('boite, COALESCE(SUM(envoyes),0) e7, COALESCE(SUM(rebonds_durs),0) r7, COALESCE(SUM(reponses),0) a7, COALESCE(SUM(envoyes) FILTER (WHERE jour = ?),0) e1', [$jour->format('Y-m-d')])
            ->get()->keyBy('boite')->all());
    }

    /**
     * Messages envoyés par jour entre deux jours (inclus), toutes boîtes.
     *
     * @return array<string, int> jour (Y-m-d) => envoyés ; les jours sans ligne sont absents
     */
    public function envoyesParJour(string $ws, DateTimeImmutable $debut, DateTimeImmutable $fin): array
    {
        return array_map('intval', WorkspaceContext::run($ws, fn () => $this->lignesChauffe(BudgetChauffe::RESSOURCE_DOMAINE)->where('workspace_id', $ws)
            ->whereBetween('jour', [$debut->format('Y-m-d'), $fin->format('Y-m-d')])->groupBy('jour')->selectRaw('jour, SUM(envoyes) n')->pluck('n', 'jour')->all()));
    }

    public function envoyesBoite(string $ws, string $boite, DateTimeImmutable $jour): int
    {
        return (int) WorkspaceContext::run($ws, fn () => $this->lignesChauffe(BudgetChauffe::RESSOURCE_DOMAINE)
            ->where('workspace_id', $ws)->where('boite', $boite)
            ->where('jour', $jour->format('Y-m-d'))->sum('envoyes'));
    }

    /** Messages envoyés ce jour-là par UNE IP d'envoi (compteur `ip:<ref>`), tous les domaines qui la partagent. */
    public function envoyesIp(string $ws, string $ref, DateTimeImmutable $jour): int
    {
        return (int) WorkspaceContext::run($ws, fn () => $this->lignesChauffe(BudgetChauffe::RESSOURCE_IP)
            ->where('workspace_id', $ws)->where('boite', self::cleRessource(BudgetChauffe::RESSOURCE_IP, $ref))
            ->where('jour', $jour->format('Y-m-d'))->sum('envoyes'));
    }

    /** Adaptateur (`faux`, `kumo`, `smtp`) du domaine d'envoi dans cet espace, ou null si le domaine n'est pas inscrit. */
    public function adaptateurDuDomaine(string $ws, string $domaine): ?string
    {
        $a = WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->where('nom', $domaine)->value('adaptateur'));

        return is_string($a) ? $a : null;
    }

    public function incrementer(string $ws, string $boite, DateTimeImmutable $jour, string $fournisseur, string $colonne, int $n = 1, string $ressourceType = BudgetChauffe::RESSOURCE_DOMAINE): void
    {
        if (! BudgetChauffe::typeValide($ressourceType)) {
            throw new \InvalidArgumentException('type de ressource inconnu');
        }
        if ($fournisseur === Fournisseur::INCONNU) {
            $fournisseur = Fournisseur::AUTRE; // résolution impossible : compté sous « autre » (le blocage, lui, est fait par la garde)
        }
        if (! in_array($colonne, self::COLONNES, true) || ! in_array($fournisseur, Fournisseur::TOUS, true)) {
            throw new \InvalidArgumentException('colonne ou fournisseur inconnu');
        }
        WorkspaceContext::run($ws, fn () => DB::statement(
            "INSERT INTO envoi_chauffe_jours (workspace_id, boite, jour, fournisseur, ressource_type, {$colonne}) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (workspace_id, boite, jour, fournisseur)
             DO UPDATE SET {$colonne} = envoi_chauffe_jours.{$colonne} + EXCLUDED.{$colonne}, mis_a_jour_le = now()",
            [$ws, self::cleRessource($ressourceType, $boite), $jour->format('Y-m-d'), $fournisseur, $ressourceType, $n],
        ));
    }

    /** @return array{envoyes: int, rebonds_durs: int, plaintes: int, reponses: int} tous fournisseurs si $fournisseur est null */
    public function totauxDuJour(string $ws, DateTimeImmutable $jour, string $ressourceType, ?string $fournisseur = null): array
    {
        $l = WorkspaceContext::run($ws, function () use ($ws, $jour, $fournisseur, $ressourceType) {
            $q = $this->lignesChauffe($ressourceType)->where('workspace_id', $ws)->where('jour', $jour->format('Y-m-d'));
            if ($fournisseur !== null) {
                $q->where('fournisseur', $fournisseur);
            }

            return $q->selectRaw('COALESCE(SUM(envoyes),0) e, COALESCE(SUM(rebonds_durs),0) r, COALESCE(SUM(plaintes),0) p, COALESCE(SUM(reponses),0) a')->first();
        });

        return self::totauxDe($l);
    }

    /**
     * Totaux des 7 jours glissants se terminant à $jour (inclus).
     *
     * @return array{envoyes: int, rebonds_durs: int, plaintes: int, reponses: int}
     */
    public function totaux7Jours(string $ws, DateTimeImmutable $jour, string $ressourceType): array
    {
        $l = WorkspaceContext::run($ws, fn () => $this->lignesChauffe($ressourceType)->where('workspace_id', $ws)
            ->whereBetween('jour', [$this->debutFenetre($jour)->format('Y-m-d'), $jour->format('Y-m-d')])
            ->selectRaw('COALESCE(SUM(envoyes),0) e, COALESCE(SUM(rebonds_durs),0) r, COALESCE(SUM(plaintes),0) p, COALESCE(SUM(reponses),0) a')->first());

        return self::totauxDe($l);
    }

    /**
     * Plaintes des 7 jours glissants, sans celles qu'un arrêt de 48 h a déjà « consommées » : les jours APRÈS
     * $apres, plus les plaintes arrivées le jour même de l'arrêt APRÈS son ouverture (le journal de l'arrêt
     * garde le nombre de plaintes du jour à l'instant de l'ouverture ; sans cette trace, tout le jour est consommé).
     */
    public function plaintes7Jours(string $ws, DateTimeImmutable $jour, ?DateTimeImmutable $apres = null): int
    {
        $debut = $this->debutFenetre($jour)->format('Y-m-d');
        $fin = $jour->format('Y-m-d');
        $somme = fn (?string $apresJour, ?string $egal = null): int => (int) WorkspaceContext::run($ws, fn () => $this->lignesChauffe(BudgetChauffe::RESSOURCE_DOMAINE)
            ->where('workspace_id', $ws)->whereBetween('jour', [$debut, $fin])
            ->when($apresJour !== null, fn ($q) => $q->where('jour', '>', $apresJour))
            ->when($egal !== null, fn ($q) => $q->where('jour', $egal))
            ->sum('plaintes'));
        if ($apres === null) {
            return $somme(null);
        }
        $jourArret = $apres->format('Y-m-d');
        $consommees = $this->plaintesDuJourALOuvertureDeLArret($ws, $jourArret);
        $memeJour = $consommees === null ? 0 : max(0, $somme(null, $jourArret) - $consommees);

        return $somme($jourArret) + $memeJour;
    }

    /** Plaintes du jour de l'arrêt, telles qu'elles étaient à son ouverture (trace du journal), ou null si inconnu. */
    private function plaintesDuJourALOuvertureDeLArret(string $ws, string $jourArret): ?int
    {
        $d = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $ws)->where('commande', 'pause_auto')->where('jour', $jourArret)
            ->whereRaw("details::jsonb->>'motif' = ?", [DecisionFrein::PLAINTES_ARRET])
            ->whereRaw("jsonb_exists(details::jsonb, 'plaintes_jour')")
            ->orderByDesc('id')->value('details'));
        if (! is_string($d)) {
            return null;
        }
        $n = json_decode($d, true)['plaintes_jour'] ?? null;

        return is_int($n) ? $n : null;
    }

    /**
     * Dernière pause de ce frein LEVÉE À LA MAIN (hors expiration) : {par, le}, ou null. Sert au message
     * « ce frein se rouvre alors qu'il a été levé à la main ».
     *
     * @return array{par: string, le: string}|null
     */
    public function derniereLeveeManuelle(string $ws, string $motif, ?string $fournisseur): ?array
    {
        $l = WorkspaceContext::run($ws, fn () => DB::table('envoi_pauses')
            ->where('workspace_id', $ws)->where('motif', $motif)->whereNotNull('levee_le')
            ->where(fn ($q) => $q->whereNull('levee_par')->orWhere('levee_par', '<>', 'expiration'))
            ->when($fournisseur === null, fn ($q) => $q->whereNull('fournisseur'), fn ($q) => $q->where('fournisseur', $fournisseur))
            ->orderByDesc('levee_le')->first(['levee_par', 'levee_le']));

        return $l === null ? null : ['par' => (string) ($l->levee_par ?? 'inconnu'), 'le' => (string) $l->levee_le];
    }

    /** Dernier jour (7 jours glissants) où une plainte est arrivée, ou null. */
    public function dernierJourPlainte(string $ws, DateTimeImmutable $jour): ?DateTimeImmutable
    {
        $j = WorkspaceContext::run($ws, fn () => $this->lignesChauffe(BudgetChauffe::RESSOURCE_DOMAINE)->where('workspace_id', $ws)->where('plaintes', '>', 0)
            ->whereBetween('jour', [$this->debutFenetre($jour)->format('Y-m-d'), $jour->format('Y-m-d')])->max('jour'));

        return $j === null ? null : new DateTimeImmutable((string) $j, new \DateTimeZone(JourEnvoi::FUSEAU));
    }

    /**
     * TOUS les jours de plainte de l'espace jusqu'à $jour inclus : la montée tenue se rejoue depuis l'origine.
     *
     * @return list<DateTimeImmutable>
     */
    public function joursPlainte(string $ws, DateTimeImmutable $jour): array
    {
        $jours = WorkspaceContext::run($ws, fn () => $this->lignesChauffe(BudgetChauffe::RESSOURCE_DOMAINE)->where('workspace_id', $ws)->where('plaintes', '>', 0)
            ->where('jour', '<=', $jour->format('Y-m-d'))->distinct()->orderBy('jour')->pluck('jour'));

        return array_values($jours->map(fn ($j): DateTimeImmutable => new DateTimeImmutable((string) $j, new \DateTimeZone(JourEnvoi::FUSEAU)))->all());
    }

    private function debutFenetre(DateTimeImmutable $jour): DateTimeImmutable
    {
        return $jour->modify('-' . (Seuils::FENETRE_JOURS - 1) . ' days');
    }

    /**
     * Les $n fournées (jours avec envois) d'un fournisseur AVANT $jour, les plus récentes d'abord.
     *
     * @return list<array{envoyes: int, reponses: int}>
     */
    public function fourneesPrecedentes(string $ws, string $fournisseur, DateTimeImmutable $jour, int $n): array
    {
        $lignes = WorkspaceContext::run($ws, fn () => $this->lignesChauffe(BudgetChauffe::RESSOURCE_DOMAINE)
            ->where('workspace_id', $ws)->where('fournisseur', $fournisseur)->where('jour', '<', $jour->format('Y-m-d'))
            ->groupBy('jour')->havingRaw('SUM(envoyes) > 0')->orderByDesc('jour')->limit($n)
            ->selectRaw('SUM(envoyes) e, SUM(reponses) a')->get());

        return array_values($lignes->map(fn ($l): array => ['envoyes' => (int) $l->e, 'reponses' => (int) $l->a])->all());
    }

    /**
     * Pauses actives à $maintenant : non levées ET non expirées. Une pause d'absence prévue ne retient rien avant sa date d'effet.
     *
     * @return list<\stdClass> lignes {id, portee, fournisseur, motif, expire_le}
     */
    public function pausesActives(string $ws, DateTimeImmutable $maintenant): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $maintenant): array {
            $pauses = DB::table('envoi_pauses')
                ->where('workspace_id', $ws)->whereNull('levee_le')
                ->where(fn ($q) => $q->whereNull('expire_le')->orWhere('expire_le', '>', $maintenant->format('Y-m-d H:i:sP')))
                ->orderBy('id')->get(['id', 'portee', 'fournisseur', 'motif', 'expire_le']);
            if ($pauses->contains('motif', 'absence') && $this->absenceAVenir($ws, $maintenant)) {
                $pauses = $pauses->where('motif', '!=', 'absence');
            }

            return array_values($pauses->all());
        });
    }

    /**
     * Le mode absence attend-il encore son début (jour de Paris) ? Seule une date d'effet lisible et postérieure le dit
     * ({@see DepotReglages::reglerAbsence()}) : au moindre doute, la pause retient.
     */
    private function absenceAVenir(string $ws, DateTimeImmutable $maintenant): bool
    {
        $valeur = DB::table('envoi_reglages')->where('workspace_id', $ws)->where('cle', 'absence.dates')->value('valeur');
        $dates = is_string($valeur) ? json_decode($valeur, true) : null;
        $effet = is_array($dates) ? ($dates['effet'] ?? null) : null;

        return is_string($effet) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $effet) === 1 && JourEnvoi::de($maintenant)->format('Y-m-d') < $effet;
    }

    /**
     * @param  ?int  $dureeHeures  durée de la pause ; null = jusqu'à levée humaine
     * @return bool vrai si une pause a été ouverte (pas de doublon actif identique)
     */
    public function ouvrirPause(string $ws, string $motif, ?string $fournisseur, DateTimeImmutable $maintenant, ?int $dureeHeures = null): bool
    {
        return WorkspaceContext::run($ws, fn (): bool => DB::transaction(function () use ($ws, $motif, $fournisseur, $maintenant, $dureeHeures): bool {
            $instant = $maintenant->format('Y-m-d H:i:sP');
            self::poserHorloge($instant); // horloge de référence des triggers de L7
            // Une pause expirée du même motif occupe encore l'index unique : on la date « levée » (la ligne reste).
            DB::table('envoi_pauses')->where('workspace_id', $ws)->whereNull('levee_le')
                ->where('motif', $motif)->whereNotNull('expire_le')->where('expire_le', '<=', $instant)
                ->when($fournisseur === null, fn ($q) => $q->whereNull('fournisseur'), fn ($q) => $q->where('fournisseur', $fournisseur))
                ->update(['levee_le' => DB::raw('expire_le'), 'levee_par' => 'expiration']); // levée = l'instant exact d'expiration
            $insere = DB::affectingStatement(
                "INSERT INTO envoi_pauses (workspace_id, portee, fournisseur, motif, declenchee_le, expire_le)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON CONFLICT (workspace_id, motif, COALESCE(fournisseur, '')) WHERE levee_le IS NULL DO NOTHING",
                [
                    $ws, $fournisseur === null ? 'global' : 'fournisseur', $fournisseur, $motif, $instant,
                    $dureeHeures === null ? null : $maintenant->modify("+{$dureeHeures} hours")->format('Y-m-d H:i:sP'),
                ],
            );

            return $insere > 0;
        }));
    }

    /** Jour (Paris) de la dernière ouverture d'une pause de ce motif, ou null. */
    public function derniereOuverture(string $ws, string $motif): ?DateTimeImmutable
    {
        $d = WorkspaceContext::run($ws, fn () => DB::table('envoi_pauses')->where('workspace_id', $ws)->where('motif', $motif)->max('declenchee_le'));

        return $d === null ? null : JourEnvoi::de(new DateTimeImmutable((string) $d));
    }

    /** Lever = dater la levée (la ligne reste). Réservé à la commande humaine, qui l'enveloppe avec son journal. */
    public function leverPause(string $ws, int $id, string $par): bool
    {
        $instant = now();

        return WorkspaceContext::run($ws, fn (): bool => DB::transaction(function () use ($ws, $id, $par, $instant): bool {
            self::poserHorloge($instant->format('Y-m-d H:i:sP')); // même horloge que la levée datée

            return DB::table('envoi_pauses')
                ->where('workspace_id', $ws)->where('id', $id)->whereNull('levee_le')
                ->update(['levee_le' => $instant, 'levee_par' => $par]) > 0;
        }));
    }

    /** Boîtes actives d'un domaine d'envoi : au-dessus du palier 3, elles se partagent son budget. */
    public function boitesActives(string $ws, string $domaine): int
    {
        return (int) WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->where('etat', 'active')
            ->whereRaw("split_part(lower(adresse), '@', 2) = ?", [strtolower($domaine)])->count());
    }

    /** Dernière valeur journalisée du palier maximal, ou null si aucun changement n'a jamais été constaté. */
    public function dernierPalierJournalise(string $ws): ?int
    {
        $details = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $ws)->where('commande', 'chauffe_palier_max')->orderByDesc('id')->value('details'));
        $apres = is_string($details) ? (json_decode($details, true)['apres'] ?? null) : null;

        return is_int($apres) ? $apres : null;
    }

    /**
     * Changements du palier maximal journalisés pour l'espace, le plus récent d'abord. Une valeur illisible est null.
     *
     * @return list<array{avant: ?int, apres: ?int, jour: string}>
     */
    public function changementsDePalier(string $ws): array
    {
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $ws)->where('commande', 'chauffe_palier_max')->orderByDesc('id')->limit(100)->get(['details', 'jour']));

        return array_values($lignes->map(function (object $l): array {
            $d = json_decode((string) $l->details, true);
            $lire = fn (string $cle): ?int => is_array($d) && is_int($d[$cle] ?? null) ? $d[$cle] : null;

            return ['avant' => $lire('avant'), 'apres' => $lire('apres'), 'jour' => (string) $l->jour];
        })->all());
    }

    /** Cette commande a-t-elle déjà été journalisée ce jour-là (dédoublonnage des alertes) ? */
    public function dejaJournaliseLe(string $ws, string $commande, DateTimeImmutable $jour): bool
    {
        return WorkspaceContext::run($ws, fn (): bool => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $ws)->where('commande', $commande)->where('jour', $jour->format('Y-m-d'))->exists());
    }

    /** Homme mort INF-025 : dernier appel à sante() (global, sans donnée de personne). */
    public function noterBattement(DateTimeImmutable $maintenant): void
    {
        $instant = $maintenant->format('Y-m-d H:i:sP');
        // Le trigger borne le battement à l'horloge de référence (jamais dans le futur) et le rend monotone.
        DB::transaction(function () use ($instant): void {
            self::poserHorloge($instant);
            DB::statement(
                'INSERT INTO envoi_sante_battement (id, dernier_le) VALUES (1, ?)
                 ON CONFLICT (id) DO UPDATE SET dernier_le = EXCLUDED.dernier_le',
                [$instant],
            );
        });
    }

    public function dernierBattement(): ?DateTimeImmutable
    {
        $d = DB::table('envoi_sante_battement')->where('id', 1)->value('dernier_le');

        return $d === null ? null : new DateTimeImmutable((string) $d);
    }

    /**
     * Applique UN événement de retour, une seule fois (clé = identifiant de l'événement, dans le journal) :
     * vrai si le compteur a été incrémenté, faux si l'événement était déjà compté.
     */
    public function compterRetour(string $ws, string $idEvenement, string $colonne, DateTimeImmutable $jour, string $fournisseur, ?string $domaine = null): bool
    {
        return WorkspaceContext::run($ws, fn (): bool => DB::transaction(function () use ($ws, $idEvenement, $colonne, $jour, $fournisseur, $domaine): bool {
            $nouveau = DB::affectingStatement(
                "INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, jour, cle_idempotence)
                 VALUES (?, 'retour_applique', 'retours', ?, ?, ?)
                 ON CONFLICT (workspace_id, cle_idempotence) WHERE commande = 'retour_applique' AND cle_idempotence IS NOT NULL DO NOTHING",
                [$ws, json_encode(array_filter(['colonne' => $colonne, 'domaine' => $domaine], 'is_string'), JSON_THROW_ON_ERROR), $jour->format('Y-m-d'), $idEvenement],
            );
            // Les signaux B2B (refus 5.7.x, STOP) ne vivent que dans le journal (par domaine) : aucun compteur global neuf.
            if ($nouveau > 0 && in_array($colonne, ['rebonds_durs', 'plaintes', 'reponses'], true)) {
                $this->incrementer($ws, self::BOITE_RETOURS, $jour, $fournisseur, $colonne);
            }

            return $nouveau > 0;
        }));
    }

    /** Domaine d'envoi d'une injection, d'après sa réservation (journal) : null si inconnue (le signal reste alors global seulement). */
    public function domaineDeLInjection(string $ws, string $idInjection): ?string
    {
        $d = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes as c')
            ->join('envoi_journal_commandes as r', fn ($j) => $j->on('r.workspace_id', '=', 'c.workspace_id')->on('r.cle_idempotence', '=', 'c.cle_idempotence'))
            ->where('c.workspace_id', $ws)->where('c.commande', 'injection_issue')->where('r.commande', 'injection')
            ->whereRaw("c.details::jsonb->>'id_injection' = ?", [$idInjection])
            ->selectRaw("r.details::jsonb->>'domaine' as domaine")->value('domaine'));

        return is_string($d) && $d !== '' ? $d : null;
    }

    /**
     * Mesures d'UN domaine d'envoi pour les freins par domaine : envois et signaux sur 7 jours glissants se terminant à $jour.
     *
     * @return array{envoyes7j: int, plaintes7j: int, rebonds7j: int, rebondsJour: int, refus57x24h: int, stop7j: int, temoin: bool}
     */
    public function mesuresDomaine(string $ws, string $domaine, DateTimeImmutable $jour): array
    {
        return WorkspaceContext::run($ws, function () use ($ws, $domaine, $jour): array {
            $debut = $this->debutFenetre($jour)->format('Y-m-d');
            $fin = $jour->format('Y-m-d');
            $envoyes = (int) $this->lignesDomaineParBoite($ws)->whereBetween('c.jour', [$debut, $fin])
                ->whereRaw("split_part(lower(b.adresse), '@', 2) = ?", [strtolower($domaine)])->sum('c.envoyes');
            $signal = fn (string $colonne, string $de, string $a): int => (int) DB::table('envoi_journal_commandes')
                ->where('workspace_id', $ws)->where('commande', 'retour_applique')->whereBetween('jour', [$de, $a])
                ->whereRaw("details::jsonb->>'colonne' = ?", [$colonne])->whereRaw("lower(details::jsonb->>'domaine') = ?", [strtolower($domaine)])->count();

            return [
                'envoyes7j' => $envoyes, 'plaintes7j' => $signal('plaintes', $debut, $fin), 'rebonds7j' => $signal('rebonds_durs', $debut, $fin),
                'rebondsJour' => $signal('rebonds_durs', $fin, $fin), 'refus57x24h' => $signal('refus_5_7x', $fin, $fin), 'stop7j' => $signal('stop', $debut, $fin),
                'temoin' => false, // le constat « témoin en indésirables » ne se mesure pas ici : il pose la pause directement ({@see GardeChauffe::indesirableTemoinParInjection})
            ];
        });
    }

    /** Signaux de ce domaine reçus depuis $heures heures GLISSANTES (heure réelle de réception), là où {@see self::mesuresDomaine()} compte par jour civil. */
    public function signauxRecents(string $ws, string $domaine, string $colonne, int $heures): int
    {
        return (int) WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'retour_applique')
            ->whereRaw('cree_le > now() - make_interval(hours => ?)', [$heures])
            ->whereRaw("details::jsonb->>'colonne' = ?", [$colonne])->whereRaw("lower(details::jsonb->>'domaine') = ?", [strtolower($domaine)])->count());
    }

    /** Motif de la pause de ce domaine, ou null s'il n'est pas en pause (la dernière ligne gagne : pause_domaine / pause_domaine_levee). */
    public function domaineEnPause(string $ws, string $domaine): ?string
    {
        $l = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)
            ->whereIn('commande', ['pause_domaine', 'pause_domaine_levee'])->whereRaw("lower(details::jsonb->>'domaine') = ?", [strtolower($domaine)])
            ->orderByDesc('id')->first(['commande', 'details']));

        return $l !== null && $l->commande === 'pause_domaine' ? (string) (json_decode((string) $l->details, true)['motif'] ?? 'pause') : null;
    }

    /**
     * Met CE domaine seul en pause (journal d'abord : c'est lui qui bloque l'envoi, même hors pool), puis le sort du tour du pool
     * s'il en est membre. Vrai si la pause est neuve. Jamais de levée automatique : {@see self::leverPauseDomaine()}.
     */
    public function pauseDomaine(string $ws, string $domaine, string $motif, string $auteur, DateTimeImmutable $jour): bool
    {
        if ($this->domaineEnPause($ws, $domaine) !== null) {
            return false;
        }

        return WorkspaceContext::run($ws, function () use ($ws, $domaine, $motif, $auteur, $jour): bool {
            return DB::transaction(function () use ($ws, $domaine, $motif, $auteur, $jour): bool {
                // Verrou de transaction PAR domaine, puis relecture SOUS verrou : deux évaluations simultanées n'écrivent qu'UNE pause (et une alerte).
                $this->verrouillerPauseDomaine($ws, $domaine);
                if ($this->domaineEnPause($ws, $domaine) !== null) {
                    return false;
                }
                DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => 'pause_domaine', 'auteur' => $auteur,
                    'details' => json_encode(['domaine' => strtolower($domaine), 'motif' => $motif], JSON_THROW_ON_ERROR), 'jour' => $jour->format('Y-m-d')]);
                DB::table('envoi_pool_membres')->where('workspace_id', $ws)->where('type', 'domaine')->where('domaine_nom', strtolower($domaine))
                    ->where('etat', 'actif')->update(['etat' => 'pause']);

                return true;
            });
        });
    }

    /** Verrou de transaction PAR domaine, commun à la pose et à la levée (réentrant). */
    public function verrouillerPauseDomaine(string $ws, string $domaine): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['pause_domaine:' . $ws . ':' . strtolower($domaine)]);
    }

    /** Levée HUMAINE d'une pause de domaine (le pool n'est pas rouvert ici : décision à part). La cause est vérifiée par {@see LeveePauses}. */
    public function leverPauseDomaine(string $ws, string $domaine, string $par, DateTimeImmutable $jour, ?string $motif = null): bool
    {
        return DB::transaction(function () use ($ws, $domaine, $par, $jour, $motif): bool {
            $this->verrouillerPauseDomaine($ws, $domaine);
            $pause = $this->domaineEnPause($ws, $domaine);
            if ($pause === null) {
                return false;
            }
            $details = ['domaine' => strtolower($domaine)] + ($motif === null ? [] : ['motif' => $motif, 'pause_motif' => $pause]);
            WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => 'pause_domaine_levee', 'auteur' => $par,
                'details' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'jour' => $jour->format('Y-m-d')]));

            return true;
        });
    }

    /**
     * Réponses « en attente » : le plus grand de (reçues − traitées d'après le journal, commandes `reponse_recue` / `reponse_traitee`)
     * et de la file réelle des réponses non classées. Le maximum ne fait qu'envoyer moins (frein).
     */
    public function reponsesEnAttente(string $ws): int
    {
        $c = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $ws)->whereIn('commande', ['reponse_recue', 'reponse_traitee'])
            ->selectRaw("COUNT(*) FILTER (WHERE commande = 'reponse_recue') r, COUNT(*) FILTER (WHERE commande = 'reponse_traitee') t")->first());

        return max(0, (int) ($c->r ?? 0) - (int) ($c->t ?? 0), ServiceReponses::nonTraitees($ws));
    }

    public function derniereValidation(string $ws): ?DateTimeImmutable
    {
        $v = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')
            ->where('workspace_id', $ws)->where('commande', 'tableau_valide')->max('cree_le'));

        return $v === null ? null : new DateTimeImmutable((string) $v);
    }

    public function seuil(string $ws, string $nom): ?float
    {
        $v = WorkspaceContext::run($ws, fn () => DB::table('envoi_seuils')->where('workspace_id', $ws)->where('nom', $nom)->value('valeur'));

        return $v === null ? null : (float) $v;
    }

    public function fixerSeuil(string $ws, string $nom, float $valeur, string $auteur): void
    {
        if (! in_array($nom, Seuils::NOMS, true)) {
            throw new \InvalidArgumentException('seuil inconnu');
        }
        if (! is_finite($valeur)) {
            throw new \InvalidArgumentException('seuil non fini (NaN / infini) refusé');
        }
        WorkspaceContext::run($ws, fn () => DB::statement(
            'INSERT INTO envoi_seuils (workspace_id, nom, valeur, auteur) VALUES (?, ?, ?, ?)
             ON CONFLICT (workspace_id, nom) DO UPDATE SET valeur = EXCLUDED.valeur, auteur = EXCLUDED.auteur, mis_a_jour_le = now()',
            [$ws, $nom, $valeur, $auteur],
        ));
    }

    /**
     * Horloge de référence des triggers (`app.maintenant`, locale à la transaction), posée depuis l'horloge injectable
     * de l'appli. Ce n'est PAS une protection : n'importe quelle session SQL peut poser ce réglage elle-même. La
     * protection est dans la base (migration 2026_11_13_000140) : `envoi_l7_horloge()` n'obéit à `app.maintenant`
     * que sur une base portant le paramètre `axion.test_horloge = on` (ALTER DATABASE, posé seulement sur les bases de
     * test) ; ailleurs elle ignore ce réglage et retombe sur l'horloge de la base, qu'une session ne peut pas avancer.
     * Ici, hors environnement de test, on vide le réglage par hygiène (jamais d'horloge d'appli résiduelle).
     */
    private static function poserHorloge(string $instant): void
    {
        DB::select("SELECT set_config('app.maintenant', ?, true)", [app()->environment('testing') ? $instant : '']);
    }

    /** @return array{envoyes: int, rebonds_durs: int, plaintes: int, reponses: int} */
    private static function totauxDe(?object $l): array
    {
        return [
            'envoyes' => (int) ($l->e ?? 0),
            'rebonds_durs' => (int) ($l->r ?? 0),
            'plaintes' => (int) ($l->p ?? 0),
            'reponses' => (int) ($l->a ?? 0),
        ];
    }

    /**
     * Dates des reculs d'UNE ressource nommée, jusqu'à $jour inclus (matière de {@see CourbeChauffe::jourDeChauffeAvecReculs()}).
     *
     * @return list<DateTimeImmutable>
     */
    public function reculsDe(string $ws, string $ressourceType, string $ressource, DateTimeImmutable $jour): array
    {
        $dates = WorkspaceContext::run($ws, fn () => DB::table('envoi_chauffe_reculs')
            ->where('workspace_id', $ws)->where('ressource_type', $ressourceType)->where('ressource', $ressource)
            ->where('date_recul', '<=', JourEnvoi::de($jour)->format('Y-m-d'))->orderBy('date_recul')->pluck('date_recul'));

        return array_values($dates->map(fn ($d): DateTimeImmutable => new DateTimeImmutable((string) $d, new \DateTimeZone(JourEnvoi::FUSEAU)))->all());
    }

    /**
     * Recule UNE ressource nommée (IP ou domaine) d'UN palier, ce jour-là. Retourne false si un recul existe déjà
     * ce jour-là pour cette ressource (idempotent : jamais deux reculs le même jour) ; lève {@see ReculRefuse}
     * (409) si elle est déjà en P1. Aucune autre ressource n'est touchée ; il n'existe aucune opération « avancer ».
     */
    public function reculer(string $ws, string $ressourceType, string $ressource, string $motif, string $auteur, DateTimeImmutable $jour): bool
    {
        if (! BudgetChauffe::typeValide($ressourceType)) {
            throw new \InvalidArgumentException('type de ressource inconnu');
        }
        $civil = JourEnvoi::de($jour);
        $reculs = $this->reculsDe($ws, $ressourceType, $ressource, $civil);
        foreach ($reculs as $r) {
            if ($r->format('Y-m-d') === $civil->format('Y-m-d')) {
                return false;
            }
        }
        $effectifs = BudgetChauffe::joursEffectifs($this->volumesRessource($ws, $ressourceType, $ressource, $civil), Seuils::JOUR_EFFECTIF_PART, $reculs);
        if (CourbeChauffe::palierEtendu(CourbeChauffe::jourDeChauffeAvecReculs($effectifs, $reculs, $civil)) === 'P1') {
            throw ReculRefuse::dejaAuPlusBas($ressourceType, $ressource);
        }

        return WorkspaceContext::run($ws, fn (): bool => DB::affectingStatement(
            'INSERT INTO envoi_chauffe_reculs (workspace_id, ressource_type, ressource, motif, auteur, date_recul) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (workspace_id, ressource_type, ressource, date_recul) DO NOTHING',
            [$ws, $ressourceType, $ressource, $motif, $auteur, $civil->format('Y-m-d')],
        ) === 1);
    }
}
