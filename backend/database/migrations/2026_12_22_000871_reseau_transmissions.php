<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Contacts transmis par les apporteurs : la SEULE migration de ce lot. Un type d'événement sortant, un petit index, deux fonctions de lecture.
 *
 * ── 1. MC-08 ── la mini-outbox accepte le type `reseau_enrichissement_pris_en_compte` (retour neutre : « transmission arrivée »). AJOUT SEUL : la liste
 * fermée gagne un type, les quatre existants restent, aucune ligne n'est touchée, la table n'est pas réécrite.
 *
 * Sans verrou long, donc hors transaction : la nouvelle contrainte est posée `NOT VALID` à côté de l'ancienne (verrou exclusif, un instant), puis
 * relue par `VALIDATE` (lectures et écritures continuent), et seulement alors l'ancienne part et la nouvelle prend son nom, dans une même
 * transaction : la table n'est jamais sans contrainte.
 *
 * ── 2. MC-03 ── retrouver l'entreprise et la personne transmises SOUS LA RLS. `companies` et `contacts` portent une RLS forcée : sous le rôle
 * applicatif, Postgres n'évalue un prédicat non « leakproof » (`%`, `LIKE`, `citext =`) qu'APRÈS la politique, donc sans aucun index : chaque
 * réception lisait toute la table (cause prouvée et patron : `2026_10_02_000050`). Deux fonctions `SECURITY DEFINER`, qui ne rendent que des
 * identifiants, bornées, dans le SEUL espace du contexte de la connexion, `search_path` fixé, EXECUTE au seul rôle applicatif. L'appelant relit les lignes
 * sous la RLS. Corbeille comprise : une fiche supprimée est signalée, jamais recréée.
 *  - Les identifiants EXACTS d'abord, puis le domaine, puis les noms proches : une fiche au bon SIREN n'est jamais coupée par la borne.
 *  - `idx_companies_siret_sans_siren` : les rares fiches que leur SIREN ne donne pas. `idx_companies_ville` : un nom proche dans la même ville (le code
 *    postal a déjà le sien ; par le seul nom, un mot courant relirait des dizaines de milliers de fiches). Posés CONCURRENTLY : les écritures sur
 *    `companies` continuent.
 *
 * `up()` rejouable, même après une interruption. `down()` réel : il repose l'ancienne liste et retire les fonctions et l'index, mais REFUSE dès qu'une
 * ligne du nouveau type existe (jamais d'effacement pour pouvoir revenir).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const TYPE = 'reseau_enrichissement_pris_en_compte';

    private const CONTRAINTE = 'crm_outbound_events_event_type_check';

    private const PROVISOIRE = 'crm_outbound_events_event_type_check_v2';

    private const INDEX = [
        'idx_companies_siret_sans_siren' => 'companies (workspace_id, substr(siret, 1, 9)) WHERE siret IS NOT NULL AND (siren IS NULL OR siren <> substr(siret, 1, 9))',
        'idx_companies_ville' => 'companies (workspace_id, lower(city)) WHERE city IS NOT NULL',
    ];

    private const ENTREPRISES = 'reseau_rapprocher_entreprises(UUID, TEXT, TEXT, TEXT, TEXT, TEXT, TEXT, INT)';

    private const PERSONNES = 'reseau_contacts_a_l_adresse(UUID, TEXT, INT)';

    private const AVANT = ['consent_optout', 'consent_optin', 'erasure', 'reseau_apporteur_changed'];

    public function up(): void
    {
        $this->poser([...self::AVANT, self::TYPE]);
        $this->indexer();
        $this->fonctions();
    }

    public function down(): void
    {
        if (DB::table('crm_outbound_events')->where('event_type', self::TYPE)->exists()) {
            throw new RuntimeException('Retour arrière refusé : crm_outbound_events contient des lignes ' . self::TYPE . '.');
        }
        $this->poser(self::AVANT);
        DB::statement('DROP FUNCTION IF EXISTS public.' . self::ENTREPRISES);
        DB::statement('DROP FUNCTION IF EXISTS public.' . self::PERSONNES);
        foreach (array_keys(self::INDEX) as $nom) {
            DB::statement("DROP INDEX{$this->concurrement()} IF EXISTS public.{$nom}");
        }
    }

    /** @param  list<string>  $types */
    private function poser(array $types): void
    {
        DB::statement("SET lock_timeout = '30s'");
        try {
            DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT IF EXISTS ' . self::PROVISOIRE);
            DB::statement('ALTER TABLE crm_outbound_events ADD CONSTRAINT ' . self::PROVISOIRE . " CHECK (event_type IN ('" . implode("', '", $types) . "')) NOT VALID");
            DB::statement('ALTER TABLE crm_outbound_events VALIDATE CONSTRAINT ' . self::PROVISOIRE);
            DB::transaction(static function (): void {
                DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT IF EXISTS ' . self::CONTRAINTE);
                DB::statement('ALTER TABLE crm_outbound_events RENAME CONSTRAINT ' . self::PROVISOIRE . ' TO ' . self::CONTRAINTE);
            });
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    private function indexer(): void
    {
        $valide = static fn (string $nom): ?bool => ($i = DB::selectOne('SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass(?)', ['public.' . $nom])) === null ? null : (bool) $i->ok;
        DB::statement("SET lock_timeout = '30s'");
        try {
            foreach (self::INDEX as $nom => $definition) {
                if ($valide($nom) === false) { // création interrompue : lui seul est repris
                    DB::statement("DROP INDEX{$this->concurrement()} IF EXISTS public.{$nom}");
                }
                DB::statement("CREATE INDEX{$this->concurrement()} IF NOT EXISTS {$nom} ON public.{$definition}");
                if ($valide($nom) !== true) {
                    throw new RuntimeException($nom . ' est INVALIDE : relancer la migration.');
                }
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    private function fonctions(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.reseau_rapprocher_entreprises(
                p_workspace UUID, p_siren TEXT, p_siret TEXT, p_nom TEXT, p_code_postal TEXT, p_ville TEXT, p_domaine TEXT, p_limite INT
            )
            RETURNS SETOF BIGINT
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            SET pg_trgm.similarity_threshold = 0.5
            SET plan_cache_mode = force_custom_plan
            AS $fn$
            DECLARE
                v_limite INT := least(greatest(coalesce(p_limite, 30), 1), 50);
                v_siren  TEXT := coalesce(nullif(p_siren, ''), substr(nullif(p_siret, ''), 1, 9));
                v_nom    TEXT := public.normalize_name(p_nom);
            BEGIN
                -- L'espace demandé doit être CELUI du contexte de la connexion.
                IF p_workspace IS NULL OR p_workspace::TEXT IS DISTINCT FROM NULLIF(current_setting('app.current_workspace_id', true), '') THEN
                    RETURN;
                END IF;

                RETURN QUERY
                -- Chaque recherche est MATERIALIZED, et triée APRÈS seulement : « ORDER BY id LIMIT 30 » sur la table elle-même fait parcourir
                -- `companies_pkey` en entier dès que rien ne correspond (4,4 M de lignes, 3 s).
                WITH meme_siren AS MATERIALIZED (
                    SELECT c.id FROM public.companies c WHERE c.workspace_id = p_workspace AND c.siren = v_siren::BPCHAR
                ), siret_sans_siren AS MATERIALIZED (
                    SELECT c.id, coalesce(c.siret = p_siret::BPCHAR, false) AS exact FROM public.companies c
                     WHERE c.workspace_id = p_workspace AND c.siret IS NOT NULL AND (c.siren IS NULL OR c.siren <> substr(c.siret, 1, 9))
                       AND substr(c.siret, 1, 9) = v_siren
                ), domaine AS MATERIALIZED (
                    SELECT c.id FROM public.companies c
                     WHERE c.workspace_id = p_workspace AND c.website IS NOT NULL AND p_domaine <> ''
                       AND lower(regexp_replace(regexp_replace(btrim(c.website), '^([a-zA-Z][a-zA-Z0-9+.-]*://)?(www\.)?', '', 'i'), '[/:?#].*$', '')) = p_domaine
                ), nom_proche AS MATERIALIZED (
                    SELECT c.id, public.similarity(c.denomination_normalized, v_nom) AS score FROM public.companies c
                     WHERE c.workspace_id = p_workspace AND v_nom <> '' AND c.denomination_normalized OPERATOR(public.%) v_nom
                       AND ((p_code_postal <> '' AND c.postcode = p_code_postal) OR (p_ville <> '' AND c.city IS NOT NULL AND lower(c.city) = lower(p_ville)))
                )
                SELECT t.id FROM (
                    SELECT DISTINCT ON (u.id) u.id, u.rang, u.score FROM (
                        (SELECT m.id, 0 AS rang, 1::REAL AS score FROM meme_siren m ORDER BY m.id LIMIT v_limite)
                        UNION ALL
                        (SELECT s.id, 0, 1::REAL FROM siret_sans_siren s ORDER BY s.exact DESC, s.id LIMIT v_limite)
                        UNION ALL
                        (SELECT d.id, 1, 1::REAL FROM domaine d ORDER BY d.id LIMIT v_limite)
                        UNION ALL
                        (SELECT n.id, 2, n.score FROM nom_proche n ORDER BY n.score DESC, n.id LIMIT v_limite)
                    ) u ORDER BY u.id, u.rang
                ) t ORDER BY t.rang, t.score DESC, t.id LIMIT v_limite;
            END
            $fn$;

            CREATE OR REPLACE FUNCTION public.reseau_contacts_a_l_adresse(p_workspace UUID, p_email TEXT, p_limite INT)
            RETURNS SETOF BIGINT
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            AS $fn$
            BEGIN
                IF p_workspace IS NULL OR p_workspace::TEXT IS DISTINCT FROM NULLIF(current_setting('app.current_workspace_id', true), '') THEN
                    RETURN;
                END IF;

                RETURN QUERY WITH meme_adresse AS MATERIALIZED (
                    SELECT c.id FROM public.contacts c WHERE c.workspace_id = p_workspace AND c.email = p_email::public.citext
                )
                SELECT m.id FROM meme_adresse m ORDER BY m.id LIMIT least(greatest(coalesce(p_limite, 30), 1), 100);
            END
            $fn$;
        SQL);
        $applicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        $role = $applicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$applicatif]) !== null ? '"' . str_replace('"', '""', $applicatif) . '"' : null;
        foreach ([self::ENTREPRISES, self::PERSONNES] as $fonction) {
            DB::statement("REVOKE EXECUTE ON FUNCTION public.{$fonction} FROM PUBLIC");
            $role === null || DB::statement("GRANT EXECUTE ON FUNCTION public.{$fonction} TO {$role}");
        }
    }

    /** En test, tout tourne dans la transaction de RefreshDatabase : index simple. */
    private function concurrement(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }
};
