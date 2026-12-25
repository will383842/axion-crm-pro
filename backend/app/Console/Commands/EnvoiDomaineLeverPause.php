<?php

namespace App\Console\Commands;

use App\Envoi\Chauffe\CausesDePause;
use App\Envoi\Chauffe\LeveePauses;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Lève la pause d'UN domaine d'envoi : décision humaine, locale, journalisée, refusée tant que la cause est présente ou inconnue. */
class EnvoiDomaineLeverPause extends Command
{
    protected $signature = 'envoi:domaine-lever-pause {workspace : identifiant du workspace} {domaine : domaine d’envoi} {--auteur= : qui lève (obligatoire)} {--motif= : pourquoi, 10 à 500 caractères, sans adresse (obligatoire)}';

    protected $description = 'Lève la pause d’un domaine d’envoi si sa cause a disparu (local, journalisé, jamais par API)';

    public function handle(LeveePauses $levee, CausesDePause $constats): int
    {
        $ws = (string) $this->argument('workspace');
        $domaine = mb_strtolower(trim((string) $this->argument('domaine')));
        if (! Str::isUuid($ws)) {
            $this->error('Identifiant de workspace invalide.');

            return self::FAILURE;
        }
        try {
            $causes = $levee->domaine($ws, $domaine, (string) $this->option('auteur'), (string) $this->option('motif'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage() . ' Rien n’est écrit.');

            return self::FAILURE;
        }
        if ($causes === null) {
            $this->error('Aucune pause active pour ce domaine dans ce workspace.');

            return self::FAILURE;
        }
        if ($causes !== []) {
            $this->error('Refusé, le domaine reste en pause :');
            foreach ($causes as $c) {
                $this->error('- ' . $c);
            }

            return self::FAILURE;
        }
        $this->info('Pause du domaine levée (journalisé).');
        foreach ($constats->pausesDeListage($ws, $domaine) as $r) {
            $this->warn("RESTE BLOQUÉ : {$r} n’est plus sur une liste noire, mais sa pause de liste noire tient toujours et aucune commande ne la lève. Le signaler.");
        }

        return self::SUCCESS;
    }
}
