<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lancer au fil de l'eau : la garde de « reprise » d'une séquence de campagne (2026_12_04_000030) accepte aussi une préparation EN COURS
 * dont la séquence a déjà au moins une inscription. Tout le reste est refusé comme avant.
 * Seule la fonction du déclencheur est remplacée : aucune table, aucune donnée. Retour arrière réel.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION envoi_sequences_gestes_reprise_campagne() RETURNS trigger AS $f$
            DECLARE
                seq_campagne UUID;
                c RECORD;
                etat_mat TEXT;
                trouvee BOOLEAN;
                reliee BOOLEAN := false;
            BEGIN
                IF NEW.geste <> 'reprise' THEN
                    RETURN NEW;
                END IF;
                SELECT s.campagne_id, true INTO seq_campagne, trouvee FROM envoi_sequences s WHERE s.id = NEW.sequence_id AND s.workspace_id = NEW.workspace_id;
                IF trouvee IS NOT TRUE THEN
                    RAISE EXCEPTION 'envoi_sequences_gestes : reprise refusée (séquence introuvable)';
                END IF;
                -- la campagne se retrouve par la séquence (campagne_id) ET par la campagne (sequence_id) : toutes doivent être en_cours + préparées
                FOR c IN SELECT k.id, k.statut FROM envoi_campagnes k
                         WHERE k.workspace_id = NEW.workspace_id AND (k.id = seq_campagne OR k.sequence_id = NEW.sequence_id) ORDER BY k.id FOR SHARE
                LOOP
                    reliee := true;
                    SELECT m.etat INTO etat_mat FROM envoi_campagnes_materialisations m WHERE m.campagne_id = c.id AND m.workspace_id = NEW.workspace_id;
                    -- au fil de l'eau : une préparation en cours suffit si la séquence a déjà une inscription RÉELLE (les compteurs repartent de
                    -- zéro quand le segment est recalculé) ; le calendrier plein est jugé par l'application
                    IF c.statut IS DISTINCT FROM 'en_cours' OR NOT COALESCE(etat_mat = 'terminee' OR (etat_mat = 'en_cours' AND EXISTS (
                           SELECT 1 FROM envoi_inscriptions i WHERE i.workspace_id = NEW.workspace_id AND i.sequence_id = NEW.sequence_id)), false) THEN
                        RAISE EXCEPTION 'envoi_sequences_gestes : reprise refusée (campagne en_cours et préparation terminée ou commencée exigées)';
                    END IF;
                END LOOP;
                IF seq_campagne IS NOT NULL AND NOT reliee THEN
                    RAISE EXCEPTION 'envoi_sequences_gestes : reprise refusée (campagne de la séquence introuvable)';
                END IF;
                RETURN NEW;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION envoi_sequences_gestes_reprise_campagne() RETURNS trigger AS $f$
            DECLARE
                seq_campagne UUID;
                c RECORD;
                etat_mat TEXT;
                trouvee BOOLEAN;
                reliee BOOLEAN := false;
            BEGIN
                IF NEW.geste <> 'reprise' THEN
                    RETURN NEW;
                END IF;
                SELECT s.campagne_id, true INTO seq_campagne, trouvee FROM envoi_sequences s WHERE s.id = NEW.sequence_id AND s.workspace_id = NEW.workspace_id;
                IF trouvee IS NOT TRUE THEN
                    RAISE EXCEPTION 'envoi_sequences_gestes : reprise refusée (séquence introuvable)';
                END IF;
                -- la campagne se retrouve par la séquence (campagne_id) ET par la campagne (sequence_id) : toutes doivent être en_cours + terminee
                FOR c IN SELECT k.id, k.statut FROM envoi_campagnes k
                         WHERE k.workspace_id = NEW.workspace_id AND (k.id = seq_campagne OR k.sequence_id = NEW.sequence_id) ORDER BY k.id FOR SHARE
                LOOP
                    reliee := true;
                    SELECT m.etat INTO etat_mat FROM envoi_campagnes_materialisations m WHERE m.campagne_id = c.id AND m.workspace_id = NEW.workspace_id;
                    IF c.statut IS DISTINCT FROM 'en_cours' OR etat_mat IS DISTINCT FROM 'terminee' THEN
                        RAISE EXCEPTION 'envoi_sequences_gestes : reprise refusée (campagne en_cours et matérialisation terminée exigées)';
                    END IF;
                END LOOP;
                IF seq_campagne IS NOT NULL AND NOT reliee THEN
                    RAISE EXCEPTION 'envoi_sequences_gestes : reprise refusée (campagne de la séquence introuvable)';
                END IF;
                RETURN NEW;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp;
        SQL);
    }
};
