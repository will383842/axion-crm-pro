<?php

namespace App\Envoi\Chauffe;

use App\Envoi\Depot\DepotSocle;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\JourEnvoi;
use App\Envoi\ListesNoires\GardeListes;
use App\Envoi\Sante\DepotSante;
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

    public function __construct(
        private readonly DepotChauffe $chauffe,
        private readonly DepotSocle $socle,
        private readonly DepotSante $sante,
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
        foreach (['domaine:' . $domaine, ...$this->ipsDeclarees($ws)] as $r) {
            $l = $listes[$r] ?? null;
            if ($l === null || $l['statut'] === 'non_fiable' || ! self::recent($l['controle_le'], ListeFeuVert::CONTINUER_LISTES_SECONDES)) {
                $causes[] = "listage : pas de contrôle récent et fiable de {$r}. Lancer envoi:listes-noires:controler.";
            } elseif ($l['statut'] !== 'non_liste') {
                $causes[] = "listage : {$r} est sur une liste noire. Demander son retrait, puis relancer envoi:listes-noires:controler.";
            }
        }

        $frein = FreinsDomaine::decider($this->chauffe->mesuresDomaine($ws, $domaine, JourEnvoi::de()));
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
     * Pauses de listage encore portées par ces ressources alors qu'elles ne sont plus listées : le contrôle les reporte (« tant qu'un
     * humain ne l'a pas levée ») et elles bloquent l'envoi. À dire après une levée, qui ne les touche pas.
     *
     * @return list<string>
     */
    public function pausesDeListage(string $ws, string $domaine): array
    {
        $listes = $this->listes($ws);

        return array_values(array_filter(['domaine:' . $domaine, ...$this->ipsDeclarees($ws)], static fn (string $r): bool => ($listes[$r]['pause'] ?? false) === true));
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
}
