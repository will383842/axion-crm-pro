<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * UNE PAGE DE LISTE LUE EN SUIVANT L'INDEX DE SON TRI, SANS JAMAIS TRIER LA TABLE.
 *
 * Sous la sécurité par espace (`workspace_id::text = …`), PostgreSQL croit l'espace 200 fois plus petit qu'il n'est
 * (6 650 contacts au lieu de 1,33 M). Passé la moitié de ce nombre, il juge moins cher de lire et trier TOUTE la table que de
 * suivre l'index : mesuré, la page 100 suivait l'index, la page 150 non. On lui retire ce choix, pour cette lecture seule.
 *
 * Réservé aux listes SANS filtre, dans leur ordre par défaut, qu'un index sert : un filtre sélectif a, lui, besoin du tri.
 */
final class LectureParIndex
{
    /**
     * Sans parallélisme : plusieurs processus rendraient les ex æquo (même score) dans un ordre différent d'une page à l'autre.
     * La compilation à la volée (`jit`) n'est PAS ici : `LimiteDureeRequetesSql` la coupe pour toute la requête HTTP, et un `RESET`
     * à la fin de cette lecture la rallumerait pour les suivantes.
     */
    private const REGLAGES = ['enable_seqscan' => 'off', 'enable_bitmapscan' => 'off', 'enable_sort' => 'off', 'max_parallel_workers_per_gather' => '0'];

    /**
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     */
    public static function suivre(Closure $lecture): mixed
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return $lecture();
        }

        try {
            foreach (self::REGLAGES as $reglage => $valeur) {
                DB::statement('SET ' . $reglage . ' = ' . $valeur);
            }

            return $lecture();
        } finally {
            try {
                foreach (array_keys(self::REGLAGES) as $reglage) {
                    DB::statement('RESET ' . $reglage);
                }
            } catch (\Throwable) {
                // Transaction avortée par la lecture : son annulation rétablit les réglages d'avant.
            }
        }
    }
}
