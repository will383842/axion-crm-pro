<?php

namespace App\Console\Commands;

use App\Services\Auth\SecoursDoubleAuth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Chemin du workflow manuel `secours-connexion.yml` : dit si le secours de connexion est prêt, ou envoie un code au propriétaire.
 *
 * La sortie finit dans un journal PUBLIC : une seule ligne, `secours : prêt | indisponible | envoyé | refusé`. Aucun argument de
 * compte, aucun motif, aucune adresse, aucun code.
 */
class CrmSecoursDoubleAuth extends Command
{
    protected $signature = 'crm:secours-double-auth {action=etat : etat ou envoyer}';

    protected $description = 'Secours de connexion : état, ou envoi d\'un code au propriétaire (sortie publiable)';

    public function handle(SecoursDoubleAuth $secours): int
    {
        try {
            $action = (string) $this->argument('action');
            if ($action === 'etat') {
                return $this->dire($secours->pret(), 'prêt', 'indisponible');
            }

            return $this->dire($action === 'envoyer' && $secours->emettre(), 'envoyé', 'refusé');
        } catch (Throwable $e) {
            Log::error('secours_double_auth : échec.', ['exception' => $e::class]);

            return $this->dire(false, '', 'refusé');
        }
    }

    private function dire(bool $reussi, string $oui, string $non): int
    {
        $this->line('secours : ' . ($reussi ? $oui : $non));

        return $reussi ? self::SUCCESS : self::FAILURE;
    }
}
