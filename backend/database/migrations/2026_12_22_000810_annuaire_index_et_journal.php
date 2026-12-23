<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V4-01 — annuaire de l'espace apporteur : les index de recherche et le journal des appels. AJOUTS SEULS.
 *
 * INDEX : limités aux fiches PRÉSENTABLES et COUVRANTS (tri et filtres lus dans l'index, sans le tas). Sous la RLS forcée
 * (`axion_app`), une expression régulière, un opérateur JSON, un LIKE ou même un COALESCE n'est pas « leakproof » : il
 * n'entre dans aucune condition d'index, sauf si un index partiel porte la condition MOT POUR MOT. `PRESENTABLE`,
 * `SITE_FIABLE` et `COMMUNE` sont donc recopiées à l'identique par la requête de l'annuaire (un `CASE`, lui, est admis).
 *   naf, departement, commune : le filtre du même nom ; nom : secteur, texte et tri par nom ; site : avec ou sans site.
 * `CONCURRENTLY` hors transaction (aucune écriture bloquée) ; un index resté INVALIDE est retiré puis reconstruit.
 *
 * TABLE `espace_apporteur_journal` : une ligne par appel authentifié. Les filtres n'y sont JAMAIS en clair : seulement
 * leur empreinte à clé (HMAC). Ni apporteur, ni SIRET, ni entreprise, ni adresse IP, ni nonce. `requete_id` est tiré au
 * sort par le CRM. Jamais purgée : UPDATE, DELETE et TRUNCATE refusés (`collecte_ajout_seul()`), RLS forcée, rôle
 * applicatif SELECT et INSERT seulement.
 *
 * `down()` retire les index (aucune donnée) et GARDE le journal. `up()` rejouable.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const PRESENTABLE = "deleted_at IS NULL AND siren IS NOT NULL AND denomination IS NOT NULL AND country_code = 'FR'"
        . " AND legal_form ~ '^[2-9][0-9]{3}$' AND COALESCE(metadata->>'personne_physique', '') <> 'true'"
        . ' AND insee_non_diffusible_le IS NULL AND insee_ferme_le IS NULL'
        . " AND COALESCE(archive_reason, '') NOT IN ('non_diffusible', 'entreprise_radiee', 'duplicate', 'manual')";

    /** Copie de `SiteFiable::fiableSql()` : un site deviné et jamais vérifié ne compte pas. */
    private const SITE_FIABLE = "website <> '' AND (COALESCE(website_method, '') NOT LIKE 'guess%'"
        . " OR COALESCE(metadata -> 'site_entreprise' ->> 'statut', '') IN ('verifie', 'trouve-verifie'))";

    private const COMMUNE = '(CASE WHEN commune_code IS NULL THEN insee ELSE commune_code END)';

    /** nom => [clé, colonnes couvertes, condition en plus de PRESENTABLE] */
    private const INDEX = [
        'idx_companies_annuaire_naf' => ['workspace_id, naf, department_code, denomination_normalized, id', 'effectif_range', null],
        'idx_companies_annuaire_departement' => ['workspace_id, department_code, denomination_normalized, id', 'naf, sector_main, effectif_range', null],
        'idx_companies_annuaire_commune' => ['workspace_id, ' . self::COMMUNE . ', denomination_normalized, id', 'effectif_range, department_code, commune_code, insee', null],
        'idx_companies_annuaire_nom' => ['workspace_id, denomination_normalized, id', 'department_code, naf, sector_main, effectif_range', null],
        'idx_companies_annuaire_site' => ['workspace_id, id', null, self::SITE_FIABLE],
    ];

    /** En test (NR-17), up()/down() sont rejoués dans une transaction : forme ordinaire. */
    private static function concurremment(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }

    public function up(): void
    {
        foreach (self::INDEX as $nom => [$cle, $couvertes, $condition]) {
            $invalide = DB::selectOne(
                'SELECT 1 AS e FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ? AND NOT i.indisvalid',
                [$nom],
            );
            if ($invalide !== null) {
                DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . $nom);
            }
            DB::statement('CREATE INDEX' . self::concurremment() . ' IF NOT EXISTS ' . $nom
                . ' ON companies (' . $cle . ')' . ($couvertes === null ? '' : ' INCLUDE (' . $couvertes . ')')
                . ' WHERE ' . self::PRESENTABLE . ($condition === null ? '' : ' AND ' . $condition));
        }

        DB::transaction(function (): void {
            DB::statement(<<<'SQL'
                CREATE TABLE IF NOT EXISTS espace_apporteur_journal (
                    id            UUID        PRIMARY KEY DEFAULT gen_random_uuid(),
                    workspace_id  UUID        NOT NULL REFERENCES workspaces(id),
                    geste         TEXT        NOT NULL CHECK (geste IN ('recherche','fiche')),
                    requete_id    UUID        NOT NULL,
                    statut        SMALLINT    NOT NULL CHECK (statut IN (200,400,404,429,503)),
                    nb_resultats  INTEGER     NULL CHECK (nb_resultats >= 0),
                    page          INTEGER     NULL CHECK (page BETWEEN 1 AND 25),
                    empreinte_filtres TEXT NULL CHECK (empreinte_filtres ~ '^[0-9a-f]{64}$'),
                    duree_ms      INTEGER     NOT NULL CHECK (duree_ms >= 0),
                    cree_le       TIMESTAMPTZ NOT NULL DEFAULT clock_timestamp()
                )
                SQL);
            DB::statement('CREATE INDEX IF NOT EXISTS espace_apporteur_journal_par_date ON espace_apporteur_journal (workspace_id, cree_le)');

            DB::statement('DROP TRIGGER IF EXISTS espace_apporteur_journal_ajout_seul ON espace_apporteur_journal');
            DB::statement('CREATE TRIGGER espace_apporteur_journal_ajout_seul BEFORE UPDATE OR DELETE ON espace_apporteur_journal FOR EACH ROW EXECUTE FUNCTION collecte_ajout_seul()');
            DB::statement('DROP TRIGGER IF EXISTS espace_apporteur_journal_pas_de_truncate ON espace_apporteur_journal');
            DB::statement('CREATE TRIGGER espace_apporteur_journal_pas_de_truncate BEFORE TRUNCATE ON espace_apporteur_journal FOR EACH STATEMENT EXECUTE FUNCTION collecte_ajout_seul()');

            DB::statement('ALTER TABLE espace_apporteur_journal ENABLE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE espace_apporteur_journal FORCE ROW LEVEL SECURITY');
            DB::statement('DROP POLICY IF EXISTS espace_apporteur_journal_workspace_isolation ON espace_apporteur_journal');
            DB::statement("CREATE POLICY espace_apporteur_journal_workspace_isolation ON espace_apporteur_journal FOR ALL
                USING (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))
                WITH CHECK (workspace_id::TEXT = NULLIF(current_setting('app.current_workspace_id', true), ''))");
            DB::statement("COMMENT ON TABLE espace_apporteur_journal IS 'Appels de l''annuaire de l''espace apporteur, sans identifiant d''apporteur ni filtre en clair. Ajout seul, jamais purgé.'");

            $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
            if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
                $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
                DB::statement('REVOKE ALL ON public.espace_apporteur_journal FROM ' . $role);
                DB::statement('GRANT SELECT, INSERT ON public.espace_apporteur_journal TO ' . $role);
            }
        });
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEX) as $nom) {
            DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . $nom);
        }
    }
};
