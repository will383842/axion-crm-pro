<?php

namespace App\Services\Audit;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;
use WeakReference;

/**
 * Compte les écritures du journal des actions qui ont échoué : la requête continue, mais l'échec se voit
 * (page Technique, `audit:diagnostic`). Jamais de donnée personnelle : ni SQL, ni valeur, ni message d'erreur
 * (ils citent l'adresse et le chemin), seulement un nombre, une date et un code.
 */
final class EchecsJournal
{
    public const MESSAGE = 'Journal des actions : une écriture a échoué.';

    private const PREFIXE = 'audit:echecs:';

    private const JOURS = 7;

    /** @var WeakReference<Throwable>|null La dernière erreur comptée : la même, relancée puis rattrapée, ne compte qu'une fois. */
    private static ?WeakReference $derniere = null;

    public static function noter(Throwable $e): void
    {
        if (self::$derniere?->get() === $e) {
            return;
        }
        self::$derniere = WeakReference::create($e);
        $cause = $e instanceof QueryException ? 'SQLSTATE ' . $e->getCode() : class_basename($e);

        try {
            Log::critical(self::MESSAGE, ['cause' => $cause]);
            $expire = now()->addDays(self::JOURS + 1);
            Cache::add(self::cle(0), 0, $expire);
            Cache::increment(self::cle(0));
            Cache::put(self::PREFIXE . 'dernier', ['le' => now()->toIso8601String(), 'cause' => $cause], $expire);
        } catch (Throwable) {
            // Compter un échec ne doit jamais casser la requête : le journal d'application a déjà la ligne.
        }
    }

    /** @return array{echecs_7j: int|null, dernier_echec_le: string|null, cause: string|null} `null` = compteur illisible, pas « zéro ». */
    public static function bilan(): array
    {
        try {
            $total = 0;
            for ($j = 0; $j < self::JOURS; $j++) {
                $total += (int) Cache::get(self::cle($j), 0);
            }
            $dernier = $total > 0 ? Cache::get(self::PREFIXE . 'dernier') : null;

            return ['echecs_7j' => $total, 'dernier_echec_le' => $dernier['le'] ?? null, 'cause' => $dernier['cause'] ?? null];
        } catch (Throwable) {
            return ['echecs_7j' => null, 'dernier_echec_le' => null, 'cause' => null];
        }
    }

    private static function cle(int $joursAvant): string
    {
        return self::PREFIXE . now()->subDays($joursAvant)->format('Y-m-d');
    }
}
