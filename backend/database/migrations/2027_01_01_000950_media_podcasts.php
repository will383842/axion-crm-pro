<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PODCASTS — ce que `media` ne porte pas : dates d'épisodes, nombre, flux, note,
 * provenance et date du relevé. Table LIÉE au média (une ligne au plus par
 * média) plutôt que des colonnes vides sur tous les autres médias.
 *
 * Les contacts PUBLIÉS du podcast vivent ici, avec leur source et leur date
 * (`releve_le`), hors de `media`, des fiches et des contacts : aucune audience
 * ni campagne ne les lit. Oppositions et effacement : `ContactsPodcast`.
 *
 * AJOUT SEUL. Le retour arrière retire la table créée ici, et elle seule.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS media_podcasts (
                id              BIGSERIAL PRIMARY KEY,
                workspace_id    UUID NOT NULL REFERENCES workspaces(id) ON DELETE CASCADE,
                media_id        BIGINT NOT NULL REFERENCES media(id) ON DELETE CASCADE,
                premier_episode DATE NULL,
                dernier_episode DATE NULL,
                nombre_episodes INTEGER NULL CHECK (nombre_episodes >= 0),
                flux_rss        TEXT NULL,
                note            SMALLINT NULL CHECK (note BETWEEN 0 AND 100),
                note_detail     JSONB NULL,
                source_url      TEXT NULL,
                releve_le       DATE NOT NULL,
                pi_id           BIGINT NULL,
                genre           TEXT NULL,
                radio           TEXT NULL,
                anciennete      TEXT NULL,
                format          TEXT NULL,
                format_preuve   TEXT NULL,
                video           TEXT NULL,
                nouveau         TEXT NULL,
                nouveaute       TEXT NULL,
                langue          TEXT NULL,
                activite        TEXT NULL,
                autres_activites TEXT NULL,
                rubrique        TEXT NULL,
                presentation    TEXT NULL,
                region          TEXT NULL,
                region_certitude TEXT NULL,
                pays            TEXT NULL,
                pays_certitude  TEXT NULL,
                pays_preuve     TEXT NULL,
                ville           TEXT NULL,
                apple           TEXT NULL,
                deja_connu      TEXT NULL,
                -- Contacts publiés du podcast (`ContactsPodcast`) : jamais recopiés dans media, fiche ni contact.
                podcasteur      TEXT NULL,
                societe_ou_proprietaire TEXT NULL,
                email           TEXT NULL,
                email_source    TEXT NULL,
                autres_emails   TEXT NULL,
                linkedin        TEXT NULL,
                linkedin_source TEXT NULL,
                linkedin_a_verifier TEXT NULL,
                autres_reseaux  TEXT NULL,
                telephone_source TEXT NULL,
                chaine_youtube  TEXT NULL,
                contacts_effaces_le TIMESTAMPTZ NULL,
                created_at      TIMESTAMPTZ NULL,
                updated_at      TIMESTAMPTZ NULL
            )
        SQL);
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS media_podcasts_media_unique ON media_podcasts (media_id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS media_podcasts_flux_unique ON media_podcasts (workspace_id, flux_rss) WHERE flux_rss IS NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS media_podcasts_note_idx ON media_podcasts (workspace_id, note)');
        DB::statement('CREATE INDEX IF NOT EXISTS media_podcasts_debut_idx ON media_podcasts (workspace_id, premier_episode)');

        DB::statement('ALTER TABLE media_podcasts ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE media_podcasts FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS media_podcasts_workspace_isolation ON media_podcasts');
        DB::statement("CREATE POLICY media_podcasts_workspace_isolation ON media_podcasts FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");

        // Aucun code ne supprime un relevé : pas de DELETE pour le rôle applicatif.
        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.media_podcasts FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.media_podcasts TO ' . $role);
        }
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS media_podcasts');
    }
};
