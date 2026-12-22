<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/* CRM v2 · L8-02 — `audit_logs` en ajout seul (mère, partitions existantes et futures). Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

function alLigne(): int
{
    return (int) DB::table('audit_logs')->insertGetId([
        'event_type' => 'al.test', 'path' => '/al', 'ip' => '203.0.113.77', 'current_hash' => 'x',
        'prev_hash' => str_repeat('0', 64), 'created_at' => now(),
    ]);
}

function alRefuse(Closure $f): bool
{
    try {
        DB::transaction($f);
    } catch (QueryException) {
        return true;
    }

    return false;
}

function alPartitionDe(int $id): string
{
    return (string) DB::selectOne('SELECT tableoid::regclass::text AS p FROM audit_logs WHERE id = ?', [$id])->p;
}

test('DELETE et TRUNCATE sont refusés sur la mère', function () {
    $id = alLigne();
    expect(alRefuse(fn () => DB::statement('DELETE FROM audit_logs WHERE id = ?', [$id])))->toBeTrue()
        ->and(alRefuse(fn () => DB::statement('TRUNCATE audit_logs')))->toBeTrue()
        ->and(DB::table('audit_logs')->where('id', $id)->count())->toBe(1);
});

test('UPDATE d une colonne du maillon est refusé sur la mère', function () {
    $id = alLigne();
    foreach (["path = '/x'", "event_type = 'x'", "current_hash = 'y'", "prev_hash = 'y'", 'status_code = 500', "created_at = created_at + interval '1 second'"] as $set) {
        expect(alRefuse(fn () => DB::statement("UPDATE audit_logs SET {$set} WHERE id = ?", [$id])))->toBeTrue($set);
    }
    expect(DB::table('audit_logs')->where('id', $id)->value('path'))->toBe('/al');
});

test('UPDATE et DELETE sont refusés directement sur une partition existante', function () {
    $partition = alPartitionDe($id = alLigne());
    expect(alRefuse(fn () => DB::statement("UPDATE {$partition} SET path = '/x' WHERE id = ?", [$id])))->toBeTrue()
        ->and(alRefuse(fn () => DB::statement("DELETE FROM {$partition} WHERE id = ?", [$id])))->toBeTrue();
});

test('TRUNCATE est refusé directement sur une partition existante', function () {
    $partition = alPartitionDe($id = alLigne());
    expect(alRefuse(fn () => DB::statement("TRUNCATE {$partition}")))->toBeTrue()
        ->and(DB::table('audit_logs')->where('id', $id)->count())->toBe(1);
});

test('TRUNCATE est refusé sur une partition créée APRÈS la migration, une fois db:partman-maintenir passé', function () {
    DB::statement("CREATE TABLE audit_logs_zz_trunc PARTITION OF audit_logs FOR VALUES FROM ('2041-01-01') TO ('2041-02-01')");
    $id = (int) DB::table('audit_logs')->insertGetId([
        'event_type' => 'al.trunc', 'current_hash' => 'x', 'prev_hash' => str_repeat('0', 64), 'created_at' => '2041-01-15 10:00:00+00',
    ]);
    expect(Artisan::call('db:partman-maintenir'))->toBe(0)
        ->and(alRefuse(fn () => DB::statement('TRUNCATE audit_logs_zz_trunc')))->toBeTrue()
        ->and(DB::table('audit_logs')->where('id', $id)->count())->toBe(1);
});

test('une partition créée APRÈS la migration hérite de la garde (création + db:partman-maintenir)', function () {
    DB::statement("CREATE TABLE audit_logs_zz_apres PARTITION OF audit_logs FOR VALUES FROM ('2040-01-01') TO ('2040-02-01')");
    $id = (int) DB::table('audit_logs')->insertGetId([
        'event_type' => 'al.futur', 'current_hash' => 'x', 'prev_hash' => str_repeat('0', 64), 'created_at' => '2040-01-15 10:00:00+00',
    ]);
    expect(alPartitionDe($id))->toBe('audit_logs_zz_apres')
        ->and(alRefuse(fn () => DB::statement("UPDATE audit_logs_zz_apres SET path = '/x' WHERE id = ?", [$id])))->toBeTrue()
        ->and(alRefuse(fn () => DB::statement('DELETE FROM audit_logs_zz_apres WHERE id = ?', [$id])))->toBeTrue();

    expect(Artisan::call('db:partman-maintenir'))->toBe(0);
    $sansGarde = DB::select(<<<'SQL'
        SELECT c.relname FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid
        WHERE i.inhparent = 'public.audit_logs'::regclass
          AND (NOT EXISTS (SELECT 1 FROM pg_trigger t WHERE t.tgrelid = c.oid AND t.tgname = 'audit_logs_ajout_seul' AND NOT t.tgisinternal)
           OR NOT EXISTS (SELECT 1 FROM pg_trigger t WHERE t.tgrelid = c.oid AND t.tgname = 'audit_logs_pas_de_truncate' AND NOT t.tgisinternal))
    SQL);
    expect($sansGarde)->toBe([]);
});

test('les deux exceptions : ip seul (RGPD) et user_id vers NULL sont acceptés, le reste non', function () {
    $user = (string) Str::uuid();
    DB::table('users')->insert(['id' => $user, 'name' => 'Al', 'email' => 'al-' . substr($user, 0, 8) . '@example.invalid', 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    $id = alLigne();
    expect(DB::update("UPDATE audit_logs SET ip = '203.0.113.0' WHERE id = ?", [$id]))->toBe(1)
        ->and(alRefuse(fn () => DB::statement('UPDATE audit_logs SET user_id = ? WHERE id = ?', [$user, $id])))->toBeTrue()
        ->and(alRefuse(fn () => DB::statement("UPDATE audit_logs SET ip = '203.0.113.1', path = '/x' WHERE id = ?", [$id])))->toBeTrue();
    // ON DELETE SET NULL de la clé étrangère : la suppression du compte reste possible.
    $id2 = (int) DB::table('audit_logs')->insertGetId(['event_type' => 'al.u', 'user_id' => $user, 'current_hash' => 'x', 'prev_hash' => str_repeat('0', 64), 'created_at' => now()]);
    expect(DB::delete('DELETE FROM users WHERE id = ?', [$user]))->toBe(1)
        ->and(DB::table('audit_logs')->where('id', $id2)->value('user_id'))->toBeNull();
});

test('la rétention pg_partman d audit_logs détache sans supprimer (valeurs réelles lues)', function () {
    $schema = (string) DB::selectOne("SELECT n.nspname AS s FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relname = 'part_config' AND n.nspname IN ('partman','public') ORDER BY (n.nspname = 'partman') DESC LIMIT 1")->s;
    $conf = DB::selectOne("SELECT retention, retention_keep_table, retention_keep_index FROM {$schema}.part_config WHERE parent_table = 'public.audit_logs'");
    fwrite(STDERR, sprintf("\n[L8-02] part_config audit_logs : retention=%s retention_keep_table=%s retention_keep_index=%s\n", var_export($conf->retention, true), var_export($conf->retention_keep_table, true), var_export($conf->retention_keep_index, true)));
    expect($conf->retention)->toBe('24 months')
        ->and((bool) $conf->retention_keep_table)->toBeTrue();
});

test('up() est rejouable et pose exactement deux déclencheurs sur la mère', function () {
    $m = require database_path('migrations/2026_12_22_000710_audit_logs_ajout_seul.php');
    $m->up();
    $m->up();
    expect((int) DB::selectOne("SELECT count(*) AS n FROM pg_trigger WHERE tgrelid = 'audit_logs'::regclass AND tgname LIKE 'audit_logs_%' AND NOT tgisinternal")->n)->toBe(2);
});
