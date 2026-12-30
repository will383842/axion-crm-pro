<?php

namespace App\Crm\Sites;

use Closure;

/**
 * LA CHARGE DE LA MACHINE, par cœur, sur une minute (celle de l'hôte). Le frein de la vérification des sites la lit ici ;
 * un essai donne sa propre lecture, pour ne pas dépendre du poste qui le joue.
 */
final class ChargeMachine
{
    /** @param  (Closure(): float)|null  $lecture  charge par cœur, à la place de celle de la machine */
    public function __construct(private readonly ?Closure $lecture = null) {}

    public function parCoeur(): float
    {
        return $this->lecture !== null
            ? ($this->lecture)()
            : (float) (sys_getloadavg()[0] ?? 0.0) / self::coeurs();
    }

    public static function coeurs(): int
    {
        static $coeurs = null;

        return $coeurs ??= max(1, substr_count((string) @file_get_contents('/proc/cpuinfo'), "\nprocessor") + 1);
    }
}
