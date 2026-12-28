<?php

/** Désarchiver un site, et reprendre un site déjà validé après une pause, collecte réelle ÉTEINTE. Données fictives, aucun réseau. */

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
    config(['collecte.sites_reel_enabled' => false]);
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ap-' . Str::random(8), 'name' => 'Ap'])->id;
    $this->site = (string) Str::uuid();
    $this->url = "/api/v1/collecte/sites/{$this->site}";
    $this->compte = function (string $role): User {
        $u = User::create(['id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
            'password_hash' => 'x', 'current_workspace_id' => $this->espace, 'first_login_completed_at' => now()]);
        DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $this->espace, 'role_slug' => $role]);
        setPermissionsTeamId($this->espace);
        $u->assignRole($role);

        return $u;
    };
    // Un site dont la recette courante a un essai réussi.
    $this->valide = function (string $statut): void {
        DB::table('collecte_sites')->insert(['id' => $this->site, 'workspace_id' => $this->espace, 'domaine' => 'exemple.test', 'statut' => $statut]);
        DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->espace, 'site_id' => $this->site, 'version' => 1,
            'definition' => '{"format":"recette.v2"}', 'empreinte' => str_repeat('a', 64), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => 'test']);
        DB::table('collecte_passages')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->espace, 'systeme' => 'sites', 'site_id' => $this->site,
            'recette_version' => 1, 'mode' => 'essai', 'declencheur' => 'ecran', 'issue' => 'reussi']);
    };
    $this->regler = fn (string $statut) => $this->putJson($this->url . '/reglages', ['statut' => $statut]);
});

test('un site déjà actif redevient actif après une pause, interrupteur fermé ; la lecture réelle reste refusée', function () {
    ($this->valide)('actif');
    $this->actingAs(($this->compte)('owner'));
    DB::statement('SET LOCAL ROLE axion_app');
    ($this->regler)('en_pause')->assertOk()->assertJsonPath('data.activation_refus', null)->assertJsonPath('data.reel_ouvert', false);
    ($this->regler)('actif')->assertOk()->assertJsonPath('data.statut', 'actif');
    $this->postJson($this->url . '/passages', ['mode' => 'reel'])->assertStatus(409);
    DB::statement('RESET ROLE');
});

test('jamais actif, ou recette changée depuis : l’interrupteur ou l’essai manquant refuse toujours', function () {
    ($this->valide)('essai');
    $this->actingAs(($this->compte)('owner'));
    ($this->regler)('en_pause')->assertOk();
    ($this->regler)('actif')->assertStatus(422)->assertJsonPath('erreurs.statut', fn ($m) => str_contains($m, 'fermée'));

    DB::table('collecte_sites')->where('id', $this->site)->update(['statut' => 'actif']);
    ($this->regler)('en_pause')->assertOk();
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->espace, 'site_id' => $this->site, 'version' => 2,
        'definition' => '{"format":"recette.v2"}', 'empreinte' => str_repeat('b', 64), 'moteur' => 'http', 'origine' => 'ecran', 'auteur' => 'test']);
    ($this->regler)('actif')->assertStatus(422)->assertJsonPath('erreurs.statut', fn ($m) => str_contains($m, 'version 2'));
});

test('désarchiver rend l’état d’avant, jamais « actif » d’un coup, avec une trace aux deux journaux', function (string $avant, string $apres) {
    ($this->valide)($avant);
    $this->actingAs(($this->compte)('owner'));
    DB::statement('SET LOCAL ROLE axion_app');
    $this->postJson($this->url . '/archiver')->assertOk()->assertJsonPath('data.statut', 'archive');
    $this->postJson($this->url . '/desarchiver')->assertOk()->assertJsonPath('data.statut', $apres);
    $this->postJson($this->url . '/desarchiver')->assertStatus(409); // il n’est plus archivé
    DB::statement('RESET ROLE');
    expect(DB::table('collecte_sites_journal')->where('site_id', $this->site)->where('champ', 'statut')->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('workspace_id', $this->espace)->where('event_type', 'REGLAGES_SITE')->count())->toBe(2);
})->with([['actif', 'en_pause'], ['en_pause', 'en_pause'], ['essai', 'essai'], ['brouillon', 'brouillon']]);

test('désarchiver : propriétaire seul, comme la règle déjà en place ; autre espace introuvable', function () {
    ($this->valide)('archive');
    $this->actingAs(($this->compte)('admin'))->postJson($this->url . '/desarchiver')->assertForbidden();
    $this->actingAs(($this->compte)('viewer'))->postJson($this->url . '/desarchiver')->assertForbidden();
    expect(DB::table('collecte_sites')->where('id', $this->site)->value('statut'))->toBe('archive');
    $this->actingAs(($this->compte)('owner'))->postJson('/api/v1/collecte/sites/' . Str::uuid() . '/desarchiver')->assertNotFound();
    $this->postJson($this->url . '/desarchiver')->assertOk()->assertJsonPath('data.statut', 'brouillon'); // aucun journal : le plus prudent
});
