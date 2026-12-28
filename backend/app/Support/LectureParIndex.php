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
     * À 16 Mo il l'accepte jusqu'à un million de fermées environ (le hachage a droit au double) ; 32 Mo ne va pas plus vite.
     */
    private const ENSEMBLE = ['work_mem' => "'16MB'"];

    /** Chaque processus parallèle referait cet ensemble en entier : 47 Mo par processus, trois fois (mesuré), pour 0,6 s de gagnée. */
    private const UN_SEUL_PROCESSUS = ['max_parallel_workers_per_gather' => '0'];

    /** Un grand ensemble : chaque table lue une fois, jamais une fiche après l'autre. Une taille mal estimée ne peut alors plus coûter cher. */
    private const EN_UN_PASSAGE = ['enable_nestloop' => 'off'];

    /**
     * PostgreSQL peut-il se servir de cet index, là, maintenant ? Le déploiement sert le code AVANT de jouer les migrations, et une pose
     * peut échouer : sans lui, suivre un ordre qu'aucun index ne porte trierait toute la table.
     *
     * Valide ne suffit pas. Un index posé sans `CONCURRENTLY` pendant qu'une transaction ayant écrit est ouverte peut porter
     * `indcheckxmin` : le planificateur (`get_relation_info`) l'ignore tant que la transaction qui l'a posé ne PRÉCÈDE pas la plus
     * ancienne encore ouverte (`TransactionXmin`, ici le bas de l'instantané courant). `age()` compare des numéros qui bouclent.
     *
     * Relu à chaque appel, jamais gardé : une ligne de catalogue, et la réponse change quand la vieille transaction finit.
     */
    public static function pret(string $index): bool
    {
        return (bool) DB::scalar(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_index WHERE indexrelid = to_regclass(?) AND indisvalid
                   AND (NOT indcheckxmin OR age(xmin) > age(pg_snapshot_xmin(pg_current_snapshot())::xid)))
        SQL, [$index]);
    }

    /** PostgreSQL connaît-il le vrai nombre de fiches de l'espace ? Ces statistiques attendent les index : elles peuvent manquer longtemps. */
    private static function statistiquesPosees(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql'
            && (bool) DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_statistic_ext WHERE stxname = 'st_companies_espace')");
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
     * @param  bool  $parallele  vrai pour un calcul rare qui lit tout l'espace (l'aperçu d'un segment)
     * @param  bool  $enUnPassage  vrai si l'ensemble lu est grand et que PostgreSQL le croit petit
     * @return T
     */
    public static function avecEnsemble(Closure $lecture, bool $parallele = false, bool $enUnPassage = false): mixed
    {
        // Sans les statistiques, PostgreSQL croit l'ensemble petit : il le hache déjà, et lit à plusieurs. Rien à régler, la page se lit
        // comme avant elles ; la priver de parallélisme la ralentissait (fermées seules : 1,4 s au lieu de 0,8 s).
        if (! $parallele && ! self::statistiquesPosees()) {
            return $lecture();
        }

        return self::sous(self::ENSEMBLE + ($parallele ? [] : self::UN_SEUL_PROCESSUS) + ($enUnPassage ? self::EN_UN_PASSAGE : []), $lecture);
    }

    /**
     * Un compte sur un grand segment, à plusieurs processus même quand PostgreSQL les juge trop chers à lancer (mesuré : 1,0 s → 0,65 s
     * sur 250 000 fiches). Réglages de cette seule lecture, rendus ensuite ; le résultat ne change pas.
     * Sans hachage PARTAGÉ : il passe par `/dev/shm`, 64 Mo par défaut dans un conteneur, et l'aperçu échouerait au lieu de ralentir.
     *
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     */
    public static function aPlusieurs(Closure $lecture): mixed
    {
        return self::sous(['parallel_setup_cost' => '0', 'parallel_tuple_cost' => '0', 'min_parallel_table_scan_size' => '0', 'enable_parallel_hash' => 'off'], $lecture);
    }

    /**
     * Des lectures que plusieurs tâches font EN MÊME TEMPS : aucune ne se découpe en processus. Leurs mémoires partagées s'ajoutent, et
     * `/dev/shm` (64 Mo par défaut dans un conteneur) refuse les suivantes : elles échouent au lieu d'attendre.
     *
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     */
    public static function unSeulProcessus(Closure $lecture): mixed
    {
        return self::sous(self::UN_SEUL_PROCESSUS, $lecture);
    }

    /**
     * Une lecture de tout l'espace qui peut rester à plusieurs processus, sans leur grand ensemble commun dans `/dev/shm`.
     *
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     */
    public static function sansHachagePartage(Closure $lecture): mixed
    {
        return self::sous(['enable_parallel_hash' => 'off'], $lecture);
    }

    /**
     * Les premières lignes d'un ensemble peut-être immense, sans ordre : rien ne doit attendre d'avoir tout lu. Une jointure par
     * hachage, découpée sur disque, ne rend qu'une ligne sur seize avant la fin : 8 s au lieu de 0,6 pour 50 000 fiches.
     *
     * @template T
     *
     * @param  Closure(): T  $lecture
     * @return T
     */
    public static function auFilDeLEau(Closure $lecture): mixed
    {
        return self::sous(['enable_hashjoin' => 'off'], $lecture);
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
