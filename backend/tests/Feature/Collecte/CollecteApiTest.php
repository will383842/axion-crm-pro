<?php

use App\Crm\Collecte\RegistreCollectes;
use App\Crm\Collecte\VueSystemes;
use App\Http\Controllers\Api\CollecteController;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-27 — API Collecte : systèmes et passages. Données inventées (exemple.test). Horloge fixée en UTC.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    Cache::flush();
});

/** @return array{0: User, 1: string} */
function compteCollecte(string $role, ?string $espace = null): array
{
    $espace ??= (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'col-' . Str::random(8), 'name' => 'Espace'])->id;
    $compte = User::create([
        'id' => (string) Str::uuid(),
        'email' => 'col-' . Str::random(6) . '@exemple.test',
        'name' => 'Compte',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace,
        'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace);
    $compte->assignRole($role);

    return [$compte, $espace];
}

function passageCollecte(string $espace, string $systeme, string $issue = 'reussi', string $debut = '2026-12-16 10:00:00+00'): void
{
    DB::table('collecte_passages')->insert([
        'id' => (string) Str::uuid(), 'workspace_id' => $espace, 'systeme' => $systeme, 'mode' => 'essai',
        'declencheur' => 'commande', 'debut_le' => $debut, 'issue' => $issue,
    ]);
}

it('liste une entrée par système du registre', function () {
    [$u] = compteCollecte('admin');
    $r = $this->actingAs($u)->getJson('/api/v1/collecte/systemes')->assertOk();

    expect(array_column($r->json('data'), 'cle'))->toBe(RegistreCollectes::cles())
        ->and($r->json('menu.systemes'))->toBe(count(RegistreCollectes::cles()));
});

it('rend 403 sans le droit scraping.run (viewer)', function () {
    [$u] = compteCollecte('viewer');
    $this->actingAs($u)->getJson('/api/v1/collecte/systemes')->assertForbidden();
    $this->actingAs($u)->getJson('/api/v1/collecte/systemes/signaux/passages')->assertForbidden();
});

it('rend 401 sans connexion', function () {
    $this->getJson('/api/v1/collecte/systemes')->assertUnauthorized();
});

it('signale « fermé par drapeau », jamais lancé, dernier passage et anomalie', function () {
    config(['crm.enrichissement.payant_actif' => false]);
    [$u, $e] = compteCollecte('admin');
    passageCollecte($e, 'signaux', 'echec');
    // Requête web : routes/console.php n'est pas chargé tant que le noyau console n'est pas amorcé (prochain_passage ≠ null).
    app()->forgetInstance(Schedule::class);
    app()->forgetInstance(Kernel::class);
    Illuminate\Support\Facades\Schedule::clearResolvedInstances();
    $d = collect($this->actingAs($u)->getJson('/api/v1/collecte/systemes')->json('data'))->keyBy('cle');

    expect($d['google_places']['ferme_par_drapeau'])->toBeTrue()
        ->and($d['signaux']['ferme_par_drapeau'])->toBeFalse()
        ->and($d['signaux']['anomalie'])->toBeTrue()
        ->and($d['signaux']['dernier_passage']['issue'])->toBe('echec')
        ->and($d['signaux']['prochain_passage'])->not->toBeNull()
        ->and($d['presse']['dernier_passage'])->toBeNull();
});

it('cloisonne par espace : le passage d’un autre espace n’apparaît ni dans la vue ni dans la liste', function () {
    [$u] = compteCollecte('admin');
    [, $autre] = compteCollecte('admin');
    passageCollecte($autre, 'signaux');

    $d = collect($this->actingAs($u)->getJson('/api/v1/collecte/systemes')->json('data'))->keyBy('cle');
    expect($d['signaux']['dernier_passage'])->toBeNull();
    $this->actingAs($u)->getJson('/api/v1/collecte/systemes/signaux/passages')->assertOk()->assertJsonCount(0, 'data');
});

it('rend les 20 derniers passages, du plus récent au plus ancien', function () {
    [$u, $e] = compteCollecte('admin');
    for ($i = 1; $i <= 25; $i++) {
        passageCollecte($e, 'signaux', 'reussi', sprintf('2026-11-%02d 10:00:00+00', $i));
    }
    $r = $this->actingAs($u)->getJson('/api/v1/collecte/systemes/signaux/passages')->assertOk();

    expect($r->json('data'))->toHaveCount(20)
        ->and($r->json('data.0.debut_le'))->toStartWith('2026-11-25');
});

it('rend 404 pour une clé inconnue', function () {
    [$u] = compteCollecte('admin');
    $this->actingAs($u)->getJson('/api/v1/collecte/systemes/inconnu_xyz/passages')->assertNotFound();
});

it('rend une réponse vide (pas une erreur 500) quand aucun espace n’est actif', function () {
    WorkspaceContext::clear();
    $controleur = app(CollecteController::class);
    $vue = app(VueSystemes::class);

    $systemes = $controleur->systemes($vue);
    expect($systemes->getStatusCode())->toBe(200)
        ->and($systemes->getData(true)['data'])->toBe([])
        ->and($systemes->getData(true)['menu']['systemes'])->toBe(0);

    $passages = $controleur->passages($vue, 'signaux');
    expect($passages->getStatusCode())->toBe(200)
        ->and($passages->getData(true)['data'])->toBe([]);
});
