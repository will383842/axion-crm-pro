<?php

namespace App\Http\Controllers\Api;

use App\Envoi\Chauffe\BudgetChauffe;
use App\Envoi\Chauffe\CourbeChauffe;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\Seuils;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\ReculRefuse;
use App\Envoi\JourEnvoi;
use App\Envoi\PasserelleLocale;
use App\Support\WorkspaceContext;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * D5 : chauffe des domaines et des adresses IP (contrat `openapi/envoi/infrastructure.yaml`).
 *
 * `index` lit les compteurs de l'espace courant (jamais `ServeurEnvoi`). `reculer` est le seul geste : il ramène UNE
 * ressource d'un palier (propriétaire seul), il est idempotent pour la même journée et ne peut jamais faire monter.
 * L'identifiant `ip:<clé>` / `domaine:<nom de domaine>` est la clé sous laquelle `envoi_chauffe_jours` compte la ressource.
 * Chaque requête est bornée à l'espace courant, et une ressource d'un autre espace est inconnue (404).
 */
class EnvoiChauffeController extends ApiController
{
    private const TERMES = [
        BudgetChauffe::GOULOT_SERVEUR => ['plafond_serveur', 'Plafond du serveur d\'envoi'],
        BudgetChauffe::GOULOT_BOITES => ['plafond_boites', 'Plafond des boîtes d\'envoi'],
        BudgetChauffe::RESSOURCE_IP => ['courbe_ip', 'Montée en douceur de l\'adresse IP'],
        BudgetChauffe::RESSOURCE_DOMAINE => ['courbe_domaine', 'Montée en douceur du domaine'],
        'reponse' => ['capacite_reponse', 'Capacité de réponse'],
    ];

    /** @var array<string, array{domaine: int, boites: int}>|null calculé une fois par requête (remis à zéro à chaque action) */
    private ?array $plafondsCalcules = null;

    public function __construct(private readonly DepotChauffe $depot, private readonly GardeChauffe $garde, private readonly DepotSocle $socle) {}

    public function index(): JsonResponse
    {
        $this->plafondsCalcules = null;
        $ws = (string) WorkspaceContext::current();
        $jour = JourEnvoi::de(new DateTimeImmutable('now'));
        $ressources = [];
        $suivis = ['ip' => null, 'domaine' => null];
        foreach ($this->ressourcesConnues($ws, $jour) as $r) {
            $v = $this->vue($ws, $r['type'], $r['cle'], $r['envoyes'], $jour);
            $ressources[] = $v['ressource'];
            // Le budget suit la ressource la plus basse de chaque type : le sens prudent.
            if ($suivis[$r['type']] === null || $v['jourDeChauffe'] < $suivis[$r['type']]['jourDeChauffe']) {
                $suivis[$r['type']] = $v;
            }
        }
        usort($ressources, fn ($a, $b) => strcmp($a['id'], $b['id']));
        $nbBoites = (int) WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->count());
        $budget = BudgetChauffe::duJourComplet(
            $suivis['ip']['effectifs'] ?? [],
            $suivis['ip']['reculs'] ?? [],
            $suivis['domaine']['effectifs'] ?? [],
            $suivis['domaine']['reculs'] ?? [],
            $jour,
            $nbBoites,
        );
        $jourJ = $budget->budget;
        $goulot = $budget->goulot;
        $termes = [
            'courbe_ip' => $budget->courbeIp, 'courbe_domaine' => $budget->courbeDomaine, 'plafond_boites' => $budget->plafondBoites,
            'plafond_serveur' => $budget->plafondServeur, 'capacite_reponse' => $budget->capaciteReponse,
        ];
        if ($this->garde->auDessusDuDefaut($ws, $jour)) {
            ['budget' => $jourJ, 'goulot' => $goulot, 'termes' => $termes] = $this->appliques($ws, $jour, $suivis, $ressources);
        }
        [$terme, $libelle] = self::TERMES[$goulot];
        $source = $suivis[$goulot] ?? null;

        return response()->json([
            'jour' => $jour->format('Y-m-d'),
            'budget_du_jour' => $jourJ,
            'plafond_boite' => CourbeChauffe::PLAFOND_BOITE_JOUR,
            'goulot' => ['terme' => $terme, 'ressource_id' => $source['ressource']['id'] ?? null, 'libelle' => $libelle],
            'termes' => $termes,
            'ressources' => $ressources,
            'paliers' => $this->paliers(),
        ]);
    }

    public function reculer(Request $request, string $id): JsonResponse
    {
        $this->plafondsCalcules = null;
        $ws = (string) WorkspaceContext::current();
        $jour = JourEnvoi::de(new DateTimeImmutable('now'));
        [$type, $cle] = explode(':', $id, 2) + [1 => ''];
        $connue = null;
        foreach ($this->ressourcesConnues($ws, $jour) as $r) {
            if ($r['type'] === $type && $r['cle'] === $cle) {
                $connue = $r;
            }
        }
        if ($connue === null) {
            return response()->json(['error' => 'non_trouve', 'message' => 'Cette ressource de chauffe est introuvable.'], 404);
        }
        try {
            $this->depot->reculer($ws, $type, $cle, 'Recul demandé par le propriétaire', (string) $request->user()?->id, new DateTimeImmutable('now'));
        } catch (ReculRefuse) {
            return response()->json(['error' => 'recul_impossible', 'message' => 'Cette ressource est déjà au palier le plus bas : elle ne peut pas reculer.'], 409);
        }

        return response()->json($this->vue($ws, $type, $cle, $connue['envoyes'], $jour)['ressource']);
    }

    /**
     * Met UN domaine en pause (propriétaire seul) : geste prudent, idempotent, journalisé par `pauseDomaine`.
     * Une adresse IP n'a pas de pause propre (422) ; une ressource d'un autre espace est inconnue (404). Aucune route ne lève la pause ni ne fait monter.
     */
    public function pauser(Request $request, string $id): JsonResponse
    {
        $this->plafondsCalcules = null;
        $ws = (string) WorkspaceContext::current();
        $jour = JourEnvoi::de(new DateTimeImmutable('now'));
        [$type, $cle] = explode(':', $id, 2) + [1 => ''];
        $connue = null;
        foreach ($this->ressourcesConnues($ws, $jour) as $r) {
            if ($r['type'] === $type && $r['cle'] === $cle) {
                $connue = $r;
            }
        }
        if ($connue === null) {
            return response()->json(['error' => 'non_trouve', 'message' => 'Cette ressource de chauffe est introuvable.'], 404);
        }
        if ($type !== BudgetChauffe::RESSOURCE_DOMAINE) {
            return response()->json(['error' => 'pause_ip_impossible', 'message' => 'Une adresse IP ne se met pas en pause seule : mettez en pause le domaine ou la boîte.'], 422);
        }
        $this->depot->pauseDomaine($ws, $cle, 'Pause demandée par le propriétaire', (string) $request->user()?->id, new DateTimeImmutable('now'));

        return response()->json($this->vue($ws, $type, $cle, $connue['envoyes'], $jour)['ressource']);
    }

    /**
     * Au-dessus du palier 3 : budget et termes d'après les plafonds que la porte applique. Chaque domaine vaut le plus petit
     * de son plafond et de la somme de ses boîtes ; les domaines d'une IP sont bornés ensemble par elle ; le tout par le
     * plafond d'envoi de l'espace.
     *
     * @param  array<string, ?array<string, mixed>>  $suivis
     * @param  list<array<string, mixed>>  $ressources
     * @return array{budget: int, goulot: string, termes: array<string, ?int>}
     */
    private function appliques(string $ws, DateTimeImmutable $jour, array $suivis, array $ressources): array
    {
        $boites = 0;
        $parIp = [];
        $sansIp = 0;
        foreach ($this->plafondsDomaines($ws, $jour) as $domaine => $d) {
            $boites += $d['boites'];
            $ip = (new DepotIps)->ipDuDomaine($ws, $domaine);
            if ($ip === null) {
                $sansIp += min($d['domaine'], $d['boites']);
            } else {
                $parIp[$ip] = ($parIp[$ip] ?? 0) + min($d['domaine'], $d['boites']);
            }
        }
        $total = $sansIp;
        foreach ($parIp as $ip => $somme) {
            $total += min($somme, $this->totalApplique($ws, BudgetChauffe::RESSOURCE_IP, (string) $ip, $jour));
        }
        $plafonds = array_column($ressources, 'total_palier', 'id');
        $serveur = $this->plafondEspace($ws);
        $termes = [
            'courbe_ip' => $suivis['ip'] === null ? null : (int) $plafonds[$suivis['ip']['ressource']['id']],
            'courbe_domaine' => $suivis['domaine'] === null ? null : (int) $plafonds[$suivis['domaine']['ressource']['id']],
            'plafond_boites' => $boites, 'plafond_serveur' => $serveur, 'capacite_reponse' => null,
        ];
        // Même ordre qu'au défaut : à égalité, le premier terme est nommé.
        $candidats = array_filter([
            BudgetChauffe::GOULOT_SERVEUR => $serveur, BudgetChauffe::GOULOT_BOITES => $boites,
            BudgetChauffe::RESSOURCE_IP => $termes['courbe_ip'], BudgetChauffe::RESSOURCE_DOMAINE => $termes['courbe_domaine'],
        ], fn (?int $v): bool => $v !== null);

        return ['budget' => min($total, $serveur), 'goulot' => (string) array_search(min($candidats), $candidats, true), 'termes' => $termes];
    }

    private function totalApplique(string $ws, string $type, string $cle, DateTimeImmutable $jour): int
    {
        if ($type === BudgetChauffe::RESSOURCE_IP) {
            return (int) $this->garde->limiteIp($ws, $cle, $jour, $this->garde->freinsDesLimites($ws, new DateTimeImmutable('now'))['part']);
        }

        return $this->plafondsDomaines($ws, $jour)[$cle]['domaine'] ?? 0;
    }

    /** @return array<string, array{domaine: int, boites: int}> plafond de chaque domaine et somme des quotas de ses boîtes actives */
    private function plafondsDomaines(string $ws, DateTimeImmutable $jour): array
    {
        if ($this->plafondsCalcules !== null) {
            return $this->plafondsCalcules;
        }
        $freins = $this->garde->freinsDesLimites($ws, new DateTimeImmutable('now'));
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->where('etat', 'active')
            ->orderBy('cree_le')->orderBy('id')->get(['id', 'adresse']));
        $plafonds = [];
        foreach ($lignes as $b) {
            $domaine = strtolower(substr(strrchr((string) $b->adresse, '@') ?: '@', 1));
            $l = $this->garde->limites($ws, (string) $b->id, (string) $b->adresse, $jour, $freins['humain'], $freins['part']);
            $plafonds[$domaine] = [
                'domaine' => max($plafonds[$domaine]['domaine'] ?? 0, $l['domaine']),
                'boites' => ($plafonds[$domaine]['boites'] ?? 0) + $l['boite'],
            ];
        }

        return $this->plafondsCalcules = $plafonds;
    }

    /** Le plafond du jour de l'espace, calculé comme la passerelle le fait (réglages et plafond dur). */
    private function plafondEspace(string $ws): int
    {
        $dur = max(1, min($this->socle->plafondDur($ws), PasserelleLocale::PLAFOND_ABSOLU));
        $borne = max(1, min((int) config('envoi.plafond_global_borne'), PasserelleLocale::PLAFOND_ABSOLU));

        return max(0, min((int) config('envoi.plafond_jour'), (int) config('envoi.plafond_global_jour'), $dur, $borne));
    }

    /**
     * Ressources comptées pour l'espace (une ligne par type et par clé) et messages envoyés aujourd'hui.
     *
     * @return list<array{type: string, cle: string, envoyes: int}>
     */
    private function ressourcesConnues(string $ws, DateTimeImmutable $jour): array
    {
        $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_chauffe_jours')->where('workspace_id', $ws)
            ->where('ressource_type', BudgetChauffe::RESSOURCE_IP)->where('boite', '<>', DepotChauffe::BOITE_RETOURS)
            ->groupBy('boite')->orderBy('boite')
            ->selectRaw('boite, COALESCE(SUM(envoyes) FILTER (WHERE jour = ?), 0) AS aujourdhui', [$jour->format('Y-m-d')])->get());
        $liste = [];
        foreach ($lignes as $l) {
            $cle = (string) $l->boite;
            $liste[] = ['type' => BudgetChauffe::RESSOURCE_IP, 'cle' => str_starts_with($cle, 'ip:') ? substr($cle, 3) : $cle, 'envoyes' => (int) $l->aujourdhui];
        }
        // Domaines : UNE ressource par nom de domaine (boîtes sommées), jamais l'identifiant d'une boîte ni la pseudo-boîte des retours.
        foreach ($this->depot->domainesDeLEspace($ws, $jour) as $domaine => $envoyes) {
            $liste[] = ['type' => BudgetChauffe::RESSOURCE_DOMAINE, 'cle' => (string) $domaine, 'envoyes' => $envoyes];
        }

        return $liste;
    }

    /**
     * @return array{ressource: array<string, mixed>, jourDeChauffe: int, effectifs: list<DateTimeImmutable>, reculs: list<DateTimeImmutable>}
     */
    private function vue(string $ws, string $type, string $cle, int $envoyes, DateTimeImmutable $jour): array
    {
        $reculs = $this->depot->reculsDe($ws, $type, $cle, $jour);
        $effectifs = BudgetChauffe::joursEffectifs($this->depot->volumesRessource($ws, $type, $cle, $jour), Seuils::JOUR_EFFECTIF_PART, $reculs);
        $jc = CourbeChauffe::jourDeChauffeAvecReculs($effectifs, $reculs, $jour);
        $palier = CourbeChauffe::palierEtendu($jc);
        $fin = null;
        foreach (CourbeChauffe::PALIERS_ETENDUS as $ligne) {
            if ($ligne['jusqua'] === null || max(1, $jc) <= $ligne['jusqua']) {
                $fin = $ligne['jusqua'];
                break;
            }
        }
        $estDomaine = $type === BudgetChauffe::RESSOURCE_DOMAINE;
        $mesures = $estDomaine ? $this->depot->mesuresDomaine($ws, $cle, $jour) : null;
        $motifPause = $estDomaine ? $this->depot->domaineEnPause($ws, $cle) : null;
        $reculAujourdhui = false;
        foreach ($reculs as $r) {
            $reculAujourdhui = $reculAujourdhui || $r->format('Y-m-d') === $jour->format('Y-m-d');
        }

        return [
            'jourDeChauffe' => $jc, 'effectifs' => $effectifs, 'reculs' => $reculs,
            'ressource' => [
                'id' => $type . ':' . $cle,
                'type' => $type,
                'libelle' => $this->libelle($ws, $type, $cle),
                'palier' => $palier,
                'jours_effectifs' => count($effectifs),
                'jours_avant_palier_suivant' => $fin === null ? null : max(0, $fin - max(1, $jc) + 1),
                'total_palier' => $this->garde->auDessusDuDefaut($ws, $jour) ? $this->totalApplique($ws, $type, $cle, $jour) : CourbeChauffe::quotaRessourceEtendu($jc),
                'envoyes_aujourdhui' => $envoyes,
                'tenu_jusqu_au' => null,
                'motif_tenue' => null,
                'peut_reculer' => $palier !== 'P1' && ! $reculAujourdhui,
                'plaintes_7j' => $mesures['plaintes7j'] ?? null,
                'rebonds_durs_7j' => $mesures['rebonds7j'] ?? null,
                'en_pause' => $motifPause !== null,
                'motif_pause' => $motifPause,
                'peut_pauser' => $estDomaine && $motifPause === null,
            ],
        ];
    }

    /** Nom affiché : le domaine de la boîte pour un domaine (jamais l'adresse entière), la clé elle-même pour une IP. */
    private function libelle(string $ws, string $type, string $cle): string
    {
        if ($type !== BudgetChauffe::RESSOURCE_DOMAINE) {
            return $cle;
        }
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $cle) !== 1) {
            return $cle;
        }
        $adresse = WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->where('workspace_id', $ws)->where('id', $cle)->value('adresse'));

        return is_string($adresse) && str_contains($adresse, '@') ? strtolower(substr($adresse, (int) strrpos($adresse, '@') + 1)) : $cle;
    }

    /** @return list<array{palier: string, jours_min: int, jours_max: int, total_jour: int}> P8 n'a pas de fin : `jours_max` y vaut `jours_min`. */
    private function paliers(): array
    {
        $table = [];
        $debut = 1;
        foreach (CourbeChauffe::PALIERS_ETENDUS as $ligne) {
            $fin = $ligne['jusqua'] ?? $debut;
            $table[] = ['palier' => $ligne['palier'], 'jours_min' => $debut, 'jours_max' => $fin, 'total_jour' => $ligne['total']];
            $debut = $fin + 1;
        }

        return $table;
    }
}
