<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-20 — espace « reseau-apporteurs » et table `reseau_apporteurs` (ADR V2-18).
 * ADDITIF SEULEMENT. `down()` inerte (rien n'est retiré ni effacé).
 *
 * - L'espace (`workspaces.slug = 'reseau-apporteurs'`) est créé s'il manque, INACTIF (`is_active = false`) : il ne
 *   porte que la table ci-dessous, aucune collecte, aucun envoi, aucun budget ne dépend de lui. S'il existe, rien ne change.
 * - `reseau_apporteurs` : un apporteur sous contrat, identifié côté CRM par la référence que Partners lui donne.
 *   JAMAIS d'IBAN, de pièce d'identité, d'adresse ni de montant : ces données restent chez Partners. Le CRM
 *   ne calcule aucune commission (garde V2-19).
 * - Jamais supprimé : DELETE et TRUNCATE refusés (fonction `collecte_jamais_supprime()` de V1-35) ; un apporteur
 *   qui part passe en statut `termine`.
 * - RLS forcée, même policy que les autres tables de l'espace (`app.current_workspace_id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO workspaces (slug, name, settings, cost_cap_eur, is_active)
            VALUES ('reseau-apporteurs', 'Réseau d''apporteurs', '{}'::jsonb, 0, false)
            ON CONFLICT (slug) DO NOTHING
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS reseau_apporteurs (
                id                    UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                workspace_id          UUID        NOT NULL REFERENCES workspaces(id),
                reference_externe     TEXT        NOT NULL CHECK (reference_externe ~ '^[A-Za-z0-9_:-]{8,128}$'),
                type                  TEXT        NOT NULL CHECK (type IN ('particulier','societe')),
                statut                TEXT        NOT NULL DEFAULT 'en_attente' CHECK (statut IN ('en_attente','actif','suspendu','termine')),
                contrat_signe_le      DATE        NULL,
                contrat_fin_le        DATE        NULL,
                emis_le               TIMESTAMPTZ NULL,
                derniere_synchro_le   TIMESTAMPTZ NULL,
                cree_le               TIMESTAMPTZ NOT NULL DEFAULT now(),
                modifie_le            TIMESTAMPTZ NOT NULL DEFAULT now(),
                CONSTRAINT reseau_apporteurs_fin_apres_signature CHECK (contrat_fin_le IS NULL OR contrat_signe_le IS NULL OR contrat_fin_le >= contrat_signe_le),
                CONSTRAINT reseau_apporteurs_une_reference_par_espace UNIQUE (workspace_id, reference_externe),
                CONSTRAINT reseau_apporteurs_espace_id UNIQUE (workspace_id, id)
            )
            SQL);

        DB::statement('DROP TRIGGER IF EXISTS reseau_apporteurs_pas_de_suppression ON reseau_apporteurs');
        DB::statement('CREATE TRIGGER reseau_apporteurs_pas_de_suppression BEFORE DELETE ON reseau_apporteurs FOR EACH ROW EXECUTE FUNCTION collecte_jamais_supprime()');
        DB::statement('DROP TRIGGER IF EXISTS reseau_apporteurs_pas_de_truncate ON reseau_apporteurs');
        DB::statement('CREATE TRIGGER reseau_apporteurs_pas_de_truncate BEFORE TRUNCATE ON reseau_apporteurs FOR EACH STATEMENT EXECUTE FUNCTION collecte_jamais_supprime()');

        DB::statement('ALTER TABLE reseau_apporteurs ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE reseau_apporteurs FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS reseau_apporteurs_workspace_isolation ON reseau_apporteurs');
        DB::statement("CREATE POLICY reseau_apporteurs_workspace_isolation ON reseau_apporteurs FOR ALL
            USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
            WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
        DB::statement("COMMENT ON TABLE reseau_apporteurs IS 'Apporteurs sous contrat (ADR V2-18). Jamais d''IBAN ni de pièce d''identité ; aucune commission calculée ici ; jamais supprimé.'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.reseau_apporteurs FROM ' . $role);
            DB::statement('GRANT SELECT, INSERT, UPDATE ON public.reseau_apporteurs TO ' . $role);
        }
    }

    /** Retour arrière INERTE : aucun apporteur n'est effacé, aucune protection retirée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
