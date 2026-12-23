<?php

namespace App\Envoi\Liens;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** ENV-L5B — alerte critique de la surveillance des liens : une par heure et par clé. Cache en panne : l'alerte part quand même. */
final class AlerteLiens
{
    private const SILENCE_SECONDES = 3600;

    /** @param  array<string, mixed>  $contexte */
    public static function critique(string $cle, string $message, array $contexte = []): void
    {
        try {
            $deja = ! Cache::add('envoi:liens:alerte:' . $cle, 1, self::SILENCE_SECONDES);
        } catch (Throwable) {
            $deja = false;
        }
        if (! $deja) {
            Log::critical($message, $contexte);
        }
    }
}
