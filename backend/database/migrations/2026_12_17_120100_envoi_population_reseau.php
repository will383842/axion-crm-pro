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
 * Le déclencheur de garde (repris tel quel de P2-A) FIGE aussi `reseau_apporteur_id` (comme contact, personne, entreprise) et
 * le surveille dans `UPDATE OF` : une inscription « reseau » ne peut pas être redirigée vers un autre apporteur. Il ne ferme
 * que « personnes » : « reseau » passe à l'insertion, la porte reste le code (V2-36).
 * Note verrous : `ADD CONSTRAINT … NOT VALID` puis `VALIDATE` dans la même transaction ne raccourcit pas le verrou tenu ;
 * acceptable pour la taille actuelle de la table (même patron que P2-A), à ne pas présenter comme « sans verrou long ».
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
                FOREIGN KEY (workspace_id, reseau_apporteur_id) REFERENCES reseau_apporteurs (workspace_id, id) NOT VALID;
            ALTER TABLE envoi_inscriptions VALIDATE CONSTRAINT envoi_inscriptions_reseau_apporteur_fk;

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

            CREATE OR REPLACE FUNCTION envoi_inscriptions_population_garde() RETURNS trigger AS $f$
            DECLARE ouvert BOOLEAN;
            BEGIN
              IF TG_OP = 'UPDATE' AND (NEW.population IS DISTINCT FROM OLD.population OR NEW.personne_id IS DISTINCT FROM OLD.personne_id
                  OR NEW.contact_id IS DISTINCT FROM OLD.contact_id OR NEW.entreprise_id IS DISTINCT FROM OLD.entreprise_id
                  OR NEW.reseau_apporteur_id IS DISTINCT FROM OLD.reseau_apporteur_id) THEN
                RAISE EXCEPTION 'envoi_inscriptions : population, personne, contact, entreprise et apporteur du réseau sont figés';
              END IF;
              IF NEW.population = 'personnes' THEN
                SELECT (r.valeur = 'true') INTO ouvert FROM public.envoi_reglages r
                 WHERE r.workspace_id = NEW.workspace_id AND r.cle = 'envoi.population_personnes';
                IF ouvert IS NOT TRUE THEN
                  RAISE EXCEPTION 'envoi_inscriptions : population personnes fermée dans cet espace (envoi.population_personnes)';
                END IF;
              END IF;
              RETURN NEW;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp;

            DROP TRIGGER IF EXISTS envoi_inscriptions_population_garde ON envoi_inscriptions;
            CREATE TRIGGER envoi_inscriptions_population_garde BEFORE INSERT OR UPDATE OF population, personne_id, contact_id, entreprise_id, reseau_apporteur_id
                ON envoi_inscriptions FOR EACH ROW EXECUTE FUNCTION envoi_inscriptions_population_garde();
        SQL);
    }

    /** Retour arrière INERTE : colonne et contraintes élargies sont conservées (rien n'est retiré ni effacé). */
    public function down(): void {}
};
