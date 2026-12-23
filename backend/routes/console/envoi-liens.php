<?php

use App\Console\Commands\EnvoiLiensListes;
use App\Console\Commands\EnvoiLiensSonde;
use Illuminate\Support\Facades\Schedule;

// ENV-L5B — surveillance des hôtes de liens. Chacune DERRIÈRE son interrupteur (faux par défaut) ; la commande se garde aussi elle-même.
// Lecture DNS ou HTTP seulement : rien n'est envoyé. Les commandes journalisent elles-mêmes un contrôle douteux.
Schedule::command(EnvoiLiensListes::SIGNATURE_PLANIFIEE)
    ->everyFifteenMinutes()
    ->withoutOverlapping(14)
    ->onOneServer()
    ->when(fn (): bool => config('envoi.liens.surveillance_active') === true);

Schedule::command(EnvoiLiensSonde::SIGNATURE_PLANIFIEE)
    ->hourlyAt(7)
    ->withoutOverlapping(55)
    ->onOneServer()
    ->when(fn (): bool => config('envoi.liens.sonde_active') === true);
