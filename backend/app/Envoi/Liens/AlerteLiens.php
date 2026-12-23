<?php

namespace App\Envoi\Liens;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** ENV-L5B — alerte critique de la surveillance des liens : une par heure et par clé. Cache en panne : l'alerte part quand même. */
final class AlerteLiens
{
    private const SILENCE_SECONDES = 3600;

    /** Un week-end prolongé sépare parfois deux essais d'un même message. */
    private const MEMOIRE_CONSTAT_SECONDES = 7 * 86400;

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

    /**
     * Une situation déjà constatée il y a `$minutes` ou plus, et toujours là ? Le premier constat est seulement noté. Cache en panne :
     * vrai (mieux vaut une alerte de trop qu'un silence).
     */
    public static function dure(string $cle, int $minutes): bool
    {
        try {
            $cle = 'envoi:liens:constat:' . hash('sha256', $cle);
            Cache::add($cle, now()->getTimestamp(), self::MEMOIRE_CONSTAT_SECONDES);

            return now()->getTimestamp() - (int) Cache::get($cle, now()->getTimestamp()) >= $minutes * 60;
        } catch (Throwable) {
            return true;
        }
    }
}
