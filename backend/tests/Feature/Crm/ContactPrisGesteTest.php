<?php

/** « J'ai pris contact aujourd'hui » : une ligne par fiche et par jour de Paris, annulable sans rien effacer. Données fictives. */

use App\Crm\Gestes\ContactPris;
use App\Crm\Taxonomy;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'UTC'));
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-cpg', 'name' => 'Espace', 'settings' => []])->id;
    $this->fiche = cpgFiche('companies', $this->espace, ['siren' => '900000970', 'denomination' => 'ZZ TEST', 'signals' => '{}']);
    $this->actingAs($this->moi = cpgActeur($this->espace, 'operator'));
});

afterEach(fn () => Carbon::setTestNow());

function cpgActeur(string $espace, string $role): User
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $espace, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);
    DB::table('user_workspaces')->insertOrIgnore(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role, 'invited_at' => now(), 'joined_at' => now()]);

    return $u;
}

/** @param array<string, mixed> $champs */
function cpgFiche(string $table, string $espace, array $champs): int
{
    return (int) DB::table($table)->insertGetId($champs + ['workspace_id' => $espace, 'created_at' => now(), 'updated_at' => now()]);
}

function cpgNoter(string $sujet, int $id, array $plus = [])
{
    return test()->postJson('/api/v1/crm/contacts-pris', ['sujet' => $sujet, 'id' => $id] + $plus);
}

function cpgLignes(): int
{
    return DB::table('activities')->where('kind', 'contact_pris')->count();
}

it('note une seule fois par jour de Paris, avec l’auteur et une trace au journal', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-02 22:59:00', 'UTC')); // 23 h 59 à Paris
    $premier = cpgNoter('entreprise', $this->fiche)->assertStatus(201)->assertJsonPath('deja_note', false)->assertJsonPath('data.par_moi', true);
    cpgNoter('entreprise', $this->fiche)->assertOk()->assertJsonPath('deja_note', true)->assertJsonPath('data.id', $premier->json('data.id'));
    expect(cpgLignes())->toBe(1)->and(DB::table('business_events')->where('action', 'contacts.pris')->count())->toBe(1);
    Carbon::setTestNow(Carbon::parse('2027-01-02 23:01:00', 'UTC')); // le lendemain à Paris
    cpgNoter('entreprise', $this->fiche)->assertStatus(201);
    expect(cpgLignes())->toBe(2)->and(Taxonomy::ACTIVITY_KINDS)->toContain('contact_pris');
});

it('annule sans rien effacer, rend le précédent, et laisse renoter', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-01 10:00:00', 'UTC'));
    $hier = cpgNoter('entreprise', $this->fiche)->json('data.id');
    Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'UTC'));
    $id = cpgNoter('entreprise', $this->fiche)->json('data.id');
    $this->postJson("/api/v1/crm/contacts-pris/{$id}/annuler")->assertOk()->assertJsonPath('data.id', $hier);
    $trace = DB::table('activities')->where('id', $id)->value('payload');
    Carbon::setTestNow(Carbon::parse('2027-01-02 11:00:00', 'UTC'));
    $this->postJson("/api/v1/crm/contacts-pris/{$id}/annuler")->assertOk()->assertJsonPath('data.id', $hier);
    expect(DB::table('activities')->where('id', $id)->value('payload'))->toBe($trace)->and($trace)->toContain('annule_par')
        ->and(DB::table('business_events')->where('action', 'contacts.pris_annule')->count())->toBe(1);
    $neuf = cpgNoter('entreprise', $this->fiche)->assertStatus(201)->json('data.id');
    expect(cpgLignes())->toBe(3)
        ->and(ContactPris::pour($this->espace, 'entreprise', [$this->fiche])[$this->fiche]['id'])->toBe($neuf);
});

it('refuse une fiche, une personne ou un journaliste qui a refusé, sans rien écrire', function () {
    $contact = cpgFiche('contacts', $this->espace, ['company_id' => $this->fiche, 'last_name' => 'Exemple', 'email' => 'alice@example.test',
        'discovery_source' => 'site', 'sources' => '["site"]', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b']);
    $journaliste = cpgFiche('journalists', $this->espace, ['last_name' => 'Exemple', 'opt_out' => true]);
    cpgNoter('journaliste', $journaliste)->assertStatus(422)->assertJsonPath('error', 'opposition');
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'alice@example.test'), 'scope' => 'business', 'source' => 'site', 'created_at' => now()]);
    cpgNoter('entreprise', $this->fiche, ['contact_id' => $contact])->assertStatus(422)->assertJsonPath('error', 'opposition');
    cpgNoter('entreprise', $this->fiche)->assertStatus(422)->assertJsonPath('error', 'opposition');
    expect(cpgLignes())->toBe(0);
});

it('ne prend jamais une lecture impossible pour un accord', function () {
    DB::statement('ALTER TABLE envoi_oppositions RENAME TO envoi_oppositions_absente');
    cpgNoter('journaliste', cpgFiche('journalists', $this->espace, ['last_name' => 'Exemple', 'email' => 'paul@example.test']))
        ->assertStatus(503)->assertJsonPath('error', 'opposition_illisible');
    expect(cpgLignes())->toBe(0);
});

it('répond « mise à jour en cours » tant que la base refuse la nature', function () {
    DB::statement("ALTER TABLE activities DROP CONSTRAINT activities_kind_check, ADD CONSTRAINT activities_kind_check CHECK (kind IS DISTINCT FROM 'contact_pris')");
    cpgNoter('entreprise', $this->fiche)->assertStatus(503)->assertJsonPath('error', 'mise_a_jour_en_cours');
});

it('ne sort pas de l’espace, du droit ni de la fiche', function () {
    $autre = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-cpg-b', 'name' => 'B', 'settings' => []])->id;
    $ailleurs = cpgFiche('companies', $autre, ['siren' => '900000971', 'denomination' => 'ZZ B', 'signals' => '{}']);
    cpgNoter('entreprise', $ailleurs)->assertNotFound();
    cpgNoter('journaliste', cpgFiche('journalists', $this->espace, ['last_name' => 'Retiré', 'deleted_at' => now()]))->assertNotFound();
    cpgNoter('entreprise', $this->fiche, ['contact_id' => 999999])->assertStatus(422)->assertJsonPath('error', 'contact_hors_fiche');
    $this->postJson('/api/v1/crm/contacts-pris/999999/annuler')->assertNotFound();
    $this->actingAs(cpgActeur($this->espace, 'viewer'));
    cpgNoter('entreprise', $this->fiche)->assertForbidden();
    expect(cpgLignes())->toBe(0);
});

it('écrit le candidat dans son espace, pour ses membres seulement', function () {
    $vivier = (string) Workspace::where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id');
    $candidat = cpgFiche('candidates', $vivier, ['last_name' => 'Exemple', 'relation_type' => 'candidat_commercial']);
    cpgNoter('candidat', $candidat)->assertForbidden();
    DB::table('user_workspaces')->insert(['user_id' => $this->moi->id, 'workspace_id' => $vivier, 'role_slug' => 'operator', 'invited_at' => now(), 'joined_at' => now()]);
    setPermissionsTeamId($vivier);
    $this->moi->assignRole('operator');
    $id = cpgNoter('candidat', $candidat)->assertStatus(201)->json('data.id');
    expect(DB::table('activities')->where('id', $id)->value('workspace_id'))->toBe($vivier);
    $this->postJson("/api/v1/crm/contacts-pris/{$id}/annuler")->assertOk()->assertJsonPath('data', null);
});
