<?php

use App\Crm\Conservation\DernierContact;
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
use Tests\Support\SollicitationsFixtures;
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
        'contrat' => DB::table('deals')->insert(['workspace_id' => $ws, 'company_id' => DB::table('contacts')->where('id', $id)->value('company_id'), 'primary_contact_id' => $id, 'etape' => 'devis', 'updated_at' => $le]),
        'demande' => DB::table('rgpd_requests')->insert(['workspace_id' => $ws, 'type' => 'access', 'status' => 'done', 'subject_email' => $email, 'requested_at' => $le, 'metadata' => '{}']),
        'autre fiche, même adresse' => troisAnsFiche($ws, ['email' => $email, 'dernier_echange_initiative_at' => $le]),
    };
    troisAnsPreparer();

    expect(troisAnsRetenus($ws))->not->toContain($id);
})->with(['echange', 'rendez-vous', 'appel', 'contrat', 'demande', 'autre fiche, même adresse']);

/** Une réponse reçue par courriel, sans séquence : seule l'empreinte de l'adresse la relie à la personne. */
function troisAnsReponse(string $ws, string $email, string $le, string $classe = 'reponse_humaine'): int
{
    $evenement = (int) DB::table('envoi_evenements')->insertGetId([
        'workspace_id' => $ws, 'boite' => 'zz', 'uid_validity' => 1, 'uid' => random_int(1, 2_000_000_000), 'empreinte_message' => hash('sha256', (string) Str::uuid()),
        'classe' => $classe, 'statut' => 'a_rattacher', 'empreinte_expediteur' => hash('sha256', $email), 'recu_le' => $le,
    ]);

    return (int) DB::table('envoi_reponses')->insertGetId([
        'workspace_id' => $ws, 'evenement_id' => $evenement, 'objet_chiffre' => 'x', 'extrait_chiffre' => 'x', 'expediteur_chiffre' => 'x',
        'empreinte_expediteur' => hash('sha256', $email), 'recue_le' => $le, 'conserver_jusqu_au' => '2029-01-01',
    ]);
}

it('un fait venu de la personne compte, même sans lien direct avec la fiche', function (string $cas) {
    $email = 'retour@example.test';
    $ws = $this->a->id;
    $id = troisAnsFiche($ws, ['email' => $email, 'person_key' => 'cle-factice']);
    $le = '2026-06-01 00:00:00+00';
    match ($cas) {
        'réponse reçue par courriel' => troisAnsReponse($ws, $email, $le),
        'réponse d’une autre adresse, reliée à la main' => DB::table('envoi_reponses_classements')->insert([
            'workspace_id' => $ws, 'reponse_id' => troisAnsReponse($ws, 'ailleurs@example.test', $le), 'geste' => 'fiche', 'classement' => 'a_rattacher',
            'confiance' => 100, 'auteur' => 'humain', 'contact_id' => $id]),
        'refus des envois' => DB::table('opt_out')->insert(['email_hash' => hash('sha256', $email), 'scope' => 'business', 'source' => 'essai', 'created_at' => $le]),
        'formulaire rangé sous la clé de la personne' => DB::table('activities')->insert(['workspace_id' => $ws, 'person_key' => 'cle-factice', 'type' => 'form_submission', 'kind' => 'form_submission', 'occurred_at' => $le]),
        'relation LinkedIn acceptée' => DB::table('relations_linkedin')->insert(['workspace_id' => $ws, 'utilisateur_id' => troisAnsActeur($ws, 'owner')->id, 'profil_empreinte' => 'x', 'relation_le' => '2026-06-01', 'etat' => 'rattachee', 'contact_id' => $id, 'lot' => (string) Str::uuid()]),
    };
    troisAnsPreparer();

    expect(troisAnsRetenus($ws))->toBe([]);
})->with(['réponse reçue par courriel', 'réponse d’une autre adresse, reliée à la main', 'refus des envois', 'formulaire rangé sous la clé de la personne', 'relation LinkedIn acceptée']);

it('ce qui vient de nous et reste sans réponse ne compte pas', function () {
    $ws = $this->a->id;
    $id = troisAnsFiche($ws);
    $hier = now()->subDay();
    $u = troisAnsActeur($ws, 'viewer');
    $entreprise = (int) DB::table('contacts')->where('id', $id)->value('company_id');
    SollicitationsFixtures::servie(['ws' => $ws, 'auteur' => $u->id], SollicitationsFixtures::sequence(['ws' => $ws]), [$entreprise, $id], (string) $hier);
    troisAnsReponse($ws, Str::lower((string) DB::table('contacts')->where('id', $id)->value('email')), (string) $hier, 'auto_reponse');
    foreach (['press_release_sent', 'press_followup', 'linkedin_message', 'intervention_proposee', 'partenariat_propose'] as $kind) {
        DB::table('activities')->insert(['workspace_id' => $ws, 'contact_id' => $id, 'type' => $kind, 'kind' => $kind, 'occurred_at' => $hier]);
    }
    DB::table('activities')->insert(['workspace_id' => $ws, 'contact_id' => $id, 'type' => 'email', 'occurred_at' => $hier]);
    DB::table('activities')->insert(['workspace_id' => $ws, 'contact_id' => $id, 'type' => 'task', 'kind' => 'task', 'occurred_at' => $hier, 'done_at' => $hier]);
    DB::table('deals')->insert(['workspace_id' => $ws, 'company_id' => $entreprise, 'primary_contact_id' => $id, 'etape' => 'contacte', 'updated_at' => $hier]);
    troisAnsPreparer();

    expect(troisAnsRetenus($ws))->toBe([$id])
        ->and(DB::table('liste_trois_ans')->where('contact_id', $id)->value('nature'))->toBe('creation');
});

it('un fait daté de travers rend la date inconnue : comptée à part, ni retenue ni oubliée', function (string $le) {
    $id = troisAnsFiche($this->a->id);
    DB::table('contacts')->where('id', $id)->update(['dernier_echange_initiative_at' => $le]);
    DB::table('activities')->insert(['workspace_id' => $this->a->id, 'contact_id' => $id, 'type' => 'call', 'kind' => 'call', 'occurred_at' => '2021-01-01 00:00:00+00']);
    troisAnsPreparer();

    expect(troisAnsRetenus($this->a->id))->toBe([])
        ->and(DB::table('liste_trois_ans')->where('contact_id', $id)->where('retenu', true)->whereNull('dernier_contact_le')->count())->toBe(1);
})->with(['1970-01-01 00:00:00+00', '2099-01-01 00:00:00+00']);

it('une demande d’effacement ouverte vaut pour toutes les fiches de la même adresse', function () {
    $une = troisAnsFiche($this->a->id, ['email' => 'jumelle@example.test']);
    $deux = troisAnsFiche($this->a->id, ['email' => 'jumelle@example.test']);
    troisAnsPreparer();
    expect(troisAnsRetenus($this->a->id))->toBe([$une, $deux]);
    $this->actingAs(troisAnsActeur($this->a->id, 'owner'));
    troisAnsGeste($this->a->id, $une, 'effacer');

    expect($this->getJson('/api/v1/rgpd/sans-contact')->json('data'))->toBe([]);
    $this->postJson("/api/v1/rgpd/sans-contact/{$deux}/effacer")->assertStatus(409);
    $this->postJson("/api/v1/rgpd/sans-contact/{$deux}/garder")->assertStatus(409);
    $this->postJson("/api/v1/rgpd/sans-contact/{$une}/garder")->assertStatus(409);
    expect(DB::table('rgpd_requests')->count())->toBe(1);
    Carbon::setTestNow('2027-02-01 06:40:00');
    troisAnsPreparer();
    expect(troisAnsRetenus($this->a->id))->toBe([]);
});

it('demande d’effacement close sans effacer la fiche : la personne revient plus tard, et se décide de nouveau', function () {
    $id = troisAnsFiche($this->a->id);
    troisAnsPreparer();
    $this->actingAs(troisAnsActeur($this->a->id, 'owner'));
    $demande = $this->postJson("/api/v1/rgpd/sans-contact/{$id}/effacer")->assertOk()->json('demande_id');
    DB::table('rgpd_requests')->where('id', $demande)->update(['status' => 'rejected', 'processed_at' => now()]);

    Carbon::setTestNow('2027-12-01 06:20:00');
    troisAnsPreparer();
    expect($this->getJson('/api/v1/rgpd/sans-contact')->json('data'))->toBe([]);
    $this->postJson("/api/v1/rgpd/sans-contact/{$id}/garder")->assertStatus(409);

    Carbon::setTestNow('2028-02-01 06:20:00');
    troisAnsPreparer();
    expect($this->getJson('/api/v1/rgpd/sans-contact')->json('data.*.contact_id'))->toBe([$id]);
    $this->postJson("/api/v1/rgpd/sans-contact/{$id}/effacer")->assertOk();
    expect(DB::table('rgpd_requests')->count())->toBe(2);
});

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

it('les fiches de même adresse se cherchent par la fonction prévue : sous le cloisonnement, une égalité directe relit toute la table', function () {
    expect(DernierContact::sql())->toContain('public.contacts_portant_adresse(')
        ->not->toMatch('/JOIN contacts x ON x\\.email/');
});

it('le retour arrière de la table est refusé dès qu’une décision existe, et rien n’est perdu', function () {
    $id = troisAnsFiche($this->a->id);
    troisAnsPreparer();
    DB::table('liste_trois_ans')->where('contact_id', $id)->update(['decision' => 'garder', 'reparait_le' => '2028-01-15']);

    expect(fn () => (require database_path('migrations/2026_12_30_000913_liste_trois_ans.php'))->down())->toThrow(RuntimeException::class);
    expect(DB::table('liste_trois_ans')->count())->toBe(1);
});
