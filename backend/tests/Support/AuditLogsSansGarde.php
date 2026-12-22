<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Tests seulement (connexion propriétaire). `audit_logs` est en ajout seul (L8-02) : les tests qui SIMULENT
 * une falsification (pour prouver que la chaîne la détecte) ou qui nettoient leurs données suspendent le
 * déclencheur le temps d'UN geste, dans une transaction. Le déclencheur de production n'est pas touché.
 */
final class AuditLogsSansGarde
{
    public static function executer(Closure $geste, ?Connection $connexion = null): mixed
    {
        $c = $connexion ?? DB::connection();

        return $c->transaction(function () use ($c, $geste) {
            $c->statement('ALTER TABLE audit_logs DISABLE TRIGGER USER');
            try {
                return $geste();
            } finally {
                $c->statement('ALTER TABLE audit_logs ENABLE TRIGGER USER');
            }
        });
    }
}
