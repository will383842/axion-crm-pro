<?php

use App\Crm\Taxonomy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * `contact_pris` rejoint la liste fermée `activities_kind_check`. Ajout seul : aucune ligne n'est touchée.
 *
 * Grande table : l'ancienne contrainte est remplacée par UNE seule instruction, posée `NOT VALID` (aucune relecture ici ;
 * `2027_01_02_000961` valide). Le verrou exclusif est attendu quelques secondes au plus, puis redemandé : les lectures et les
 * écritures ne restent pas en file derrière lui. Après le dernier essai, la migration échoue sans rien changer : la relancer.
 *
 * `down()` INERTE par conception : des lignes peuvent porter la nature. Retour arrière à la main, seulement si
 * `SELECT count(*) FROM activities WHERE kind = 'contact_pris'` rend 0 : reposer `activities_kind_check` avec la liste sans
 * `contact_pris`, `NOT VALID` puis `VALIDATE CONSTRAINT`.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** Publiques, ces trois valeurs ne sont changées que par les essais. */
    public string $attente = '3s';

    public int $essais = 10;

    /** Secondes entre deux essais. */
    public int $pause = 5;

    public function up(): void
    {
        for ($essai = 1; ; $essai++) {
            try {
                DB::transaction(function (): void {
                    DB::statement("SET LOCAL lock_timeout = '" . $this->attente . "'");
                    DB::statement(
                        'ALTER TABLE activities DROP CONSTRAINT IF EXISTS activities_kind_check, ADD CONSTRAINT activities_kind_check
                         CHECK (kind IS NULL OR kind IN (' . Taxonomy::sqlList(Taxonomy::ACTIVITY_KINDS) . ')) NOT VALID',
                    );
                });

                return;
            } catch (QueryException $e) {
                if (($e->errorInfo[0] ?? null) !== '55P03' || $essai >= $this->essais) {
                    throw $e;
                }
                sleep($this->pause);
            }
        }
    }

    public function down(): void {}
};
