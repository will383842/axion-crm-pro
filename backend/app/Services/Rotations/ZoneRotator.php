<?php

namespace App\Services\Rotations;

use App\Http\Controllers\Api\CoverageController;
use Illuminate\Support\Facades\DB;

/**
 * Sélection « prochaine zone à attaquer » selon coverage_matrix_cells +
 * coverage_zones cooldown 24h. Advisory lock pour éviter les concurrent picks.
 */
class ZoneRotator
{
    public function pickNextZone(string $workspaceId, ?string $preferredDept = null): ?array
    {
        // Advisory lock 32 bits sur workspace_id hash + 'zones'
        $lockKey = crc32($workspaceId . ':zones');
        $locked = (bool) DB::selectOne('SELECT pg_try_advisory_xact_lock(?)', [$lockKey])->pg_try_advisory_xact_lock;
        if (! $locked) {
            return null;
        }

        // Mêmes départements que la carte (Corse, outre-mer), sinon la zone conseillée y serait introuvable.
        $dept = CoverageController::DEPARTEMENT_SQL;

        // - `CAST(? AS text)` : sans type, PostgreSQL refuse le paramètre et la zone restait « indisponible ».
        // - Le département le moins couvert d'abord (total de ses fiches), puis sa plus petite cellule ; ordre fixe.
        // - Une pause sans activité ni taille (celle que pose l'écran) vaut pour tout le département.
        $row = DB::selectOne(<<<SQL
            WITH cellules AS (
                SELECT {$dept} AS department, cm.naf, cm.size_category, SUM(cm.company_count)::bigint AS company_count
                FROM coverage_matrix_cells cm
                WHERE cm.workspace_id = ?
                GROUP BY 1, 2, 3
            ), classees AS (
                SELECT c.*, SUM(c.company_count) OVER (PARTITION BY c.department) AS total
                FROM cellules c
                JOIN departments d ON d.code = c.department
            )
            SELECT z.department, z.naf, z.size_category, z.company_count
            FROM classees z
            WHERE (CAST(? AS text) IS NULL OR z.department = CAST(? AS text))
              AND NOT EXISTS (
                  SELECT 1 FROM coverage_zones cz
                  WHERE cz.workspace_id = ?
                    AND cz.department = z.department
                    AND (cz.naf IS NULL OR cz.naf = z.naf)
                    AND (cz.size_category IS NULL OR cz.size_category = z.size_category)
                    AND cz.cooldown_until >= now()
              )
            ORDER BY z.total, z.department, z.company_count, z.naf NULLS FIRST, z.size_category NULLS FIRST
            LIMIT 1
        SQL, [$workspaceId, $preferredDept, $preferredDept, $workspaceId]);

        return $row ? (array) $row : null;
    }
}
