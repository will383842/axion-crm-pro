<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-36 — `envoi_campagnes.cible` admet le type « tous » (« tous les contacts du CRM », D6 / K-quater), en plus de
 * « liste », « audience », « etiquette » et « carnet ». ÉLARGISSEMENT seulement : la contrainte est reprise à l'identique
 * (forme fermée, aucune adresse, 2 Ko) avec une valeur de plus. Aucune ligne lue, réécrite ni effacée (toutes satisfont déjà
 * l'ancienne règle, donc la nouvelle). Le type seul n'envoie rien : la sélection garde toutes les exclusions.
 * Verrou court (lock_timeout) : échec = déploiement rouge, on relance. `down()` inerte ; `up()` rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '5s';
            ALTER TABLE envoi_campagnes DROP CONSTRAINT IF EXISTS envoi_campagnes_cible_check;
            ALTER TABLE envoi_campagnes ADD CONSTRAINT envoi_campagnes_cible_check CHECK (
                jsonb_typeof(cible) = 'object'
                AND cible ?& ARRAY['type', 'reference', 'libelle']
                AND (cible - 'type' - 'reference' - 'libelle') = '{}'::jsonb
                AND cible->>'type' IN ('liste', 'audience', 'etiquette', 'carnet', 'tous')
                AND jsonb_typeof(cible->'reference') = 'string' AND jsonb_typeof(cible->'libelle') = 'string'
                AND strpos(cible::text, '@') = 0
                AND octet_length(cible::text) <= 2048) NOT VALID;
            ALTER TABLE envoi_campagnes VALIDATE CONSTRAINT envoi_campagnes_cible_check;
        SQL);
    }

    /** Retour arrière INERTE : la contrainte élargie est conservée (la resserrer rejetterait des campagnes « tous » valides). */
    public function down(): void {}
};
