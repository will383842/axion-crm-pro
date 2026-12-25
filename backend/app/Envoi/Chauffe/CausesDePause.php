<?php

namespace App\Envoi\Chauffe;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Imap\DepotAccesImap;
use App\Envoi\JourEnvoi;
use App\Envoi\ListesNoires\GardeListes;
use App\Envoi\Sante\DepotSante;
use App\Envoi\Serveur\TirageEvenements;
use App\Envoi\Smtp\AdaptateurSmtp;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Causes qui interdisent de lever une pause : listage, rebonds et autres freins du domaine, DNS, refus SMTP récents, arrêt général.
 * Lecture seule, rien n'est résolu ni contacté. Un contrôle absent, trop vieux, daté du futur ou « non fiable » est une cause INCONNUE,
 * donc présente. Mêmes âges maximaux que la règle « continuer » du feu vert.
 */
final class CausesDePause
{
    private const TOLERANCE_FUTUR_SECONDES = 300;

    /** Âge maximal de la dernière lecture complète des retours (événements notés au plus tous les quarts d'heure, relève chaque minute). */
    private const MESURE_MAX_MINUTES = 45;

    /** Retrait d'une liste noire : écart minimal entre deux contrôles complets concordants (un état inchangé n'est réécrit qu'une fois par heure). */
    private const RETRAIT_CONSTATE_SECONDES = 3600;

    public function __construct(
        private readonly DepotChauffe $chauffe,
        private readonly DepotSocle $socle,
        private readonly DepotSante $sante,
        private readonly DepotAccesImap $acces,
    ) {}

    /** @return list<string> phrases à afficher ; vide : aucune cause constatée */
    public function domaine(string $ws, string $domaine): array
    {
        $causes = $this->socle->toutArreter($ws) ? ['« Tout arrêter » est armé pour cet espace : envoi:reprendre d’abord.'] : [];

        $dns = null;
        foreach ($this->sante->controlesDns($ws) as $c) {
            $dns = strtolower($c['domaine']) === $domaine ? $c : $dns;
        }
        if ($dns === null || ! self::recent($dns['controle_le'], ListeFeuVert::CONTINUER_DNS_SECONDES)) {
            $causes[] = "DNS : aucun contrôle récent de {$domaine}. Lancer envoi:controle-dns.";
        } elseif (! $dns['pret'] || $dns['pause']) {
            $causes[] = "DNS : {$domaine} n’est pas prêt. Corriger ses enregistrements, puis relancer envoi:controle-dns.";
        }

        $listes = $this->listes($ws);
        foreach ($this->ressources($ws, $domaine) as $r) {
            $l = $listes[$r] ?? null;
            if ($l === null || $l['statut'] === 'non_fiable' || ! self::recent($l['controle_le'], ListeFeuVert::CONTINUER_LISTES_SECONDES)) {
                $causes[] = "listage : pas de contrôle récent et fiable de {$r}. Lancer envoi:listes-noires:controler.";
            } elseif ($l['statut'] !== 'non_liste') {
                $causes[] = "listage : {$r} est sur une liste noire. Demander son retrait, puis relancer envoi:listes-noires:controler.";
            }
        }

        $causes = [...$causes, ...$this->mesureInconnue($ws, $domaine)];
        // Seuils du frein inchangés, mais les règles « du jour » portent ici sur 24 heures glissantes : minuit n'efface pas les rebonds du soir.
        $m = $this->chauffe->mesuresDomaine($ws, $domaine, JourEnvoi::de());
        $m['rebondsJour'] = max($m['rebondsJour'], $this->chauffe->signauxRecents($ws, $domaine, 'rebonds_durs', 24));
        $m['refus57x24h'] = max($m['refus57x24h'], $this->chauffe->signauxRecents($ws, $domaine, 'refus_5_7x', 24));
        $frein = FreinsDomaine::decider($m);
        if ($frein !== null) {
            $causes[] = "frein : {$domaine} dépasse encore un seuil sur ses derniers jours ({$frein}). Attendre que la mesure redescende.";
        }

        return $causes;
    }

    /** @return list<string> */
    public function boite(string $ws, string $boiteId, string $domaine): array
    {
        $causes = $this->domaine($ws, $domaine);
        if ($this->chauffe->domaineEnPause($ws, $domaine) !== null) {
            $causes[] = "le domaine {$domaine} est lui-même en pause : envoi:domaine-lever-pause d’abord.";
        }
        $n = WorkspaceContext::run($ws, fn () => DB::selectOne(
            "SELECT count(*) FILTER (WHERE etat = 'echec') AS refus, count(*) FILTER (WHERE etat = 'reporte' AND code_smtp >= 500) AS connexions
             FROM envoi_injections_smtp WHERE workspace_id = ? AND boite_id = ? AND maj_le >= now() - make_interval(mins => ?)",
            [$ws, $boiteId, AdaptateurSmtp::FENETRE_5XX_MINUTES],
        ));
        if ((int) $n->refus >= AdaptateurSmtp::SEUIL_5XX || (int) $n->connexions > 0) {
            $causes[] = 'rebonds : le serveur de cette boîte a refusé des messages ou la connexion dans les dix dernières minutes.';
        }

        return $causes;
    }

    /**
     * Pauses de listage portées par ce domaine et par les IP déclarées de l'espace : le contrôle les reporte tant qu'un humain ne les a pas
     * levées, et elles bloquent l'envoi.
     *
     * @return list<string> « type:ressource »
     */
    public function pausesDeListage(string $ws, string $domaine): array
    {
        $listes = $this->listes($ws);

        return array_values(array_filter($this->ressources($ws, $domaine), static fn (string $r): bool => ($listes[$r]['pause'] ?? false) === true));
    }

    /** @return list<string> « type:ressource » : ce domaine, puis les IP déclarées de l'espace */
    public function ressources(string $ws, string $domaine): array
    {
        return ['domaine:' . $domaine, ...$this->ipsDeclarees($ws)];
    }

    /**
     * Le retrait de la liste est-il constaté ? En remontant depuis le dernier contrôle : une suite de contrôles complets « non listé partout »,
     * couvrant au moins une heure. La suite s'arrête au premier contrôle listé, en échec, partiel ou illisible, et à toute date pas
     * plausible : pas strictement plus récente que la précédente, ou plus de 75 minutes après elle (surveillance arrêtée, ou horloge fausse ;
     * un état inchangé est réécrit chaque heure). La fraîcheur du dernier contrôle est vérifiée par {@see self::domaine()}.
     */
    public function retraitConstate(string $ws, string $ressource): bool
    {
        [$type, $valeur] = explode(':', $ressource, 2);
        $lignes = WorkspaceContext::run($ws, fn () => DB::select(
            'SELECT statut, zone, controle_le FROM envoi_controles_listes WHERE workspace_id = ? AND type = ? AND ressource = ? ORDER BY id DESC LIMIT 50',
            [$ws, $type, $valeur],
        ));
        $suite = [];
        foreach ($lignes as $l) {
            $le = Carbon::parse((string) $l->controle_le)->getTimestamp();
            $ecart = $suite === [] ? 1 : $suite[count($suite) - 1] - $le;
            if ($l->statut !== 'non_liste' || $l->zone !== '*' || $ecart <= 0 || $ecart > ListeFeuVert::CONTINUER_LISTES_SECONDES) {
                $suite = array_filter($suite, static fn (int $t): bool => $t > $le); // rien qui soit daté d'avant un contrôle déjà écrit
                break;
            }
            $suite[] = $le;
        }

        return $suite !== [] && max($suite) - min($suite) >= self::RETRAIT_CONSTATE_SECONDES;
    }

    /** @return array<string, array{statut: string, pause: bool, controle_le: string}> « type:ressource » => dernier contrôle */
    private function listes(string $ws): array
    {
        $r = [];
        foreach (WorkspaceContext::run($ws, fn () => DB::select('SELECT DISTINCT ON (type, ressource) type, ressource, statut, pause, controle_le FROM envoi_controles_listes WHERE workspace_id = ? ORDER BY type, ressource, id DESC', [$ws])) as $l) {
            $r[$l->type . ':' . $l->ressource] = ['statut' => (string) $l->statut, 'pause' => (bool) $l->pause, 'controle_le' => (string) $l->controle_le];
        }

        return $r;
    }

    /**
     * Toutes les IP déclarées de l'espace : une seule listée arrête déjà tout l'espace (voir `GardeListes`).
     *
     * @return list<string>
     */
    private function ipsDeclarees(string $ws): array
    {
        $ips = [];
        foreach ((array) config('envoi.listes_noires.ips', []) as $entree) {
            [$ip, $espace] = array_pad(explode('@', (string) $entree, 2), 2, '');
            if (strcasecmp(trim($espace), $ws) === 0 && trim($ip) !== '') {
                $ips[] = 'ip:' . trim($ip);
            }
        }

        return $ips;
    }

    private static function recent(string $date, int $maxSecondes): bool
    {
        $age = Carbon::now()->getTimestamp() - Carbon::parse($date)->getTimestamp();

        return $age <= $maxSecondes && $age >= -self::TOLERANCE_FUTUR_SECONDES;
    }

    /**
     * Rebonds, plaintes et « STOP » sont-ils encore lus ? Sans preuve récente, une mesure basse ne prouve rien : cause inconnue. Deux canaux :
     * les événements de chaque serveur actif de l'espace, et la relève de chaque boîte de ce domaine qui a un accès IMAP.
     *
     * @return list<string>
     */
    private function mesureInconnue(string $ws, string $domaine): array
    {
        $causes = [];
        $serveurs = WorkspaceContext::run($ws, fn () => DB::select(
            "SELECT s.source, s.tirage_bloque_le IS NOT NULL AS bloque, EXISTS (
                SELECT 1 FROM envoi_journal_commandes j WHERE j.workspace_id = s.workspace_id AND j.commande = ? AND j.details::jsonb ->> 'source' = s.source
                  AND j.cree_le > now() - make_interval(mins => ?)) AS a_jour
             FROM envoi_serveurs s WHERE s.workspace_id = ? AND s.actif ORDER BY s.source",
            [TirageEvenements::A_JOUR, self::MESURE_MAX_MINUTES, $ws],
        ));
        if ($serveurs === [] && $this->chauffe->adaptateurDuDomaine($ws, $domaine) === 'kumo') {
            $causes[] = "mesure : {$domaine} est relié au serveur d’envoi, mais aucun serveur n’est actif : ses rebonds ne sont pas lus.";
        }
        foreach ($serveurs as $s) {
            if ($s->bloque) {
                $causes[] = "mesure : la lecture des événements du serveur « {$s->source} » est arrêtée, les rebonds ne sont plus comptés. Lancer envoi:tirer-evenements {$ws} --reprendre={$s->source}.";
            } elseif (! $s->a_jour) {
                $causes[] = "mesure : les événements du serveur « {$s->source} » ne sont pas lus jusqu’au bout depuis " . self::MESURE_MAX_MINUTES . ' minutes, les rebonds peuvent manquer. Vérifier envoi:tirer-evenements.';
            }
        }
        $boites = WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->whereRaw("split_part(lower(adresse), '@', 2) = ?", [$domaine])->orderBy('id')->pluck('id'));
        foreach ($boites as $boite) {
            if ($this->acces->decrire($ws, (string) $boite) === null) {
                continue;
            }
            $releve = $this->sante->dernierReleveImap($ws, (string) $boite);
            if ($releve === null || ! self::recent($releve->format('c'), self::MESURE_MAX_MINUTES * 60)) {
                $causes[] = "mesure : la boîte {$boite} de ce domaine n’a pas été relevée depuis " . self::MESURE_MAX_MINUTES . ' minutes, des rebonds ou des plaintes peuvent manquer. Vérifier envoi:releve-imap.';
            }
        }

        return $causes;
    }
}
