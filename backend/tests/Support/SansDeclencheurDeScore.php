<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Peuple `contacts` en volume SANS rejouer le déclencheur de score à chaque ligne.
 *
 * `contacts_recompute_score` recompte les contacts de l'entreprise et la réécrit à chaque insertion : mesuré le 2026-12-23,
 * 13,5 s des 15 s d'un peuplement de 20 000 lignes, et un coût quadratique quand une seule fiche les porte toutes. Il ne touche
 * ni les adresses, ni les index que ces tests mesurent. Lui seul est coupé (clés étrangères et autres déclencheurs restent), dans
 * la transaction du test, et il est rendu avant toute mesure ; une erreur annule la transaction, donc la coupure.
 */
final class SansDeclencheurDeScore
{
    public static function pendant(Closure $peupler): void
    {
        DB::statement('ALTER TABLE contacts DISABLE TRIGGER contacts_recompute_score');
        $peupler();
        DB::statement('ALTER TABLE contacts ENABLE TRIGGER contacts_recompute_score');
    }
}
