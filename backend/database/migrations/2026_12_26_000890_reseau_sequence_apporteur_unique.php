<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Réseau R1-A — AJOUT SEUL, INERTE (aucun code n'écrit encore ces colonnes) :
 * - index UNIQUE PARTIEL (workspace_id, sequence_id, reseau_apporteur_id) : un apporteur au plus une fois par séquence, tous statuts ;
 * - `envoi_sequences.reseau_validation_id` nullable, une séquence au plus par validation, clé étrangère COMPOSITE
 *   (workspace_id, reseau_validation_id) : la validation d'un autre espace est refusée ;
 * - `reseau_campagnes_validations.objet` nullable (la table reste en ajout seul).
 *
 * Même schéma que 2026_12_12_000110. Contrôle des doublons HORS RLS avant chaque index : s'il y en a, la migration S'ARRÊTE avec un
 * message sans donnée, elle ne corrige RIEN et ne supprime RIEN. Hors transaction : CREATE UNIQUE INDEX CONCURRENTLY ; dans une
 * transaction (tests) : index simple. Verrou court (lock_timeout 5 s). Un index de CE nom laissé INVALIDE est retiré puis recréé,
 * lui seul. `down()` inerte ; `up()` rejouable. Droits et sécurité par lignes inchangés.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INSCRIPTION = 'envoi_inscriptions_reseau_apporteur_unique';

    private const SEQUENCE = 'envoi_sequences_reseau_validation_unique';

    private const VALIDATION = 'reseau_campagnes_validations_espace_id_unique';

    private const CLE = 'envoi_sequences_reseau_validation_fk';

    public function up(): void
    {
        $horsTransaction = DB::transactionLevel() === 0;
        // Avant toute écriture : un doublon d'inscription arrête tout.
        $this->refuserDoublons($horsTransaction, 'envoi_inscriptions', 'workspace_id, sequence_id, reseau_apporteur_id', 'reseau_apporteur_id');

        $this->avecVerrouCourt($horsTransaction, function () use ($horsTransaction) {
            DB::statement('ALTER TABLE reseau_campagnes_validations ADD COLUMN IF NOT EXISTS objet TEXT NULL');
            DB::statement('ALTER TABLE envoi_sequences ADD COLUMN IF NOT EXISTS reseau_validation_id UUID NULL');

            $this->indexUnique($horsTransaction, self::VALIDATION, 'reseau_campagnes_validations', 'workspace_id, id', null);
            $this->indexUnique($horsTransaction, self::SEQUENCE, 'envoi_sequences', 'workspace_id, reseau_validation_id', 'reseau_validation_id');
            $this->cleEtrangere();
            $this->indexUnique($horsTransaction, self::INSCRIPTION, 'envoi_inscriptions', 'workspace_id, sequence_id, reseau_apporteur_id', 'reseau_apporteur_id');
        });
    }

    /** Retour arrière INERTE : colonnes, index et clé sont conservés. */
    public function down(): void {}

    /** NOT VALID puis VALIDATE ; chaque instruction est sa propre transaction hors transaction. */
    private function cleEtrangere(): void
    {
        $existe = DB::selectOne("SELECT 1 AS e FROM pg_constraint WHERE conname = ? AND conrelid = 'public.envoi_sequences'::regclass", [self::CLE]);
        if ($existe === null) {
            DB::statement('ALTER TABLE envoi_sequences ADD CONSTRAINT ' . self::CLE
                . ' FOREIGN KEY (workspace_id, reseau_validation_id) REFERENCES reseau_campagnes_validations (workspace_id, id) NOT VALID');
        }
        DB::statement('ALTER TABLE envoi_sequences VALIDATE CONSTRAINT ' . self::CLE);
    }

    /** @param  string|null  $partiel  colonne non nulle de l'index partiel ; null = index total (la clé primaire exclut tout doublon) */
    private function indexUnique(bool $horsTransaction, string $index, string $table, string $colonnes, ?string $partiel): void
    {
        if ($partiel !== null) {
            $this->refuserDoublons($horsTransaction, $table, $colonnes, $partiel);
        }
        $this->supprimerSiInvalide($horsTransaction, $index);
        $concurrent = $horsTransaction ? 'CONCURRENTLY ' : '';
        $ou = $partiel === null ? '' : " WHERE {$partiel} IS NOT NULL";
        try {
            DB::unprepared("CREATE UNIQUE INDEX {$concurrent}IF NOT EXISTS {$index} ON {$table} ({$colonnes}){$ou}");
        } catch (QueryException $e) {
            if ($e->getCode() !== '23505' || $partiel === null) {
                throw $e;
            }
            // Un doublon écrit entre le contrôle et la création : ne JAMAIS laisser un index invalide.
            $this->supprimerSiInvalide($horsTransaction, $index);
            throw new RuntimeException($this->message($table, max(1, $this->nombreDoublons($horsTransaction, $table, $colonnes, $partiel))), 0, $e);
        }
    }

    private function refuserDoublons(bool $horsTransaction, string $table, string $colonnes, string $partiel): void
    {
        $n = $this->nombreDoublons($horsTransaction, $table, $colonnes, $partiel);
        if ($n > 0) {
            throw new RuntimeException($this->message($table, $n));
        }
    }

    private function message(string $table, int $n): string
    {
        return "{$table} : {$n} groupe(s) en double empêchent l'index unique ; la migration s'arrête, rien n'est modifié. À traiter à la main avant de relancer.";
    }

    /** lock_timeout 5 s : dans une transaction, borné à elle (LOCAL) ; hors transaction, remis à sa valeur après coup. */
    private function avecVerrouCourt(bool $horsTransaction, Closure $f): void
    {
        if (! $horsTransaction) {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            $f();

            return;
        }
        DB::statement("SET lock_timeout = '5s'");
        try {
            $f();
        } finally {
            DB::statement('RESET lock_timeout');
        }
    }

    private function nombreDoublons(bool $horsTransaction, string $table, string $colonnes, string $partiel): int
    {
        // Colonne pas encore ajoutée : aucun doublon possible.
        if (DB::selectOne('SELECT 1 AS e FROM information_schema.columns WHERE table_schema = \'public\' AND table_name = ? AND column_name = ?', [$table, $partiel]) === null) {
            return 0;
        }
        $sql = "SELECT count(*) AS n FROM (SELECT 1 FROM {$table} WHERE {$partiel} IS NOT NULL GROUP BY {$colonnes} HAVING count(*) > 1) d";
        if ($horsTransaction) {
            return (int) DB::transaction(function () use ($sql) {
                DB::statement('SET LOCAL row_security = off');

                return DB::selectOne($sql)->n;
            });
        }
        $avant = (string) DB::selectOne("SELECT current_setting('row_security') AS v")->v;
        DB::statement("SELECT set_config('row_security', 'off', true)");
        try {
            return (int) DB::selectOne($sql)->n;
        } finally {
            DB::statement("SELECT set_config('row_security', ?, true)", [$avant]);
        }
    }

    private function supprimerSiInvalide(bool $horsTransaction, string $index): void
    {
        $invalide = DB::selectOne(
            'SELECT 1 AS e FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE c.relname = ? AND n.nspname = \'public\' AND NOT i.indisvalid',
            [$index],
        );
        if ($invalide === null) {
            return;
        }
        DB::unprepared('DROP INDEX ' . ($horsTransaction ? 'CONCURRENTLY ' : '') . 'IF EXISTS public.' . $index);
    }
};
