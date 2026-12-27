<?php

namespace App\Jobs;

use App\Crm\Presse\ClassementRattachement;
use App\Jobs\Concerns\RunsInWorkspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Le classement des « journalistes à rattacher » d'un espace (C10) : un seul à la fois par espace. Lecture de la base, écriture du cache. */
class ClasserRattachementPresse implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RunsInWorkspace;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function uniqueId(): string
    {
        return (string) $this->espaceCible;
    }

    public function handle(ClassementRattachement $classement): void
    {
        $espace = $this->espaceDuJob();
        $this->inWorkspace($espace, fn () => $classement->classer((string) $espace));
    }
}
