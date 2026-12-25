<?php

namespace App\Support\Pannes;

use App\Exceptions\PanneSobre;
use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Repositories\RedisJobRepository;

/** Horizon garde 7 jours le texte entier de l'exception d'une tâche échouée : on ne lui remet que {@see PanneSobre}. */
final class HorizonPannesSobres extends RedisJobRepository
{
    public function failed($exception, $connection, $queue, JobPayload $payload)
    {
        parent::failed(new PanneSobre($exception), $connection, $queue, $payload);
    }
}
