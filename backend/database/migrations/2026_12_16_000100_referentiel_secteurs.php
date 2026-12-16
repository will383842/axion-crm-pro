<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * V2-05m — table `referentiel_secteurs` : la liste des secteurs, en base.
 * MIGRATION SEULE : rien ne la lit ni ne l'écrit encore. ADDITIF SEULEMENT. `down()` inerte.
 *
 * - Référentiel GLOBAL (aucun `workspace_id`) : mêmes secteurs pour tous les espaces.
 * - Jamais de suppression : un secteur retiré passe `actif = false`. DELETE et TRUNCATE sont refusés par
 *   déclencheur ET par droits (le rôle applicatif ne reçoit que SELECT).
 * - RLS posée et FORCÉE, avec une seule policy de lecture ouverte (il n'y a rien à cloisonner).
 * - Amorçage : copie FIGÉE des valeurs de `App\Crm\Taxonomy::SECTEURS`, plus `ia` (sect:ia). Le code reste
 *   la clé de `SECTEURS` (sans préfixe `sect:`, préfixe réservé aux étiquettes). Rejouable sans doublon.
 */
return new class extends Migration
{
    /** @var list<array{0: string, 1: string}> */
    private const AMORCE = [
        ['agriculture', 'Agriculture, sylviculture, pêche'],
        ['agroalimentaire', 'Agroalimentaire et boissons'],
        ['industrie', 'Industrie'],
        ['energie', 'Énergie'],
        ['eau_dechets', 'Eau, déchets, dépollution'],
        ['btp', 'Bâtiment et travaux publics'],
        ['automobile', 'Automobile (commerce et réparation)'],
        ['commerce_gros', 'Commerce de gros'],
        ['commerce_detail', 'Commerce de détail'],
        ['transport_logistique', 'Transport et logistique'],
        ['hebergement_tourisme', 'Hébergement et tourisme'],
        ['restauration', 'Restauration'],
        ['edition_medias', 'Édition, audiovisuel, médias'],
        ['numerique_telecoms', 'Numérique et télécoms'],
        ['ia', 'Intelligence artificielle'],
        ['banque_finance', 'Banque et finance'],
        ['assurance', 'Assurance'],
        ['immobilier', 'Immobilier'],
        ['droit', 'Droit'],
        ['comptabilite_audit', 'Comptabilité et audit'],
        ['conseil_management', 'Conseil et management'],
        ['architecture_ingenierie', 'Architecture, ingénierie, contrôle technique'],
        ['recherche_developpement', 'Recherche et développement'],
        ['marketing_publicite', 'Marketing, publicité, études'],
        ['services_specialises', 'Design, photo, traduction et services spécialisés'],
        ['services_entreprises', 'Services aux entreprises'],
        ['enseignement_formation', 'Enseignement et formation'],
        ['sante', 'Santé humaine et vétérinaire'],
        ['medico_social', 'Médico-social et action sociale'],
        ['culture_sport_loisirs', 'Culture, sport et loisirs'],
        ['services_personne', 'Services à la personne'],
        ['administration_publique', 'Administration publique'],
        ['interprofessionnel', 'Interprofessionnel'],
        ['non_classe', 'Non classé'],
    ];

    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS referentiel_secteurs (
                code    TEXT    PRIMARY KEY CHECK (code ~ '^[a-z][a-z0-9_]{1,49}$'),
                libelle TEXT    NOT NULL CHECK (length(libelle) BETWEEN 1 AND 200),
                actif   BOOLEAN NOT NULL DEFAULT true,
                ordre   INTEGER NOT NULL CHECK (ordre > 0),
                CONSTRAINT referentiel_secteurs_ordre_unique UNIQUE (ordre)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION referentiel_secteurs_jamais_supprime() RETURNS trigger AS $f$
            BEGIN
                RAISE EXCEPTION '% : jamais de suppression (DELETE/TRUNCATE refusés) — passer actif à false', TG_TABLE_NAME;
            END $f$ LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
            SQL);
        DB::statement('DROP TRIGGER IF EXISTS referentiel_secteurs_pas_de_suppression ON referentiel_secteurs');
        DB::statement('CREATE TRIGGER referentiel_secteurs_pas_de_suppression BEFORE DELETE ON referentiel_secteurs FOR EACH ROW EXECUTE FUNCTION referentiel_secteurs_jamais_supprime()');
        DB::statement('DROP TRIGGER IF EXISTS referentiel_secteurs_pas_de_truncate ON referentiel_secteurs');
        DB::statement('CREATE TRIGGER referentiel_secteurs_pas_de_truncate BEFORE TRUNCATE ON referentiel_secteurs FOR EACH STATEMENT EXECUTE FUNCTION referentiel_secteurs_jamais_supprime()');

        // Amorçage AVANT d'activer/forcer la RLS : la seule policy est en lecture, l'insertion serait refusée ensuite.
        foreach (self::AMORCE as $i => [$code, $libelle]) {
            DB::statement(
                'INSERT INTO referentiel_secteurs (code, libelle, actif, ordre) SELECT ?, ?, true, ? WHERE NOT EXISTS (SELECT 1 FROM referentiel_secteurs WHERE code = ?)',
                [$code, $libelle, $i + 1, $code],
            );
        }

        DB::statement('ALTER TABLE referentiel_secteurs ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE referentiel_secteurs FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS referentiel_secteurs_lecture ON referentiel_secteurs');
        DB::statement('CREATE POLICY referentiel_secteurs_lecture ON referentiel_secteurs FOR SELECT USING (true)');
        DB::statement("COMMENT ON TABLE referentiel_secteurs IS 'Référentiel global des secteurs : jamais de suppression (retiré = inactif), aucune donnée personnelle.'");

        $roleApplicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($roleApplicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$roleApplicatif]) !== null) {
            $role = '"' . str_replace('"', '""', $roleApplicatif) . '"';
            DB::statement('REVOKE ALL ON public.referentiel_secteurs FROM ' . $role);
            DB::statement('GRANT SELECT ON public.referentiel_secteurs TO ' . $role);
        }
    }

    /** Retour arrière INERTE : le référentiel est conservé, aucune protection retirée. */
    public function down(): void
    {
        // Volontairement vide.
    }
};
