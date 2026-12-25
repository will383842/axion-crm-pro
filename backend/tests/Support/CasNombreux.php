<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithCachedConfig;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;

/**
 * `RefreshDatabase`, pour un fichier qui joue des centaines de cas ou des dizaines de milliers de petites requêtes. À la place de lui :
 * `uses(TestCase::class, CasNombreux::class)`. Mesuré le 24/12/2026 (EcrituresNumeroTest, 170 cas) : 23 s, puis 8,5 s.
 *
 * Rien de ce qu'un cas voit ne change : même base migrée, une transaction par cas, annulée à la fin. Seule la mise en place coûte moins :
 *  - les routes (près de 900) et la configuration sont lues une fois par processus, par les deux traits de Laravel prévus pour cela ;
 *  - la connexion Postgres reste ouverte d'un cas à l'autre. Neuve, elle relit tout le catalogue et recompile chaque déclencheur : un
 *    premier INSERT dans `companies` prend 7 ms au lieu de moins d'une. Elle est remise à neuf avant chaque cas : variables de session
 *    (dont l'espace courant de la RLS), rôle, verrous, tables temporaires, séquences ;
 *  - chaque requête part en un aller-retour au lieu de trois (préparer, exécuter, libérer). Ses valeurs restent des paramètres liés.
 */
trait CasNombreux
{
    use RefreshDatabase;
    use WithCachedConfig;
    use WithCachedRoutes;

    /** Tout ce que fait `DISCARD ALL`, sauf jeter les plans : c'est justement ce qu'on garde. */
    private const REMISE_A_NEUF = 'CLOSE ALL; RESET SESSION AUTHORIZATION; RESET ALL; DEALLOCATE ALL; UNLISTEN *; SELECT pg_advisory_unlock_all(); DISCARD TEMP; DISCARD SEQUENCES';

    protected function beforeRefreshingDatabase(): void
    {
        // Un PDO du cas précédent, oublié dans un cycle, partage cette connexion : détruit plus tard par le ramasse-miettes, il annulerait la
        // transaction du cas en cours, sans erreur. Il part donc maintenant ; et si un autre a survécu ailleurs, le cas échoue.
        gc_collect_cycles();
        $nom = DB::getDefaultConnection();
        config(["database.connections.{$nom}.options" => [
            PDO::ATTR_PERSISTENT => 'cas-nombreux', // un nom à part : jamais partagée avec une autre connexion de même compte
            PDO::PGSQL_ATTR_DISABLE_PREPARES => true,
        ] + (array) config("database.connections.{$nom}.options", [])]);
        DB::purge($nom);
        DB::connection($nom)->getPdo()->exec(self::REMISE_A_NEUF);
        DB::purge($nom); // rouverte par Laravel, qui repose fuseau horaire et schéma
        // Posée avant celle de `RefreshDatabase`, qui annule la transaction : jouée avant elle.
        $this->beforeApplicationDestroyed(static fn () => self::exigerTransaction(DB::connection($nom)));
    }

    /** Laravel croit sa transaction ouverte ; Postgres doit être du même avis. */
    public static function exigerTransaction(Connection $connexion): void
    {
        if ($connexion->transactionLevel() > 0 && ! $connexion->getPdo()->inTransaction()) {
            throw new LogicException('La transaction du cas a été annulée en route : ses écritures sont perdues ou validées pour de bon.');
        }
    }
}
