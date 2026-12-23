<?php

use App\Console\Commands\EnvoiLiensListes;
use App\Console\Commands\EnvoiLiensSonde;
use App\Envoi\Liens\AlerteLiens;
use Illuminate\Support\Facades\Schedule;

// ENV-L5B — surveillance des hôtes de liens. Chacune DERRIÈRE son interrupteur (faux par défaut) ; la commande se garde aussi elle-même.
// Lecture DNS ou HTTP seulement : rien n'est envoyé. Un contrôle douteux, incomplet ou mort en route sort en échec, et seul `onFailure` lit
// ce code : sans lui, une panne durable arrêterait les envois en silence. Une tâche qui ne tourne plus du tout est dite par le séquenceur.
$alerter = static fn (string $commande, string $effet): Closure => static function () use ($commande, $effet): void {
    AlerteLiens::critique('tache:' . $commande, '[ENVOI] ' . $commande . ' : contrôle des liens douteux ou incomplet. ' . $effet);
};

Schedule::command(EnvoiLiensListes::SIGNATURE_PLANIFIEE)
    ->everyFifteenMinutes()
    ->withoutOverlapping(14)
    ->onOneServer()
    ->when(fn (): bool => config('envoi.liens.surveillance_active') === true)
    ->onFailure($alerter(EnvoiLiensListes::SIGNATURE_PLANIFIEE, 'Si cela dure 45 minutes, les messages avec lien attendent.'));

Schedule::command(EnvoiLiensSonde::SIGNATURE_PLANIFIEE)
    ->hourlyAt(7)
    ->withoutOverlapping(55)
    ->onOneServer()
    ->when(fn (): bool => config('envoi.liens.sonde_active') === true)
    ->onFailure($alerter(EnvoiLiensSonde::SIGNATURE_PLANIFIEE, 'Si cela dure trois heures, les messages avec lien attendent.'))
    ->runInBackground(); // jusqu'à dix minutes : ne retarde pas les autres tâches de la même minute
