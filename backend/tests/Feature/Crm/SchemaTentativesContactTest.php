<?php

/**
 * V4-25 — migration SEULE `2026_12_17_100100` : champs de suivi des tentatives de contact sur `deals`
 * (nombre, dernière tentative, canal, résultat, prochaine relance). Rien ne les lit dans ce lot. Données fictives.
 */

use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const TC_FICHIER = '2026_12_17_100100_deals_tentatives_contact.php';
const TC_COLONNES = ['nb_tentatives_contact', 'derniere_tentative_le', 'derniere_tentative_canal', 'derniere_tentative_resultat', 'prochaine_relance_le'];

function tcMigration(): object
{
    return require database_path('migrations/' . TC_FICHIER);
}

function tcAffaire(string $ws, array $en = []): int
{
    $e = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $ws, 'siren' => (string) random_int(900100000, 900199999), 'denomination' => 'ZZ TEST',
        'discovery_source' => 'site', 'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}',
        'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau',
        'legal_basis' => 'legitimate_interest_b2b', 'field_origins' => '{}',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return (int) DB::table('deals')->insertGetId(array_merge([
        'workspace_id' => $ws, 'company_id' => $e, 'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
    ], $en));
}

function tcColonnes(): array
{
    return collect(DB::select(
        'SELECT column_name, is_nullable, column_default FROM information_schema.columns
         WHERE table_name = ? AND column_name = ANY (?)',
        ['deals', '{' . implode(',', TC_COLONNES) . '}'],
    ))->keyBy('column_name')->all();
}

function tcCode(callable $f): string
{
    DB::statement('SAVEPOINT tc');
    try {
        $f();

        return 'accepte';
    } catch (Throwable $e) {
        return (string) ($e->getPrevious()?->getCode() ?? $e->getCode());
    } finally {
        DB::statement('ROLLBACK TO SAVEPOINT tc');
    }
}

beforeEach(function () {
    $this->ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-tc', 'name' => 'Espace TC', 'settings' => []])->id;
});

test('1. les cinq colonnes existent ; le compteur vaut 0 par défaut, les autres sont nulles', function () {
    $c = tcColonnes();
    expect(array_keys($c))->toEqualCanonicalizing(TC_COLONNES)
        ->and($c['nb_tentatives_contact']->is_nullable)->toBe('NO')
        ->and($c['nb_tentatives_contact']->column_default)->toBe('0');

    $l = DB::table('deals')->where('id', tcAffaire($this->ws))->first();
    expect((int) $l->nb_tentatives_contact)->toBe(0)->and($l->derniere_tentative_le)->toBeNull()
        ->and($l->derniere_tentative_canal)->toBeNull()->and($l->prochaine_relance_le)->toBeNull();
});

test('2. valeurs hors liste ou compteur négatif refusés (23514), valeurs valides acceptées', function () {
    $ws = $this->ws;
    expect(tcCode(fn () => tcAffaire($ws, ['nb_tentatives_contact' => -1])))->toBe('23514')
        ->and(tcCode(fn () => tcAffaire($ws, ['nb_tentatives_contact' => 1001])))->toBe('23514')
        ->and(tcCode(fn () => tcAffaire($ws, ['derniere_tentative_canal' => 'pigeon'])))->toBe('23514')
        ->and(tcCode(fn () => tcAffaire($ws, ['derniere_tentative_resultat' => 'inconnu'])))->toBe('23514');

    foreach (['email', 'telephone', 'sms', 'autre'] as $canal) {
        expect(tcAffaire($ws, ['derniere_tentative_canal' => $canal, 'nb_tentatives_contact' => 3]))->toBeGreaterThan(0);
    }
    foreach (['sans_reponse', 'message_laisse', 'repondu', 'refus', 'coordonnee_invalide'] as $res) {
        expect(tcAffaire($ws, ['derniere_tentative_resultat' => $res]))->toBeGreaterThan(0);
    }
});

test('3. une affaire existante garde ses valeurs et reçoit 0 tentative', function () {
    $m = tcMigration();
    $m->down();
    $id = tcAffaire($this->ws, ['value_eur' => 99.5, 'probability' => 30]);
    $m->up();

    $l = DB::table('deals')->where('id', $id)->first();
    expect((int) $l->nb_tentatives_contact)->toBe(0)->and((float) $l->value_eur)->toBe(99.5)
        ->and((int) $l->probability)->toBe(30)->and(DB::table('deals')->count())->toBe(1);
});

test('4. up() rejouable', function () {
    $id = tcAffaire($this->ws, ['nb_tentatives_contact' => 2, 'derniere_tentative_canal' => 'email']);
    $avant = DB::table('deals')->where('id', $id)->first();
    tcMigration()->up();
    tcMigration()->up();

    expect(DB::table('deals')->where('id', $id)->first())->toEqual($avant)->and(tcColonnes())->toHaveCount(5);
});

test('5. down() ne retire rien si une affaire porte un suivi, sinon retire et up() remet', function () {
    $id = tcAffaire($this->ws, ['nb_tentatives_contact' => 1]);
    tcMigration()->down();
    expect(tcColonnes())->toHaveCount(5)->and(DB::table('deals')->where('id', $id)->exists())->toBeTrue();

    DB::table('deals')->where('id', $id)->update(['nb_tentatives_contact' => 0]);
    tcMigration()->down();
    expect(tcColonnes())->toBe([])->and(DB::table('deals')->count())->toBe(1);
    tcMigration()->up();
    expect(tcColonnes())->toHaveCount(5);
});

test('6. migration additive : ni DROP TABLE/COLUMN, ni DELETE, ni TRUNCATE dans up()', function () {
    $src = (string) file_get_contents(database_path('migrations/' . TC_FICHIER));
    $up = substr($src, (int) strpos($src, 'function up'), (int) strpos($src, 'function down') - (int) strpos($src, 'function up'));

    expect($up)->not->toMatch('/DROP\s+(TABLE|COLUMN)|DELETE\s+FROM|TRUNCATE/i')->and($up)->toContain("lock_timeout = '5s'");
});
