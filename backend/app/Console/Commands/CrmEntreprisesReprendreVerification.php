<?php

namespace App\Console\Commands;

use App\Crm\Sites\DemandeContinue;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * REPRENDRE la vérification des sites demandée en CONTINU (toutes les 5
 * minutes, `routes/console.php`) — ou l'arrêter (`--arreter`).
 *
 * Sans demande active, ne fait rien : ce n'est jamais elle qui décide de
 * vérifier. Elle ne fait rien non plus quand un passage tient le verrou, ni
 * pendant la pause d'un autre traitement lourd. Elle n'ouvre pas de passage au
 * journal des collectes : c'est la vérification qu'elle relance qui l'ouvre.
 */
class CrmEntreprisesReprendreVerification extends Command
{
    public const SIGNATURE_PLANIFIEE = 'crm:entreprises:verification-continue-reprendre';

    protected $signature = self::SIGNATURE_PLANIFIEE
        . ' {--arreter : Arrêter le mode continu (le curseur est gardé)}';

    protected $description = 'Reprend la vérification des sites demandée en continu, au curseur ; --arreter la clôt.';

    public function handle(): int
    {
        $slug = (string) config('crm.ingest.business_workspace', 'axion-ia');
        $id = DB::table('workspaces')->where('slug', $slug)->whereNull('deleted_at')->value('id');
        if ($id === null) {
            return self::SUCCESS;
        }
        $workspaceId = (string) $id;

        if ((bool) $this->option('arreter')) {
            $arrete = WorkspaceContext::run($workspaceId, static fn (): bool => DemandeContinue::clore($workspaceId, 'arrete'));
            $this->line($arrete ? 'Mode continu arrêté.' : 'Aucun mode continu à arrêter.');

            return self::SUCCESS;
        }

        $demande = WorkspaceContext::run($workspaceId, static function () use ($workspaceId): ?array {
            $demande = DemandeContinue::lire($workspaceId);
            if ($demande === null || ($demande['active'] ?? false) !== true || DemandeContinue::verrouTenu($workspaceId)) {
                return null;
            }
            if ((int) ($demande['echecs'] ?? 0) >= DemandeContinue::ESSAIS_MAX) {
                DemandeContinue::abandonner($workspaceId);

                return null;
            }

            return DemandeContinue::doitCeder($workspaceId, Carbon::now()) ? null : $demande;
        });
        if ($demande === null) {
            return self::SUCCESS;
        }

        // Demande écrite avant le plafond à 24 : « 6 » et « 40 » étaient les défauts d'alors, pas un choix. Les défauts d'aujourd'hui valent.
        if (! isset($demande['reglage']) && (int) ($demande['concurrence'] ?? 0) === 6) {
            unset($demande['concurrence'], $demande['paquet']);
        }

        $options = ['--continu' => true, '--reprise' => true];
        foreach (['audience' => '--audience', 'metier' => '--metier', 'paquet' => '--paquet', 'concurrence' => '--concurrence', 'delai' => '--delai-domaine-ms', 'timeout' => '--timeout'] as $cle => $option) {
            if (isset($demande[$cle])) {
                $options[$option] = (string) $demande[$cle];
            }
        }

        return $this->call('crm:entreprises:verifier-sites', $options);
    }
}
