<?php

namespace App\Console\Commands;

use App\Console\Concerns\ParcourtLesEspaces;
use App\Socle\Alertes\Alerte;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Anomaly detector (15 min) — deux contrôles à SEUIL FIXE (aucune moyenne n'est calculée) :
 * - taux d'échec des collectes sur 1 h > 15 %, tous espaces réunis, à partir de 20 passages ;
 * - coût LLM de l'espace depuis minuit > 80 % de son plafond (`cost_cap_eur` ; 0 = pas de plafond, comme `LLMRouterService`).
 * Si anomalie détectée → alerte (cloche + e-mail) + journal d'application.
 *
 * 🔴 PENDANT DES MOIS, CETTE COMMANDE N'A ALERTE PERSONNE (audit 360, 21/08).
 *
 * Elle détectait, puis écrivait :
 *
 *     $this->warn(json_encode($a));
 *     // Sprint 11 : envoi de l'alerte($anomalies);
 *
 * Deux défauts, et ce sont exactement ceux relevés sur `AuditVerifyChain` :
 *
 * 1. LE COMMENTAIRE TENAIT LIEU DE CODE. L'alerte n'existait nulle part.
 * 2. `$this->warn()` ÉCRIT SUR UN FLUX QUE PERSONNE NE LIT. Lancée toutes les
 *    15 minutes par le planificateur, cette commande n'a pas de terminal : sa
 *    sortie part dans le vide.
 *
 * Autrement dit, un détecteur d'anomalies parfaitement fonctionnel tournait
 * quatre fois par heure en ne prévenant personne. *Un détecteur qui n'alerte
 * pas ne se distingue pas d'un détecteur éteint.*
 *
 * Désormais : journal d'application (canal fiable) ET cloche + e-mail (canal lu), par
 * `Alerte`, qui DIT quand elle est éteinte au lieu de se taire.
 *
 * ESPACE COURANT : `scraper_runs` et `llm_usage` sont sous RLS forcée. Sous `axion_app`, les lire sans espace rendait 0 ligne,
 * donc jamais d'anomalie. Elles sont lues espace par espace ; le taux d'échec reste celui de la plateforme (somme des espaces).
 */
class AnomalyDetect extends Command
{
    use ParcourtLesEspaces;

    protected $signature = 'anomaly:detect';

    protected $description = 'Détecte les anomalies de collecte (échecs sur 1 h) et de coût LLM (depuis minuit), à seuils fixes.';

    public function handle(): int
    {
        $echecs = 0;
        $total = 0;
        $couts = [];
        $this->dansChaqueEspace(function (string $espace) use (&$echecs, &$total, &$couts): int {
            // Échecs de scraping (1h)
            $row = DB::selectOne(<<<'SQL'
                SELECT COUNT(*) FILTER (WHERE status = 'failed') AS echecs, COUNT(*) AS total
                FROM scraper_runs
                WHERE workspace_id = ? AND created_at > now() - INTERVAL '1 hour'
            SQL, [$espace]);
            $echecs += (int) ($row->echecs ?? 0);
            $total += (int) ($row->total ?? 0);

            // Coût LLM de l'espace (depuis minuit)
            $cout = (float) (DB::selectOne(<<<'SQL'
                SELECT SUM(cost_eur) AS total_eur
                FROM llm_usage
                WHERE workspace_id = ? AND created_at >= date_trunc('day', now())
            SQL, [$espace])->total_eur ?? 0);
            $cap = (float) DB::table('workspaces')->where('id', $espace)->value('cost_cap_eur');
            if ($cap > 0 && $cout > $cap * 0.8) {
                $couts[] = ['kind' => 'llm_cost_near_cap', 'workspace_id' => $espace, 'value' => $cout, 'threshold' => $cap * 0.8];
            }

            return self::SUCCESS;
        });

        $rate = $total > 0 ? $echecs / $total : 0.0;
        $anomalies = $rate > 0.15 && $total >= 20
            ? [['kind' => 'scraping_failure_rate', 'value' => $rate, 'threshold' => 0.15, 'window' => '1h'], ...$couts]
            : $couts;

        if (empty($anomalies)) {
            $this->info('Aucune anomalie détectée.');

            return self::SUCCESS;
        }

        foreach ($anomalies as $a) {
            $this->warn(json_encode($a, JSON_UNESCAPED_SLASHES));
        }

        // ── L'ALERTE, ENFIN ─────────────────────────────────────────────────
        //
        // Le corps est écrit pour être lu sur un téléphone, à 3 h du matin, par
        // quelqu'un qui n'a pas le contexte : une anomalie par ligne, avec sa
        // valeur ET son seuil, pour qu'on sache tout de suite si c'est un
        // frémissement ou un incendie.
        // ⚠️ Pas de `is_float()` ni de `?? '?'` ici : PHPStan a montre que ces
        // garde-fous etaient du CODE MORT — `value` et `threshold` sont toujours
        // des flottants dans les deux formes d'anomalie ci-dessus. Un garde-fou
        // qui ne peut jamais servir donne l'illusion d'une robustesse, et cache
        // le jour ou la forme change vraiment.
        $lignes = array_map(
            static fn (array $a): string => sprintf(
                '· %s : %s (seuil %s)%s',
                $a['kind'],
                number_format($a['value'], 4, ',', ' '),
                number_format($a['threshold'], 4, ',', ' '),
                isset($a['workspace_id']) ? ' — espace ' . $a['workspace_id'] : '',
            ),
            $anomalies,
        );

        app(Alerte::class)->envoyer(
            'CRM — ' . count($anomalies) . ' anomalie(s) detectee(s)',
            implode('
', $lignes)
            . '

Detecteur : `anomaly:detect`, toutes les 15 min.'
            . '
Seuils fixes : echecs de collecte > 15 % sur 1 h (tous espaces reunis, au moins 20 passages) ; cout LLM depuis minuit > 80 % du plafond de l\'espace (0 = pas de plafond).',
            'crm',
            'critique',
            null,
            ['anomalies' => $anomalies],
        );

        return self::SUCCESS;
    }
}
