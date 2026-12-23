<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Tests seulement (connexion propriétaire). `audit_logs` est en ajout seul (L8-02) : les tests qui SIMULENT
 * une falsification (pour prouver que la chaîne la détecte) ou qui nettoient leurs données suspendent le
 * déclencheur le temps d'UN geste, dans une transaction. Le déclencheur de production n'est pas touché.
 * Suspendre la mère ne suffit pas : la garde TRUNCATE est posée séparément sur chaque partition (`pg_inherits`).
 */
final class AuditLogsSansGarde
{
    public static function executer(Closure $geste, ?Connection $connexion = null): mixed
    {
        $c = $connexion ?? DB::connection();

        return $c->transaction(function () use ($c, $geste) {
            $partitions = $c->select("SELECT inhrelid::regclass::text AS nom FROM pg_inherits WHERE inhparent = 'audit_logs'::regclass");
            $tables = ['audit_logs', ...array_column($partitions, 'nom')];
            foreach ($tables as $table) {
                $c->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
            }
            try {
                return $geste();
            } finally {
                foreach ($tables as $table) {
                    $c->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
                }
            }
        });
    }
}
