<?php

namespace App\Console\Commands;

use App\Support\CodeErreurSql;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Voir, et au besoin arrêter, UNE instruction UPDATE restée ouverte des heures. Mode d'emploi : `docs/recettes/ENTRETIEN-BASE.md`.
 *
 * La sortie va dans un journal PUBLIC : le texte des requêtes ne quitte jamais la base (le premier mot et la forme y sont calculés),
 * et ni adresse, ni rôle, ni paramètre n'est lu. Une session est désignée par son pid ET ses heures de début : un pid réutilisé, ou
 * une autre instruction de la même session, n'est jamais touché.
 */
class BaseOperationLongue extends Command
{
    /** En dessous, une instruction longue peut être un travail normal. Non négociable. */
    public const PLANCHER_MINUTES = 120;

    /** Rattachement des médias aux entreprises (`MediaLinkToCompanies`) : par SIREN ou ancienne forme par nom, puis forme par lots. */
    public const FORME_RATTACHEMENT = '^\s*(UPDATE\s+media\s+m\s+SET\s+company_id\s*=|WITH\s+lot\s+AS\s+MATERIALIZED\s*\(\s*SELECT\s+m1\.id,\s*m1\.siren,\s*normalize_name)';

    private const ATTENTE_ANNULATION = 30;

    private const ATTENTE_FERMETURE = 10;

    private const MOTS = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'MERGE', 'WITH', 'COPY', 'CREATE', 'ALTER', 'DROP', 'REINDEX', 'VACUUM', 'AUTOVACUUM',
        'ANALYZE', 'REFRESH', 'CLUSTER', 'LOCK', 'TRUNCATE', 'BEGIN', 'START', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE', 'SET', 'SHOW', 'FETCH', 'DECLARE', 'CALL', 'DO'];

    protected $signature = 'base:operation-longue {action=voir : voir (n\'écrit rien) ou arreter}
        {--minutes=360 : Âge minimal de la transaction, en minutes (120 au moins pour arreter)}
        {--confirmer= : Écrire OUI pour autoriser arreter}';

    protected $description = 'Liste les transactions ouvertes depuis longtemps ; arrête, sur confirmation, une UPDATE et une seule.';

    public function handle(): int
    {
        $action = $this->argument('action');
        $minutes = (string) $this->option('minutes');
        $refus = match (true) {
            ! in_array($action, ['voir', 'arreter'], true) => 'action inconnue, choisir voir ou arreter',
            preg_match('/^[1-9][0-9]{0,5}$/', $minutes) !== 1 => 'les minutes sont un entier positif',
            $action === 'arreter' && $this->option('confirmer') !== 'OUI' => 'arreter demande --confirmer=OUI',
            $action === 'arreter' && (int) $minutes < self::PLANCHER_MINUTES => 'arreter demande au moins ' . self::PLANCHER_MINUTES . ' minutes',
            default => null,
        };
        if ($refus !== null) {
            return $this->refuser($refus);
        }

        try {
            // Sans ce droit, les autres sessions paraissent vides : « aucune » serait faux.
            if (! (bool) $this->base()->scalar("SELECT pg_has_role(current_user, 'pg_read_all_stats', 'USAGE')")) {
                return $this->refuser('ce rôle ne voit pas les autres sessions de la base');
            }

            return $action === 'voir' ? $this->voir((int) $minutes) : $this->arreter((int) $minutes);
        } catch (Throwable $e) {
            // Jamais le message : il peut citer l'hôte ou une requête.
            $code = CodeErreurSql::de($e) ?? 'inconnu';
            $this->error("ÉCHEC : erreur de la base, code {$code}. Relancer voir pour connaître l'état.");
            Log::error('base:operation-longue : échec.', ['action' => $action, 'code' => $code, 'exception' => $e::class]);

            return self::FAILURE;
        }
    }

    private function voir(int $minutes): int
    {
        $lignes = $this->lire($minutes);
        $this->line("Transactions ouvertes depuis plus de {$minutes} min : " . count($lignes));
        foreach ($lignes as $i => $l) {
            $this->line('n°' . ($i + 1) . ' : ' . $this->decrire($l));
        }
        Log::info('base:operation-longue : lecture.', ['minutes' => $minutes, 'transactions' => array_map($this->decrire(...), $lignes)]);

        return self::SUCCESS;
    }

    private function arreter(int $minutes): int
    {
        $cibles = array_values(array_filter($this->lire($minutes), static fn (\stdClass $l): bool => $l->genre === 'client backend' && $l->etat === 'active' && $l->mot === 'UPDATE'));
        if (count($cibles) !== 1) {
            return $this->refuser('il faut exactement une UPDATE active de plus de ' . $minutes . ' min, il y en a ' . count($cibles));
        }
        $cible = $cibles[0];
        $this->line('Cible : ' . $this->decrire($cible));

        $this->signaler('pg_cancel_backend', $cible);
        $this->line('Annulation demandée.');
        $fermee = false;
        if (! $this->attendreLaFin($cible, self::ATTENTE_ANNULATION) && $this->signaler('pg_terminate_backend', $cible)) {
            $fermee = true;
            $this->line('Fermeture de la session demandée.');
            $this->attendreLaFin($cible, self::ATTENTE_FERMETURE);
        }

        $resultat = $this->ouverte($cible) ? 'toujours là' : 'arrêtée';
        Log::warning("base:operation-longue : {$resultat}.", ['minutes' => $minutes, 'cible' => $this->decrire($cible), 'session_fermee' => $fermee]);
        $this->line("Résultat : {$resultat}");

        return $resultat === 'arrêtée' ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Les transactions de CETTE base plus vieilles que `$minutes`, sauf la nôtre. `READ ONLY` : la base refuserait toute écriture.
     *
     * @return list<\stdClass>
     */
    private function lire(int $minutes): array
    {
        return $this->base()->transaction(function (Connection $base) use ($minutes): array {
            $base->statement('SET TRANSACTION READ ONLY');

            return array_values($base->select(<<<'SQL'
                SELECT a.pid, a.backend_start::text AS debut_session, a.xact_start::text AS debut_transaction, a.query_start::text AS debut_instruction,
                       floor(extract(epoch FROM clock_timestamp() - a.xact_start) / 60)::int AS age,
                       a.backend_type AS genre, a.state AS etat,
                       upper(substring(a.query FROM '^\s*([A-Za-z]+)')) AS mot,
                       a.query ~* ?::text AS rattachement,
                       (SELECT string_agg(DISTINCT c.relname, ', ' ORDER BY c.relname)
                          FROM pg_locks l
                          JOIN pg_class c ON c.oid = l.relation AND c.relkind IN ('r', 'p')
                         WHERE l.pid = a.pid AND l.granted
                           AND l.database = (SELECT d.oid FROM pg_database d WHERE d.datname = current_database())
                           AND l.mode NOT IN ('AccessShareLock', 'RowShareLock')) AS tables
                  FROM pg_stat_activity a
                 WHERE a.datname = current_database()
                   AND a.pid <> pg_backend_pid()
                   AND a.xact_start < clock_timestamp() - make_interval(mins => ?::int)
                 ORDER BY a.xact_start, a.pid
                SQL, [self::FORME_RATTACHEMENT, $minutes]));
        });
    }

    /**
     * Le signal part dans la requête qui revérifie la session : même pid, mêmes heures de début, toujours active.
     *
     * @param  'pg_cancel_backend'|'pg_terminate_backend'  $fonction
     */
    private function signaler(string $fonction, \stdClass $cible): bool
    {
        return (bool) $this->base()->scalar(
            "SELECT {$fonction}(a.pid) FROM pg_stat_activity a
              WHERE a.pid = ? AND a.backend_start = ?::timestamptz AND a.xact_start = ?::timestamptz AND a.query_start = ?::timestamptz
                AND a.datname = current_database() AND a.backend_type = 'client backend' AND a.state = 'active' AND a.pid <> pg_backend_pid()",
            [$cible->pid, $cible->debut_session, $cible->debut_transaction, $cible->debut_instruction],
        );
    }

    /** La transaction visée est-elle encore ouverte ? Une transaction déjà annulée par la base ne tient plus rien. */
    private function ouverte(\stdClass $cible): bool
    {
        return (bool) $this->base()->scalar(
            "SELECT EXISTS (SELECT 1 FROM pg_stat_activity a WHERE a.pid = ? AND a.backend_start = ?::timestamptz AND a.xact_start = ?::timestamptz
                AND a.state IS DISTINCT FROM 'idle in transaction (aborted)')",
            [$cible->pid, $cible->debut_session, $cible->debut_transaction],
        );
    }

    private function attendreLaFin(\stdClass $cible, int $secondes): bool
    {
        for ($fin = microtime(true) + $secondes; $this->ouverte($cible); usleep(500_000)) {
            if (microtime(true) >= $fin) {
                return false;
            }
        }

        return true;
    }

    /** Une ligne sans texte de requête : mots pris dans des listes fermées, noms de tables simples. */
    private function decrire(\stdClass $l): string
    {
        $simple = static fn (?string $v, string $motif, string $sinon): string => $v !== null && preg_match($motif, $v) === 1 ? $v : $sinon;

        return "âge {$l->age} min ; processus " . $simple($l->genre, '/^[a-z ]+$/', 'autre')
            . ' ; état ' . $simple($l->etat, '/^[a-z ()]+$/', 'inconnu')
            . ' ; instruction ' . (in_array($l->mot, self::MOTS, true) ? $l->mot : 'AUTRE')
            . ' ; tables verrouillées en écriture : ' . $simple($l->tables ?? 'aucune', '/^[a-z0-9_, ]+$/', 'autre')
            . ' ; rattachement des médias aux entreprises : ' . ($l->rattachement ? 'oui' : 'non');
    }

    private function refuser(string $raison): int
    {
        $this->error("REFUS : {$raison}.");
        Log::warning('base:operation-longue : refus.', ['raison' => $raison]);

        return self::FAILURE;
    }

    private function base(): Connection
    {
        return DB::connection('pgsql_owner');
    }
}
