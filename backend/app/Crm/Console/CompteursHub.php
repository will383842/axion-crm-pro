<?php

namespace App\Crm\Console;

use App\Crm\Taxonomy;
use App\Support\ChiffreLent;
use App\Support\DelaiRequeteSql;
use App\Support\EntreprisesFermees;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * COMPTEURS DU HUB DE CONTACTS — les pastilles de la navigation (conception
 * §2.2), rendues à CHAQUE affichage de l'écran.
 *
 * Pourquoi cette classe existe (mesure, pas supposition) :
 * `_REPORTS/2026-08-18_MESURE-PERFORMANCE-REFERENCE.md` §4 n°1 — l'agrégat
 * `GROUP BY relation_type, lifecycle_stage` était un **balayage séquentiel
 * complet** de `companies`. 300 000 fiches → 337 à 476 ms mesurés ; la
 * production en porte **4,29 M dans le même workspace**, donc de l'ordre de
 * **3 s à chaque rendu de navigation**, et ça grandit avec la collecte.
 *
 * Deux correctifs, qui ne se remplacent pas :
 *
 *   1. **Un index couvrant** (`idx_companies_ws_counts`, migration
 *      `2026_08_19_000001`) : le calcul devient un `Index Only Scan` — c'est le
 *      plancher, ce qu'on paye quand le cache est froid.
 *   2. **Un cache court, par workspace** (ci-dessous) : le calcul sort du
 *      chemin d'affichage. Le cahier des charges demande des compteurs qui
 *      « appellent une action », pas un total à la seconde près — le rapport de
 *      mesure conclut que « les rafraîchir toutes les cinq minutes suffit ».
 *
 * `Cache::flexible` plutôt que `Cache::remember`, à dessein : au-delà de la
 * fenêtre fraîche, la valeur périmée est servie IMMÉDIATEMENT et le recalcul
 * part en différé, sous verrou. Avec `remember`, l'expiration provoque une
 * ruée : le critère §29 n°17 exige dix sessions simultanées sans dégradation,
 * et dix balayages lancés à la même seconde sont exactement ce qu'il ne faut
 * pas. Le verrou de `flexible` fait qu'un seul recalcule.
 *
 * ⚠️ Le cache est **par workspace**, jamais global : deux univers ne partagent
 * pas un compteur. La clé porte l'identifiant de workspace, et un test le garde
 * (`CompteursHubTest`, « le cache ne fuit pas d'un workspace à l'autre »).
 */
final class CompteursHub
{
    /**
     * Fenêtre FRAÎCHE : en deçà, la valeur en cache est servie telle quelle.
     * Cinq minutes — la valeur du rapport de mesure §4 n°1.
     */
    public const FRAIS_SECONDES = 300;

    /**
     * Fenêtre PÉRIMÉE : entre `FRAIS_SECONDES` et celle-ci, la valeur est encore
     * servie (immédiatement) mais un recalcul part en différé. Au-delà, plus
     * rien en cache : le calcul redevient synchrone.
     */
    public const PERIME_SECONDES = ChiffreLent::PERIME_SECONDES;

    /**
     * `v1` dans la clé : le jour où la forme de la charge utile change, la
     * version change avec elle. Sans cela, un déploiement sert pendant une heure
     * des charges utiles de l'ancienne forme à du code neuf.
     */
    public static function cle(string $workspaceId): string
    {
        return 'crm:hub:counts:v1:' . $workspaceId;
    }

    /**
     * Les compteurs du workspace, depuis le cache quand c'est possible.
     *
     * @return array{total: int, by_relation_type: array<string, int>, by_lifecycle_stage: array<string, int>, computed_at: string}
     */
    public static function pour(string $workspaceId): array
    {
        /** @var mixed $charge */
        $charge = Cache::flexible(
            self::cle($workspaceId),
            [self::FRAIS_SECONDES, self::PERIME_SECONDES],
            static fn (): array => self::calculer($workspaceId),
            // Verrou BORNÉ. Par défaut `flexible` prend un verrou SANS expiration :
            // un processus tué entre la prise et le relâchement le laisserait posé
            // pour toujours, et les compteurs de ce workspace ne se
            // rafraîchiraient plus JAMAIS — une panne muette, celle qui coûte le
            // plus cher à diagnostiquer. Trente secondes : très au-dessus du
            // calcul mesuré, très en dessous de la fenêtre de fraîcheur.
            lock: ['seconds' => 30],
        );

        // Défense contre une charge utile d'une forme antérieure restée en
        // cache (déploiement, clé recyclée) : on recalcule plutôt que de servir
        // un objet incomplet à l'écran.
        if (! is_array($charge) || ! isset($charge['total'], $charge['by_relation_type'], $charge['by_lifecycle_stage'], $charge['computed_at'])) {
            return self::calculer($workspaceId);
        }

        /** @var array{total: int, by_relation_type: array<string, int>, by_lifecycle_stage: array<string, int>, computed_at: string} $charge */
        return $charge;
    }

    /**
     * Les mêmes compteurs, `null` tant qu'ils ne sont pas connus : l'écran ne
     * paie plus le calcul (mesuré jusqu'à 20 s à froid). Cf. `ChiffreLent`.
     *
     * @return array{total: int, by_relation_type: array<string, int>, by_lifecycle_stage: array<string, int>, computed_at: string}|null
     */
    public static function pourOuInconnu(string $workspaceId): ?array
    {
        $charge = ChiffreLent::lire(self::cle($workspaceId), $workspaceId, self::FRAIS_SECONDES, self::calcul($workspaceId));
        // Forme inconnue laissée par une version antérieure : `pour()` recalcule.
        if (is_array($charge) && ! isset($charge['total'], $charge['by_relation_type'], $charge['by_lifecycle_stage'], $charge['computed_at'])) {
            return self::pour($workspaceId);
        }

        /** @var array{total: int, by_relation_type: array<string, int>, by_lifecycle_stage: array<string, int>, computed_at: string}|null $charge */
        return $charge;
    }

    /** Les compteurs servis sont-ils anciens (un recalcul est parti, l'écran doit les redemander) ? */
    public static function aRelire(string $workspaceId): bool
    {
        return ! ChiffreLent::estFraiche(self::cle($workspaceId), self::FRAIS_SECONDES);
    }

    /** Réchauffage : calcule maintenant si rien de frais n'est en cache. L'échec remonte. */
    public static function rechauffer(string $workspaceId): bool
    {
        return ChiffreLent::rechaufferOuEchouer(self::cle($workspaceId), $workspaceId, self::FRAIS_SECONDES, self::calcul($workspaceId));
    }

    /** @return \Closure(): array<string, mixed> */
    private static function calcul(string $workspaceId): \Closure
    {
        return static fn (): array => self::calculer($workspaceId, elargirDelai: false);
    }

    /**
     * Oublie les compteurs d'un workspace — à appeler depuis les écritures de la
     * console qui déplacent une fiche d'une case à l'autre (changement d'étape
     * en masse). Volontairement PAS branché sur les écritures de la collecte :
     * celle-ci insère par centaines de milliers, et invalider à chaque insertion
     * ferait recalculer en permanence ce que le cache est là pour éviter.
     */
    public static function oublier(string $workspaceId): void
    {
        $cle = self::cle($workspaceId);

        Cache::forget($cle);
        // `flexible` tient un second marqueur : sans lui, la date de calcul
        // survivrait à l'oubli et fausserait la fenêtre de fraîcheur.
        Cache::forget('illuminate:cache:flexible:created:' . $cle);
    }

    /**
     * Le calcul, sans cache. Une seule requête agrégée : un compteur par entrée
     * de menu aurait fait huit requêtes à chaque rendu de page.
     *
     * Les tableaux sont pré-remplis à zéro sur la taxonomie FERMÉE (§Taxonomy) :
     * une case sans fiche doit s'afficher « 0 », pas disparaître de l'écran.
     *
     * @return array{total: int, by_relation_type: array<string, int>, by_lifecycle_stage: array<string, int>, computed_at: string}
     */
    public static function calculer(string $workspaceId, bool $elargirDelai = true): array
    {
        /** @var array<string, int> $byType */
        $byType = array_fill_keys(Taxonomy::BUSINESS_RELATION_TYPES, 0);
        /** @var array<string, int> $byStage */
        $byStage = array_fill_keys(Taxonomy::BUSINESS_LIFECYCLE_STAGES, 0);

        // Les trois colonnes, et rien d'autre : c'est ce qui rend l'index
        // `idx_companies_ws_counts` COUVRANT. Ajouter une colonne ici
        // (`created_at`, `quality_score`…) suffirait à faire retomber le plan
        // sur un accès au tas — la garde « les compteurs sont servis par un
        // index couvrant » (`CompteursHubTest`) rougit dans ce cas.
        //
        // `WorkspaceContext::run` et pas seulement le `where` : `companies` porte
        // une policy RLS en FORCE, alimentée par la variable de session
        // `app.current_workspace_id`. En HTTP c'est le middleware
        // `SetCurrentWorkspace` qui la pose — mais il la RETIRE au `terminate()`,
        // et le rafraîchissement différé de `Cache::flexible` s'exécute
        // précisément après la réponse. Sans ce contexte posé par le calcul
        // lui-même, la requête verrait ZÉRO ligne sous le rôle applicatif et
        // mettrait en cache « total : 0 » pour une heure — un écran vide, sans
        // erreur nulle part. Le contexte est restauré ensuite, y compris sur
        // exception.
        //
        // `DelaiRequeteSql::etendu` : mesuré à ~20 s à froid en production le
        // 2026-10-02 (4,3 M de fiches, carte de visibilité à 62 % → relectures
        // du tas). Ce calcul tourne PENDANT une requête web — synchrone au
        // premier affichage, différé ensuite — donc sous le délai de 15 s des
        // écrans : sans élargissement local, il échouerait à chaque fois et
        // les pastilles ne s'afficheraient plus jamais.
        $delai = static fn (callable $lecture): mixed => $elargirDelai ? DelaiRequeteSql::etendu(120, $lecture) : $lecture();
        $rows = $delai(static fn () => WorkspaceContext::run($workspaceId, static fn () => DB::table('companies')
            ->selectRaw('relation_type, lifecycle_stage, count(*) AS total')
            ->where('workspace_id', $workspaceId)
            ->whereNull('deleted_at')
            ->groupBy('relation_type', 'lifecycle_stage')
            ->get()));

        // 27/10/2026 — les fiches fermées selon l'INSEE ne comptent pas, PAR
        // DIFFÉRENCE (cf. `EntreprisesFermees`) : le comptage de toutes garde
        // son parcours d'index couvrant, celui des fermées passe par leur
        // petit index partiel `idx_companies_ws_fermees`.
        $fermees = $delai(static fn () => WorkspaceContext::run($workspaceId, static fn () => EntreprisesFermees::appliquer(
            DB::table('companies')
                ->selectRaw('relation_type, lifecycle_stage, count(*) AS total')
                ->where('workspace_id', $workspaceId)
                ->whereNull('deleted_at'),
            EntreprisesFermees::SEULES,
        )->groupBy('relation_type', 'lifecycle_stage')->get()));
        $aRetirer = [];
        foreach ($fermees as $row) {
            $aRetirer[(string) $row->relation_type . '|' . (string) $row->lifecycle_stage] = (int) $row->total;
        }

        $total = 0;
        foreach ($rows as $row) {
            $count = max(0, (int) $row->total - ($aRetirer[(string) $row->relation_type . '|' . (string) $row->lifecycle_stage] ?? 0));
            $total += $count;

            $type = is_string($row->relation_type) ? $row->relation_type : '';
            if (array_key_exists($type, $byType)) {
                $byType[$type] += $count;
            }

            $stage = is_string($row->lifecycle_stage) ? $row->lifecycle_stage : '';
            if (array_key_exists($stage, $byStage)) {
                $byStage[$stage] += $count;
            }
        }

        return [
            'total' => $total,
            'by_relation_type' => $byType,
            'by_lifecycle_stage' => $byStage,
            // Temps universel (§29 n°16) : l'écran affiche dans le fuseau de
            // l'utilisateur, la donnée se stocke et circule en UTC.
            'computed_at' => now()->utc()->toIso8601ZuluString(),
        ];
    }
}
