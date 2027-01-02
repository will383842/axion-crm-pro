<?php

/** Lecteurs d'`activities` : un contact annulé est montré comme annulé, jamais comme valable. Données fictives. */

use App\Crm\Gestes\ContactPris;
use App\Crm\Rgpd\SiteGdprService;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Rgpd\GdprPortabilityService;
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
    $this->espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-cpl', 'name' => 'Espace', 'settings' => []])->id;
    $this->moi = User::create(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $this->espace, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($this->espace);
    $this->moi->assignRole('operator');
    DB::table('user_workspaces')->insert(['user_id' => $this->moi->id, 'workspace_id' => $this->espace, 'role_slug' => 'operator', 'invited_at' => now(), 'joined_at' => now()]);
    $this->actingAs($this->moi);
});

afterEach(fn () => Carbon::setTestNow());

/** @param array<string, mixed> $champs */
function cplFiche(string $table, array $champs): int
{
    return (int) DB::table($table)->insertGetId($champs + ['workspace_id' => test()->espace, 'created_at' => now(), 'updated_at' => now()]);
}

/** Un contact annulé puis un valable, sur la même fiche. @return array{0: int, 1: int} */
function cplAnnulePuisValable(string $sujet, int $id, ?int $contact = null): array
{
    $geste = new ContactPris;
    $annule = $geste->noter(test()->espace, $sujet, $id, $contact, test()->moi->id)['data']['id'];
    $geste->annuler(test()->espace, $annule, test()->moi->id);

    return [$annule, $geste->noter(test()->espace, $sujet, $id, $contact, test()->moi->id)['data']['id']];
}

/** @param list<array<string, mixed>> $lignes */
function cplVerifier(array $lignes, int $annule, int $valable): void
{
    $par = collect($lignes)->keyBy('id');
    expect($par[$annule]['annule_le'])->not->toBeNull()->and($par[$valable]['annule_le'])->toBeNull();
}

/** @return array{cle: string, entreprise: int, contact: int} */
function cplPersonne(): array
{
    $cle = hash('sha256', 'zz-cpl');
    $entreprise = cplFiche('companies', ['siren' => '900000980', 'denomination' => 'ZZ TEST', 'signals' => '{}']);
    $contact = cplFiche('contacts', ['company_id' => $entreprise, 'last_name' => 'Exemple', 'email' => 'alice@example.test', 'person_key' => $cle,
        'discovery_source' => 'site', 'sources' => '["site"]', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b']);

    return ['cle' => $cle, 'entreprise' => $entreprise, 'contact' => $contact];
}

it('dit « annulé » dans les échanges d’un média et d’un journaliste', function () {
    $media = cplFiche('media', ['name' => 'ZZ Gazette', 'media_type' => 'presse_hebdo']);
    [$a, $v] = cplAnnulePuisValable('media', $media);
    cplVerifier($this->getJson("/api/v1/media/{$media}")->assertOk()->json('timeline'), $a, $v);

    $journaliste = cplFiche('journalists', ['last_name' => 'Exemple']);
    [$a, $v] = cplAnnulePuisValable('journaliste', $journaliste);
    cplVerifier($this->getJson("/api/v1/journalists/{$journaliste}")->assertOk()->json('timeline'), $a, $v);
    $this->getJson('/api/v1/presse/envois')->assertOk()->assertJsonPath('meta.total', 0);
});

it('dit « annulé » dans l’historique d’un événement et d’une fédération', function () {
    $evenement = cplFiche('events', ['external_ref' => 'zz-cpl', 'nom' => 'ZZ Salon', 'type' => 'salon']);
    [$a, $v] = cplAnnulePuisValable('evenement', $evenement);
    cplVerifier($this->getJson("/api/v1/evenements/{$evenement}")->assertOk()->json('historique'), $a, $v);

    $federation = cplFiche('companies', ['siren' => '900000981', 'denomination' => 'ZZ Fédération', 'entity_nature' => 'federation', 'signals' => '{}']);
    DB::table('federations')->insert(['company_id' => $federation, 'workspace_id' => $this->espace, 'famille' => 'federation_syndicat_pro', 'niveau' => 'national', 'pertinence' => 'haute', 'contactabilite' => 'email_verifie']);
    [$a, $v] = cplAnnulePuisValable('entreprise', $federation);
    cplVerifier($this->getJson("/api/v1/federations/{$federation}")->assertOk()->json('historique'), $a, $v);
});

it('ne met que le contact valable dans la chronologie, et dit « annulé » dans les historiques complets', function () {
    $p = cplPersonne();
    [$a, $v] = cplAnnulePuisValable('entreprise', $p['entreprise'], $p['contact']);
    $chrono = $this->getJson("/api/v1/crm/persons/{$p['cle']}/chronologie")->assertOk()->json('data');
    expect(array_column($chrono, 'id'))->toBe([(string) $v])->and($chrono[0]['titre'])->toBe('Contact pris');
    cplVerifier($this->getJson("/api/v1/crm/persons/{$p['cle']}/timeline")->assertOk()->json('data'), $a, $v);

    $personne = cplFiche('personnes', ['person_key' => $p['cle'], 'email' => 'alice@example.test', 'premiere_source' => 'newsletter', 'premiere_source_at' => now(), 'legal_basis' => 'legitimate_interest_b2b']);
    cplVerifier($this->getJson("/api/v1/crm/personnes/{$personne}")->assertOk()->json('timeline'), $a, $v);
});

it('remet à la personne ses contacts annulés comme tels, sans le collègue qui a annulé', function () {
    $p = cplPersonne();
    [$a, $v] = cplAnnulePuisValable('entreprise', $p['entreprise'], $p['contact']);
    config(['crm.ingest.business_workspace' => 'ws-cpl']);

    DB::table('rgpd_requests')->insert(['workspace_id' => $this->espace, 'type' => 'portability', 'status' => 'pending', 'subject_email' => 'alice@example.test',
        'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $service = app(GdprPortabilityService::class);
    $acces = (string) $service->retrieve($service->export('alice@example.test')['token']);
    $site = app(SiteGdprService::class)->export($p['cle'], 'alice@example.test');
    foreach ([$acces, $site] as $export) {
        $json = is_string($export) ? $export : json_encode($export, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        expect($json)->toContain('Contact pris (annulé)')->toContain('annule_le')->not->toContain('annule_par')->not->toContain($this->moi->id);
        expect(substr_count($json, 'Contact pris (annulé)'))->toBe(1);
    }
});
