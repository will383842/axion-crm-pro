<?php

/**
 * `crm:entreprises:rechauffer-cache` jouée COMME EN PRODUCTION : aucun contexte
 * d'espace posé avant, `crm.strict_workspace_scope` allumé, rôle `axion_app`
 * soumis à la RLS.
 *
 * Pourquoi `StatsEntreprisesSansCalculSynchroneTest` ne voyait rien : la suite
 * tourne avec `CRM_STRICT_WORKSPACE_SCOPE=false` (le scope Eloquent y est inerte)
 * et sous le rôle propriétaire (hors RLS). La commande y passait sans contexte,
 * alors qu'en production elle levait « Contexte workspace absent » à chaque espace.
 *
 * Tout reste dans la transaction du test (`SET LOCAL ROLE`) : rien n'est commité.
 * Fixtures FICTIVES (dépôt public).
 */

use App\Models\User;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Un espace, son opérateur, `$ouvertes` fiches ouvertes et `$fermees` fermées. */
function rechaufEspace(int $ouvertes, int $fermees, string $taille): User
{
    $espace = (string) Str::uuid();
    DB::table('workspaces')->insert([
        'id' => $espace, 'slug' => 'zz-rechauf-' . Str::lower(Str::random(8)), 'name' => 'ZZ réchauffage',
        'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    for ($i = 0; $i < $ouvertes + $fermees; $i++) {
        DB::table('companies')->insert([
            'workspace_id' => $espace, 'siren' => (string) random_int(900000000, 999999999), 'denomination' => 'ZZ RECHAUF ' . $i,
            'size_category' => $taille, 'sector_main' => 'btp', 'insee_ferme_le' => $i < $ouvertes ? null : '2026-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Console',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($espace);
    $user->assignRole('owner');

    return $user;
}

/** L'état d'un `php artisan` lancé par le déploiement : cache vide, aucun contexte, scope strict, RLS. */
function rechaufCommeEnProduction(): void
{
    Cache::flush();
    config(['crm.strict_workspace_scope' => true]);
    WorkspaceContext::clear();
    DB::statement('SET LOCAL ROLE axion_app');
}

/** @return array{ecrites: list<string>, lues: list<string>} les clés de l'écran Entreprises touchées par `$travail` */
function rechaufCles(callable $travail): array
{
    $cles = ['ecrites' => [], 'lues' => []];
    $actif = true;
    $noter = static function (string $genre, array $noms) use (&$cles, &$actif): void {
        foreach ($noms as $nom) {
            if ($actif && preg_match('/^(crm:(companies:stats:v|companies:pays:v|liste:total:v|hub:counts:v|tags:comptes:v)|observability:summary:v)/', $nom) === 1 && ! in_array($nom, $cles[$genre], true)) {
                $cles[$genre][] = $nom;
            }
        }
    };
    Event::listen(KeyWritten::class, static fn (KeyWritten $e) => $noter('ecrites', [$e->key]));
    Event::listen(RetrievingKey::class, static fn (RetrievingKey $e) => $noter('lues', [$e->key]));
    Event::listen(RetrievingManyKeys::class, static fn (RetrievingManyKeys $e) => $noter('lues', $e->keys));
    $travail();
    $actif = false;
    sort($cles['ecrites']);
    sort($cles['lues']);

    return $cles;
}

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    // Les espaces posés par les migrations sortent du jeu (transaction annulée à la fin).
    DB::table('workspaces')->update(['is_active' => false]);
});

test('comme en production, la commande écrit exactement les clés que lit l écran de chaque espace, avec les mêmes chiffres', function () {
    $operateurs = [rechaufEspace(3, 1, 'tpe'), rechaufEspace(2, 2, 'pme')];
    rechaufCommeEnProduction();
    config(['crm.console_v2' => true]);

    // Témoin : le rôle est bien soumis à la RLS (sans contexte, zéro fiche).
    expect(DB::table('companies')->count())->toBe(0);

    $code = null;
    $commande = rechaufCles(function () use (&$code): void {
        $code = Artisan::call('crm:entreprises:rechauffer-cache');
    });

    expect($code)->toBe(0, Artisan::output())
        ->and(WorkspaceContext::current())->toBeNull()
        ->and((string) DB::scalar("SELECT current_setting('app.current_workspace_id', true)"))->toBe('');

    $luesParLesEcrans = [];
    foreach ([[3, 'tpe'], [2, 'pme']] as $i => [$total, $taille]) {
        $espace = $operateurs[$i]->current_workspace_id;
        $this->actingAs($operateurs[$i]);
        $chaud = [];
        $ecran = rechaufCles(function () use (&$chaud): void {
            $chaud['stats'] = $this->getJson('/api/v1/companies/stats')->assertOk()->json();
            $chaud['liste'] = $this->getJson('/api/v1/companies?vue=liste')->assertOk()->assertJsonMissingPath('degraded')->json('meta.total');
        });

        // L'écran n'a rien recalculé, et n'a lu que des clés de SON espace.
        expect($ecran['ecrites'])->toBe([])
            ->and($ecran['lues'])->toHaveCount(3)
            ->and(array_filter($ecran['lues'], static fn (string $cle): bool => ! str_contains($cle, $espace)))->toBe([])
            ->and($chaud['stats']['total'])->toBe($total)
            ->and($chaud['stats']['top_taille']['code'])->toBe($taille)
            ->and($chaud['liste'])->toBe($total);
        $luesParLesEcrans = [...$luesParLesEcrans, ...$ecran['lues']];

        // Les autres écrans à comptage cher lisent, eux aussi, ce que la commande a écrit : rien à recalculer.
        $autres = rechaufCles(function (): void {
            foreach (['companies/pays', 'crm/contacts-hub/counts', 'federations', 'tags', 'scraper-runs', 'observability/summary'] as $route) {
                $this->getJson('/api/v1/' . $route)->assertOk()->assertJsonMissingPath('degraded')->assertJsonMissingPath('calcul_en_cours');
            }
        });
        expect($autres['ecrites'])->toBe([])
            ->and($autres['lues'])->toHaveCount(6)
            ->and(array_filter($autres['lues'], static fn (string $cle): bool => ! str_contains($cle, $espace)))->toBe([]);
        $luesParLesEcrans = [...$luesParLesEcrans, ...$autres['lues']];
    }

    sort($luesParLesEcrans);
    expect($commande['ecrites'])->toBe($luesParLesEcrans);

    // Mêmes chiffres quand l'écran les calcule lui-même, à froid.
    Cache::flush();
    foreach ([3, 2] as $i => $total) {
        $this->actingAs($operateurs[$i]);
        $this->getJson('/api/v1/companies?vue=liste')->assertOk()->assertJsonPath('meta.total', $total);
    }
});

test('un espace en échec n empêche pas les suivants, et aucun contexte ne reste posé', function () {
    $espaces = array_map(static fn (User $u): string => $u->current_workspace_id, [
        rechaufEspace(1, 0, 'tpe'), rechaufEspace(1, 0, 'tpe'), rechaufEspace(1, 0, 'tpe'),
    ]);
    rechaufCommeEnProduction();
    DB::connection()->beforeExecuting(static function (string $sql) use ($espaces): void {
        if (WorkspaceContext::current() === $espaces[1] && str_contains($sql, 'companies')) {
            throw new RuntimeException('panne fictive');
        }
    });

    $code = Artisan::call('crm:entreprises:rechauffer-cache');
    $sortie = Artisan::output();

    expect($code)->toBe(1)
        ->and($sortie)->toContain("Espace {$espaces[0]} : indicateurs recalculés, total par défaut 1.")
        ->toContain("Espace {$espaces[1]} : échec du réchauffage (panne fictive).")
        ->toContain("Espace {$espaces[2]} : indicateurs recalculés, total par défaut 1.")
        ->and(WorkspaceContext::current())->toBeNull()
        ->and((string) DB::scalar("SELECT current_setting('app.current_workspace_id', true)"))->toBe('');
});
