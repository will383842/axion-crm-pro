<?php

/**
 * LE COMPTEUR GLOBAL DE DÉPENSE CLAUDE (`BudgetClaude`, table `depenses_claude_jour`).
 *
 * Montants en micro-dollars. Horloge figée en UTC, aucun réseau.
 */

use App\Crm\Claude\BudgetClaude;
use App\Crm\Claude\ErreurClaude;
use App\Crm\Claude\RotationCles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const BC_M = 1_000_000;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00', 'UTC'));
    Config::set('crm.enrichissement.payant_actif', true);
    Config::set('crm.claude', [
        'plafond_jour_usd' => null,
        'plafond_execution_usd' => null,
        'plafonds_postes_usd' => ['recherche-web' => null, 'arbitrage' => null, 'extraction' => null],
    ]);
    Config::set('services.anthropic.plafond_total_usd', null);
    Config::set('services.anthropic.plafond_total_usd_illisible', false);
});

afterEach(fn () => Carbon::setTestNow());

function bcLigne(string $jour, string $poste, int $reserve): void
{
    DB::table('depenses_claude_jour')->insert([
        'jour' => $jour, 'poste' => $poste, 'reserve_micro' => $reserve, 'reel_micro' => 0,
        'appels' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('refuse une réservation au-delà du total, tous jours et tous postes confondus', function () {
    bcLigne('2026-12-01', 'recherche-web', 100 * BC_M);
    bcLigne('2026-12-02', 'arbitrage', 20 * BC_M);
    bcLigne('2026-12-03', 'extraction', 20 * BC_M);
    bcLigne('2026-12-04', 'recherche-web', 59 * BC_M);

    $budget = new BudgetClaude;

    expect($budget->reserver('recherche-web', 2 * BC_M))->toBeNull()
        ->and($budget->reserver('recherche-web', BC_M))->toBe('2026-12-14');
});

it('refuse une réservation au-delà du plafond du jour', function () {
    // 14 M déjà réservés aujourd'hui : reste 1 M sous le plafond du jour (15 M),
    // alors que l'exécution (5 M), le poste et le total auraient de la marge.
    bcLigne('2026-12-14', 'arbitrage', 10 * BC_M);
    bcLigne('2026-12-14', 'extraction', 4 * BC_M);

    $budget = new BudgetClaude;

    expect($budget->reserver('recherche-web', BC_M + 1))->toBeNull()
        ->and($budget->reserver('recherche-web', BC_M))->toBe('2026-12-14');
});

it('refuse une réservation au-delà du plafond du poste', function () {
    bcLigne('2026-12-01', 'arbitrage', 19 * BC_M);

    $budget = new BudgetClaude;

    expect($budget->reserver('arbitrage', BC_M + 1))->toBeNull()
        ->and($budget->reserver('arbitrage', BC_M))->not->toBeNull();
});

it('refuse une réservation au-delà du plafond de l\'exécution', function () {
    $budget = new BudgetClaude;

    expect($budget->reserver('recherche-web', 3 * BC_M))->not->toBeNull()
        ->and($budget->reserver('recherche-web', 2 * BC_M + 1))->toBeNull()
        ->and($budget->reserver('recherche-web', 2 * BC_M))->not->toBeNull()
        // Une autre exécution (autre instance) repart de zéro, mais le jour compte.
        ->and((new BudgetClaude)->reserver('recherche-web', BC_M))->not->toBeNull();
});

it('refuse un poste inconnu', function () {
    (new BudgetClaude)->reserver('inconnu', 1);
})->throws(InvalidArgumentException::class);

it('ne laisse la configuration qu\'abaisser le plafond total', function () {
    Log::spy();

    Config::set('services.anthropic.plafond_total_usd', '500');
    expect((new BudgetClaude)->plafondTotal())->toBe(200 * BC_M);
    Log::shouldHaveReceived('warning')->once();

    Config::set('services.anthropic.plafond_total_usd', '50');
    expect((new BudgetClaude)->plafondTotal())->toBe(50 * BC_M);
});

it('applique un plafond abaissé du jour', function () {
    Config::set('crm.claude.plafond_jour_usd', '1');
    $budget = new BudgetClaude;

    expect($budget->reserver('arbitrage', BC_M + 1))->toBeNull()
        ->and($budget->reserver('arbitrage', BC_M))->not->toBeNull();
});

it('ajuster remplace la réservation par le réel', function () {
    $budget = new BudgetClaude;
    $jour = $budget->reserver('recherche-web', 2 * BC_M);

    $budget->ajuster('recherche-web', $jour, 2 * BC_M, 500_000);

    $ligne = DB::table('depenses_claude_jour')->first();
    expect((int) $ligne->reserve_micro)->toBe(500_000)
        ->and((int) $ligne->reel_micro)->toBe(500_000)
        ->and((int) $ligne->appels)->toBe(1)
        ->and($budget->restant('recherche-web'))->toBe(5 * BC_M - 500_000);
});

it('une réponse illisible garde la réservation maximale', function () {
    $budget = new BudgetClaude;
    $jour = $budget->reserver('recherche-web', 2 * BC_M);

    $budget->ajuster('recherche-web', $jour, 2 * BC_M, null);

    $ligne = DB::table('depenses_claude_jour')->first();
    expect((int) $ligne->reserve_micro)->toBe(2 * BC_M)
        ->and((int) $ligne->reel_micro)->toBe(0);
});

it('deux réservations successives ne dépassent jamais le plafond', function () {
    Config::set('services.anthropic.plafond_total_usd', '4');

    $a = new BudgetClaude;
    $b = new BudgetClaude;

    expect($a->reserver('extraction', 3 * BC_M))->not->toBeNull()
        ->and($b->reserver('extraction', 3 * BC_M))->toBeNull()
        ->and($b->reserver('extraction', BC_M))->not->toBeNull()
        ->and((int) DB::table('depenses_claude_jour')->sum('reserve_micro'))->toBe(4 * BC_M);
});

it('refuse tout quand l\'interrupteur payant est fermé', function () {
    Config::set('crm.enrichissement.payant_actif', false);

    expect((new BudgetClaude)->reserver('extraction', 1))->toBeNull()
        ->and(DB::table('depenses_claude_jour')->count())->toBe(0);

    Config::set('crm.enrichissement', []); // clé absente : fermé par défaut
    expect((new BudgetClaude)->reserver('extraction', 1))->toBeNull();
});

it('demande le verrou consultatif à chaque réservation et chaque ajustement', function () {
    $requetes = [];
    DB::listen(function ($q) use (&$requetes) {
        $requetes[] = $q->sql;
    });

    $budget = new BudgetClaude;
    $jour = $budget->reserver('extraction', BC_M);
    $budget->ajuster('extraction', $jour, BC_M, 100);

    $verrous = array_filter($requetes, fn ($sql) => str_contains($sql, 'pg_advisory_xact_lock'));
    expect(count($verrous))->toBe(2);
});

it('ajuster sans ligne écrit un avertissement', function () {
    Log::spy();

    (new BudgetClaude)->ajuster('extraction', '2026-01-01', BC_M, 100);

    Log::shouldHaveReceived('warning')->once();
});

it('un coût réel supérieur au maximum est compté, même au-dessus du plafond', function () {
    Config::set('services.anthropic.plafond_total_usd', '2');
    $budget = new BudgetClaude;
    $jour = $budget->reserver('extraction', 2 * BC_M);

    $budget->ajuster('extraction', $jour, 2 * BC_M, 3 * BC_M);

    expect((int) DB::table('depenses_claude_jour')->value('reserve_micro'))->toBe(3 * BC_M)
        ->and($budget->reserver('extraction', 1))->toBeNull();
});

it('restant rend la borne la plus basse', function () {
    $budget = new BudgetClaude;

    expect($budget->restant())->toBe(5 * BC_M)
        ->and($budget->restant('arbitrage'))->toBe(5 * BC_M);
    Config::set('crm.claude.plafonds_postes_usd.arbitrage', '2');
    expect($budget->restant('arbitrage'))->toBe(2 * BC_M);
});

function bcMigration(): Migration
{
    return require database_path('migrations/2026_12_13_000100_depenses_claude_jour.php');
}

it('down() refuse si la table contient des lignes', function () {
    bcLigne('2026-12-01', 'arbitrage', 1);

    expect(fn () => bcMigration()->down())->toThrow(RuntimeException::class, 'Retour arrière refusé');
    expect(DB::table('depenses_claude_jour')->count())->toBe(1);
});

it('down() refuse si le journal llm_usage est rempli', function () {
    $espace = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $espace, 'slug' => 'bc-' . substr($espace, 0, 8), 'name' => 'Espace budget']);
    DB::table('llm_usage')->insert([
        'workspace_id' => $espace, 'use_case_slug' => 'x', 'provider' => 'anthropic',
        'model' => 'claude-haiku-5-5', 'cout_usd_micro' => 10, 'cle_alias' => 'compte_a',
    ]);

    expect(fn () => bcMigration()->down())->toThrow(RuntimeException::class, 'llm_usage');
});

it('NR-17 : aller-retour-aller de la migration', function () {
    $migration = bcMigration();

    $migration->down();
    expect(Schema::hasTable('depenses_claude_jour'))->toBeFalse()
        ->and(Schema::hasColumn('llm_usage', 'cle_alias'))->toBeFalse();

    $migration->up();
    expect(Schema::hasTable('depenses_claude_jour'))->toBeTrue()
        ->and(Schema::hasColumns('llm_usage', ['cout_usd_micro', 'recherches_web', 'cle_alias', 'poste']))->toBeTrue();
});

it('une réservation de J à 23:59:59 réglée à J+1 n\'ajuste que J', function () {
    bcLigne('2026-12-15', 'arbitrage', 7);
    Carbon::setTestNow(Carbon::parse('2026-12-14 23:59:59', 'UTC'));
    $budget = new BudgetClaude;
    expect($budget->reserverPourClient('arbitrage', BC_M))->toBeTrue();

    Carbon::setTestNow(Carbon::parse('2026-12-15 00:00:01', 'UTC'));
    $budget->regler('arbitrage', BC_M, 400);

    $lignes = DB::table('depenses_claude_jour')->orderBy('jour')->get();
    expect($lignes)->toHaveCount(2)
        ->and((int) $lignes[0]->reserve_micro)->toBe(400)
        ->and((int) $lignes[0]->reel_micro)->toBe(400)
        ->and((int) $lignes[1]->reserve_micro)->toBe(7)
        ->and((int) $lignes[1]->reel_micro)->toBe(0);
});

it('un règlement sans réservation est signalé et ne change rien', function () {
    Log::spy();
    bcLigne('2026-12-14', 'arbitrage', 7);

    (new BudgetClaude)->regler('arbitrage', 7, 1);

    expect((int) DB::table('depenses_claude_jour')->value('reserve_micro'))->toBe(7);
    Log::shouldHaveReceived('warning')->once();
});

function bcAppeler(BudgetClaude $budget): array
{
    Config::set('services.anthropic.modele', 'claude-haiku-5-5');

    return $budget->client(new RotationCles(['compte_a'], ['compte_a' => 'cle-factice']))
        ->appeler('arbitrage', 'x', ['type' => 'object', 'properties' => ['site' => ['type' => 'string']], 'required' => ['site']]);
}

it('client() compte le coût réel d\'une réponse 200', function () {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([
        'content' => [['type' => 'text', 'text' => '{"site":"https://exemple.test"}']],
        'usage' => ['input_tokens' => 1000, 'output_tokens' => 50],
    ], 200)]);

    bcAppeler(new BudgetClaude);

    $ligne = DB::table('depenses_claude_jour')->first();
    expect((int) $ligne->reserve_micro)->toBe(125)
        ->and((int) $ligne->reel_micro)->toBe(125);
});

it('client() rend la réservation sur un 429', function () {
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['error' => ['type' => 'rate_limit_error']], 429)]);

    expect(fn () => bcAppeler(new BudgetClaude))->toThrow(ErreurClaude::class);

    $ligne = DB::table('depenses_claude_jour')->first();
    expect((int) $ligne->appels)->toBe(1)
        ->and((int) $ligne->reserve_micro)->toBe(0)
        ->and((int) $ligne->reel_micro)->toBe(0);
});

/** Recharge `config/services.php` avec la variable du plafond total posée à `$valeur`. */
function bcPlafondEnv(string $valeur): void
{
    $nom = 'CRM_CLAUDE_PLAFOND_TOTAL_USD';
    $avant = [$_SERVER[$nom] ?? null, $_ENV[$nom] ?? null, getenv($nom)];
    $_SERVER[$nom] = $_ENV[$nom] = $valeur;
    putenv("{$nom}={$valeur}");
    try {
        Config::set('services.anthropic', (require config_path('services.php'))['anthropic']);
    } finally {
        unset($_SERVER[$nom], $_ENV[$nom]);
        if ($avant[0] !== null) {
            $_SERVER[$nom] = $avant[0];
        }
        if ($avant[1] !== null) {
            $_ENV[$nom] = $avant[1];
        }
        putenv($avant[2] === false ? $nom : "{$nom}={$avant[2]}");
    }
}

it('un plafond total nul, négatif ou infime ferme toute dépense', function (string $valeur) {
    bcPlafondEnv($valeur);
    $budget = new BudgetClaude;

    expect($budget->plafondTotal())->toBe(0)
        ->and($budget->reserver('extraction', 1))->toBeNull()
        ->and(DB::table('depenses_claude_jour')->count())->toBe(0);
})->with(['0', '-1', '0.0000004']);

it('un plafond total non numérique garde le plafond codé en dur et le signale', function () {
    bcPlafondEnv('abc');
    Log::spy();

    expect((new BudgetClaude)->plafondTotal())->toBe(200 * BC_M);
    Log::shouldHaveReceived('warning')->once();
});

it('le rôle applicatif ne peut ni effacer ni vider le compteur', function () {
    $app = (string) config('database.connections.pgsql_app.username');
    foreach (['SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => false, 'TRUNCATE' => false] as $droit => $ok) {
        expect((bool) DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS ok', [$app, 'public.depenses_claude_jour', $droit])->ok)->toBe($ok, $droit);
    }
});
