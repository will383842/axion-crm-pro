<?php

/**
 * Un compte qui peut modifier mais ne voit pas les coordonnées : ce qui lui est masqué n'est ni écrasé, ni pris pour vide,
 * quand il enregistre ce que son écran a reçu. HTTP réel, données fictives.
 */

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-masque', 'name' => 'Espace', 'settings' => []])->id;
    $compte = accorderLectureEspace(User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Compte', 'password_hash' => Hash::make('MotDePasseDeTest12345!'),
        'current_workspace_id' => $this->espace, 'first_login_completed_at' => now(),
    ]));
    $compte->assignRole('viewer');
    OriginesJeu::rattacher($compte, $this->espace, 'viewer');
    setPermissionsTeamId($this->espace);
    $compte->givePermissionTo('companies.update');
    $this->actingAs($compte);
    $this->fiche = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000823', 'denomination' => 'ZZ FÉDÉRATION', 'discovery_source' => 'site', 'phone' => '+33100000000',
        'entity_nature' => 'federation', 'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}', 'field_origins' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

test('événement : la note masquée est signalée, et n’est ni effacée ni remplacée', function () {
    $id = (int) DB::table('events')->insertGetId(['workspace_id' => $this->espace, 'external_ref' => 'zz-masque', 'nom' => 'ZZ Salon', 'type' => 'salon', 'demarche_note' => 'note privée', 'created_at' => now(), 'updated_at' => now()]);
    $url = "/api/v1/evenements/{$id}";
    $lue = $this->getJson($url)->assertOk()->assertJsonPath('demarche_note', null)->assertJsonPath('demarche_note_masquee', true)->assertJsonPath('demarche_note_presente', true);

    foreach ([null, '', 'autre'] as $envoyee) {
        $this->patchJson("{$url}/demarche", ['participation' => 'repere', 'demarche_note' => $envoyee], ['If-Match' => $this->getJson($url)->json('version')])->assertOk();
        expect(DB::table('events')->where('id', $id)->value('demarche_note'))->toBe('note privée');
    }
    expect($lue->json('version'))->toBeString();
});

test('fédération : la note masquée est signalée, et reste en place', function () {
    DB::table('federations')->insert(['company_id' => $this->fiche, 'workspace_id' => $this->espace, 'famille' => 'ordre', 'niveau' => 'national', 'pertinence' => 'haute', 'contactabilite' => 'aucun_contact', 'partenariat_note' => 'note privée']);
    $url = "/api/v1/federations/{$this->fiche}";
    $this->getJson($url)->assertOk()->assertJsonPath('partenariat_note', null)->assertJsonPath('partenariat_note_masquee', true)->assertJsonPath('partenariat_note_presente', true);
    $this->patchJson("{$url}/demarche", ['partenariat_note' => null])->assertOk();
    expect(DB::table('federations')->where('company_id', $this->fiche)->value('partenariat_note'))->toBe('note privée');
});

test('personne : l’adresse et le numéro masqués, renvoyés tels quels, ne remplacent pas les vrais', function () {
    $id = (int) DB::table('contacts')->insertGetId(['workspace_id' => $this->espace, 'company_id' => $this->fiche, 'last_name' => 'Exemple', 'first_name' => 'Jeanne',
        'email' => 'jeanne@masque.example.test', 'phone' => '+33100000001', 'discovery_source' => 'test', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]);
    $lu = $this->getJson("/api/v1/contacts/{$id}")->assertOk()->json();

    $this->patchJson("/api/v1/crm/contacts/{$id}", ['first_name' => 'Jeannette', 'email' => $lu['email'], 'phone' => $lu['phone']])->assertOk();
    $ligne = DB::table('contacts')->where('id', $id)->whereNull('deleted_at')->first();
    expect($ligne->first_name)->toBe('Jeannette')->and($ligne->email)->toBe('jeanne@masque.example.test')->and($ligne->phone)->toBe('+33100000001');

    // Un masque qui ne correspond plus (adresse changée entre-temps) est refusé, jamais enregistré.
    $this->patchJson("/api/v1/crm/contacts/{$id}", ['email' => 'z***@masque.example.test'])->assertStatus(422);
    $this->patchJson("/api/v1/crm/contacts/{$id}", ['phone' => '+330******99'])->assertStatus(422);
    // Une nouvelle adresse tapée en entier reste une correction.
    $this->patchJson("/api/v1/crm/contacts/{$id}", ['email' => 'nouvelle@masque.example.test'])->assertOk();
    expect(DB::table('contacts')->where('id', $id)->whereNull('deleted_at')->value('email'))->toBe('nouvelle@masque.example.test');
});

test('entreprise : le numéro masqué renvoyé ne remplace pas le vrai', function () {
    $lu = $this->getJson("/api/v1/companies/{$this->fiche}")->assertOk()->json('phone');
    $this->putJson("/api/v1/companies/{$this->fiche}", ['phone' => $lu, 'priority' => 'haute'])->assertOk();
    $ligne = DB::table('companies')->where('id', $this->fiche)->whereNull('deleted_at')->first();
    expect($ligne->priority)->toBe('haute')->and($ligne->phone)->toBe('+33100000000');
    $this->putJson("/api/v1/companies/{$this->fiche}", ['phone' => '+331******99'])->assertStatus(422);
});

test('journaliste : ce qui a été reçu masqué, renvoyé tel quel, ne remplace ni ne vide rien', function () {
    $id = (int) DB::table('journalists')->insertGetId(['workspace_id' => $this->espace, 'first_name' => 'Julie', 'last_name' => 'Exemple',
        'email' => 'julie@masque.example.test', 'phone' => '+33100000002', 'linkedin_slug' => 'zz-masque-julie']);
    $lu = $this->getJson("/api/v1/journalists/{$id}")->assertOk()->json('data');

    $this->patchJson("/api/v1/journalists/{$id}", ['role' => 'Pigiste', 'email' => $lu['email'], 'phone' => $lu['phone'], 'linkedin_url' => null])->assertOk();
    $ligne = DB::table('journalists')->where('id', $id)->whereNull('deleted_at')->first();
    expect($ligne->role)->toBe('Pigiste')->and($ligne->email)->toBe('julie@masque.example.test')
        ->and($ligne->phone)->toBe('+33100000002')->and($ligne->linkedin_slug)->toBe('zz-masque-julie');
    $this->patchJson("/api/v1/journalists/{$id}", ['email' => 'z***@masque.example.test'])->assertStatus(422);
});
