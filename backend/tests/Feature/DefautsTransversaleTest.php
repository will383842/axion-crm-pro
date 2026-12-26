<?php

/**
 * Défauts de la recette transversale (fiche V4-24, `docs/recettes/RECETTE-TRANSVERSALE.md`) : t1, t3, t8, t9, t14.
 * HTTP réel, données fictives (example.test).
 */

use App\Crm\Identite\CleDePersonne;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.console_v2' => true, 'crm.person_key.secret' => str_repeat('dtr-', 10)]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = dtrEspace('a');
    $this->entreprise = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000811', 'denomination' => 'ZZ TRANSVERSALE', 'discovery_source' => 'site',
        'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}', 'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau',
        'legal_basis' => 'legitimate_interest_b2b', 'field_origins' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->cle = CleDePersonne::pour('alice@example.test');
    $this->contact = (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $this->espace, 'company_id' => $this->entreprise, 'first_name' => 'Alice', 'last_name' => 'Durandal',
        'role' => 'Acheteuse', 'email' => 'alice@example.test', 'person_key' => $this->cle, 'discovery_source' => 'site', 'sources' => '["site"]',
        'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
    ]);
});

function dtrEspace(string $nom): string
{
    return (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-dtr-' . $nom, 'name' => 'Espace ' . $nom, 'settings' => []])->id;
}

function dtrCompte(string $espace, ?string $role, array $plus = []): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Compte ' . ($role ?? 'sans rôle'),
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    $u->forceFill($plus)->save();
    if ($role !== null) {
        setPermissionsTeamId($espace);
        $u->assignRole($role);
    }

    return $u;
}

test('t1 : la liste rend le rôle de chacun dans CET espace et l’état de sa double authentification, rien de plus', function () {
    $moi = dtrCompte($this->espace, 'owner');
    $operateur = dtrCompte($this->espace, 'operator', ['totp_secret' => 'SECRETFICTIF', 'totp_enabled_at' => now()]);
    $sansRole = dtrCompte($this->espace, null);
    // Propriétaire d'un AUTRE espace : ce rôle-là ne doit pas paraître ici.
    $autre = dtrEspace('b');
    setPermissionsTeamId($autre);
    $operateur->unsetRelation('roles')->assignRole('owner');

    $lignes = collect($this->actingAs($moi)->getJson('/api/v1/users')->assertOk()->json('data'))->keyBy('id');

    expect($lignes[$moi->id]['roles'])->toBe(['owner'])
        ->and($lignes[$operateur->id]['roles'])->toBe(['operator'])
        ->and($lignes[$sansRole->id]['roles'])->toBe([])
        ->and($lignes[$operateur->id]['two_factor_enabled'])->toBeTrue()
        ->and($lignes[$moi->id]['two_factor_enabled'])->toBeFalse()
        ->and(array_keys($lignes[$operateur->id]))->not->toContain('totp_secret');
});

test('t1 : la réponse d’un changement de rôle rend le nouveau rôle ; opérateur et lecteur ne lisent toujours pas la liste', function () {
    $cible = dtrCompte($this->espace, 'operator');
    $this->actingAs(dtrCompte($this->espace, 'owner'))
        ->putJson("/api/v1/users/{$cible->id}", ['role' => 'viewer'])->assertOk()->assertJsonPath('data.roles', ['viewer']);

    foreach (['operator', 'viewer'] as $role) {
        $this->actingAs(dtrCompte($this->espace, $role))->getJson('/api/v1/users')->assertForbidden();
    }
});

test('t3 : personne modifiée entre-temps : 409, la première saisie survit, puis la version relue passe', function () {
    $this->actingAs(dtrCompte($this->espace, 'operator'));
    $lire = fn (): string => (string) $this->getJson("/api/v1/crm/persons/{$this->cle}/timeline")->assertOk()->json('fiche.version');
    $lue = $lire();
    expect($lue)->not->toBe('')->and($lire())->toBe($lue);

    $url = "/api/v1/crm/contacts/{$this->contact}";
    $this->withHeaders(['If-Match' => $lue])->patchJson($url, ['fonction' => 'Directrice'])->assertOk();
    $this->withHeaders(['If-Match' => $lue])->patchJson($url, ['first_name' => 'Alicia', 'fonction' => 'Acheteuse'])
        ->assertStatus(409)->assertJsonPath('error', 'version_conflict');
    $ligne = DB::table('contacts')->where('id', $this->contact)->first();
    expect($ligne->role)->toBe('Directrice')->and($ligne->first_name)->toBe('Alice');

    $this->withHeaders(['If-Match' => $lire()])->patchJson($url, ['first_name' => 'Alicia'])->assertOk();
});

test('t3 : la version d’une personne est revérifiée une fois la ligne verrouillée', function () {
    $this->actingAs(dtrCompte($this->espace, 'operator'));
    $lue = (string) $this->getJson("/api/v1/crm/persons/{$this->cle}/timeline")->json('fiche.version');
    // Un autre enregistrement passe entre la première vérification et le verrou.
    $passe = false;
    DB::listen(function ($q) use (&$passe): void {
        if (! $passe && stripos($q->sql, 'for no key update') !== false) {
            $passe = true;
            DB::table('contacts')->where('id', $this->contact)->update(['role' => 'Directrice']);
        }
    });
    $this->withHeaders(['If-Match' => $lue])->patchJson("/api/v1/crm/contacts/{$this->contact}", ['fonction' => 'Stagiaire'])->assertStatus(409);
    expect($passe)->toBeTrue()->and(DB::table('contacts')->where('id', $this->contact)->value('role'))->not->toBe('Stagiaire');
});

test('t3 : une écriture glissée pendant la lecture de la fiche n’est jamais écrasée : valeurs et version vont ensemble', function () {
    $this->actingAs(dtrCompte($this->espace, 'operator'));
    // Un autre enregistrement passe juste après la première lecture de la fiche.
    $neuves = ['first_name' => 'Alicia', 'last_name' => 'Duval', 'role' => 'Directrice', 'email' => 'alicia@example.test'];
    $passe = false;
    DB::listen(function ($q) use (&$passe, $neuves): void {
        if (! $passe && stripos($q->sql, 'FROM contacts c LEFT JOIN companies e') !== false) {
            $passe = true;
            DB::table('contacts')->where('id', $this->contact)->update($neuves);
        }
    });
    $fiche = $this->getJson("/api/v1/crm/persons/{$this->cle}/timeline")->assertOk()->json('fiche');
    expect($passe)->toBeTrue();

    // L'écran renvoie tout ce qu'il a lu, avec la version reçue : accepté ou refusé, l'autre saisie reste.
    $r = $this->withHeaders(['If-Match' => $fiche['version']])->patchJson("/api/v1/crm/contacts/{$this->contact}", [
        'first_name' => $fiche['first_name'], 'last_name' => $fiche['last_name'], 'fonction' => $fiche['fonction'], 'email' => $fiche['email'],
    ]);
    expect($r->status())->toBeIn([200, 409])
        ->and((array) DB::table('contacts')->where('id', $this->contact)->first(array_keys($neuves)))->toBe($neuves);
});

test('t3 : entreprise modifiée entre-temps : 409, la première saisie survit, puis la version relue passe', function () {
    $this->actingAs(dtrCompte($this->espace, 'operator'));
    $lire = fn (): string => (string) $this->getJson("/api/v1/companies/{$this->entreprise}")->assertOk()->json('version');
    $lue = $lire();
    expect($lue)->not->toBe('')->and($lire())->toBe($lue);

    $url = "/api/v1/companies/{$this->entreprise}/relation";
    $this->withHeaders(['If-Match' => $lue])->putJson($url, ['relation_type' => 'client', 'lifecycle_stage' => 'client'])->assertOk();
    $this->withHeaders(['If-Match' => $lue])->putJson($url, ['relation_type' => 'prospect', 'lifecycle_stage' => 'contacte'])
        ->assertStatus(409)->assertJsonPath('error', 'version_conflict');
    expect(DB::table('companies')->where('id', $this->entreprise)->value('lifecycle_stage'))->toBe('client');

    $this->withHeaders(['If-Match' => $lire()])->putJson($url, ['lifecycle_stage' => 'opportunite'])->assertOk();
});

test('t8 et t9 : la clé de la personne suit son adresse, et la recherche comme la fiche entreprise la rendent', function () {
    $this->actingAs(dtrCompte($this->espace, 'operator'));
    $this->getJson('/api/v1/search?q=Durandal')->assertOk()->assertJsonPath('contacts.0.person_key', $this->cle);
    $this->getJson("/api/v1/companies/{$this->entreprise}")->assertOk()->assertJsonPath('contacts.0.person_key', $this->cle);
    $this->patchJson("/api/v1/crm/contacts/{$this->contact}", ['email' => 'alice.neuve@example.test'])
        ->assertOk()->assertJsonPath('data.person_key', CleDePersonne::pour('alice.neuve@example.test'));
});

test('t14 : un refus nomme le champ en français', function () {
    $this->actingAs(dtrCompte($this->espace, 'operator'));
    $texte = $this->patchJson("/api/v1/crm/contacts/{$this->contact}", ['last_name' => str_repeat('a', 300)])->assertStatus(422)->getContent();
    expect($texte)->not->toContain('last name')->not->toContain('last_name est');
});
