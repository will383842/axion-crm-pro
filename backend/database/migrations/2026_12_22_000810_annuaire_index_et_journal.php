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

    /**
     * Liste FERMÉE des formes juridiques INSEE admises : des personnes morales. Absents, donc écartés : « 1… » (personnes
     * physiques), « 2… » (indivisions, sociétés de fait ou en participation) et tout code inconnu.
     * En expression régulière : au-delà de 100 valeurs, PostgreSQL ne reconnaît plus un IN dans le prédicat d'un index.
     */
    private const FORMES = '3110|3120|3205|3210|3220|3290|'
        . '4110|4120|4130|4140|4150|4160|'
        . '5191|5192|5193|5194|5195|5196|5202|5203|5306|5307|5308|5309|5370|5385|5410|5415|'
        . '5422|5426|5430|5431|5432|5442|5443|5451|5453|5454|5455|5458|5459|5460|5470|5485|'
        . '5498|5499|5505|5510|5515|5520|5522|5525|5530|5531|5532|5542|5543|5546|5547|5548|'
        . '5551|5552|5553|5554|5555|5558|5559|5560|5570|5585|5599|5605|5610|5615|5620|5622|'
        . '5625|5630|5631|5632|5642|5643|5646|5647|5648|5651|5652|5653|5654|5655|5658|5659|'
        . '5660|5670|5685|5699|5710|5720|5770|5785|5800|'
        . '6100|6210|6220|6316|6317|6318|6411|6511|6521|6532|6533|6534|6535|6536|6537|6538|'
        . '6539|6540|6541|6542|6543|6544|6551|6554|6558|6560|6561|6562|6563|6564|6565|6566|'
        . '6567|6568|6569|6571|6572|6573|6574|6575|6576|6577|6578|6585|6588|6589|6595|6596|'
        . '6597|6598|6599|6901|'
        . '7111|7112|7113|7120|7150|7160|7171|7172|7179|7190|7210|7220|7225|7229|7230|7312|'
        . '7313|7321|7322|7323|7331|7340|7341|7342|7343|7344|7345|7346|7347|7348|7349|7351|'
        . '7352|7353|7354|7355|7356|7357|7361|7362|7363|7364|7365|7366|7367|7371|7372|7373|'
        . '7378|7379|7381|7382|7383|7384|7385|7389|7410|7430|7450|7470|7490|'
        . '8110|8120|8130|8140|8150|8160|8170|8190|8210|8250|8290|8310|8311|8410|8420|8450|'
        . '8470|8490|'
        . '9110|9150|9210|9220|9221|9222|9223|9224|9230|9240|9260|9300|9900|9970';

    private const PRESENTABLE = "deleted_at IS NULL AND siren IS NOT NULL AND denomination IS NOT NULL AND country_code = 'FR'"
        . " AND legal_form ~ '^(" . self::FORMES . ")$' AND denomination NOT LIKE '%[ND]%' AND COALESCE(metadata->>'personne_physique', '') <> 'true'"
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

    /** null : l'index n'existe pas. */
    private static function valide(string $index): ?bool
    {
        $i = DB::selectOne('SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass(?)', [$index]);

        return $i === null ? null : (bool) $i->ok;
    }

    public function up(): void
    {
        // Une transaction longue déjà ouverte ferait attendre la pose sans fin.
        DB::statement("SET lock_timeout = '30s'");
        try {
            foreach (self::INDEX as $nom => [$cle, $couvertes, $condition]) {
                if (self::valide($nom) === false) {
                    DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . $nom);
                }
                DB::statement('CREATE INDEX' . self::concurremment() . ' IF NOT EXISTS ' . $nom
                    . ' ON companies (' . $cle . ')' . ($couvertes === null ? '' : ' INCLUDE (' . $couvertes . ')')
                    . ' WHERE ' . self::PRESENTABLE . ($condition === null ? '' : ' AND ' . $condition));
                // Connexion coupée pendant la pose : Laravel rejoue l'instruction, IF NOT EXISTS trouve l'index invalide et passe.
                if (self::valide($nom) !== true) {
                    throw new RuntimeException($nom . ' est INVALIDE : relancer la migration.');
                }
            }
        } finally {
            DB::statement('RESET lock_timeout');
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
