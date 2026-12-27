<?php

/**
 * C10 (audit vitesse) : « Journalistes à rattacher » ne cherche en direct que les groupes affichés ; le classement des autres est calculé
 * en tâche de fond, gardé par espace, daté, et ne se dit frais que s'il l'est. Aucune coordonnée en cache. Données inventées.
 */

use App\Crm\Presse\ClassementRattachement;
use App\Jobs\ClasserRattachementPresse;
use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RPC = '/api/v1/journalists/rattachement';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-rpc');
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'rpc-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($this->ws);
    $u->assignRole('owner');
    Sanctum::actingAs($u);
    Cache::flush();

    // 30 groupes qui nomment un média (une évidence chacun), 2 qui n'en nomment aucun.
    foreach (range(1, 30) as $i) {
        $nom = 'Gazette ' . ['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot', 'Golf', 'Hotel', 'India', 'Juliett', 'Kilo', 'Lima', 'Mike', 'November', 'Oscar',
            'Papa', 'Quebec', 'Romeo', 'Sierra', 'Tango', 'Uniform', 'Victor', 'Whisky', 'Xray', 'Yankee', 'Zulu', 'Amber', 'Basalt', 'Cobalt', 'Dune'][$i - 1];
        DB::table('media')->insert(['workspace_id' => $this->ws, 'name' => $nom, 'media_type' => 'radio', 'email' => "redac{$i}@zz.example.test"]);
        DB::table('journalists')->insert(['workspace_id' => $this->ws, 'first_name' => 'Jo', 'last_name' => "Nom{$i}", 'media_raw' => $nom, 'email' => "jo{$i}@zz.example.test"]);
    }
    foreach (['Journaliste', 'Rédacteur en chef'] as $raw) {
        DB::table('journalists')->insert(['workspace_id' => $this->ws, 'last_name' => 'Sans', 'media_raw' => $raw]);
    }
});

function rpcRecherches(Closure $appel): int
{
    $n = 0;
    $actif = true;
    DB::listen(function ($q) use (&$n, &$actif) {
        if ($actif && str_contains($q->sql, 'word_similarity')) {
            $n++;
        }
    });
    $appel();
    $actif = false;

    return $n;
}

function rpcClasser(string $ws): void
{
    (new ClasserRattachementPresse)->pourEspace($ws)->handle(app(ClassementRattachement::class));
}

test('sans classement : seuls les groupes affichés sont cherchés, le calcul part en tâche de fond, rien ne se dit frais', function () {
    Queue::fake();
    $meta = null;
    $recherches = rpcRecherches(function () use (&$meta) {
        $meta = $this->getJson(RPC)->assertOk()->json('meta');
    });

    Queue::assertPushed(ClasserRattachementPresse::class, fn (ClasserRattachementPresse $j): bool => $j->espaceCible === $this->ws);
    expect($recherches)->toBeLessThanOrEqual(25)->toBeGreaterThan(0)
        ->and($meta['classement']['date'])->toBeNull()
        ->and($meta['classement']['a_jour'])->toBeFalse()
        ->and($meta['classement']['en_cours'])->toBeTrue()
        ->and($meta['classement']['a_classer'])->toBeGreaterThan(0)
        ->and($meta['piles']['a'])->toBe(2)
        ->and($meta['total'])->toBe(32);
});

test('classement fait : volumes complets et datés, aucune recherche au-delà des groupes affichés, aucune tâche relancée', function () {
    rpcClasser($this->ws);
    Queue::fake();
    $r = null;
    $recherches = rpcRecherches(function () use (&$r) {
        $r = $this->getJson(RPC . '?pile=b&page=2')->assertOk()->json();
    });

    Queue::assertNothingPushed();
    expect($recherches)->toBe(5)
        ->and($r['data'])->toHaveCount(5)
        ->and($r['data'][0]['candidats'])->not->toBeEmpty()
        ->and($r['meta']['total'])->toBe(30)
        ->and($r['meta']['piles'])->toBe(['a' => 2, 'b' => 30, 'c' => 0])
        ->and($r['meta']['classement'])->toMatchArray(['a_jour' => true, 'en_cours' => false, 'a_classer' => 0])
        ->and($r['meta']['classement']['date'])->not->toBeNull();
});

test('classement ancien : sa vraie date est rendue, il ne se dit pas à jour et se recalcule', function () {
    rpcClasser($this->ws);
    $date = $this->getJson(RPC)->json('meta.classement.date');
    $this->travel(2)->hours();
    Queue::fake();

    $c = $this->getJson(RPC)->assertOk()->json('meta.classement');
    expect($c['date'])->toBe($date)->and($c['a_jour'])->toBeFalse()->and($c['en_cours'])->toBeTrue();
    Queue::assertPushed(ClasserRattachementPresse::class);
});

test('un groupe affiché qui a changé de pile est rangé selon la recherche du moment', function () {
    rpcClasser($this->ws);
    // Le média de « Gazette Alpha » disparaît : ce n'est plus une évidence.
    DB::table('media')->where('workspace_id', $this->ws)->where('name', 'Gazette Alpha')->update(['deleted_at' => now()]);
    Queue::fake();

    $r = $this->getJson(RPC . '?pile=b')->assertOk()->json();
    expect(array_column($r['data'], 'media_raw'))->not->toContain('Gazette Alpha')
        ->and($r['meta']['piles'])->toBe(['a' => 2, 'b' => 29, 'c' => 1]);
});

test('rien de personnel ni aucune coordonnée en cache : des empreintes et des piles', function () {
    rpcClasser($this->ws);

    $cache = serialize(Cache::get(ClassementRattachement::cle($this->ws)));
    expect($cache)->not->toContain('@')->not->toContain('Gazette')->not->toContain('Nom1');
    expect(ClassementRattachement::cle(F::espace('zz-autre')))->not->toBe(ClassementRattachement::cle($this->ws));
});
