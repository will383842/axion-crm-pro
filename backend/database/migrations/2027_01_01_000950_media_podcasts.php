<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PODCASTS — ce que `media` ne porte pas : dates d'épisodes, nombre, flux, note,
 * provenance et date du relevé. Table LIÉE au média (une ligne au plus par
 * média) plutôt que des colonnes vides sur tous les autres médias.
 *
 * Aucune coordonnée de personne ici : l'animateur reste dans `journalists` et
 * `contacts`, avec leurs portes d'opposition.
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
                created_at      TIMESTAMPTZ NULL,
                updated_at      TIMESTAMPTZ NULL
            )
        SQL);
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS media_podcasts_media_unique ON media_podcasts (media_id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS media_podcasts_flux_unique ON media_podcasts (workspace_id, flux_rss) WHERE flux_rss IS NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS media_podcasts_note_idx ON media_podcasts (workspace_id, note)');

        DB::statement('ALTER TABLE media_podcasts ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE media_podcasts FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS media_podcasts_workspace_isolation ON media_podcasts');
        DB::statement("CREATE POLICY media_podcasts_workspace_isolation ON media_podcasts
            FOR ALL
            USING (
                NULLIF(current_setting('app.current_workspace_id', true), '') IS NULL
                OR workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), '')
            )
            WITH CHECK (
                NULLIF(current_setting('app.current_workspace_id', true), '') IS NULL
                OR workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), '')
            )");
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS media_podcasts');
    }
};
