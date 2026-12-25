<?php

namespace App\Console\Commands;

use App\Envoi\Chauffe\CausesDePause;
use App\Envoi\Chauffe\LeveePauses;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Lève la pause d'UN domaine d'envoi, et les pauses de liste noire qui le bloquent (domaine, IP de l'espace) : décision humaine, locale, journalisée, refusée tant que la cause est présente ou inconnue. */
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
        $avant = $constats->pausesDeListage($ws, $domaine);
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
        $restent = $constats->pausesDeListage($ws, $domaine);
        $this->info("Plus aucune pause propre au domaine {$domaine} (journalisé).");
        foreach (array_diff($avant, $restent) as $r) {
            $this->info("Pause de liste noire levée pour {$r} (journalisé).");
        }
        foreach ($restent as $r) {
            $this->warn("RESTE BLOQUÉ : {$r}, pause de liste noire. " . ucfirst(LeveePauses::RETRAIT_A_CONSTATER));
        }

        return self::SUCCESS;
    }
}
