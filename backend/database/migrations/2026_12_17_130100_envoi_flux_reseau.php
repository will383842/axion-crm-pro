<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-36dm — `envoi_domaines.flux` admet « reseau » (domaine propre à la lettre du réseau d'apporteurs, ADR V2-18),
 * en plus de « prospection » et « lettre ». MIGRATION SEULE : aucun code n'écrit encore ce flux (V2-36d).
 *
 * ÉLARGISSEMENT seulement : `NULL`, « prospection » et « lettre » restent admis à l'identique. Aucune ligne lue, réécrite
 * ni effacée (toutes ont déjà un flux admis). L'inventaire des IP (`envoi_ips.flux`) n'est pas touché : hors périmètre.
 * Verrou court (lock_timeout) : échec = déploiement rouge, on relance. `down()` inerte ; `up()` rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '5s';
            ALTER TABLE envoi_domaines DROP CONSTRAINT IF EXISTS envoi_domaines_flux_valide;
            ALTER TABLE envoi_domaines ADD CONSTRAINT envoi_domaines_flux_valide
                CHECK (flux IS NULL OR flux IN ('prospection', 'lettre', 'reseau')) NOT VALID;
            ALTER TABLE envoi_domaines VALIDATE CONSTRAINT envoi_domaines_flux_valide;
            COMMENT ON COLUMN envoi_domaines.flux IS 'R07 : flux du domaine (prospection, lettre ou reseau), NULL = non étiqueté.';
        SQL);
    }

    /** Retour arrière INERTE : la contrainte élargie est conservée (la resserrer rejetterait des domaines « reseau » valides). */
    public function down(): void {}
};
