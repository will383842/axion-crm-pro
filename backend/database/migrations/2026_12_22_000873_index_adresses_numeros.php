<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Deux recherches relisaient toute une table sous le rôle applicatif : `contacts` et `companies` portent une RLS forcée, et Postgres n'y évalue une
 * expression non « leakproof » (`lower`, `regexp_replace`, `citext =`) qu'APRÈS la politique, donc sans aucun index dessus. TROIS INDEX ET UNE FONCTION DE LECTURE,
 * aucune donnée touchée, ni BYPASSRLS ni LEAKPROOF.
 *
 * ── 1. Qui d'autre porte cette adresse (`FusionFiches::autresPorteurs`, suite 2 de #1181) ──
 * L'index porte l'adresse SANS alias, espace ni point final : l'expression de `FormesAdresse::sansAliasSql()`, FIGÉE ici (`IndexAdressesNumerosTest` rougit si
 * l'une change sans l'autre). Fonctions toutes IMMUTABLE. Sous la RLS, il faut en plus `fiches_a_l_adresse`, patron de `2026_12_22_000871` : SECURITY DEFINER, ne rend que
 * des identifiants, dans le SEUL espace du contexte de la connexion, `search_path` fixé, EXECUTE au seul rôle applicatif. L'appelant relit les lignes sous la RLS.
 * Corbeille comprise : c'est l'appelant qui l'écarte. Pas d'index sur `journalists` : 50 000 lignes se lisent en 40 ms.
 *
 * ── 2. L'état du téléphone d'un contact (`EcartTelephone::refusants`, #1159) ──
 * `idx_contacts_telephone_chiffres` existe, mais ne sert pas sous la RLS : une lecture entière de la table par ÉCRITURE du numéro. Un second index sur le numéro n'y
 * changerait rien. La requête ne cherche que parmi les fiches qui ont refusé d'être appelées : `idx_contacts_refus_telephone` ne contient qu'elles, et son prédicat, mot pour mot celui de la
 * requête, est reconnu même sous la RLS. Aucun code à changer.
 *
 * Patron de 2026_12_22_000860 : CONCURRENTLY hors transaction ; un index laissé INVALIDE par une création coupée est supprimé (lui seul) puis recréé ; encore invalide, la
 * migration échoue. `up()` rejouable. `down()` réel : la fonction et ces trois index, rien d'autre ; revenir d'abord au code d'avant, qui n'appelle pas la fonction.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const FONCTION = 'public.fiches_a_l_adresse(UUID, TEXT[])';

    /** `%s` : la colonne. */
    private const SANS_ALIAS = "rtrim(regexp_replace(regexp_replace(lower(%s::text), '[[:space:]\\u00A0\\u2007\\u202F\\u200B-\\u200D\\u2060\\uFEFF]+', '', 'g'), '(.)\\+[^@]*@', '\\1@'), '.')";

    /** Prédicat qu'aucune autre requête ne porte. Avec « IS NOT NULL », la détection des doublons pouvait lire cet index EN ENTIER à la place du sien (`DoublonsServisParDesIndexTest`). */
    private const ADRESSE = "strpos(%s::text, '@') > 0";

    /** @return array<string, string> nom => définition (après `ON public.`) */
    private static function index(): array
    {
        return [
            'idx_contacts_adresse_sans_alias' => 'contacts ((' . sprintf(self::SANS_ALIAS, 'email') . ')) WHERE ' . sprintf(self::ADRESSE, 'email'),
            'idx_companies_adresse_sans_alias' => 'companies ((' . sprintf(self::SANS_ALIAS, 'email_generic') . ')) WHERE ' . sprintf(self::ADRESSE, 'email_generic'),
            'idx_contacts_refus_telephone' => "contacts (workspace_id) WHERE COALESCE(metadata ->> 'telephone_ecarte_le', metadata ->> 'opposition_presse_le') IS NOT NULL",
        ];
    }

    public function up(): void
    {
        $concurrement = $this->concurrement();
        // Une transaction longue déjà ouverte ferait attendre la pose sans fin.
        DB::statement("SET lock_timeout = '30s'");
        try {
            foreach (self::index() as $nom => $definition) {
                if ($this->valide($nom) === false) {
                    DB::unprepared("DROP INDEX{$concurrement} IF EXISTS public.{$nom}");
                }
                DB::unprepared("CREATE INDEX{$concurrement} IF NOT EXISTS {$nom} ON public.{$definition}");
                // Connexion coupée pendant la pose : Laravel rejoue l'instruction, IF NOT EXISTS trouve l'index invalide et passe.
                if ($this->valide($nom) !== true) {
                    throw new RuntimeException($nom . ' est INVALIDE : relancer la migration.');
                }
            }
            $this->fonction();
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS ' . self::FONCTION);
        foreach (array_keys(self::index()) as $nom) {
            DB::unprepared("DROP INDEX{$this->concurrement()} IF EXISTS public.{$nom}");
        }
    }

    private function fonction(): void
    {
        [$contacts, $companies] = [sprintf(self::SANS_ALIAS, 'c.email'), sprintf(self::SANS_ALIAS, 'c.email_generic')];
        [$siContacts, $siCompanies] = [sprintf(self::ADRESSE, 'c.email'), sprintf(self::ADRESSE, 'c.email_generic')];
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION public.fiches_a_l_adresse(p_workspace UUID, p_formes TEXT[])
            RETURNS TABLE (genre TEXT, id BIGINT)
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            SET plan_cache_mode = force_custom_plan
            AS \$fn\$
            BEGIN
                -- L'espace demandé doit être CELUI du contexte de la connexion.
                IF p_workspace IS NULL OR p_workspace::TEXT IS DISTINCT FROM NULLIF(current_setting('app.current_workspace_id', true), '') THEN
                    RETURN;
                END IF;

                RETURN QUERY
                SELECT 'contacts'::TEXT, c.id FROM public.contacts c WHERE c.workspace_id = p_workspace AND {$siContacts} AND {$contacts} = ANY(p_formes)
                UNION ALL
                SELECT 'companies'::TEXT, c.id FROM public.companies c WHERE c.workspace_id = p_workspace AND {$siCompanies} AND {$companies} = ANY(p_formes);
            END
            \$fn\$;
        SQL);
        DB::statement('REVOKE EXECUTE ON FUNCTION ' . self::FONCTION . ' FROM PUBLIC');
        $applicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        if ($applicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$applicatif]) !== null) {
            DB::statement('GRANT EXECUTE ON FUNCTION ' . self::FONCTION . ' TO "' . str_replace('"', '""', $applicatif) . '"');
        }
    }

    /** null : l'index n'existe pas. */
    private function valide(string $nom): ?bool
    {
        $i = DB::selectOne('SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass(?)', ['public.' . $nom]);

        return $i === null ? null : (bool) $i->ok;
    }

    /** En test, tout tourne dans la transaction de RefreshDatabase : index simple. */
    private function concurrement(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }
};
