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
    private const REGLAGES = ['enable_seqscan' => 'off', 'enable_bitmapscan' => 'off', 'enable_sort' => 'off', 'enable_incremental_sort' => 'off', 'max_parallel_workers_per_gather' => '0'];

    /**
     * Les fermées tiennent dans un ensemble haché (`EntreprisesFermees::appliquerAPageDeContacts`) SI PostgreSQL le croit : à 4 Mo il
     * les compare une à une dès qu'il en connaît le vrai nombre (470 000 : 15 s au lieu de 0,5 s). Pour cette lecture seule.
     */
    private const ENSEMBLE = ['work_mem' => "'32MB'"];

    /**
     * Cet index est posé et valide ? Le déploiement sert le code AVANT de jouer les migrations, et une pose peut échouer : sans lui,
     * suivre un ordre qu'aucun index ne porte trierait toute la table.
     */
    public static function pret(string $index): bool
    {
        return once(static fn (): bool => (bool) DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND indisvalid)', [$index]));
    }

    /**
     * La page lue en suivant l'index de son tri.
     *
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     */
    public static function suivre(Closure $lecture): mixed
    {
        return self::sous(self::REGLAGES + self::ENSEMBLE, $lecture);
    }

    /**
     * Une page filtrée ou triée : PostgreSQL garde le choix du plan, avec la place pour l'ensemble des fermées.
     *
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     */
    public static function avecEnsemble(Closure $lecture): mixed
    {
        return self::sous(self::ENSEMBLE, $lecture);
    }

    /**
     * @template T
     *
     * @param  array<string, string>  $reglages
     * @param  Closure(): T  $lecture
     * @return T
     */
    private static function sous(array $reglages, Closure $lecture): mixed
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return $lecture();
        }

        try {
            foreach ($reglages as $reglage => $valeur) {
                DB::statement('SET ' . $reglage . ' = ' . $valeur);
            }

            return $lecture();
        } finally {
            try {
                foreach (array_keys($reglages) as $reglage) {
                    DB::statement('RESET ' . $reglage);
                }
            } catch (\Throwable) {
                // Transaction avortée par la lecture : son annulation rétablit les réglages d'avant.
            }
        }
    }
}
