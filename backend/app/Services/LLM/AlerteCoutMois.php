<?php

namespace App\Services\LLM;

use App\Console\Commands\AnomalyDetect;
use App\Services\Audit\AuditHashChain;
use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;

/**
 * Annonce UNE fois par espace, par mois, par palier (80 %, 100 %) ET par plafond que la dépense IA approche ou atteint le plafond.
 *
 *  - MARQUE : une ligne `audit_logs` (ajout seul), écrite seulement quand le courriel est parti, comme `EcartsReseauApporteur`.
 *    Sans marque, l'alerte est retentée au passage suivant ; la cloche, elle, ne sonne qu'une fois dans le mois.
 *  - DEUX PROCESSUS : un verrou consultatif par espace, de session (aucune transaction ouverte pendant l'envoi du courriel). Verrou
 *    pris ailleurs = l'autre processus s'en charge. La marque est relue SOUS le verrou.
 *  - PLAFOND CHANGÉ en cours de mois : il est dans la marque et dans le titre (cloche et regroupement), donc le nouveau plafond a ses
 *    propres alertes. Sans cela, l'IA se couperait en silence au nouveau plafond.
 *  - Le palier 100 % atteint d'emblée ne fait partir que l'alerte 100 %.
 */
final class AlerteCoutMois
{
    public const EVENEMENT = 'llm.alerte_cout';

    public function __construct(private readonly Alerte $alerte, private readonly AuditHashChain $audit) {}

    /** @return ?array{kind: string, workspace_id: string, value: float, threshold: float} l'anomalie non encore annoncée, ou null */
    public function verifier(string $espace): ?array
    {
        $mois = DepenseMoisLlm::lire($espace);
        $palier = $mois->palier();
        if ($palier === null) {
            return null;
        }
        $cle = self::EVENEMENT . ':' . $espace;
        if (! (bool) DB::selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', [$cle])->ok) {
            return null;
        }
        try {
            return $this->annoncer($espace, $mois, $palier);
        } finally {
            DB::select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$cle]);
        }
    }

    /** @return ?array{kind: string, workspace_id: string, value: float, threshold: float} */
    private function annoncer(string $espace, DepenseMoisLlm $mois, int $palier): ?array
    {
        $chemin = 'llm/cout/' . $mois->debut->format('Y-m') . '/palier/' . $palier . '/plafond/' . number_format($mois->plafond, 2, '.', '');
        if (DB::table('audit_logs')->where('workspace_id', $espace)->where('created_at', '>=', $mois->debut)
            ->where('event_type', self::EVENEMENT)->where('path', $chemin)->exists()) {
            return null;
        }

        $coupee = $palier === DepenseMoisLlm::PALIER_COUPE;
        $anomalie = ['kind' => $coupee ? 'llm_cost_cap_reached' : 'llm_cost_near_cap', 'workspace_id' => $espace, 'value' => $mois->depense, 'threshold' => $mois->seuil($palier)];
        $partie = $this->alerte->envoyerJusquAuCourriel(
            'CRM : coût IA de ' . $mois->debut->format('m/Y') . ', ' . $palier . ' % du plafond de ' . self::euros($mois->plafond) . ' atteint (espace ' . $espace . ')',
            'Dépense IA depuis le début du mois : ' . self::euros($mois->depense) . ' pour un plafond de ' . self::euros($mois->plafond) . '. '
            . ($coupee
                ? 'L’IA est COUPÉE pour cet espace jusqu’au mois prochain, ou jusqu’à ce que le plafond soit relevé.'
                : 'À 100 %, l’IA sera coupée pour cet espace jusqu’au mois prochain.')
            . "\n\nDétecteur : `anomaly:detect`.\n" . AnomalyDetect::SEUILS,
            'crm',
            'critique',
            null,
            ['anomalies' => [$anomalie]],
            $mois->debut,
        );
        if ($partie) {
            // L'écriture de la cloche a pu changer l'espace courant : on repose celui de la marque.
            WorkspaceContext::run($espace, fn (): int => $this->audit->record([
                'workspace_id' => $espace, 'method' => self::EVENEMENT, 'path' => $chemin, 'status' => 200, 'user_agent' => 'anomaly-detect',
            ]));
        }

        return $anomalie;
    }

    private static function euros(float $montant): string
    {
        return number_format($montant, 2, ',', ' ') . ' €';
    }
}
