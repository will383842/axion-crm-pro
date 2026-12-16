<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-36m — `envoi_inscriptions.population` admet « reseau » (lettre du réseau d'apporteurs, ADR V2-18) et la colonne
 * `reseau_apporteur_id` (nullable, sans défaut) désigne l'apporteur destinataire, clé composite (workspace_id, id) vers
 * `reseau_apporteurs`. MIGRATION SEULE : aucun code n'écrit encore cette population.
 *
 * ÉLARGISSEMENT seulement : « entreprises » et « personnes » restent admises, leurs règles de cohérence sont reprises à
 * l'identique (+ `reseau_apporteur_id` nul). Aucune ligne lue, réécrite ni effacée (toutes ont déjà reseau_apporteur_id nul).
 * Le déclencheur de garde ne ferme que « personnes » : « reseau » passe, la porte reste le code (V2-36).
 * Verrou court (lock_timeout) : échec = déploiement rouge, on relance. `down()` inerte ; `up()` rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '5s';
            ALTER TABLE envoi_inscriptions ADD COLUMN IF NOT EXISTS reseau_apporteur_id UUID NULL;

            ALTER TABLE envoi_inscriptions DROP CONSTRAINT IF EXISTS envoi_inscriptions_reseau_apporteur_fk;
            ALTER TABLE envoi_inscriptions ADD CONSTRAINT envoi_inscriptions_reseau_apporteur_fk
                FOREIGN KEY (workspace_id, reseau_apporteur_id) REFERENCES reseau_apporteurs (workspace_id, id);

            ALTER TABLE envoi_inscriptions DROP CONSTRAINT IF EXISTS envoi_inscriptions_population_valeur;
            ALTER TABLE envoi_inscriptions ADD CONSTRAINT envoi_inscriptions_population_valeur
                CHECK (population IN ('entreprises', 'personnes', 'reseau')) NOT VALID;
            ALTER TABLE envoi_inscriptions VALIDATE CONSTRAINT envoi_inscriptions_population_valeur;

            ALTER TABLE envoi_inscriptions DROP CONSTRAINT IF EXISTS envoi_inscriptions_population_coherence;
            ALTER TABLE envoi_inscriptions ADD CONSTRAINT envoi_inscriptions_population_coherence CHECK (
                   (population = 'entreprises' AND contact_id IS NOT NULL AND entreprise_id IS NOT NULL AND personne_id IS NULL AND reseau_apporteur_id IS NULL)
                OR (population = 'personnes'   AND personne_id IS NOT NULL AND contact_id IS NULL AND entreprise_id IS NULL AND reseau_apporteur_id IS NULL)
                OR (population = 'reseau'      AND reseau_apporteur_id IS NOT NULL AND contact_id IS NULL AND entreprise_id IS NULL AND personne_id IS NULL)
            ) NOT VALID;
            ALTER TABLE envoi_inscriptions VALIDATE CONSTRAINT envoi_inscriptions_population_coherence;
        SQL);
    }

    /** Retour arrière INERTE : colonne et contraintes élargies sont conservées (rien n'est retiré ni effacé). */
    public function down(): void {}
};
