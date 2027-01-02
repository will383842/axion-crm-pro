<?php

/** « J'ai pris contact aujourd'hui » : une ligne par fiche et par jour de Paris, annulable sans rien effacer. Données fictives. */

use App\Crm\Gestes\ContactPris;
use App\Crm\Rgpd\SiteGdprService;
use App\Crm\Taxonomy;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Rgpd\DonneesDeTiers;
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

it('refuse un média dont le SIREN, le numéro ou la fiche liée sont opposés', function (string $voie) {
    $media = cpgFiche('media', $this->espace, ['name' => 'ZZ Média', 'media_type' => 'radio', 'company_id' => $this->fiche] + match ($voie) {
        'numéro' => ['phone' => '01.99.00.00.01'],
        'SIREN' => ['siren' => '900000972'],
        default => [],
    });
    match ($voie) {
        'numéro' => DB::table('opt_out')->insert(['phone' => '+33199000001', 'scope' => 'business', 'source' => 'site', 'created_at' => now()]),
        'SIREN' => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->espace, 'portee' => 'organisation',
            'empreinte' => RegistreOppositionManuel::empreinte('900000972'), 'valeur' => '900000972', 'motif' => 'test', 'auteur' => 'test']),
        default => [
            DB::table('companies')->where('id', $this->fiche)->update(['email_generic' => 'redaction@example.test']),
            DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'redaction@example.test'), 'scope' => 'business', 'source' => 'site', 'created_at' => now()]),
        ],
    };
    cpgNoter('media', $media)->assertStatus(422)->assertJsonPath('error', 'opposition');
    expect(cpgLignes())->toBe(0);
})->with(['numéro', 'SIREN', 'fiche liée']);

it('note un média et un événement sans refus', function () {
    $media = cpgFiche('media', $this->espace, ['name' => 'ZZ Média', 'media_type' => 'radio']);
    $evenement = cpgFiche('events', $this->espace, ['external_ref' => 'zz-cpg', 'nom' => 'ZZ Salon', 'type' => 'salon']);
    cpgNoter('media', $media)->assertStatus(201);
    cpgNoter('evenement', $evenement)->assertStatus(201);
    expect(DB::table('activities')->where('kind', 'contact_pris')->orderBy('id')->pluck('subject_type')->all())->toBe(['media', 'event']);
});

it('refuse un podcast dont un contact publié est opposé', function () {
    $media = cpgFiche('media', $this->espace, ['name' => 'ZZ Émission', 'media_type' => 'podcast']);
    cpgFiche('media_podcasts', $this->espace, ['media_id' => $media, 'releve_le' => '2027-01-01', 'email' => 'emission@example.test']);
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'emission@example.test'), 'scope' => 'business', 'source' => 'site', 'created_at' => now()]);
    cpgNoter('media', $media)->assertStatus(422)->assertJsonPath('error', 'opposition');
    expect(cpgLignes())->toBe(0);
});

it('garde la personne et sa clé sur la ligne', function () {
    $cle = hash('sha256', 'cpg-personne');
    $contact = cpgFiche('contacts', $this->espace, ['company_id' => $this->fiche, 'last_name' => 'Exemple', 'person_key' => $cle,
        'discovery_source' => 'site', 'sources' => '["site"]', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b']);
    $id = cpgNoter('entreprise', $this->fiche, ['contact_id' => $contact])->assertStatus(201)->json('data.id');
    $ligne = DB::table('activities')->where('id', $id)->first();
    expect((int) $ligne->contact_id)->toBe($contact)->and($ligne->person_key)->toBe($cle);
});

it('laisse un collègue annuler, dit qui, et ne le livre pas dans l’accès aux données de la personne', function () {
    config(['crm.ingest.business_workspace' => 'ws-cpg']);
    $cle = hash('sha256', 'cpg-personne');
    $contact = cpgFiche('contacts', $this->espace, ['company_id' => $this->fiche, 'last_name' => 'Exemple', 'email' => 'alice@example.test', 'person_key' => $cle,
        'discovery_source' => 'site', 'sources' => '["site"]', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b']);
    $id = cpgNoter('entreprise', $this->fiche, ['contact_id' => $contact])->json('data.id');
    $this->actingAs($collegue = cpgActeur($this->espace, 'operator'));
    $this->postJson("/api/v1/crm/contacts-pris/{$id}/annuler")->assertOk()->assertJsonPath('data', null);
    $ligne = DB::table('activities')->where('id', $id)->first();
    expect(json_decode((string) $ligne->payload, true)['annule_par'])->toBe($collegue->id); // l'écran peut toujours le dire

    $acces = DonneesDeTiers::activite($ligne, 'alice@example.test', [$cle], [$contact]);
    $site = app(SiteGdprService::class)->export($cle, 'alice@example.test')['business']['activities'];
    expect($acces['payload'])->toHaveKey('annule_le')->not->toHaveKey('annule_par')
        ->and($site)->toHaveCount(1)
        ->and(json_decode((string) $site[0]['payload'], true))->toHaveKey('annule_le')->not->toHaveKey('annule_par');
});
