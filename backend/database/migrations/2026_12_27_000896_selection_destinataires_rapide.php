<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Au volume réel, une campagne ne pouvait pas choisir ses destinataires (audit de vitesse, C1 et C3 ; recherche des fiches en double de #1331).
 *
 * Sous la sécurité par espace, PostgreSQL n'utilise pas un index dont l'opérateur n'est pas déclaré étanche (`citext =`, `regexp_replace`, `~`) :
 * chaque lot relisait toute la table des contacts. DEUX FONCTIONS DE LECTURE, patron de `fiches_a_l_adresse` (`2026_12_22_000873`) : SECURITY
 * DEFINER, `search_path` fixé, EXECUTE au seul rôle applicatif, des identifiants seulement ; l'appelant relit les fiches sous la sécurité par espace.
 *
 * UNE DIFFÉRENCE voulue avec ce patron : ces deux fonctions servent des GARDES. Un espace absent, ou autre que celui de la connexion, est donc
 * une ERREUR et jamais une liste vide : « personne à écarter » ouvrirait l'envoi. Un tableau NULL aussi.
 *
 * Elles sont créées AVANT les index, dont elles n'ont pas besoin pour répondre juste : le nouveau code est servi avant cette migration, et une pose
 * d'index qui échoue ne doit pas prolonger cet intervalle. D'ici là, le choix des destinataires est refusé et les écrans rendent une erreur générique.
 *
 *  1. `contacts_portant_adresse` : égalité `citext`, exactement celle de `email IN (…)`, corbeille comprise (`idx_contacts_email`, déjà là).
 *  2. `contacts_portant_identite` : mêmes numéros (`idx_contacts_telephone_chiffres`, déjà là) ou mêmes profils LinkedIn, et toutes les écritures
 *     irrégulières, que l'appelant trie. Expressions FIGÉES ici ; `SelectionRapidePoseTest` rougit si `RessembleAUnRefus` change sans elles.
 *
 * `enable_seqscan = off`, dans ces fonctions seulement : pour quelques centaines de numéros, PostgreSQL surestime les lignes trouvées et relisait
 * toute la table (0,5 s au lieu de quelques millisecondes). C'est une préférence : sans l'index, la réponse reste la même.
 *
 * CINQ INDEX : le profil (ses 200 premiers caractères : un index refuse une valeur trop longue, et la fiche avec elle ; la fonction compare ensuite le profil entier) ; les numéros et les liens irréguliers (quelques lignes) ; `opt_out (email_hash)`, relue en entier pour chaque
 * destinataire affiché, car son index existant commence par la portée ; `envoi_inscriptions` par adresse, que `envoi_information_ferme`
 * relisait en entier pour CHAQUE personne sur le point d'être retenue.
 *
 * Même méthode de pose que `2026_12_27_000893` (copiée : une migration jouée ne se modifie pas), où chaque choix est expliqué :
 * `CONCURRENTLY` sauf vieille transaction ouverte, délais courts, index invalide retiré ou reconstruit sur place.
 * PUREMENT ADDITIVE : aucune donnée touchée ; `down()` ne retire que ces fonctions et ces index (revenir d'abord au code d'avant).
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const POSE_MAX = '5min';

    /** Attente de la pose `CONCURRENTLY`. Publiques, ces trois durées ne sont raccourcies que par les essais. */
    public string $attente = '8min';

    /** Attente d'un verrou par la pose sans `CONCURRENTLY` et par le retrait d'un index invalide. */
    public string $attenteCourte = '30s';

    /** Âge, en secondes, à partir duquel une transaction ouverte fait renoncer à `CONCURRENTLY`. */
    public int $vieille = 60;

    private const PROFIL = "lower(COALESCE(substring(linkedin_url from '(?i)/in/([^/?#]+)'), btrim(linkedin_url)))";

    /** Ce que l'index garde du profil : 800 octets au plus, loin de la limite de PostgreSQL (2 704). */
    private const PROFIL_DEBUT = 'left(' . self::PROFIL . ', 200)';

    private const LIEN_IRREGULIER = "linkedin_url ~ '[^!-~]|%'";

    private const NUMERO_IRREGULIER = <<<'SQL'
        phone !~ '^([+]33 ?|0)[1-9]([ .-]?[0-9]{2}){4}$' AND (phone ~ '[^0-9+ ().-]| - ' OR regexp_replace(phone, '[^0-9]', '', 'g') ~ '^(.{16,}$|000|0[1-9](?!.{8}$)|(00)?(33(?!0?[1-9].{8}$)|508(?!0?[1-9](.{8}|.{5})$)|687(?!0?[1-9].{5}$)|689(?!0?[1-9].{7}$)|262(?!0?[1-9].{8}$)|590(?!0?[1-9].{8}$)|594(?!0?[1-9].{8}$)|596(?!0?[1-9].{8}$)|1(?!.{0,10}$)|7(?!.{0,10}$)|30(?!.{0,10}$)|31(?!0?.{0,10}$)|32(?!0?.{0,9}$)|34(?!.{0,9}$)|39(?!.{0,11}$)|40(?!0?.{0,9}$)|41(?!0?.{0,9}$)|43(?!0?.{0,13}$)|44(?!0?.{0,10}$)|45(?!.{0,8}$)|46(?!0?.{0,10}$)|47(?!.{0,8}$)|48(?!.{0,9}$)|49(?!0?.{0,13}$)|90(?!0?.{0,10}$)|212(?!0?.{0,9}$)|213(?!0?.{0,9}$)|216(?!.{0,8}$)|221(?!.{0,9}$)|225(?!.{0,10}$)|237(?!.{0,9}$)|351(?!.{0,9}$)|352(?!.{0,11}$)|353(?!0?.{0,10}$)|376(?!.{0,9}$)|377(?!0?.{0,9}$)|420(?!.{0,9}$)))'
            OR (phone !~ '[+]' AND regexp_replace(phone, '[^0-9]', '', 'g') ~ '^[1-9](?!.{8}$)(?!3[1-9].{8}$)'))
        SQL;

    /** @var array<string, array{0: string, 1: string}> nom => [table, définition] */
    private const INDEX = [
        'idx_opt_out_email_hash' => ['opt_out', 'opt_out (email_hash) WHERE email_hash IS NOT NULL'],
        'idx_envoi_inscriptions_adresse' => ['envoi_inscriptions', 'envoi_inscriptions (workspace_id, empreinte_adresse)'],
        'idx_contacts_profil_linkedin' => ['contacts', 'contacts ((' . self::PROFIL_DEBUT . ')) WHERE linkedin_url IS NOT NULL'],
        'idx_contacts_lien_irregulier' => ['contacts', 'contacts (workspace_id) WHERE ' . self::LIEN_IRREGULIER],
        'idx_contacts_numero_irregulier' => ['contacts', 'contacts (workspace_id) WHERE ' . self::NUMERO_IRREGULIER],
    ];

    private const FONCTIONS = ['public.contacts_portant_adresse(UUID, public.citext[])', 'public.contacts_portant_identite(UUID, TEXT[], TEXT[])'];

    /**
     * `CONCURRENTLY` est refusé dans une transaction : le filet NR-17 rejoue up()/down() dans celle du test.
     *
     * @phpstan-impure
     */
    private static function concurremment(): string
    {
        return DB::transactionLevel() === 0 ? ' CONCURRENTLY' : '';
    }

    public function up(): void
    {
        $this->fonctions();
        DB::statement("SET lock_timeout = '" . $this->attente . "'");
        try {
            foreach (self::INDEX as $nom => [$table, $definition]) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $invalide = DB::selectOne(
                    'SELECT NOT i.indisvalid AS invalide FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?',
                    [$nom],
                );
                $this->direLesTransactionsLongues($nom, $table);
                try {
                    $aPoser = ! ($invalide !== null && (bool) $invalide->invalide) || $this->retirerInvalide($nom);
                    if ($aPoser) {
                        $this->poser($nom, $definition);
                    }
                } catch (QueryException $e) {
                    // La transaction qui a fait attendre peut s'être ouverte APRÈS le premier relevé.
                    $this->direLesTransactionsLongues($nom, $table);
                    throw $e;
                }
                // Connexion coupée pendant la pose : Laravel rejoue l'instruction, IF NOT EXISTS trouve l'index invalide et passe.
                $pose = DB::selectOne('SELECT indisvalid AS ok, indcheckxmin AS differe FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom]);
                if ($pose === null || ! (bool) $pose->ok) {
                    throw new RuntimeException($nom . ' est INVALIDE : relancer la migration.');
                }
                if ((bool) $pose->differe && DB::transactionLevel() === 0) {
                    echo "  [{$nom}] posé et valide ; PostgreSQL peut ne s'en servir qu'après la fin des transactions déjà ouvertes." . PHP_EOL;
                }
            }
            $this->releverLesStatistiques();
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    /** Sans statistiques sur les expressions indexées, PostgreSQL estime mal ce qu'il trouvera. L'autovacuum les relèvera : jamais bloquant. */
    private function releverLesStatistiques(): void
    {
        foreach (['contacts', 'envoi_inscriptions', 'opt_out'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $relever = fn () => $this->sousDelaisCourts(static fn () => DB::statement('ANALYZE ' . $table));
            try {
                // Dans une transaction (filet NR-17), un point de reprise : l'échec ne l'annule pas.
                DB::transactionLevel() === 0 ? $relever() : DB::transaction($relever);
            } catch (QueryException $e) {
                echo "  statistiques de {$table} non relevées (" . ($e->errorInfo[0] ?? '?') . ") : à refaire par « ANALYZE {$table} »." . PHP_EOL;
            }
        }
    }

    private function fonctions(): void
    {
        [$profil, $debut, $lien, $numero] = [self::PROFIL, self::PROFIL_DEBUT, self::LIEN_IRREGULIER, self::NUMERO_IRREGULIER];
        $controle = <<<'SQL'
            IF p_workspace IS NULL OR p_workspace::TEXT IS DISTINCT FROM NULLIF(current_setting('app.current_workspace_id', true), '') THEN
                    RAISE EXCEPTION 'espace demandé différent de celui de la connexion' USING ERRCODE = 'insufficient_privilege';
                END IF;
            SQL;
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION public.contacts_portant_adresse(p_workspace UUID, p_adresses public.citext[])
            RETURNS SETOF BIGINT
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, public, pg_temp
            SET plan_cache_mode = force_custom_plan
            SET enable_seqscan = off
            AS \$fn\$
            BEGIN
                {$controle}
                IF p_adresses IS NULL THEN
                    RAISE EXCEPTION 'liste à chercher absente' USING ERRCODE = 'null_value_not_allowed';
                END IF;
                RETURN QUERY SELECT c.id FROM public.contacts c WHERE c.workspace_id = p_workspace AND c.email = ANY(p_adresses);
            END
            \$fn\$;

            CREATE OR REPLACE FUNCTION public.contacts_portant_identite(p_workspace UUID, p_chiffres TEXT[], p_profils TEXT[])
            RETURNS SETOF BIGINT
            LANGUAGE plpgsql
            STABLE
            SECURITY DEFINER
            SET search_path = pg_catalog, public, pg_temp
            SET plan_cache_mode = force_custom_plan
            SET enable_seqscan = off
            AS \$fn\$
            DECLARE
                v_debuts TEXT[] := ARRAY(SELECT left(p, 200) FROM unnest(p_profils) p);
            BEGIN
                {$controle}
                IF p_chiffres IS NULL OR p_profils IS NULL THEN
                    RAISE EXCEPTION 'liste à chercher absente' USING ERRCODE = 'null_value_not_allowed';
                END IF;
                IF cardinality(p_chiffres) > 0 THEN
                    RETURN QUERY SELECT id FROM public.contacts WHERE workspace_id = p_workspace AND phone IS NOT NULL AND regexp_replace(phone, '[^0-9]', '', 'g') = ANY(p_chiffres)
                        UNION SELECT id FROM public.contacts WHERE workspace_id = p_workspace AND {$numero};
                END IF;
                IF cardinality(p_profils) > 0 THEN
                    RETURN QUERY SELECT id FROM public.contacts WHERE workspace_id = p_workspace AND linkedin_url IS NOT NULL AND {$debut} = ANY(v_debuts) AND {$profil} = ANY(p_profils)
                        UNION SELECT id FROM public.contacts WHERE workspace_id = p_workspace AND {$lien};
                END IF;
            END
            \$fn\$;
        SQL);
        $applicatif = (string) config('database.connections.pgsql_app.username', 'axion_app');
        $existe = $applicatif !== '' && DB::selectOne('SELECT 1 AS e FROM pg_roles WHERE rolname = ?', [$applicatif]) !== null;
        foreach (self::FONCTIONS as $fonction) {
            DB::statement('REVOKE EXECUTE ON FUNCTION ' . $fonction . ' FROM PUBLIC');
            if ($existe) {
                DB::statement('GRANT EXECUTE ON FUNCTION ' . $fonction . ' TO "' . str_replace('"', '""', $applicatif) . '"');
            }
        }
    }

    private function poser(string $nom, string $definition): void
    {
        $creer = 'CREATE INDEX%s IF NOT EXISTS ' . $nom . ' ON ' . str_replace('%', '%%', $definition);
        if (! $this->vieilleTransaction()) {
            try {
                DB::statement(sprintf($creer, self::concurremment()));

                return;
            } catch (QueryException $e) {
                // 55P03 : l'attente a duré `$attente`. Si une transaction en est la cause, elle est vieille maintenant.
                if (($e->errorInfo[0] ?? null) !== '55P03' || ! $this->vieilleTransaction()) {
                    throw $e;
                }
                if (! $this->retirerInvalide($nom)) {
                    return;
                }
            }
        }
        echo "  [{$nom}] une transaction de plus de " . $this->vieille . ' s est ouverte : pose sans CONCURRENTLY.' . PHP_EOL;
        $this->sousDelaisCourts(static fn () => DB::statement(sprintf($creer, '')));
    }

    /** @return bool faux si l'index a été reconstruit sur place : il n'y a plus rien à poser */
    private function retirerInvalide(string $nom): bool
    {
        if (DB::transactionLevel() !== 0) {
            return DB::statement('DROP INDEX IF EXISTS ' . $nom);
        }
        try {
            $this->sousDelaisCourts(static fn () => DB::statement('DROP INDEX CONCURRENTLY IF EXISTS ' . $nom));

            return true;
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) !== '55P03') {
                throw $e;
            }
            echo "  [{$nom}] index invalide retenu par une transaction ouverte : reconstruction sur place." . PHP_EOL;
            $this->sousDelaisCourts(static fn () => DB::statement('REINDEX INDEX ' . $nom));

            return false;
        }
    }

    private function sousDelaisCourts(Closure $corps): void
    {
        DB::statement("SET lock_timeout = '" . $this->attenteCourte . "'");
        DB::statement("SET statement_timeout = '" . self::POSE_MAX . "'");
        try {
            $corps();
        } finally {
            DB::statement('RESET statement_timeout');
            DB::statement("SET lock_timeout = '" . $this->attente . "'");
        }
    }

    /**
     * Une transaction ouverte depuis plus de `$vieille` secondes, dans cette base ? Toujours faux dans une transaction (filet NR-17).
     *
     * @phpstan-impure
     */
    private function vieilleTransaction(): bool
    {
        return DB::transactionLevel() === 0 && (bool) DB::selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_stat_activity
                 WHERE datname = current_database() AND pid <> pg_backend_pid()
                   AND xact_start < clock_timestamp() - make_interval(secs => ?)
            ) AS oui
        SQL, [$this->vieille])->oui;
    }

    /** Au journal du déploiement : ce qui peut faire attendre la pose. Jamais le texte des requêtes (données de personnes). */
    private function direLesTransactionsLongues(string $nom, string $table): void
    {
        if (DB::transactionLevel() !== 0) {
            return;
        }
        $lignes = DB::select(<<<'SQL'
            SELECT a.backend_type AS genre, COALESCE(a.state, '-') AS etat,
                   EXTRACT(EPOCH FROM now() - a.xact_start)::int AS age,
                   COALESCE(upper(substring(a.query FROM '^\s*([A-Za-z]+)')), '-') AS ordre,
                   EXISTS (SELECT 1 FROM pg_locks l WHERE l.pid = a.pid AND l.relation = to_regclass(?)) AS tient_la_table
              FROM pg_stat_activity a
             WHERE a.datname = current_database() AND a.pid <> pg_backend_pid()
               AND a.xact_start < now() - interval '5 seconds'
             ORDER BY a.xact_start
             LIMIT 10
        SQL, [$table]);
        foreach ($lignes as $l) {
            echo "  [{$nom}] transaction ouverte depuis {$l->age} s : {$l->genre}, {$l->etat}, {$l->ordre}, verrou sur {$table} : " . ($l->tient_la_table ? 'oui' : 'non') . PHP_EOL;
        }
    }

    public function down(): void
    {
        DB::statement("SET lock_timeout = '30s'");
        try {
            foreach (self::FONCTIONS as $fonction) {
                DB::statement('DROP FUNCTION IF EXISTS ' . $fonction);
            }
            foreach (array_keys(self::INDEX) as $nom) {
                DB::statement('DROP INDEX' . self::concurremment() . ' IF EXISTS ' . $nom);
            }
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }
};
