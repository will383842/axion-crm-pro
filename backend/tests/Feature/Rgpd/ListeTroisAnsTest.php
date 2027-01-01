<?php

use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.liste_trois_ans.enabled' => true, 'crm.liste_trois_ans.report_mois' => 12]);
    $this->seed(PermissionsAndRolesSeeder::class);
    Carbon::setTestNow(CarbonImmutable::parse('2027-01-15 10:00:00', 'UTC'));
    $this->a = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-3a-a', 'name' => 'Espace A', 'settings' => []]);
    $this->b = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-3a-b', 'name' => 'Espace B', 'settings' => []]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function troisAnsActeur(string $ws, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($ws);
    $u->assignRole($role);
    DB::table('user_workspaces')->insertOrIgnore(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => $role, 'invited_at' => now(), 'joined_at' => now()]);

    return $u;
}

/** @param array<string,mixed> $plus */
function troisAnsFiche(string $ws, array $plus = []): int
{
    $entreprise = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $ws, 'siren' => (string) random_int(100000000, 999999999), 'denomination' => 'Société Factice',
        'discovery_source' => 'site', 'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}',
        'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return (int) DB::table('contacts')->insertGetId($plus + [
        'workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => 'Camille', 'last_name' => 'Exemple ' . Str::random(6),
        'email' => Str::random(10) . '@example.test', 'created_at' => '2020-05-01 00:00:00+00', 'updated_at' => '2020-05-01 00:00:00+00',
    ]);
}

function troisAnsPreparer(): void
{
    expect(Artisan::call('crm:conservation:liste-trois-ans'))->toBe(0);
}

/** @return list<int> */
function troisAnsRetenus(string $ws): array
{
    return DB::table('liste_trois_ans')->where('workspace_id', $ws)->where('retenu', true)->whereNotNull('dernier_contact_le')
        ->orderBy('contact_id')->pluck('contact_id')->map(static fn ($i): int => (int) $i)->all();
}

function troisAnsGeste(string $ws, int $contact, string $geste): void
{
    test()->postJson("/api/v1/rgpd/sans-contact/{$contact}/{$geste}")->assertOk();
}

it('retient une fiche ancienne sans aucun échange, datée de sa création', function () {
    $ancienne = troisAnsFiche($this->a->id);
    troisAnsFiche($this->a->id, ['created_at' => '2025-01-01 00:00:00+00']);
    troisAnsPreparer();

    expect(troisAnsRetenus($this->a->id))->toBe([$ancienne])
        ->and(DB::table('liste_trois_ans')->where('contact_id', $ancienne)->value('nature'))->toBe('creation');
});

it('la limite est de trois ans exactement', function () {
    $passee = troisAnsFiche($this->a->id, ['created_at' => '2024-01-14 09:00:00+00']);
    troisAnsFiche($this->a->id, ['created_at' => '2024-01-16 09:00:00+00']);
    troisAnsPreparer();

    expect(troisAnsRetenus($this->a->id))->toBe([$passee]);
});

it('un fait récent sort la personne de la liste', function (string $cas) {
    $email = 'jumelle@example.test';
    $id = troisAnsFiche($this->a->id, ['email' => $email]);
    $ws = $this->a->id;
    $le = '2026-06-01 00:00:00+00';
    match ($cas) {
        'echange' => DB::table('contacts')->where('id', $id)->update(['dernier_echange_initiative_at' => $le]),
        'rendez-vous' => DB::table('activities')->insert(['workspace_id' => $ws, 'contact_id' => $id, 'type' => 'meeting', 'kind' => 'calendly_completed', 'occurred_at' => $le]),
        'appel' => DB::table('activities')->insert(['workspace_id' => $ws, 'contact_id' => $id, 'type' => 'call', 'kind' => 'call', 'occurred_at' => $le]),
        'contrat' => DB::table('deals')->insert(['workspace_id' => $ws, 'company_id' => DB::table('contacts')->where('id', $id)->value('company_id'), 'primary_contact_id' => $id, 'updated_at' => $le]),
        'demande' => DB::table('rgpd_requests')->insert(['workspace_id' => $ws, 'type' => 'access', 'status' => 'done', 'subject_email' => $email, 'requested_at' => $le, 'metadata' => '{}']),
        'autre fiche, même adresse' => troisAnsFiche($ws, ['email' => $email, 'dernier_echange_initiative_at' => $le]),
    };
    troisAnsPreparer();

    expect(troisAnsRetenus($ws))->not->toContain($id);
})->with(['echange', 'rendez-vous', 'appel', 'contrat', 'demande', 'autre fiche, même adresse']);

it('une note interne ou une collecte ne sont pas un contact', function () {
    $id = troisAnsFiche($this->a->id);
    foreach (['note', 'scraped', 'enriched'] as $kind) {
        DB::table('activities')->insert(['workspace_id' => $this->a->id, 'contact_id' => $id, 'type' => $kind, 'kind' => $kind, 'occurred_at' => now()]);
    }
    troisAnsPreparer();

    expect(troisAnsRetenus($this->a->id))->toBe([$id]);
});

it('une date inconnue est comptée à part, jamais retenue en silence', function () {
    troisAnsFiche($this->a->id, ['created_at' => '1970-01-01 00:00:00+00']);
    troisAnsPreparer();

    expect(troisAnsRetenus($this->a->id))->toBe([]);
    $this->actingAs(troisAnsActeur($this->a->id, 'owner'))->getJson('/api/v1/rgpd/sans-contact')
        ->assertOk()->assertJsonPath('meta.sans_date', 1)->assertJsonPath('meta.total', 0);
});

it('l’espace voisin reste invisible', function () {
    $mienne = troisAnsFiche($this->a->id);
    $voisine = troisAnsFiche($this->b->id);
    troisAnsPreparer();
    $this->actingAs(troisAnsActeur($this->a->id, 'owner'));

    expect($this->getJson('/api/v1/rgpd/sans-contact')->assertOk()->json('data.*.contact_id'))->toBe([$mienne]);
    $this->postJson("/api/v1/rgpd/sans-contact/{$voisine}/garder")->assertNotFound();
});

it('réserve l’écran au propriétaire et à l’administrateur, l’effacement au propriétaire', function () {
    $id = troisAnsFiche($this->a->id);
    troisAnsPreparer();

    foreach (['operator', 'viewer'] as $role) {
        $this->actingAs(troisAnsActeur($this->a->id, $role));
        $this->getJson('/api/v1/rgpd/sans-contact')->assertForbidden();
        $this->postJson("/api/v1/rgpd/sans-contact/{$id}/garder")->assertForbidden();
    }
    $this->actingAs(troisAnsActeur($this->a->id, 'admin'));
    $this->getJson('/api/v1/rgpd/sans-contact')->assertOk()->assertJsonPath('peut_effacer', false);
    $this->postJson("/api/v1/rgpd/sans-contact/{$id}/effacer")->assertForbidden();
    expect(DB::table('rgpd_requests')->count())->toBe(0);
});

it('« Garder » retire la personne un an, puis elle revient', function () {
    $id = troisAnsFiche($this->a->id);
    troisAnsPreparer();
    $u = troisAnsActeur($this->a->id, 'admin');
    $this->actingAs($u);
    troisAnsGeste($this->a->id, $id, 'garder');

    expect($this->getJson('/api/v1/rgpd/sans-contact')->json('data'))->toBe([]);
    $ligne = DB::table('liste_trois_ans')->where('contact_id', $id)->first();
    expect($ligne->decision)->toBe('garder')->and($ligne->decide_par)->toBe($u->id)->and($ligne->reparait_le)->toBe('2028-01-15');

    Carbon::setTestNow('2028-01-14 10:00:00');
    troisAnsPreparer();
    expect($this->getJson('/api/v1/rgpd/sans-contact')->json('data'))->toBe([]);

    Carbon::setTestNow('2028-01-16 10:00:00');
    troisAnsPreparer();
    expect($this->getJson('/api/v1/rgpd/sans-contact')->json('data.*.contact_id'))->toBe([$id]);
});

it('ni la commande ni l’écran ne modifient ni n’effacent une personne ; « Effacer » ouvre la demande existante', function () {
    $id = troisAnsFiche($this->a->id);
    $autre = troisAnsFiche($this->a->id, ['email' => null]);
    $avant = DB::table('contacts')->orderBy('id')->get()->toJson();
    troisAnsPreparer();
    $this->actingAs(troisAnsActeur($this->a->id, 'owner'));
    $this->getJson('/api/v1/rgpd/sans-contact')->assertOk();

    $this->postJson("/api/v1/rgpd/sans-contact/{$autre}/effacer")->assertStatus(422);
    $demande = $this->postJson("/api/v1/rgpd/sans-contact/{$id}/effacer")->assertOk()->json('demande_id');
    troisAnsGeste($this->a->id, $autre, 'marquer');

    expect(DB::table('contacts')->orderBy('id')->get()->toJson())->toBe($avant)
        ->and(DB::table('opt_out')->count())->toBe(0)
        ->and(DB::table('rgpd_requests')->where('id', $demande)->value('status'))->toBe('pending')
        ->and(DB::table('rgpd_requests')->where('id', $demande)->value('type'))->toBe('erasure')
        ->and($this->getJson('/api/v1/rgpd/sans-contact')->json('data'))->toBe([])
        ->and($this->getJson('/api/v1/rgpd/sans-contact?vue=marquees')->json('data.*.contact_id'))->toBe([$autre]);
});

it('un échange arrivé après la préparation retire la ligne et refuse le geste', function () {
    $id = troisAnsFiche($this->a->id);
    troisAnsPreparer();
    DB::table('contacts')->where('id', $id)->update(['dernier_echange_initiative_at' => now()]);
    $this->actingAs(troisAnsActeur($this->a->id, 'owner'));

    expect($this->getJson('/api/v1/rgpd/sans-contact')->json('data'))->toBe([]);
    $this->postJson("/api/v1/rgpd/sans-contact/{$id}/effacer")->assertStatus(409);
    expect(DB::table('rgpd_requests')->count())->toBe(0);

    Carbon::setTestNow('2027-02-01 06:20:00');
    troisAnsPreparer();
    expect(troisAnsRetenus($this->a->id))->toBe([]);
});

it('sonne la cloche une fois par mois, sans nom, pour propriétaire et administrateur', function () {
    troisAnsFiche($this->a->id);
    troisAnsActeur($this->a->id, 'owner');
    troisAnsActeur($this->a->id, 'admin');
    troisAnsActeur($this->a->id, 'operator');
    troisAnsPreparer();
    troisAnsPreparer();

    $cloches = DB::table('notifications')->where('type', 'rgpd.liste_trois_ans')->get();
    expect($cloches)->toHaveCount(2)->and($cloches[0]->body)->not->toContain('Camille')->and($cloches[0]->action_url)->toBe('/rgpd/sans-contact');
});

it('interrupteur éteint : rien n’est préparé et aucun geste n’est accepté', function () {
    $id = troisAnsFiche($this->a->id);
    expect((require config_path('crm.php'))['liste_trois_ans']['enabled'])->toBeFalse();
    config(['crm.liste_trois_ans.enabled' => false]);
    troisAnsPreparer();
    $this->actingAs(troisAnsActeur($this->a->id, 'owner'));

    expect(DB::table('liste_trois_ans')->count())->toBe(0);
    $this->getJson('/api/v1/rgpd/sans-contact')->assertOk()->assertJsonPath('actif', false);
    $this->postJson("/api/v1/rgpd/sans-contact/{$id}/garder")->assertStatus(409);
});
