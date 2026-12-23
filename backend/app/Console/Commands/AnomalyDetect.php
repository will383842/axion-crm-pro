<?php

namespace App\Console\Commands;

use App\Console\Concerns\ParcourtLesEspaces;
use App\Services\LLM\AlerteCoutMois;
use App\Services\LLM\DepenseMoisLlm;
use App\Socle\Alertes\Alerte;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Anomaly detector (15 min) — deux contrôles à SEUIL FIXE (aucune moyenne n'est calculée) :
 * - taux d'échec des collectes sur 1 h > 15 %, tous espaces réunis, à partir de 20 passages ;
 * - coût IA de l'espace depuis le début du MOIS, à 80 % puis 100 % de son plafond : même calcul que la coupure de
 *   `LLMRouterService` ({@see DepenseMoisLlm}), une alerte par mois, par palier et par plafond ({@see AlerteCoutMois}).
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

    /** Dit dans chaque alerte de cette commande : les seuils réellement appliqués. */
    public const SEUILS = 'Seuils fixes : échecs de collecte > 15 % sur 1 h (tous espaces réunis, au moins 20 passages) ; '
        . 'coût IA depuis le début du mois à 80 % puis 100 % du plafond de l’espace, une alerte par mois, par palier et par plafond (0 = pas de plafond).';

    protected $signature = 'anomaly:detect';

    protected $description = 'Détecte les anomalies de collecte (échecs sur 1 h) et de coût IA (depuis le début du mois), à seuils fixes.';

    public function handle(AlerteCoutMois $alerteCout): int
    {
        $echecs = 0;
        $total = 0;
        $couts = 0;
        $code = $this->dansChaqueEspace(function (string $espace) use (&$echecs, &$total, &$couts, $alerteCout): int {
            // Échecs de scraping (1h)
            $row = DB::selectOne(<<<'SQL'
                SELECT COUNT(*) FILTER (WHERE status = 'failed') AS echecs, COUNT(*) AS total
                FROM scraper_runs
                WHERE workspace_id = ? AND created_at > now() - INTERVAL '1 hour'
            SQL, [$espace]);
            $echecs += (int) ($row->echecs ?? 0);
            $total += (int) ($row->total ?? 0);

            // Coût IA du mois : annoncé à part, une fois par mois, par palier et par plafond. Une panne ici n'empêche ni les autres espaces ni les collectes.
            try {
                $anomalie = $alerteCout->verifier($espace);
            } catch (\Throwable $e) {
                Log::error('anomaly:detect : alerte de coût en échec, retentée au passage suivant.', ['workspace_id' => $espace, 'exception' => $e::class]);

                return self::FAILURE;
            }
            if ($anomalie !== null) {
                $couts++;
                $this->warn((string) json_encode($anomalie, JSON_UNESCAPED_SLASHES));
            }

            return self::SUCCESS;
        });

        $rate = $total > 0 ? $echecs / $total : 0.0;
        $anomalies = $rate > 0.15 && $total >= 20
            ? [['kind' => 'scraping_failure_rate', 'value' => $rate, 'threshold' => 0.15, 'window' => '1h']]
            : [];

        if (empty($anomalies)) {
            if ($couts === 0) {
                $this->info('Aucune anomalie nouvelle.');
            }

            return $code;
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
                '· %s : %s (seuil %s)',
                $a['kind'],
                number_format($a['value'], 4, ',', ' '),
                number_format($a['threshold'], 4, ',', ' '),
            ),
            $anomalies,
        );

        app(Alerte::class)->envoyer(
            'CRM — ' . count($anomalies) . ' anomalie(s) detectee(s)',
            implode('
', $lignes)
            . '

Detecteur : `anomaly:detect`, toutes les 15 min.'
            . "\n" . self::SEUILS,
            'crm',
            'critique',
            null,
            ['anomalies' => $anomalies],
        );

        return $code;
    }
}
