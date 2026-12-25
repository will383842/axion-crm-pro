<?php

use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/* EM-14 : table `envoi_dkim_publiques`. Vraie connexion applicative `axion_app` pour la RLS et les droits (le propriétaire est SUPERUSER). */
uses(TestCase::class, RefreshDatabase::class)->group('envoi');

function dkpEchec(Closure $f): ?string
{
    try {
        DB::transaction($f);

        return null;
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }
}

function dkpPublique(): string
{
    return 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA' . str_repeat('A', 342) . 'IDAQAB';
}

function dkpLigne(string $ws, array $extra = []): array
{
    return $extra + ['workspace_id' => $ws, 'domaine' => 'schema.example.test', 'role' => 'principal', 'selecteur' => 'axion',
        'commande_id' => (string) Str::uuid(), 'demande_par' => (string) Str::uuid()];
}

beforeEach(function () {
    $this->ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'dkp-' . Str::random(8), 'name' => 'Espace', 'settings' => []])->id;
});

test('le CHECK n’admet qu’une clé publique RSA 2048, jamais une clé privée', function () {
    $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    openssl_pkey_export($k, $pem);
    $vraie = preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($k)['key']);
    foreach ([$pem, preg_replace('/-----[^-]+-----|\s/', '', $pem), $vraie . "\n", substr($vraie, 0, -4), ''] as $mauvaise) {
        expect(dkpEchec(fn () => DB::table('envoi_dkim_publiques')->insert(dkpLigne($this->ws, ['publique' => $mauvaise, 'recue_le' => now()]))))->toBe('23514');
    }
    expect(dkpEchec(fn () => DB::table('envoi_dkim_publiques')->insert(dkpLigne($this->ws, ['publique' => $vraie, 'recue_le' => now()]))))->toBeNull()
        ->and(dkpEchec(fn () => DB::table('envoi_dkim_publiques')->insert(dkpLigne($this->ws, ['publique' => $vraie]))))->toBe('23514');
});

test('complétée une seule fois ; ni réécrite, ni effacée ; une clé par place et par sélecteur', function () {
    DB::table('envoi_dkim_publiques')->insert(dkpLigne($this->ws));
    $t = fn () => DB::table('envoi_dkim_publiques')->where('workspace_id', $this->ws);
    expect(dkpEchec(fn () => $t()->update(['selecteur' => 'autre'])))->toBe('P0001')
        ->and(dkpEchec(fn () => $t()->update(['selecteur' => 'autre', 'publique' => dkpPublique(), 'recue_le' => now()])))->toBe('P0001')
        ->and(dkpEchec(fn () => $t()->update(['publique' => dkpPublique(), 'recue_le' => now()])))->toBeNull()
        ->and(dkpEchec(fn () => $t()->update(['recue_le' => now()->addDay()])))->toBe('P0001')
        ->and(dkpEchec(fn () => $t()->update(['publique' => null, 'recue_le' => null])))->toBe('P0001')
        ->and(dkpEchec(fn () => $t()->delete()))->toBe('P0001')
        ->and(dkpEchec(fn () => DB::statement('TRUNCATE envoi_dkim_publiques')))->toBe('P0001');
    $cle = ['publique' => dkpPublique(), 'recue_le' => now()];
    expect(dkpEchec(fn () => DB::table('envoi_dkim_publiques')->insert(dkpLigne($this->ws, ['selecteur' => 'b'] + $cle))))->toBe('23505')
        ->and(dkpEchec(fn () => DB::table('envoi_dkim_publiques')->insert(dkpLigne($this->ws, ['role' => 'secours'] + $cle))))->toBe('23505')
        ->and(dkpEchec(fn () => DB::table('envoi_dkim_publiques')->insert(dkpLigne($this->ws, ['role' => 'secours', 'selecteur' => 'b'] + $cle))))->toBeNull();
});

test('RLS et droits sous le rôle applicatif', function () {
    $app = DB::connection('pgsql_app');
    $ws = (string) Str::uuid();
    $autre = (string) Str::uuid();
    $proprietaire = DB::connection('pgsql_owner');
    foreach ([$ws, $autre] as $id) {
        $proprietaire->table('workspaces')->insert(['id' => $id, 'name' => 'Espace', 'slug' => 'dkp-' . Str::random(10), 'created_at' => now(), 'updated_at' => now()]);
    }
    $app->beginTransaction();
    try {
        $echec = function (Closure $f) use ($app): ?string {
            try {
                $app->transaction($f);

                return null;
            } catch (QueryException $e) {
                return (string) $e->getCode();
            }
        };
        $table = fn () => $app->table('envoi_dkim_publiques');
        WorkspaceContext::run($ws, function () use ($echec, $table, $ws, $autre) {
            expect($echec(fn () => $table()->insert(dkpLigne($ws))))->toBeNull()
                ->and($echec(fn () => $table()->insert(dkpLigne($autre))))->toBe('42501')
                ->and($table()->count())->toBe(1)
                ->and($echec(fn () => $table()->update(['selecteur' => 'b'])))->toBe('42501')
                ->and($echec(fn () => $table()->delete()))->toBe('42501')
                ->and($echec(fn () => $table()->update(['publique' => dkpPublique(), 'recue_le' => now()])))->toBeNull();
        }, $app);
        WorkspaceContext::run($autre, function () use ($table) {
            expect($table()->count())->toBe(0)->and($table()->update(['recue_le' => now()]))->toBe(0);
        }, $app);
        expect($table()->count())->toBe(0); // sans contexte : rien
    } finally {
        $app->rollBack();
        $proprietaire->table('workspaces')->whereIn('id', [$ws, $autre])->delete();
    }
});

test('down() ne retire rien et up() se rejoue', function () {
    DB::table('envoi_dkim_publiques')->insert(dkpLigne($this->ws));
    $m = require database_path('migrations/2026_12_22_000878_envoi_dkim_publiques.php');
    $m->down();
    $m->up();
    $m->up();
    expect(DB::table('envoi_dkim_publiques')->count())->toBe(1);
    $source = (string) file_get_contents(database_path('migrations/2026_12_22_000878_envoi_dkim_publiques.php'));
    expect(preg_match('/\bDROP\s|\bDELETE\s+FROM\b/i', $source))->toBe(0);
});
