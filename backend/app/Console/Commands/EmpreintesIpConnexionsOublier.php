<?php

namespace App\Console\Commands;

use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * CRM v2 · L8-07 — l'empreinte d'IP des connexions est gardée 12 mois, puis mise à NULL.
 *
 * AUCUNE ligne n'est supprimée : la connexion reste (date, méthode, appareil), seule la clé
 * `empreinte_ip` de `context` passe à `null`. Espace par espace : `business_events` porte une RLS.
 *
 * ⚠️ Le déclencheur « ajout seul » (L8-01) refuse aujourd'hui toute modification de `context` : tant
 * qu'il n'a pas d'exception pour ce geste, la base refuse. La commande ne le contourne pas : elle
 * échoue bruyamment (journal `critical`, code ≠ 0). Voir CRM2-LOT8-EXPLOITATION.md §2.2.
 */
class EmpreintesIpConnexionsOublier extends Command
{
    public const SIGNATURE_PLANIFIEE = 'rgpd:empreintes-ip-connexions';

    protected $signature = 'rgpd:empreintes-ip-connexions {--dry-run : Compte sans rien écrire}';

    protected $description = 'Met à NULL l’empreinte d’IP des connexions au-delà de la durée de conservation (12 mois par défaut)';

    public function handle(): int
    {
        // Durée illisible ou nulle : on refuse, plutôt que d'effacer trop tôt.
        $mois = filter_var(config('crm.journaux.empreinte_ip_mois'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! is_int($mois)) {
            Log::critical('rgpd.empreintes_ip.duree_invalide');
            $this->error('crm.journaux.empreinte_ip_mois doit être un entier supérieur ou égal à 1 : rien n’a été modifié.');

            return self::FAILURE;
        }

        $limite = now()->subMonthsNoOverflow($mois);
        $essai = (bool) $this->option('dry-run');
        $total = 0;
        $refus = [];

        foreach (DB::table('workspaces')->orderBy('id')->pluck('id')->all() as $espace) {
            $espace = (string) $espace;
            try {
                // La transaction isole le refus d'un espace : les suivants sont traités quand même.
                $total += WorkspaceContext::run($espace, static fn (): int => DB::transaction(static function () use ($espace, $limite, $essai): int {
                    $lignes = DB::table('business_events')
                        ->where('workspace_id', $espace)
                        ->where('action', 'connexion')
                        ->where('created_at', '<', $limite)
                        ->whereRaw("context->>'empreinte_ip' IS NOT NULL");

                    return $essai
                        ? $lignes->count()
                        : $lignes->update(['context' => DB::raw("jsonb_set(context, '{empreinte_ip}', 'null'::jsonb)")]);
                }));
            } catch (QueryException $e) {
                $refus[] = $espace;
                Log::critical('rgpd.empreintes_ip.refus_base', ['workspace_id' => $espace, 'sqlstate' => $e->getCode()]);
            }
        }

        $this->info("empreintes d’IP de plus de {$mois} mois : {$total} " . ($essai ? 'à mettre à NULL (essai à blanc)' : 'mises à NULL'));
        if ($refus !== []) {
            $this->error(count($refus) . ' espace(s) refusé(s) par la base : empreintes toujours présentes.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
