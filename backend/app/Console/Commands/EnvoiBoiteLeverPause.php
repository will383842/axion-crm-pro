<?php

namespace App\Console\Commands;

use App\Envoi\Chauffe\LeveePauses;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Lève la pause d'UNE boîte (automatique ou posée par « Tout arrêter ») : humaine, locale, journalisée, refusée si la cause demeure. */
class EnvoiBoiteLeverPause extends Command
{
    protected $signature = 'envoi:boite-lever-pause {workspace : identifiant du workspace} {boite : identifiant de la boîte} {--auteur= : qui lève (obligatoire)} {--motif= : pourquoi, 10 à 500 caractères, sans adresse (obligatoire)}';

    protected $description = 'Lève la pause d’une boîte d’envoi si sa cause a disparu (local, journalisé, jamais par API)';

    public function handle(LeveePauses $levee): int
    {
        $ws = (string) $this->argument('workspace');
        $boite = (string) $this->argument('boite');
        if (! Str::isUuid($ws) || ! Str::isUuid($boite)) {
            $this->error('Identifiant de workspace ou de boîte invalide.');

            return self::FAILURE;
        }
        try {
            $causes = $levee->boite($ws, $boite, (string) $this->option('auteur'), (string) $this->option('motif'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage() . ' Rien n’est écrit.');

            return self::FAILURE;
        }
        if ($causes === null) {
            $this->error('Aucune pause active : boîte inconnue de ce workspace, ou déjà active.');

            return self::FAILURE;
        }
        if ($causes !== []) {
            $this->error('Refusé, la boîte reste en pause :');
            foreach ($causes as $c) {
                $this->error('- ' . $c);
            }

            return self::FAILURE;
        }
        $this->info('Pause de la boîte levée (journalisé).');

        return self::SUCCESS;
    }
}
