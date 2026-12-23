<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ENV-L1-EVT (M-E1) — événements tirés du serveur d'envoi (`GET /v1/evenements`). AJOUT SEUL : table neuve.
 * Les types sont ceux que la passerelle émet (`Evenements\Ingestion::TYPES`). Aucune adresse : seulement l'empreinte HMAC
 * à clé secrète, NULL quand le destinataire n'est pas retrouvé. Le curseur du tirage est `max(sequence)` par (source, époque).
 * UPDATE, DELETE et TRUNCATE refusés ; RLS ENABLE + FORCE par espace. `down()` INERTE (aucun DROP) ; `up()` rejouable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS envoi_evenements_serveur (
                id                     BIGSERIAL   PRIMARY KEY,
                workspace_id           UUID        NOT NULL REFERENCES workspaces(id),
                source                 TEXT        NOT NULL CHECK (source ~ '^[a-z0-9_-]{1,64}$'),
                epoque                 TEXT        NOT NULL CHECK (epoque ~ '^[0-9a-f]{16}$'),
                sequence               BIGINT      NOT NULL CHECK (sequence >= 0),
                event_id               TEXT        NOT NULL CHECK (char_length(event_id) BETWEEN 1 AND 128),
                type                   TEXT        NOT NULL
                                       CHECK (type IN ('reception', 'livre', 'rebond_dur', 'rebond_mou', 'report', 'inconnu', 'alerte_config')),
                id_injection           TEXT        NOT NULL CHECK (octet_length(id_injection) <= 128),
                observation            BOOLEAN     NOT NULL DEFAULT false,
                empreinte_destinataire CHAR(64)    NULL CHECK (empreinte_destinataire ~ '^[0-9a-f]{64}$'),
                recu_le                TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT envoi_evenements_serveur_sequence_unique UNIQUE (workspace_id, source, epoque, sequence)
            );
            CREATE OR REPLACE FUNCTION envoi_evenements_serveur_ajout_seul() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION 'envoi_evenements_serveur : ajout seulement (UPDATE/DELETE/TRUNCATE refusés)';
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public;
            DROP TRIGGER IF EXISTS envoi_evenements_serveur_ajout_seul ON envoi_evenements_serveur;
            CREATE TRIGGER envoi_evenements_serveur_ajout_seul BEFORE UPDATE OR DELETE ON envoi_evenements_serveur
                FOR EACH ROW EXECUTE FUNCTION envoi_evenements_serveur_ajout_seul();
            DROP TRIGGER IF EXISTS envoi_evenements_serveur_pas_de_truncate ON envoi_evenements_serveur;
            CREATE TRIGGER envoi_evenements_serveur_pas_de_truncate BEFORE TRUNCATE ON envoi_evenements_serveur
                FOR EACH STATEMENT EXECUTE FUNCTION envoi_evenements_serveur_ajout_seul();
            ALTER TABLE envoi_evenements_serveur ENABLE ROW LEVEL SECURITY;
            ALTER TABLE envoi_evenements_serveur FORCE ROW LEVEL SECURITY;
            DROP POLICY IF EXISTS envoi_evenements_serveur_workspace_isolation ON envoi_evenements_serveur;
            CREATE POLICY envoi_evenements_serveur_workspace_isolation ON envoi_evenements_serveur FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''));
        SQL);

        $nom = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($nom !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$nom]) !== null) {
            $role = '"' . str_replace('"', '""', $nom) . '"';
            DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON public.envoi_evenements_serveur FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT ON public.envoi_evenements_serveur TO ' . $role);
            DB::statement('GRANT USAGE, SELECT ON SEQUENCE public.envoi_evenements_serveur_id_seq TO ' . $role);
        }
    }

    /** Retour arrière INERTE : la table, ses lignes et la protection sont conservées. */
    public function down(): void {}
};
