<?php

/**
 * Lot G1-E (cahier #619, § 7) — fiche sur la page personne, appel, rappel, annonce `gestes_fiches`, export.
 * Les cas de cloisonnement sont joués sous le rôle applicatif (`SET LOCAL ROLE`) ET sous le propriétaire.
 * Rien ne part : `Mail::fake()`, aucune table `envoi_*`. Données fictives (example.test).
 */

use App\Crm\Identite\CleDePersonne;
use App\Crm\Taxonomy;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Rgpd\GdprPortabilityService;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    config(['crm.console_v2' => true, 'crm.person_key.secret' => str_repeat('g1e-', 10)]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espaceA = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-fg-a', 'name' => 'Espace A', 'settings' => []]);
    $this->espaceB = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-fg-b', 'name' => 'Espace B', 'settings' => []]);
    $this->entrepriseA = fgEntreprise($this->espaceA->id, '900000701');
    $this->entrepriseB = fgEntreprise($this->espaceB->id, '900000702');
    $this->contactA = fgContact($this->espaceA->id, $this->entrepriseA, 'Durand', 'Alice', 'alice@example.test');
    $this->contactB = fgContact($this->espaceB->id, $this->entrepriseB, 'Martin', 'Bob', 'bob@example.test');
    $this->cle = CleDePersonne::pour('alice@example.test');
});

function fgActeur(string $espaceId, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice',
        'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $espaceId,
        'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espaceId);
    $u->assignRole($role);
    DB::table('user_workspaces')->insertOrIgnore([
        'user_id' => $u->id, 'workspace_id' => $espaceId, 'role_slug' => $role, 'invited_at' => now(), 'joined_at' => now(),
    ]);

    return $u;
}

function fgEntreprise(string $espaceId, string $siren): int
{
    return (int) DB::table('companies')->insertGetId([
        'workspace_id' => $espaceId, 'siren' => $siren, 'denomination' => 'ZZ TEST ' . $siren,
        'discovery_source' => 'site', 'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}',
        'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau',
        'legal_basis' => 'legitimate_interest_b2b', 'field_origins' => '{}',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

function fgContact(string $espaceId, int $entrepriseId, string $nom, string $prenom, ?string $email, ?string $supprimeLe = null, string $metadata = '{}'): int
{
    return (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $espaceId, 'company_id' => $entrepriseId, 'first_name' => $prenom, 'last_name' => $nom,
        'email' => $email, 'person_key' => CleDePersonne::pour($email), 'discovery_source' => 'site', 'sources' => '["site"]',
        'metadata' => $metadata, 'legal_basis' => 'legitimate_interest_b2b', 'deleted_at' => $supprimeLe,
        'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
    ]);
}

/** Joue la suite de la requête sous le rôle applicatif (ou le propriétaire). */
function fgRole(string $mode): void
{
    if ($mode === 'app') {
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    }
}

/** Revient au propriétaire (les assertions lisent la base sans contexte d'espace). */
function fgFin(): void
{
    DB::statement('RESET ROLE');
}

/** @return array<string, mixed> */
function fgTimeline(object $t, string $cle): array
{
    return $t->getJson("/api/v1/crm/persons/{$cle}/timeline")->assertOk()->json();
}

test('1. viewer : appels et rappel → 403 sans activité ; export → 403 ; témoin operator → 200', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'viewer'));
    $this->postJson("/api/v1/crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Appel ok'])->assertForbidden();
    $this->postJson("/api/v1/crm/persons/{$this->cle}/rappel", ['le' => '2027-01-12'])->assertForbidden();
    $this->postJson('/api/v1/crm/contacts/export', ['contact_ids' => [$this->contactA]])->assertForbidden();
    expect(DB::table('activities')->count())->toBe(0);

    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    $this->postJson("/api/v1/crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Appel ok'])->assertStatus(201);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/rappel", ['le' => '2027-01-12'])->assertStatus(201);
    $this->post('/api/v1/crm/contacts/export', ['contact_ids' => [$this->contactA]])->assertOk();
});

test('2. fiche : présente (actif, retiré par la console), absente (mis à l’écart) ; jamais celle d’un autre espace', function (string $mode) {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    fgRole($mode);
    $r = fgTimeline($this, $this->cle);
    expect($r['fiche']['contact_id'])->toBe($this->contactA)->and($r['fiche']['retire_le'])->toBeNull()
        ->and($r['fiche']['envois'])->toBe([])->and($r['fiche']['etape'])->toBe('nouveau')
        ->and($r['fiche']['droit_ecrire'])->toBe(['verdict' => 'prudence', 'raison' => 'verifier_avant_envoi']);

    // La personne de B n'a jamais de fiche pour A.
    expect(fgTimeline($this, CleDePersonne::pour('bob@example.test')))->not->toHaveKey('fiche');

    fgFin();
    DB::update("UPDATE contacts SET deleted_at = now(), metadata = '{\"retire_console_le\":\"2026-11-01T10:00\"}'::jsonb WHERE id = ?", [$this->contactA]);
    fgRole($mode);
    $r = fgTimeline($this, $this->cle);
    expect($r['fiche']['contact_id'])->toBe($this->contactA)->and($r['fiche']['retire_le'])->not->toBeNull();

    fgFin();
    DB::update("UPDATE contacts SET metadata = '{\"mis_a_l_ecart_le\":\"2026-11-01\"}'::jsonb WHERE id = ?", [$this->contactA]);
    fgRole($mode);
    // Lot 3 F7 (conception §2.1) : « mise à l'écart, jamais de disparition » — la fiche est RENDUE, avec `ecart`, et plus aucun droit d'écrire.
    $r = fgTimeline($this, $this->cle);
    expect($r['fiche']['contact_id'])->toBe($this->contactA)
        ->and($r['fiche']['ecart']['le'])->toBe('2026-11-01')
        ->and($r['fiche']['droit_ecrire']['verdict'])->toBe('non')
        ->and($r['fiche']['etat_prospection'])->toBe('ecarte');
})->with(['app', 'proprio']);

test('2b. personne opposée : droit_ecrire « non / opposition »', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    DB::table('opt_out')->insert(['email' => 'alice@example.test', 'email_hash' => ListeSuppression::empreinte('alice@example.test'), 'source' => 'test', 'reason' => 'gdpr_art21', 'scope' => 'business', 'created_at' => now()]);
    $r = fgTimeline($this, $this->cle);
    expect($r['fiche']['droit_ecrire'])->toBe(['verdict' => 'non', 'raison' => 'opposition']);
});

test('3. gestes_fiches: true dans les compteurs', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'viewer'));
    $this->getJson('/api/v1/crm/contacts-hub/counts')->assertOk()->assertJsonPath('gestes_fiches', true);
});

test('4. double clic sur appels → une seule activité ; l’appel est rattaché au contact', function (string $mode) {
    $u = fgActeur($this->espaceA->id, 'operator');
    $this->actingAs($u);
    fgRole($mode);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Rappeler jeudi'])->assertStatus(201);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Rappeler jeudi'])->assertOk();
    fgFin();
    $l = DB::table('activities')->where('kind', 'call')->get();
    expect($l)->toHaveCount(1)->and((int) $l[0]->contact_id)->toBe($this->contactA)->and($l[0]->person_key)->toBe($this->cle)
        ->and($l[0]->subject_type)->toBe('contact')->and($l[0]->user_id)->toBe($u->id)->and($l[0]->workspace_id)->toBe($this->espaceA->id);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/appels", ['compte_rendu' => str_repeat('x', 5001)])->assertStatus(422);
})->with(['app', 'proprio']);

test('5. rappel : une tâche kind=task rattachée au contact, visible dans la fiche ; personne d’un autre espace → 404', function (string $mode) {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    fgRole($mode);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/rappel", ['le' => '2027-01-12', 'note' => 'Envoyer le devis'])->assertStatus(201);
    fgFin();
    $t = DB::table('activities')->where('kind', 'task')->get();
    expect($t)->toHaveCount(1)->and($t[0]->title)->toBe('Envoyer le devis')->and($t[0]->subject_type)->toBe('contact')
        ->and((int) $t[0]->subject_id)->toBe($this->contactA)->and($t[0]->due_at)->not->toBeNull();
    fgRole($mode);
    $r = fgTimeline($this, $this->cle);
    expect($r['fiche']['rappel_le'])->toBe('2027-01-12')->and($r['fiche']['rappel_note'])->toBe('Envoyer le devis');

    $this->postJson('/api/v1/crm/persons/' . CleDePersonne::pour('bob@example.test') . '/rappel', ['le' => '2027-01-12'])->assertNotFound();
    $this->postJson("/api/v1/crm/persons/{$this->cle}/rappel", ['le' => 'pas une date'])->assertStatus(422);
    fgFin();
    expect(DB::table('activities')->where('kind', 'task')->count())->toBe(1);
})->with(['app', 'proprio']);

test('5b. personne opposée ou mise à l’écart : appel et rappel refusés, rien écrit (échec fermé)', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    DB::update("UPDATE contacts SET deleted_at = now(), metadata = '{\"mis_a_l_ecart_le\":\"2026-11-01\"}'::jsonb WHERE id = ?", [$this->contactA]);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Appel'])->assertNotFound();
    $this->postJson("/api/v1/crm/persons/{$this->cle}/rappel", ['le' => '2027-01-12'])->assertNotFound();
    expect(DB::table('activities')->count())->toBe(0);
});

test('6. export : CSV des seuls identifiants de l’espace ; id de B → 422 sans fichier ; journal sans valeur', function (string $mode) {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    $retire = fgContact($this->espaceA->id, $this->entrepriseA, 'Retire', 'Rita', 'rita@example.test', now()->toDateTimeString(), '{"retire_console_le":"2026-11-01T10:00"}');
    fgRole($mode);

    $r = $this->post('/api/v1/crm/contacts/export', ['company_ids' => [$this->entrepriseA]]);
    $r->assertOk();
    $csv = $r->streamedContent();
    expect($csv)->toContain('prenom;nom;email;fonction;organisation')->toContain('alice@example.test')
        ->not->toContain('bob@example.test')->not->toContain('rita@example.test');

    foreach ([['contact_ids' => [$this->contactA, $this->contactB]], ['company_ids' => [$this->entrepriseB]], ['contact_ids' => [$retire]]] as $corps) {
        $x = $this->postJson('/api/v1/crm/contacts/export', $corps);
        $x->assertStatus(422);
        expect($x->headers->get('content-type'))->toContain('json');
    }
    $this->postJson('/api/v1/crm/contacts/export', [])->assertStatus(422);
    $this->postJson('/api/v1/crm/contacts/export', ['contact_ids' => range(1, 501)])->assertStatus(422);

    fgFin();
    $brut = json_encode(DB::table('business_events')->where('workspace_id', $this->espaceA->id)->get()->all());
    expect($brut)->toContain('contacts.export')->not->toContain('alice@example.test')->not->toContain('Durand');
})->with(['app', 'proprio']);

test('6b. export : une personne opposée ne sort pas', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    DB::table('opt_out')->insert(['email' => 'alice@example.test', 'email_hash' => ListeSuppression::empreinte('alice@example.test'), 'source' => 'test', 'reason' => 'gdpr_art21', 'scope' => 'business', 'created_at' => now()]);
    $r = $this->post('/api/v1/crm/contacts/export', ['contact_ids' => [$this->contactA]]);
    $r->assertOk();
    expect($r->streamedContent())->not->toContain('alice@example.test');
});

test('7. aucune envoi : ni table envoi_* ni courriel', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    $this->postJson("/api/v1/crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Appel ok']);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    $src = file_get_contents(base_path('app/Http/Controllers/Api/Crm/ContactsGestesController.php'));
    expect($src)->not->toContain('App\\Envoi')->not->toContain('envoi_');
});

test('5c. personne opposée : appel et rappel refusés (404), rien écrit', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    DB::table('opt_out')->insert(['email' => 'alice@example.test', 'email_hash' => ListeSuppression::empreinte('alice@example.test'), 'source' => 'test', 'reason' => 'gdpr_art21', 'scope' => 'business', 'created_at' => now()]);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Appel'])->assertNotFound();
    $this->postJson("/api/v1/crm/persons/{$this->cle}/rappel", ['le' => '2027-01-12'])->assertNotFound();
    expect(DB::table('activities')->count())->toBe(0);
});

test('5d. personne qui a refusé par son profil LinkedIn : la fiche et la liste le disent, appel et rappel refusés (409), rien écrit', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    DB::table('contacts')->where('id', $this->contactA)->update(['linkedin_url' => 'https://www.linkedin.com/in/fg-refus-fictif']);
    expect(fgTimeline($this, $this->cle)['fiche']['etat_telephone'])->toBe('ouvert'); // témoin
    (new RegistreOppositionLinkedin)->inscrire($this->espaceA->id, 'https://www.linkedin.com/in/fg-refus-fictif', 'test fictif', 'test', 'manuel');

    expect(fgTimeline($this, $this->cle)['fiche']['etat_telephone'])->toBe('oppose')
        ->and(collect($this->getJson('/api/v1/contacts')->assertOk()->json('data'))->firstWhere('id', $this->contactA)['etat_telephone'])->toBe('oppose');
    $this->postJson("/api/v1/crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Appel'])->assertStatus(409)->assertJsonPath('error', 'telephone_oppose');
    $this->postJson("/api/v1/crm/persons/{$this->cle}/rappel", ['le' => '2027-01-12'])->assertStatus(409);
    expect(DB::table('activities')->count())->toBe(0);
});

// ── F10 : notes internes (kind = note) ──────────────────────────────────────────────────────────────────────────────

function fnoteOppositionEmail(string $courriel): void
{
    DB::table('opt_out')->insert(['email' => $courriel, 'email_hash' => ListeSuppression::empreinte($courriel), 'source' => 'test', 'reason' => 'gdpr_art21', 'scope' => 'business', 'created_at' => now()]);
}

function fnoteMigration(string $fichier): object
{
    return require database_path('migrations/' . $fichier);
}

test('F10-1. une note s’insère (le CHECK l’accepte), rattachée au contact, sans valeur dans la réponse ni le journal', function (string $mode) {
    $u = fgActeur($this->espaceA->id, 'operator');
    $this->actingAs($u);
    fgRole($mode);
    $r = $this->postJson("/api/v1/crm/persons/{$this->cle}/notes", ['texte' => 'Souhaite un devis en janvier'])->assertStatus(201);
    fgFin();
    $l = DB::table('activities')->where('kind', 'note')->get();
    expect($l)->toHaveCount(1)->and((int) $r->json('id'))->toBe((int) $l[0]->id)
        ->and((int) $l[0]->contact_id)->toBe($this->contactA)->and($l[0]->person_key)->toBe($this->cle)
        ->and($l[0]->user_id)->toBe($u->id)->and($l[0]->workspace_id)->toBe($this->espaceA->id)
        ->and($l[0]->content)->toBe('Souhaite un devis en janvier');
    expect(json_encode($r->json()))->not->toContain('devis');
})->with(['app', 'proprio']);

test('F10-2. un kind inconnu reste refusé par le CHECK', function () {
    expect(fn () => DB::table('activities')->insert([
        'workspace_id' => $this->espaceA->id, 'type' => 'inbound', 'kind' => 'inconnu_f10', 'title' => 'x', 'occurred_at' => now(), 'created_at' => now(),
    ]))->toThrow(QueryException::class);
});

test('F10-3. double clic → une seule note ; texte vide ou > 5000 → 422', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    $this->postJson("/api/v1/crm/persons/{$this->cle}/notes", ['texte' => 'Une note'])->assertStatus(201);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/notes", ['texte' => 'Une note'])->assertOk();
    expect(DB::table('activities')->where('kind', 'note')->count())->toBe(1);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/notes", ['texte' => str_repeat('x', 5001)])->assertStatus(422);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/notes", ['texte' => ''])->assertStatus(422);
    expect(DB::table('activities')->where('kind', 'note')->count())->toBe(1);
});

test('F10-4. contact OPPOSÉ (STOP e-mail) → note acceptée', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    fnoteOppositionEmail('alice@example.test');
    $this->postJson("/api/v1/crm/persons/{$this->cle}/notes", ['texte' => 'Opposée, à ne plus solliciter'])->assertStatus(201);
    expect(DB::table('activities')->where('kind', 'note')->count())->toBe(1);
});

test('F10-5. contact mis à l’écart → 409 ecarte ; effacé → 409 efface ; rien écrit', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    DB::update("UPDATE contacts SET deleted_at = now(), metadata = '{\"mis_a_l_ecart_le\":\"2026-11-01\",\"motif\":\"opposition\"}'::jsonb WHERE id = ?", [$this->contactA]);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/notes", ['texte' => 'Note'])->assertStatus(409)->assertJsonPath('error', 'ecarte');
    DB::update("UPDATE contacts SET metadata = '{\"mis_a_l_ecart_le\":\"2026-11-01\",\"motif\":\"demande_effacement\"}'::jsonb WHERE id = ?", [$this->contactA]);
    $this->postJson("/api/v1/crm/persons/{$this->cle}/notes", ['texte' => 'Note'])->assertStatus(409)->assertJsonPath('error', 'efface');
    expect(DB::table('activities')->where('kind', 'note')->count())->toBe(0);
});

test('F10-6. personKey inconnu, mal formée ou d’un autre espace → 404 ; viewer → 403', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    $this->postJson('/api/v1/crm/persons/' . str_repeat('a', 64) . '/notes', ['texte' => 'Note'])->assertNotFound();
    $this->postJson('/api/v1/crm/persons/pas-une-cle/notes', ['texte' => 'Note'])->assertNotFound();
    $cleB = CleDePersonne::pour('bob@example.test');
    $this->postJson("/api/v1/crm/persons/{$cleB}/notes", ['texte' => 'Note'])->assertNotFound();
    $this->actingAs(fgActeur($this->espaceA->id, 'viewer'));
    $this->postJson("/api/v1/crm/persons/{$this->cle}/notes", ['texte' => 'Note'])->assertForbidden();
    expect(DB::table('activities')->where('kind', 'note')->count())->toBe(0);
});

test('F10-7. la note sort dans l’export RGPD (art. 15)', function () {
    Storage::fake('local');
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    $this->postJson("/api/v1/crm/persons/{$this->cle}/notes", ['texte' => 'Note pour export'])->assertStatus(201);
    $r = app(GdprPortabilityService::class)->export('alice@example.test');
    $contenu = json_decode(Crypt::decryptString(Storage::disk('local')->get('gdpr-exports/' . hash('sha256', $r['token']) . '.enc')), true, 512, JSON_THROW_ON_ERROR);
    expect(collect($contenu['activities'])->pluck('kind')->all())->toContain('note');
});

test('F10-8. les deux migrations se rejouent deux fois ; le CHECK est validé ; leur retour est inerte', function () {
    foreach (['2026_12_22_000400_activities_kind_note.php', '2026_12_22_000410_activities_kind_note_validate.php'] as $f) {
        $m = fnoteMigration($f);
        $m->up();
        $m->up();
        $m->down();
    }
    $c = DB::selectOne("SELECT convalidated, pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'activities_kind_check'");
    expect((bool) $c->convalidated)->toBeTrue()->and($c->def)->toContain("'note'");
    expect(Taxonomy::ACTIVITY_KINDS)->toContain('note');
});

test('un rebond de l’adresse n’interdit pas de consigner un appel ; un refus, si', function (string $motif, bool $libre) {
    ListeSuppression::inscrire('alice@example.test', $motif, 'test');
    $this->actingAs(fgActeur($this->espaceA->id, 'admin'));

    $this->postJson("/api/v1/crm/persons/{$this->cle}/appels", ['compte_rendu' => 'Appel ok'])->assertStatus($libre ? 201 : 404);
})->with([
    'rebond dur' => [ListeSuppression::REBOND_DUR, true],
    'rebonds temporaires répétés' => [ListeSuppression::REBOND_TEMPORAIRE, true],
    'syntaxe invalide' => [ListeSuppression::SYNTAXE_INVALIDE, true],
    'plainte' => [ListeSuppression::PLAINTE, false],
    'décision humaine' => [ListeSuppression::MANUEL, false],
]);

test('fiche dont l’adresse est en rebond : « non / adresse_fermee », jamais « la personne s’est opposée »', function (string $motif, string $raison) {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    ListeSuppression::inscrire('alice@example.test', $motif, 'test');

    expect(fgTimeline($this, $this->cle)['fiche']['droit_ecrire'])->toBe(['verdict' => 'non', 'raison' => $raison]);
})->with(['rebond dur' => [ListeSuppression::REBOND_DUR, 'adresse_fermee'], 'plainte' => [ListeSuppression::PLAINTE, 'opposition']]);

/** Fiche au site DEVINÉ (`$statut` null : jamais vérifié) avec une personne relevée dessus. */
function fgSurSiteDevine(string $espaceId, string $siren, ?string $statut, string $email): int
{
    $fiche = fgEntreprise($espaceId, $siren);
    DB::table('companies')->where('id', $fiche)->update(['website' => 'zz-devine.example.invalid', 'website_method' => 'guess',
        'metadata' => $statut === null ? '{}' : json_encode(['site_entreprise' => ['statut' => $statut]])]);

    return fgContact($espaceId, $fiche, 'ZZ', 'Zoe', $email);
}

/** @return list<list<string>> lignes du CSV, en-tête exclu */
function fgExport(TestCase $t, array $corps): array
{
    $csv = $t->post('/api/v1/crm/contacts/export', $corps)->assertOk()->streamedContent();

    return array_map(static fn (string $l): array => str_getcsv($l, ';', '"', '\\'), array_slice(explode("\n", trim($csv)), 1));
}

test('export : site non vérifié → la ligne sort sans l’adresse ; site vérifié → avec ; rien n’est réécrit', function (string $mode) {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    $quarantaine = fgSurSiteDevine($this->espaceA->id, '900000703', null, 'zoe@zz-devine.example.invalid');
    $verifiee = fgSurSiteDevine($this->espaceA->id, '900000704', 'verifie', 'zia@zz-devine.example.invalid');
    fgRole($mode);

    $lignes = fgExport($this, ['contact_ids' => [$quarantaine, $verifiee]]);
    expect(array_column($lignes, 2))->toBe(['', 'zia@zz-devine.example.invalid'])
        ->and($lignes[0][0])->toBe('Zoe');
    fgFin();
    expect(DB::table('contacts')->where('id', $quarantaine)->value('email'))->toBe('zoe@zz-devine.example.invalid');

    // L’opposition se juge toujours sur l’adresse réelle, même masquée ensuite.
    ListeSuppression::inscrire('zoe@zz-devine.example.invalid', ListeSuppression::PLAINTE, 'essai');
    fgRole($mode);
    expect(array_column(fgExport($this, ['contact_ids' => [$quarantaine, $verifiee]]), 2))->toBe(['zia@zz-devine.example.invalid']);

    // Cloisonnement : la personne d’un autre espace n’est jamais lue.
    $this->post('/api/v1/crm/contacts/export', ['contact_ids' => [$this->contactB]])->assertStatus(422);
})->with(['app', 'proprio']);

test('export : le nombre de lectures ne dépend pas du nombre de lignes', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        fgExport($this, ['company_ids' => [$this->entrepriseA]]);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $compter(); // amorce les caches (droits)
    $une = $compter();
    foreach (range(1, 8) as $i) {
        fgContact($this->espaceA->id, $this->entrepriseA, 'ZZ', 'Zed' . $i, "zed{$i}@example.test");
    }

    expect($compter())->toBe($une);
});

test('export : les adresses retenues sont comptées (en-tête, journal), jamais les lignes sans adresse', function () {
    $this->actingAs(fgActeur($this->espaceA->id, 'operator'));
    // Personne d'une AUTRE source sur le domaine du site deviné : retenue.
    $memeDomaine = fgSurSiteDevine($this->espaceA->id, '900000705', null, 'zoe@zz-devine.example.invalid');
    DB::table('contacts')->where('id', $memeDomaine)->update(['discovery_source' => 'insee']);
    // Personne d'une autre source sur un AUTRE domaine : elle garde son adresse.
    $autre = fgSurSiteDevine($this->espaceA->id, '900000706', null, 'zia@zz-ailleurs.example.invalid');
    DB::table('contacts')->where('id', $autre)->update(['discovery_source' => 'insee']);
    // Site trouvé par candidat : l'adresse de l'ancien site est retenue, celle du site prouvé sort.
    $ancienne = fgSurSiteDevine($this->espaceA->id, '900000707', null, 'zed@zz-ancien.example.invalid');
    $prouvee = fgSurSiteDevine($this->espaceA->id, '900000708', null, 'zac@zz-devine.example.invalid');
    DB::table('companies')->whereIn('siren', ['900000707', '900000708'])->update(['metadata' => json_encode(['site_entreprise' => [
        'statut' => 'trouve-verifie', 'origine' => 'candidat', 'ancien' => ['url' => 'zz-ancien.example.invalid'],
    ]])]);
    // Sans adresse : rien à retenir.
    $vide = fgSurSiteDevine($this->espaceA->id, '900000709', null, 'x@zz-devine.example.invalid');
    DB::table('contacts')->where('id', $vide)->update(['email' => null]);

    $ids = [$memeDomaine, $autre, $ancienne, $prouvee, $vide];
    $r = $this->post('/api/v1/crm/contacts/export', ['contact_ids' => $ids])->assertOk();
    $lignes = array_slice(explode("\n", trim($r->streamedContent())), 1);

    expect(array_map(static fn (string $l): string => str_getcsv($l, ';', '"', '\\')[2], $lignes))
        ->toBe(['', 'zia@zz-ailleurs.example.invalid', '', 'zac@zz-devine.example.invalid', ''])
        ->and($r->headers->get('X-Adresses-Non-Verifiees'))->toBe('2')
        ->and($r->headers->get('X-Lignes-Exclues'))->toBe('0');
    $journal = DB::table('business_events')->where('action', 'contacts.export')->orderByDesc('id')->value('context');
    expect(json_decode((string) $journal, true))->toMatchArray(['lignes' => 5, 'adresses_non_verifiees' => 2]);

    $this->post('/api/v1/crm/contacts/export', ['contact_ids' => [$autre]])->assertOk()->assertHeader('X-Adresses-Non-Verifiees', '0');
});
