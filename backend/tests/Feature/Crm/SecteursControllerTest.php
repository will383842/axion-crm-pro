<?php

use App\Crm\Referentiels\Classement;
use App\Crm\Referentiels\ReferentielSecteurs;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    ReferentielSecteurs::reinitialiser();
});

/** Un compte du rôle donné (`owner` gère le référentiel, `admin` et `viewer` non). */
function compteSecteursV205b(string $role): User
{
    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'sect-' . Str::random(8), 'name' => 'Espace secteurs']);
    $compte = User::create([
        'id' => (string) Str::uuid(),
        'email' => $role . '-' . Str::random(6) . '@secteurs.test',
        'name' => 'Compte ' . $role,
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace->id,
        'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace->id);
    $compte->assignRole($role);

    return $compte;
}

it('sans droit : 403 en lecture comme en écriture, et rien ne change', function () {
    $avant = DB::table('referentiel_secteurs')->count();
    $viewer = compteSecteursV205b('viewer');

    $this->actingAs($viewer)->getJson('/api/v1/reglages/secteurs')->assertForbidden();
    $this->actingAs($viewer)->postJson('/api/v1/reglages/secteurs', ['libelle' => 'Spatial'])->assertForbidden();
    $this->actingAs($viewer)->putJson('/api/v1/reglages/secteurs/btp', ['actif' => false])->assertForbidden();

    expect(DB::table('referentiel_secteurs')->count())->toBe($avant);
    expect((bool) DB::table('referentiel_secteurs')->where('code', 'btp')->value('actif'))->toBeTrue();
});

it('ajoute un secteur SANS code saisi : le code vient du libellé, l ordre suit', function () {
    $owner = compteSecteursV205b('owner');
    $dernier = (int) DB::table('referentiel_secteurs')->max('ordre');

    $this->actingAs($owner)->postJson('/api/v1/reglages/secteurs', ['libelle' => 'Spatial et défense'])
        ->assertCreated()->assertJsonPath('code', 'spatial_et_defense')->assertJsonPath('actif', true);

    expect((int) DB::table('referentiel_secteurs')->where('code', 'spatial_et_defense')->value('ordre'))->toBe($dernier + 1);
    expect(ReferentielSecteurs::liste())->toHaveKey('spatial_et_defense');
});

it('refuse un libellé vide ou un doublon (422), sans rien écrire', function () {
    $owner = compteSecteursV205b('owner');
    $avant = DB::table('referentiel_secteurs')->count();

    $this->actingAs($owner)->postJson('/api/v1/reglages/secteurs', ['libelle' => ' '])->assertUnprocessable();
    $this->actingAs($owner)->postJson('/api/v1/reglages/secteurs', ['libelle' => 'Industrie'])->assertUnprocessable();

    expect(DB::table('referentiel_secteurs')->count())->toBe($avant);
});

it('renomme sans changer le code, désactive sans supprimer', function () {
    $owner = compteSecteursV205b('owner');

    $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/btp', ['libelle' => 'Construction'])
        ->assertOk()->assertJsonPath('code', 'btp')->assertJsonPath('libelle', 'Construction');
    $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/btp', ['actif' => false])->assertOk();

    expect(DB::table('referentiel_secteurs')->where('code', 'btp')->exists())->toBeTrue();
    expect(ReferentielSecteurs::liste(true))->not->toHaveKey('btp');
    expect(ReferentielSecteurs::liste())->toHaveKey('btp');
});

it('« non classé » ne se désactive pas ; un code inconnu donne 404 ; aucune route de suppression', function () {
    $owner = compteSecteursV205b('owner');

    $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/non_classe', ['actif' => false])->assertUnprocessable();
    $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/nexiste_pas', ['actif' => false])->assertNotFound();
    $this->actingAs($owner)->deleteJson('/api/v1/reglages/secteurs/btp')->assertStatus(405);
});

it('les filtres lisent la table : GET /secteurs ne rend que les actifs', function () {
    DB::table('referentiel_secteurs')->where('code', 'droit')->update(['actif' => false]);
    $viewer = compteSecteursV205b('viewer');

    $codes = collect($this->actingAs($viewer)->getJson('/api/v1/secteurs')->assertOk()->json())->pluck('code')->all();

    expect($codes)->not->toContain('droit')->and($codes)->toContain('btp');
});

it('le classement lit la table : libellé renommé, secteur désactivé non conservé', function () {
    DB::table('referentiel_secteurs')->where('code', 'btp')->update(['libelle' => 'Construction']);
    DB::table('referentiel_secteurs')->where('code', 'droit')->update(['actif' => false]);
    ReferentielSecteurs::reinitialiser();

    expect(Classement::libelleSecteur('btp'))->toBe('Construction');
    expect(Classement::secteurRetenu('non_classe', 'droit'))->toBe('non_classe');
    expect(Classement::secteurRetenu('non_classe', 'btp'))->toBe('btp');
    expect(Classement::secteursConservables())->not->toContain("'droit'")->and(Classement::secteursConservables())->toContain("'btp'");
});

it('table illisible : repli sur la constante, jamais une liste vide', function () {
    DB::statement('ALTER TABLE referentiel_secteurs RENAME TO referentiel_secteurs_cache');
    ReferentielSecteurs::reinitialiser();

    expect(ReferentielSecteurs::liste())->toHaveKey('btp');

    DB::statement('ALTER TABLE referentiel_secteurs_cache RENAME TO referentiel_secteurs');
});

it('le rôle applicatif peut lire, ajouter et modifier, mais jamais supprimer', function () {
    $droits = fn (string $d) => (bool) DB::selectOne("SELECT has_table_privilege('axion_app', 'public.referentiel_secteurs', ?) AS ok", [$d])->ok;

    expect($droits('SELECT'))->toBeTrue()->and($droits('INSERT'))->toBeTrue()->and($droits('UPDATE'))->toBeTrue();
    expect($droits('DELETE'))->toBeFalse()->and($droits('TRUNCATE'))->toBeFalse();
    expect(DB::table('pg_policies')->where('tablename', 'referentiel_secteurs')->whereIn('cmd', ['INSERT', 'UPDATE'])->count())->toBe(2);
});
