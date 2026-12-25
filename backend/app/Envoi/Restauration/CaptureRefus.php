<?php

namespace App\Envoi\Restauration;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use RuntimeException;
use Throwable;

/**
 * Note au journal hors base chaque refus lu par la porte d'envoi, au moment où il est écrit, QUELLE QUE SOIT la voie : écoute de toutes les
 * requêtes. La ligne notée est RELUE en base après l'écriture (`INSERT … SELECT`, valeurs par défaut et changement de statut compris).
 * Une écriture que l'écoute ne sait pas relire est notée « inconnue » : elle devient un trou au rattrapage, jamais un silence.
 * Garde : `CaptureRefusSourcesTest` compare SUIVIES et NON_SUIVIES à ce que la porte lit vraiment.
 */
final class CaptureRefus
{
    /**
     * table => cles : colonnes de l'insertion qui retrouvent la ligne écrite (vide : les valeurs insérées suffisent) ; si : colonne qui fait le
     * refus à l'insertion ; change : colonne dont la modification compte ; photo : colonnes gardées.
     * Les liens aussi : sans eux, un clic fait APRÈS la restauration sur un message parti avant elle serait refusé.
     *
     * @var array<string, array{cles?: list<string>, si?: string, change?: string, photo?: list<string>}>
     */
    public const SUIVIES = [
        'opt_out' => [],
        'email_suppressions' => [],
        'envoi_oppositions' => [],
        'envoi_oppositions_registre' => [],
        'envoi_oppositions_linkedin' => [],
        'envoi_liens_desinscription' => [],
        'envoi_inscriptions_evenements' => [],
        'entreprises_ne_pas_demarcher' => ['cles' => ['workspace_id', 'siren', 'siret', 'origine'], 'photo' => ['id', 'workspace_id', 'siren', 'siret', 'fin_le', 'empreinte', 'recu_le', 'origine']],
        'rgpd_requests' => ['cles' => ['workspace_id', 'type', 'subject_email'], 'change' => 'status', 'photo' => ['id', 'workspace_id', 'type', 'status', 'subject_email', 'requested_at', 'metadata']],
        'personnes' => ['cles' => ['workspace_id', 'email_hash'], 'si' => 'opposition_at', 'change' => 'opposition_at', 'photo' => ['id', 'workspace_id', 'email_hash', 'opposition_at', 'opposition_motif']],
        'envoi_inscriptions' => ['change' => 'statut', 'photo' => ['id', 'workspace_id', 'statut', 'motif_arret', 'arretee_le']],
    ];

    /**
     * Lu avant un départ, mais écrit par trop de voies (imports, corrections en masse) pour être suivi sûrement : TROU DÉCLARÉ à chaque
     * rattrapage, levé seulement quand l'opérateur atteste l'avoir revu (`--reste-verifie`).
     */
    public const NON_SUIVIES = [
        'contacts' => 'fiches retirées ou corrigées',
        'companies' => 'entreprises fermées, non diffusibles ou devenues clientes',
        'contacts_provenances_tiers' => 'fiches apportées par un tiers sans information suffisante',
        'company_tag' => 'étiquettes de presse ou de segment',
        'tags' => 'étiquettes de presse ou de segment',
        'activities' => 'rendez-vous pris',
        'envoi_domaines' => 'domaines mis en pause ou en liste noire',
        'envoi_controles_listes' => 'domaines mis en pause ou en liste noire',
        'envoi_verdicts_adresse' => 'adresses jugées invalides',
        'envoi_reglages' => 'réglages abaissés',
        'fonctions_espace' => 'segments fermés',
        'envoi_pauses' => 'freins et pauses',
    ];

    /** @var array<int, array{sql: string, table: string, ids: list<int|string>}> modification en cours, par connexion */
    private array $enCours = [];

    /** @param  \Closure(): JournalHorsBase  $journal */
    public function __construct(private readonly \Closure $journal) {}

    /**
     * Avant une modification : quelles lignes va-t-elle toucher ? (après, son propre filtre peut ne plus les trouver)
     *
     * @param  array<mixed>  $valeurs
     */
    public function avant(string $sql, array $valeurs, Connection $c): void
    {
        unset($this->enCours[spl_object_id($c)]);
        if (JournalHorsBase::estMuet() || stripos($sql, 'update') === false || preg_match('/\bupdate\s+(?:only\s+)?(?:public\.)?"?(\w+)"?\s.*?\bset\s(.*)$/is', $sql, $m) !== 1) {
            return;
        }
        $colonne = self::SUIVIES[$m[1]]['change'] ?? null;
        $coupe = strripos($m[2], ' where ');
        $affectations = $coupe === false ? $m[2] : substr($m[2], 0, $coupe);
        if ($colonne === null || preg_match('/(^|[\s,(])"?' . $colonne . '"?\s*=/i', $affectations) !== 1) {
            return;
        }
        $table = $m[1];
        $this->sansBloquer($table, function () use ($sql, $valeurs, $c, $table, $affectations, $m, $coupe): void {
            // Seule forme relue : une table, sans alias ni jointure. Les arrêts d'inscriptions en masse (clôture) relèvent de la campagne, remise en pause.
            if ($coupe === false || preg_match('/^update "?\w+"? set /i', $sql) !== 1 || preg_match('/\sfrom\s/i', $affectations) === 1) {
                $table === 'envoi_inscriptions' || ($this->journal)()->noter('inconnue', ['table' => $table]);

                return;
            }
            $liees = array_slice(array_values($valeurs), substr_count($affectations, '?'));
            $ids = array_map(static fn (\stdClass $l): int|string => $l->id, $this->lire($c, "select id from {$table}" . substr($m[2], $coupe), $liees));
            $this->enCours[spl_object_id($c)] = ['sql' => $sql, 'table' => $table, 'ids' => $ids];
        });
    }

    /** Après toute requête. Ne lève jamais : un refus n'est jamais bloqué. */
    public function apres(QueryExecuted $q): void
    {
        if (JournalHorsBase::estMuet()) {
            return;
        }
        $modif = $this->enCours[spl_object_id($q->connection)] ?? null;
        if ($modif !== null && $modif['sql'] === $q->sql) {
            unset($this->enCours[spl_object_id($q->connection)]);
            $this->sansBloquer($modif['table'], function () use ($modif, $q): void {
                foreach (array_chunk($modif['ids'], 500) as $ids) {
                    $this->noterLues($q->connection, $modif['table'], 'id in (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
                }
            });

            return;
        }
        if (preg_match('/^insert into "?(\w+)"?/i', $q->sql, $m) !== 1 || ! isset(self::SUIVIES[$m[1]])) {
            return;
        }
        $table = $m[1];
        $this->sansBloquer($table, function () use ($q, $table): void {
            $regle = self::SUIVIES[$table];
            if ($table === 'envoi_inscriptions') {
                return; // une inscription neuve n'est pas un refus
            }
            foreach (self::lignes($q->sql, $q->bindings) as $ligne) {
                if (isset($regle['si']) && ($ligne[$regle['si']] ?? null) === null) {
                    continue;
                }
                if (! isset($regle['cles'])) {
                    ($this->journal)()->noter('ligne', ['table' => $table, 'ligne' => $ligne]);

                    continue;
                }
                $filtre = implode(' and ', array_map(static fn (string $c): string => "{$c} is not distinct from ?", $regle['cles']));
                $this->noterLues($q->connection, $table, "{$filtre} order by " . ($table === 'entreprises_ne_pas_demarcher' ? 'recu_le desc, ' : '') . 'id desc limit 1', array_map(static fn (string $c): mixed => $ligne[$c] ?? null, $regle['cles']), true);
            }
        });
    }

    /** @param  list<mixed>  $valeurs */
    private function noterLues(Connection $c, string $table, string $filtre, array $valeurs, bool $exiger = false): void
    {
        $lues = $this->lire($c, 'select ' . implode(', ', self::SUIVIES[$table]['photo'] ?? ['*']) . " from {$table} where {$filtre}", $valeurs);
        if ($lues === [] && $exiger) {
            throw new RuntimeException('Ligne écrite introuvable.');
        }
        foreach ($lues as $l) {
            ($this->journal)()->noter('ligne', ['table' => $table, 'ligne' => (array) $l]);
        }
    }

    /**
     * Dans un point de sauvegarde si une transaction est ouverte : un échec de relecture ne casse pas l'écriture du refus.
     *
     * @param  list<mixed>  $valeurs
     * @return list<\stdClass>
     */
    private function lire(Connection $c, string $sql, array $valeurs): array
    {
        $lire = static fn (): array => array_values($c->select($sql, $valeurs, false));

        return $c->transactionLevel() > 0 ? $c->transaction($lire) : $lire();
    }

    /**
     * Lignes d'une insertion : `values (?, …), (…)` ou `select ?, ?::date, …`. Toute autre forme lève.
     *
     * @param  array<mixed>  $valeurs
     * @return list<array<string, mixed>>
     */
    private static function lignes(string $sql, array $valeurs): array
    {
        if (preg_match('/^insert into "?\w+"? \(([^)]*)\)\s+(values|select)\s+/i', $sql, $tete) !== 1) {
            throw new RuntimeException('Insertion non reconnue.');
        }
        $colonnes = array_map(static fn (string $c): string => trim($c, ' "'), explode(',', $tete[1]));
        $n = count($colonnes);
        $reste = substr($sql, strlen($tete[0]));
        $valeurs = array_map(static fn (mixed $v): mixed => $v instanceof \DateTimeInterface ? $v->format('Y-m-d\TH:i:s.uP') : $v, array_values($valeurs));
        if (strtolower($tete[2]) === 'select') {
            if (preg_match('/^\?(::\w+)?(\s*,\s*\?(::\w+)?){' . ($n - 1) . '}\s+(where|from)\b/i', $reste) !== 1) {
                throw new RuntimeException('Insertion non reconnue.');
            }

            return [array_combine($colonnes, array_slice($valeurs, 0, $n))];
        }
        $suite = substr($reste, strspn($reste, '(?), '));
        if (preg_match('/^(on conflict|returning|$)/i', $suite) !== 1 || substr_count($reste, '?') !== count($valeurs) || count($valeurs) % $n !== 0) {
            throw new RuntimeException('Insertion non reconnue.');
        }

        return array_map(static fn (array $l): array => array_combine($colonnes, $l), array_chunk($valeurs, $n));
    }

    private function sansBloquer(string $table, \Closure $f): void
    {
        try {
            $f();
        } catch (Throwable $e) {
            ($this->journal)()->marquerIncomplet($table, $e);
        }
    }
}
