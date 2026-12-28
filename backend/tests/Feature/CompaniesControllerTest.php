<?php

use App\Crm\Sites\SiteFiable;
use App\Jobs\EnrichCompanyJob;
use App\Jobs\RecalculerJoignabiliteJob;
use App\Models\Company;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * 🔴 CE FICHIER A ETE CASSE PAR `d58d75c`, ET NON MIS A JOUR PAR LUI.
 *
 * Le compte cree ici ne portait AUCUN role. C'etait sans consequence tant que
 * les routes d'ecriture des entreprises n'exigeaient rien : le constat F36-003
 * etablissait justement qu'« un compte en lecture seule cree, modifie et
 * supprime definitivement des entreprises ». Depuis le correctif, `store`,
 * `update`, `destroy`, `enrich` et `recompute-score` exigent une permission,
 * et sept tests de ce fichier ont vire au 403 sans avoir ete touches.
 *
 * **Ce rouge est la preuve que la garde marche.** C'est la realisation exacte
 * de `P5-ROLES-001`, ecrit le matin du 2026-08-19 : « le jour ou l'on cable les
 * policies, ces fichiers passeront au rouge, et ce rouge sera la preuve que le
 * correctif marche. Le risque est humain : la pente naturelle est d'assouplir
 * la garde pour les faire passer. »
 *
 * On donne donc un role au test. Spatie tourne en mode « teams » : le role est
 * attribue PAR espace de travail, d'ou `setPermissionsTeamId()`.
 *
 * ⚠️ ET ON AJOUTE LE PENDANT QUI MANQUAIT. Reverdir ces sept tests avec un
 * compte `admin` ne prouverait rien sur le defaut d'origine : il faut le cas
 * ou le compte N'A PAS le droit. C'est le dernier test du fichier, et sans lui
 * un futur relachement des routes reverdirait tout en silence.
 */
beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);

    $this->workspace = Workspace::create([
        'id' => (string) Str::uuid(), 'slug' => 'ws-tst', 'name' => 'WS', 'settings' => [],
    ]);
    $this->user = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u@example.com', 'name' => 'U',
        'password_hash' => Hash::make('PasswordTest12345!'),
        'current_workspace_id' => $this->workspace->id,
        'first_login_completed_at' => now(),
    ]);

    setPermissionsTeamId($this->workspace->id);
    $this->user->assignRole('admin');

    $this->actingAs($this->user);
});

/** Un compte en LECTURE SEULE dans le meme espace, pour le pendant negatif. */
function compteLectureSeuleEntreprises(string $workspaceId): User
{
    $viewer = User::create([
        'id' => (string) Str::uuid(),
        'email' => 'viewer-' . Str::random(6) . '@example.com',
        'name' => 'Viewer',
        'password_hash' => Hash::make('PasswordTest12345!'),
        'current_workspace_id' => $workspaceId,
        'first_login_completed_at' => now(),
    ]);

    setPermissionsTeamId($workspaceId);
    $viewer->assignRole('viewer');

    return $viewer;
}

test('index returns paginated empty list', function () {
    $r = $this->getJson('/api/v1/companies?per_page=10');
    $r->assertOk();
    $r->assertJsonStructure(['data', 'meta' => ['total', 'per_page', 'current_page', 'last_page']]);
});

test('store validates siren format 9 digits', function () {
    $this->postJson('/api/v1/companies', ['siren' => '12345'])
        ->assertStatus(422)
        ->assertJsonValidationErrorFor('siren');
});

test('store creates company with valid siren', function () {
    $r = $this->postJson('/api/v1/companies', [
        'siren' => '123456789',
        'denomination' => 'Test Corp',
    ]);
    $r->assertStatus(201);
    expect(Company::where('siren', '123456789')->exists())->toBeTrue();
});

test('update validates priority enum', function () {
    $c = Company::create([
        'workspace_id' => $this->workspace->id, 'siren' => '111111111',
        'denomination' => 'X', 'signals' => [], 'metadata' => [],
    ]);
    $this->putJson("/api/v1/companies/{$c->id}", ['priority' => 'invalid-value'])
        ->assertStatus(422);
});

test('update with valid priority succeeds', function () {
    $c = Company::create([
        'workspace_id' => $this->workspace->id, 'siren' => '222222222',
        'denomination' => 'X', 'signals' => [], 'metadata' => [],
    ]);
    $this->putJson("/api/v1/companies/{$c->id}", ['priority' => 'haute'])
        ->assertOk();
    expect($c->fresh()->priority)->toBe('haute');
});

test('destroy soft-deletes company', function () {
    $c = Company::create([
        'workspace_id' => $this->workspace->id, 'siren' => '333333333',
        'denomination' => 'X', 'signals' => [], 'metadata' => [],
    ]);
    $this->deleteJson("/api/v1/companies/{$c->id}")->assertNoContent();
});

test('recompute-score endpoint calls SQL function', function () {
    $c = Company::create([
        'workspace_id' => $this->workspace->id, 'siren' => '444444444',
        'denomination' => 'X', 'signals' => [], 'metadata' => [],
    ]);
    $r = $this->postJson("/api/v1/companies/{$c->id}/recompute-score");
    $r->assertOk();
});

test('bulkEnrich queues jobs', function () {
    $c = Company::create([
        'workspace_id' => $this->workspace->id, 'siren' => '555555555',
        'denomination' => 'X', 'signals' => [], 'metadata' => [],
    ]);
    Queue::fake();
    $this->postJson('/api/v1/companies/bulk-enrich', ['ids' => [$c->id]])->assertOk();
    Queue::assertPushed(EnrichCompanyJob::class);
});

/**
 * F36-003 — LE PENDANT NEGATIF, et la raison pour laquelle on ne relache rien.
 *
 * Sans ce test, les sept tests ci-dessus prouveraient seulement qu'un admin
 * peut ecrire. Ils ne diraient RIEN du defaut d'origine : qu'un compte en
 * lecture seule le pouvait aussi. C'est ce cas-la, et lui seul, qui garde le
 * correctif.
 */
test('F36-003 — un compte en LECTURE SEULE ne cree, ne modifie ni ne supprime une entreprise', function () {
    $viewer = compteLectureSeuleEntreprises($this->workspace->id);

    $entreprise = Company::create([
        'workspace_id' => $this->workspace->id,
        'siren' => '987654321',
        'denomination' => 'Cible',
    ]);

    $this->actingAs($viewer)
        ->postJson('/api/v1/companies', ['siren' => '123456789', 'denomination' => 'Interdit'])
        ->assertForbidden();

    $this->actingAs($viewer)
        ->putJson('/api/v1/companies/' . $entreprise->id, ['denomination' => 'Renomme'])
        ->assertForbidden();

    $this->actingAs($viewer)
        ->deleteJson('/api/v1/companies/' . $entreprise->id)
        ->assertForbidden();

    // TEMOIN : la fiche est toujours la. Un 403 qui aurait quand meme ecrit
    // serait le pire des cas -- refuser en facade et agir en coulisse.
    expect(Company::find($entreprise->id))->not->toBeNull();
    expect(Company::find($entreprise->id)->denomination)->toBe('Cible');
});

/**
 * FICHES PROTÉGÉES (organisateurs d'événements) : la corbeille de la console
 * est un UPDATE de `deleted_at`, que le déclencheur de la base ne voit pas —
 * la garde est donc dans le contrôleur. Témoin : une fiche ordinaire part.
 */
test('une fiche protegee ne part pas a la corbeille depuis la console, le temoin oui', function () {
    $protegee = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->workspace->id,
        'siren' => null,
        'country_code' => 'FR',
        'foreign_id' => 'evt:club-exemple',
        'entity_nature' => 'association',
        'denomination' => 'Club exemple',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $tagId = (int) DB::table('tags')->insertGetId([
        'workspace_id' => $this->workspace->id,
        'slug' => 'src:scraping-evenements-pro',
        'name' => 'Collecte — organisateurs',
        'category' => 'intent',
        'kind' => 'auto',
        'rules' => '{}',
        'is_locked' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('company_tag')->insert([
        'company_id' => $protegee,
        'tag_id' => $tagId,
        'workspace_id' => $this->workspace->id,
        'assigned_at' => now(),
        'assigned_by' => 'auto-rule',
    ]);
    $temoin = Company::create([
        'workspace_id' => $this->workspace->id,
        'siren' => '987650001',
        'denomination' => 'Temoin',
    ]);

    $this->deleteJson('/api/v1/companies/' . $protegee)
        ->assertStatus(409)
        ->assertJsonPath('error', 'fiche_protegee');
    expect(DB::table('companies')->where('id', $protegee)->value('deleted_at'))->toBeNull();

    // L'enrichissement unitaire le dit aussi, au lieu d'un 200 « enrichie ».
    $this->postJson('/api/v1/companies/' . $protegee . '/enrich')
        ->assertStatus(409)
        ->assertJsonPath('error', 'fiche_protegee');

    $this->deleteJson('/api/v1/companies/' . $temoin->id)->assertNoContent();
    expect(DB::table('companies')->where('id', $temoin->id)->value('deleted_at'))->not->toBeNull();
});

test('show ne renvoie jamais url_console mais garde le reste de metadata.console', function () {
    $c = Company::create([
        'workspace_id' => $this->workspace->id,
        'siren' => '123456789',
        'denomination' => 'Test Corp', 'signals' => [],
        'metadata' => ['console' => [
            'statut' => 'client',
            'sante' => 'bonne',
            'url_console' => 'https://console.example.test/secret/42',
        ]],
    ]);

    $r = $this->getJson("/api/v1/companies/{$c->id}");

    $r->assertOk();
    expect($r->getContent())->not->toContain('url_console')->not->toContain('console.example.test');
    $r->assertJsonPath('metadata.console.statut', 'client');
    $r->assertJsonPath('metadata.console.sante', 'bonne');
    // La donnée stockée n'est pas modifiée.
    expect(Company::find($c->id)->metadata['console']['url_console'])->toBe('https://console.example.test/secret/42');
});

test('aucune route ne renvoie url_console, la valeur stockée reste intacte', function () {
    $c = Company::create([
        'workspace_id' => $this->workspace->id,
        'siren' => '123456780',
        'denomination' => 'Console Corp', 'signals' => [],
        'metadata' => ['console' => [
            'statut' => 'client',
            'sante' => 'bonne',
            'url_console' => 'https://console.example.test/x',
        ]],
    ]);

    $reponses = [
        'index' => $this->getJson('/api/v1/companies'),
        'show' => $this->getJson("/api/v1/companies/{$c->id}"),
        'update' => $this->putJson("/api/v1/companies/{$c->id}", ['denomination' => 'Console Corp 2']),
        'relation' => $this->putJson("/api/v1/companies/{$c->id}/relation", ['relation_type' => 'prospect']),
        'recompute' => $this->postJson("/api/v1/companies/{$c->id}/recompute-score"),
    ];

    foreach ($reponses as $nom => $r) {
        expect($r->getStatusCode())->toBeLessThan(300, $nom);
        expect($r->getContent())->not->toContain('url_console', $nom)->not->toContain('console.example.test', $nom);
        expect(Company::find($c->id)->metadata['console']['url_console'])->toBe('https://console.example.test/x', $nom);
    }
    expect(collect($reponses['index']->json('data'))->pluck('id'))->toContain($c->id);
    foreach (['show', 'update', 'relation', 'recompute'] as $nom) {
        expect($reponses[$nom]->json('metadata.console.statut'))->toBe('client', $nom);
    }
    expect($reponses['show']->json('metadata.console.sante'))->toBe('bonne');
});

test('la mise en JSON du modèle retire url_console (cas de enrich) sans toucher au stockage', function () {
    $c = Company::create([
        'workspace_id' => $this->workspace->id,
        'siren' => '123456781',
        'denomination' => 'Json Corp', 'signals' => [],
        'metadata' => ['console' => ['statut' => 'client', 'url_console' => 'https://console.example.test/x']],
    ]);

    $json = $c->fresh()->toJson();
    expect($json)->not->toContain('url_console')->not->toContain('console.example.test');
    expect($c->fresh()->toArray()['metadata']['console']['statut'])->toBe('client');
    expect(Company::find($c->id)->metadata['console']['url_console'])->toBe('https://console.example.test/x');

    expect((new Company)->toArray())->not->toHaveKey('metadata');
    expect((new Company(['metadata' => null]))->toJson())->toBeString();
});

it('un site modifié à la main demande le recalcul de la joignabilité de la fiche ; site identique ou autre champ, non', function () {
    Queue::fake();
    $c = Company::create(['workspace_id' => $this->workspace->id, 'siren' => '940000001', 'denomination' => 'ZZ Site', 'website' => 'https://zz-ancien.example.test']);

    $this->putJson("/api/v1/companies/{$c->id}", ['denomination' => 'ZZ Renommee', 'website' => 'https://zz-ancien.example.test'])->assertOk();
    Queue::assertNotPushed(RecalculerJoignabiliteJob::class);

    $this->putJson("/api/v1/companies/{$c->id}", ['website' => 'https://zz-nouveau.example.test'])->assertOk();
    $this->putJson("/api/v1/companies/{$c->id}", ['website' => null])->assertOk();
    expect(Queue::pushed(RecalculerJoignabiliteJob::class)->map(static fn (RecalculerJoignabiliteJob $j): array => [$j->espaceCible, $j->genre, $j->valeurs])->all())
        ->toBe(array_fill(0, 2, [(string) $this->workspace->id, 'fiches', [(string) $c->id]]));
});

<<<<<<< fin2
it('un site changé à la main ne garde pas la confiance de l’ancien', function () {
    Queue::fake();
    $c = Company::create(['workspace_id' => $this->workspace->id, 'siren' => '940000002', 'denomination' => 'ZZ Confiance', 'website' => 'https://zz-ancien.example.test']);
    DB::table('companies')->where('id', $c->id)->update([
        'website_method' => 'guess2',
        'metadata' => json_encode([SiteFiable::CLE => ['statut' => SiteFiable::STATUTS_VERIFIES[0]]]),
    ]);
    $lire = fn () => DB::table('companies')->where('id', $c->id)->first(['website_method', 'metadata']);
    expect(SiteFiable::estNonVerifie($lire()->website_method, $lire()->metadata))->toBeFalse();

    $this->putJson("/api/v1/companies/{$c->id}", ['website' => 'https://zz-autre.example.test'])->assertOk();

    expect(SiteFiable::estNonVerifie($lire()->website_method, $lire()->metadata))->toBeTrue();
});

it('un numéro ajouté ou effacé à la main demande le recalcul de la joignabilité', function () {
    Queue::fake();
    $c = Company::create(['workspace_id' => $this->workspace->id, 'siren' => '940000003', 'denomination' => 'ZZ Numero']);

    $this->putJson("/api/v1/companies/{$c->id}", ['phone' => '01 99 00 00 70'])->assertOk();
    $this->putJson("/api/v1/companies/{$c->id}", ['phone' => null])->assertOk();

    Queue::assertPushed(RecalculerJoignabiliteJob::class, 2);
});

test('A3 — créer un SIREN déjà présent (même à la corbeille) rend 422 lisible, sans seconde fiche', function () {
    $this->postJson('/api/v1/companies', ['siren' => '812000001', 'denomination' => 'Premiere'])->assertCreated();
    $this->postJson('/api/v1/companies', ['siren' => '812000001'])
        ->assertStatus(422)->assertJsonPath('errors.siren.0', 'Une entreprise avec ce SIREN existe déjà.');
    Company::where('siren', '812000001')->firstOrFail()->delete();
    $this->postJson('/api/v1/companies', ['siren' => '812000001'])
        ->assertStatus(422)->assertJsonPath('errors.siren.0', 'Une entreprise avec ce SIREN est à la corbeille.');
    expect(Company::withTrashed()->where('siren', '812000001')->count())->toBe(1);
=======
test('un compte en lecture seule ne reçoit pas le repère des compléments, la valeur stockée reste', function () {
    $c = Company::create([
        'workspace_id' => $this->workspace->id,
        'siren' => '123456782',
        'denomination' => 'Repere Corp', 'signals' => [],
        'metadata' => ['complements_emis_le' => ['city' => '2026-12-10T10:00:00.000000Z'], 'sigle' => 'RC'],
    ]);
    $lecteur = User::create([
        'id' => (string) Str::uuid(), 'email' => 'lecteur@example.com', 'name' => 'L',
        'password_hash' => Hash::make('PasswordTest12345!'),
        'current_workspace_id' => $this->workspace->id,
        'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($this->workspace->id);
    $lecteur->assignRole('viewer');
    $this->actingAs($lecteur);

    foreach (['/api/v1/companies', "/api/v1/companies/{$c->id}"] as $url) {
        expect($this->getJson($url)->assertOk()->getContent())->toContain('Repere Corp')->not->toContain('complements_emis_le');
    }
    expect(Company::find($c->id)->metadata['complements_emis_le']['city'])->toBe('2026-12-10T10:00:00.000000Z');
>>>>>>> complements-co
});
