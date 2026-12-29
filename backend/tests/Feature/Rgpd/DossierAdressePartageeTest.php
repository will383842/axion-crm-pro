<?php

/**
 * U4, relecture : une adresse que plusieurs noms partagent (secrétariat, couple, boîte d'équipe). Au doute, rien n'est livré, et le manque se dit : à
 * l'écran avant la remise, et dans le dossier. Une personne habilitée désigne les fiches du demandeur. Sous `axion_app`, données fictives.
 */

use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Rgpd\SignalementFichesOpposees;
use App\Models\RgpdRequest;
use App\Models\User;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BancMicroCrm as Banc;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DAP_ADRESSE = 'accueil@partagee.test';

beforeEach(function () {
    Storage::fake('local');
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = Banc::espace();
    $this->proprio = Banc::compte($this->espace);
    $this->fiche = Banc::fiche($this->espace);
    $this->marie = Banc::contact($this->espace, $this->fiche, ['first_name' => 'Marie', 'last_name' => 'Exemple', 'email' => DAP_ADRESSE, 'phone' => '0600000001', 'person_key' => 'cle-commune']);
    $this->demande = (int) RgpdRequest::create(['workspace_id' => $this->espace, 'type' => 'access', 'status' => 'pending', 'subject_email' => DAP_ADRESSE, 'requested_at' => now()])->id;
});

/** @param  array<string, mixed>  $corps */
function dapAppeler(User $compte, string $methode, string $chemin, array $corps = []): TestResponse
{
    setPermissionsTeamId($compte->current_workspace_id);

    return Banc::sousRls(fn () => test()->actingAs($compte)->json($methode, "/api/v1/rgpd/requests/{$chemin}", $corps));
}

/** @return array<string, mixed> le dossier, ouvert comme la personne */
function dapDossier(TestResponse $remise): array
{
    auth()->forgetGuards();
    WorkspaceContext::clear();
    RateLimiter::clear(md5('magic-link127.0.0.1'));

    return Banc::sousRls(fn () => test()->getJson('/api/v1/rgpd/export/' . $remise->assertOk()->json('result.token')))->assertOk()->json();
}

/** Une ligne de Paul, à la même adresse, dans cette table. Tout ce qui est à lui porte « Secret ». */
function dapPaul(object $t, string $table): int
{
    $nom = ['first_name' => 'Paul', 'last_name' => 'Secret'];
    $commun = ['workspace_id' => $t->espace, 'email' => DAP_ADRESSE, 'created_at' => now(), 'updated_at' => now()];

    return match ($table) {
        'contacts' => Banc::contact($t->espace, $t->fiche, $nom + ['email' => DAP_ADRESSE, 'phone' => '0600000002', 'person_key' => 'cle-commune']),
        'candidates' => (int) DB::table('candidates')->insertGetId($nom + $commun + ['phone' => '0600000002', 'relation_type' => 'candidat_commercial', 'lifecycle_stage' => 'nouveau', 'legal_basis' => 'consent']),
        'personnes' => (int) DB::table('personnes')->insertGetId($nom + ['email' => null, 'email_hash' => hash('sha256', DAP_ADRESSE), 'person_key' => 'cle-paul', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent'] + $commun),
        'journalists' => (int) DB::table('journalists')->insertGetId($nom + $commun + ['phone' => '0600000002', 'source' => 'test']),
        'health_practitioners' => (int) DB::table('health_practitioners')->insertGetId(['prenom' => 'Paul', 'nom' => 'Secret', 'phone' => '0600000002', 'source' => 'test'] + $commun),
    };
}

test('plusieurs noms à l’adresse : aucune fiche ne part sans désignation, le nombre est dit avant, pendant et dans le dossier', function (string $table) {
    $avant = dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->assertOk();
    expect($avant->json())->toBe(['partagee' => false, 'fiches' => [], 'designees' => [], 'empreinte' => $avant->json('empreinte')]) // témoin : un seul nom, rien à désigner
        ->and($avant->json('empreinte'))->toMatch('/^[0-9a-f]{64}$/');

    if ($table === 'candidates') {
        DB::table('workspaces')->where('id', $this->espace)->update(['slug' => 'vivier-essai']);
    }
    $paul = dapPaul($this, $table);
    $r = dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->assertOk();
    expect($r->json('partagee'))->toBeTrue()->and(array_column($r->json('fiches'), 'ref'))->toEqualCanonicalizing(["contacts:{$this->marie}", "{$table}:{$paul}"])
        ->and(json_encode($r->json('fiches')))->toContain('Paul Secret')->toContain('Marie Exemple')->not->toContain('0600000002');

    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/process");
    expect($remise->json('result.a_verifier.fiches'))->toBe(2);
    $dossier = dapDossier($remise);
    foreach (['contacts', 'candidates', 'personnes', 'journalists', 'health_practitioners', 'fiches_organisation'] as $partie) {
        expect($dossier[$partie])->toBe([]);
    }
    expect(json_encode($dossier))->not->toContain('Secret')->not->toContain('060000000')
        ->and($dossier['a_verifier']['fiches'])->toBe(2)->and($dossier['a_verifier']['message'])->toContain('n’ont pas été joints');
})->with(['contacts', 'candidates', 'personnes', 'journalists', 'health_practitioners']);

test('la fiche désignée part, avec ce qui s’y rattache ; le reste est retenu et compté ; le geste est gardé', function () {
    $paul = dapPaul($this, 'contacts');
    $abonne = dapPaul($this, 'personnes');
    // Deux organisations joignables au numéro de l'un ou de l'autre : seule celle de Marie peut sortir.
    $aMarie = Banc::fiche($this->espace, ['siren' => '732829320', 'denomination' => 'Chez Marie', 'phone' => '0600000001']);
    Banc::fiche($this->espace, ['siren' => '552100554', 'denomination' => 'Secret, chez Paul', 'phone' => '0600000002']);
    DB::table('abonnements')->insert(['workspace_id' => $this->espace, 'personne_id' => $abonne, 'canal' => 'lettre', 'statut' => 'abonne', 'source_slug' => 'secret-abonnement', 'dernier_evenement_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $activite = fn (string $titre, array $plus) => DB::table('activities')->insert($plus + ['workspace_id' => $this->espace, 'type' => 'inbound', 'kind' => 'note', 'title' => $titre, 'occurred_at' => now(), 'created_at' => now(), 'payload' => '{}']);
    $activite('Note de Marie', ['contact_id' => $this->marie, 'person_key' => 'cle-commune']);
    $activite('Secret, note de Paul', ['contact_id' => $paul]);
    $activite('Secret, clé commune', ['person_key' => 'cle-commune']);
    $activite('Secret, simple mention', ['content' => 'Voir ' . DAP_ADRESSE]);
    foreach ([$this->marie => 'Courriel de Marie', $paul => 'Secret courriel'] as $contact => $sujet) {
        $fil = DB::table('email_threads')->insertGetId(['workspace_id' => $this->espace, 'contact_id' => $contact, 'subject' => $sujet]);
        DB::table('email_messages')->insert(['thread_id' => $fil, 'direction' => 'inbound', 'from_address' => DAP_ADRESSE, 'to_addresses' => '{}', 'subject' => $sujet]);
    }
    DB::table('notifications')->insert(['workspace_id' => $this->espace, 'user_id' => $this->proprio->id, 'type' => 'info', 'title' => 'Secret', 'body' => 'Secret de ' . DAP_ADRESSE, 'created_at' => now()]);
    RgpdRequest::create(['workspace_id' => $this->espace, 'type' => 'rectification', 'status' => 'done', 'subject_email' => DAP_ADRESSE, 'requested_at' => now(), 'metadata' => ['note' => 'Secret de Paul']]);
    User::create(['id' => (string) Str::uuid(), 'email' => DAP_ADRESSE, 'name' => 'Secret Compte', 'password_hash' => 'x']);

    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['fiches' => ["contacts:{$this->marie}"]]);
    expect($remise->json('result.a_verifier'))->toBe(['fiches' => 2, 'elements' => 7]);
    $dossier = dapDossier($remise);
    expect(json_encode($dossier))->not->toContain('Secret')->not->toContain('secret-abonnement')->not->toContain('0600000002')->not->toContain('designations')
        ->and(array_column($dossier['contacts'], 'id'))->toBe([$this->marie])
        ->and(array_column($dossier['fiches_organisation'], 'id'))->toBe([$aMarie])
        ->and(array_column($dossier['activities'], 'title'))->toBe(['Note de Marie'])
        ->and(array_column($dossier['email_messages'], 'subject'))->toBe(['Courriel de Marie'])
        ->and($dossier['a_verifier']['elements'])->toBe(7);

    $trace = json_decode((string) DB::table('rgpd_requests')->where('id', $this->demande)->value('metadata'), true)['designations'];
    expect($trace)->toHaveCount(1)->and($trace[0])->toMatchArray(['par' => $this->proprio->id, 'designees' => ["contacts:{$this->marie}"], 'retenues' => 2])->toHaveKey('le')
        ->and(DB::table('audit_logs')->where('user_id', $this->proprio->id)->where('path', "api/v1/rgpd/requests/{$this->demande}/process")->exists())->toBeTrue();

    // Refaire le lien : le dernier choix est rappelé, un nouveau s'ajoute à la trace.
    expect(dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->json('designees'))->toBe(["contacts:{$this->marie}"]);
    $dossier = dapDossier(dapAppeler($this->proprio, 'POST', "{$this->demande}/lien", ['fiches' => ["contacts:{$this->marie}", "personnes:{$abonne}"]]));
    expect($dossier['a_verifier']['fiches'])->toBe(1)->and($dossier['abonnements'])->toHaveCount(1)
        ->and(json_encode($dossier))->not->toContain('designations')->not->toContain($this->proprio->id)
        ->and(json_decode((string) DB::table('rgpd_requests')->where('id', $this->demande)->value('metadata'), true)['designations'])->toHaveCount(2);
});

test('la demande créée par le signalement d’une opposition n’ajoute rien aux éléments retenus, et reste dans le dossier', function (array $plus, int $retenus) {
    dapPaul($this, 'contacts'); // l'adresse est partagée : le dossier retient ce dont il doute
    Banc::fiche($this->espace, ['siren' => '732829320', 'denomination' => 'Chez Marie', 'phone' => '0600000001']);
    Banc::dans($this->espace, fn () => SignalementFichesOpposees::signaler($this->espace, DAP_ADRESSE, ['+33600000001']));
    $signalee = DB::table('rgpd_requests')->where('type', 'opposition')->sole();
    DB::table('rgpd_requests')->where('id', $signalee->id)->update(['metadata' => json_encode($plus + json_decode($signalee->metadata, true))]);

    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/process");
    expect($remise->json('result.a_verifier.elements'))->toBe($retenus);
    $dossier = dapDossier($remise);
    expect(array_column($dossier['rgpd_requests'], 'type'))->toEqualCanonicalizing(['access', 'opposition'])
        ->and($dossier['a_verifier']['elements'])->toBe($retenus);
})->with([
    'telle que créée' => [[], 0],
    'complétée par un autre traitement' => [['note' => 'Secret'], 1],
]);

test('une désignation hors de l’adresse ou de l’espace est refusée : la demande reste ouverte', function () {
    dapPaul($this, 'contacts');
    $ailleurs = Banc::contact($this->espace, Banc::fiche($this->espace, ['siren' => '732829320']), ['last_name' => 'Voisin', 'email' => 'voisin@partagee.test']);
    $b = Banc::espace();
    $autreEspace = Banc::contact($b, Banc::fiche($b), ['last_name' => 'Exemple', 'email' => DAP_ADRESSE]);
    foreach (["contacts:{$ailleurs}", "contacts:{$autreEspace}", 'contacts:999999999', "users:{$this->marie}", 'contacts:1 or 1=1'] as $ref) {
        dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['fiches' => [$ref]])->assertStatus(422);
    }
    expect(DB::table('rgpd_requests')->where('id', $this->demande)->value('status'))->toBe('pending')
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

test('les noms et les fiches ne se lisent qu’avec le droit de traiter, dans son espace', function () {
    dapPaul($this, 'contacts');
    foreach (['admin', 'operator', 'viewer'] as $role) {
        dapAppeler(Banc::compte($this->espace, $role), 'GET', "{$this->demande}/fiches")->assertForbidden();
    }
    dapAppeler(Banc::compte(Banc::espace()), 'GET', "{$this->demande}/fiches")->assertNotFound();
    DB::table('rgpd_requests')->where('id', $this->demande)->update(['type' => 'opposition']);
    dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->assertStatus(409);
});

test('même nom sur plusieurs fiches, ou une fiche sans nom à côté d’un seul nom : ce n’est pas un doute, tout part', function () {
    DB::table('workspaces')->where('id', $this->espace)->update(['slug' => 'vivier-essai']);
    DB::table('candidates')->insert(['workspace_id' => $this->espace, 'first_name' => 'MARIE', 'last_name' => 'exemple', 'email' => DAP_ADRESSE, 'relation_type' => 'candidat_commercial', 'lifecycle_stage' => 'nouveau', 'legal_basis' => 'consent', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('personnes')->insert(['workspace_id' => $this->espace, 'email' => DAP_ADRESSE, 'email_hash' => hash('sha256', DAP_ADRESSE), 'person_key' => 'cle-commune', 'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent', 'created_at' => now(), 'updated_at' => now()]);
    $dossier = dapDossier(dapAppeler($this->proprio, 'POST', "{$this->demande}/process"));
    expect($dossier['contacts'])->toHaveCount(1)->and($dossier['candidates'])->toHaveCount(1)->and($dossier['personnes'])->toHaveCount(1)
        ->and($dossier['a_verifier'])->toBe(['fiches' => 0, 'elements' => 0, 'message' => null]);
});

test('l’adresse d’un tiers dans une fiche livrée est masquée, et une notification d’une adresse voisine ne sort pas', function () {
    DB::table('contacts')->where('id', $this->marie)->update(['metadata' => json_encode(['assistant' => 'paul@tiers.test', 'sien' => DAP_ADRESSE])]);
    foreach (['Secret x' . DAP_ADRESSE, 'Pour ' . DAP_ADRESSE . ', copie paul@tiers.test'] as $corps) {
        DB::table('notifications')->insert(['workspace_id' => $this->espace, 'user_id' => $this->proprio->id, 'type' => 'info', 'title' => 'T', 'body' => $corps, 'created_at' => now()]);
    }
    $dossier = dapDossier(dapAppeler($this->proprio, 'POST', "{$this->demande}/process"));
    expect(json_encode($dossier))->not->toContain('tiers.test')->not->toContain('Secret')
        ->and($dossier['notifications'])->toHaveCount(1)->and($dossier['contacts'][0]['metadata'])->toContain(DAP_ADRESSE);
});

/** @return array<string, mixed> */
function dapMetadata(object $t): array
{
    return (array) json_decode((string) DB::table('rgpd_requests')->where('id', $t->demande)->value('metadata'), true);
}

test('un compte du CRM d’un autre nom que l’unique fiche est retenu avec ses sessions, et compté ; du même nom, il part', function (string $nom, bool $aElle) {
    $compte = User::create(['id' => (string) Str::uuid(), 'email' => DAP_ADRESSE, 'name' => $nom, 'password_hash' => 'x']);
    $compte->forceFill(['last_login_ip' => '192.0.2.77'])->save();
    DB::table('sessions')->insert(['id' => 'essai-' . Str::random(8), 'user_id' => $compte->id, 'workspace_id' => $this->espace, 'ip_address' => '192.0.2.78', 'user_agent' => 'Essai', 'payload' => '', 'last_activity' => time()]);

    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/process");
    $dossier = dapDossier($remise);
    expect($dossier['contacts'])->toHaveCount(1)
        ->and($dossier['comptes_crm'])->toHaveCount($aElle ? 1 : 0)->and($dossier['sessions_ouvertes'])->toHaveCount($aElle ? 1 : 0)
        ->and($remise->json('result.a_verifier'))->toBe(['fiches' => 0, 'elements' => $aElle ? 0 : 2])
        ->and($dossier['a_verifier']['elements'])->toBe($aElle ? 0 : 2)
        ->and(str_contains((string) json_encode($dossier), '192.0.2.7'))->toBe($aElle);
})->with([['Paul Autre', false], ['Marie Autre', false], ['EXEMPLE Marie', true], ['Marie Exemple', true]]);

test('la clé de personne ne prouve rien dès qu’une fiche est retenue, même si celle-ci n’a pas de clé', function () {
    dapPaul($this, 'journalists');
    DB::table('activities')->insert(['workspace_id' => $this->espace, 'type' => 'inbound', 'kind' => 'note', 'title' => 'Secret par la clé', 'person_key' => 'cle-commune', 'occurred_at' => now(), 'created_at' => now(), 'payload' => '{}']);
    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['fiches' => ["contacts:{$this->marie}"]]);
    expect(dapDossier($remise)['activities'])->toBe([])->and($remise->json('result.a_verifier'))->toBe(['fiches' => 1, 'elements' => 1]);
});

test('toutes les fiches désignées : plus rien n’est retenu, la clé compte de nouveau', function () {
    $paul = dapPaul($this, 'journalists');
    DB::table('activities')->insert(['workspace_id' => $this->espace, 'type' => 'inbound', 'kind' => 'note', 'title' => 'Par la clé', 'person_key' => 'cle-commune', 'occurred_at' => now(), 'created_at' => now(), 'payload' => '{}']);
    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['fiches' => ["contacts:{$this->marie}", "journalists:{$paul}"]]);
    expect(dapDossier($remise)['activities'])->toHaveCount(1)->and($remise->json('result.a_verifier'))->toBe(['fiches' => 0, 'elements' => 0]);
});

test('la note interne ne sort pas quand on refait le lien : retenue et comptée, le bilan technique reste', function () {
    dapPaul($this, 'journalists');
    $choix = ['fiches' => ["contacts:{$this->marie}"]];
    dapAppeler($this->proprio, 'POST', "{$this->demande}/process", $choix + ['note' => 'Secret : Paul est écarté'])->assertOk();
    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/lien", $choix);
    $dossier = dapDossier($remise);
    expect(json_encode($dossier))->not->toContain('Secret')->and(array_keys($dossier['rgpd_requests'][0]['metadata']))->toBe(['result'])
        ->and($remise->json('result.a_verifier'))->toBe(['fiches' => 1, 'elements' => 1])
        ->and(dapMetadata($this)['note'])->toBe('Secret : Paul est écarté'); // toujours gardée au CRM
});

test('fiche renommée, ajoutée ou retirée depuis la lecture : 422, rien n’est fabriqué ; relue, elle passe', function (string $cas, string $geste) {
    $paul = dapPaul($this, 'contacts');
    if ($geste === 'lien') {
        dapAppeler($this->proprio, 'POST', "{$this->demande}/process")->assertOk();
    }
    $avant = DB::table('rgpd_requests')->where('id', $this->demande)->first();
    $lire = fn (): string => dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->assertOk()->json('empreinte');
    $empreinte = $lire();
    match ($cas) {
        'renommée' => DB::table('contacts')->where('id', $this->marie)->update(['last_name' => 'Autrement']),
        'ajoutée' => dapPaul($this, 'journalists'),
        'retirée' => DB::table('contacts')->where('id', $paul)->update(['email' => 'ailleurs@partagee.test']),
    };
    $choix = ['fiches' => ["contacts:{$this->marie}"]];
    dapAppeler($this->proprio, 'POST', "{$this->demande}/{$geste}", $choix + ['empreinte' => $empreinte])->assertStatus(422)->assertJsonPath('error', 'fiche_hors_demande');
    expect(DB::table('rgpd_requests')->where('id', $this->demande)->first())->toEqual($avant);
    dapAppeler($this->proprio, 'POST', "{$this->demande}/{$geste}", $choix + ['empreinte' => $lire()])->assertOk();
})->with(['renommée', 'ajoutée', 'retirée'])->with(['process', 'lien']);

test('une proposition d’apporteur retirée du dossier est comptée quand l’adresse est partagée', function () {
    dapPaul($this, 'contacts');
    $ref = 'site:transmission:' . Str::uuid();
    Banc::file($this->espace, ['subject_ref' => $ref], ['prenom' => 'Autre', 'nom' => 'Personne', 'email' => 'ailleurs@partagee.test', 'telephone' => null]);
    DB::table('propositions_champs')->insert(['workspace_id' => $this->espace, 'entite' => 'personne', 'entite_id' => $this->marie, 'champ' => 'fonction', 'valeur_proposee' => 'Secret poste', 'origine' => AppliquerEnrichissement::ORIGINE, 'reference_externe' => $ref, 'statut' => 'en_attente', 'created_at' => now(), 'updated_at' => now()]);
    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['fiches' => ["contacts:{$this->marie}"]]);
    $dossier = dapDossier($remise);
    expect($dossier['propositions_champs'])->toBe([])->and(json_encode($dossier))->not->toContain('Secret poste')
        ->and($remise->json('result.a_verifier'))->toBe(['fiches' => 1, 'elements' => 1]);
});

/** Un compte du CRM à l'adresse de la demande, avec une session ouverte ici. */
function dapCompte(object $t, string $nom, ?string $espace = null): string
{
    $id = (string) Str::uuid();
    User::create(['id' => $id, 'email' => DAP_ADRESSE, 'name' => $nom, 'password_hash' => 'x', 'current_workspace_id' => $espace ?? $t->espace])->forceFill(['last_login_ip' => '192.0.2.77'])->save();
    DB::table('sessions')->insert(['id' => 'essai-' . Str::random(8), 'user_id' => $id, 'workspace_id' => $t->espace, 'ip_address' => '192.0.2.78', 'user_agent' => 'Essai', 'payload' => '', 'last_activity' => time()]);

    return $id;
}

test('la note interne ne sort jamais quand le dossier retient quelque chose, même si l’adresse n’est pas partagée', function (string $cas) {
    match ($cas) {
        'compte' => dapCompte($this, 'Paul Autre'),
        'transmission' => Banc::file($this->espace, [], ['prenom' => 'Paul', 'nom' => 'Autre', 'email' => DAP_ADRESSE]),
        'rien' => null,
    };
    RgpdRequest::create(['workspace_id' => $this->espace, 'type' => 'rectification', 'status' => 'done', 'subject_email' => DAP_ADRESSE, 'requested_at' => now(), 'metadata' => ['note' => 'Secret ancien']]);
    dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['note' => 'Secret du jour'])->assertOk();
    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/lien");
    $dossier = dapDossier($remise);
    $metadata = array_column($dossier['rgpd_requests'], 'metadata', 'id');
    if ($cas === 'rien') { // témoin : rien n'est retenu, ses demandes sortent entières
        expect($metadata[$this->demande]['note'])->toBe('Secret du jour')->and($remise->json('result.a_verifier.elements'))->toBe(0);

        return;
    }
    expect(json_encode($dossier))->not->toContain('Secret')->and(array_keys($metadata[$this->demande]))->toBe(['result'])
        ->and($remise->json('result.a_verifier'))->toBe(['fiches' => 0, 'elements' => $cas === 'compte' ? 4 : 3]) // ce qui est retenu, et les deux notes
        ->and(dapMetadata($this)['note'])->toBe('Secret du jour');
})->with(['compte', 'transmission', 'rien']);

test('un compte retenu se voit et se désigne : il part alors avec ses sessions, et le geste est gardé comme pour une fiche', function (bool $partagee) {
    $paul = $partagee ? dapPaul($this, 'journalists') : null;
    $compte = dapCompte($this, 'M. Usage');
    $lu = dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->assertOk();
    expect($lu->json('partagee'))->toBe($partagee)->and(collect($lu->json('fiches'))->firstWhere('ref', "comptes:{$compte}"))->toBe(['ref' => "comptes:{$compte}", 'table' => 'comptes', 'nom' => 'M. Usage', 'precision' => null, 'a_la_corbeille' => false])
        ->and($lu->json('fiches'))->toHaveCount($partagee ? 3 : 1)->and($lu->content())->not->toContain('192.0.2');

    $sans = dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['empreinte' => $lu->json('empreinte')]);
    expect(json_encode(dapDossier($sans)))->not->toContain('192.0.2')->not->toContain('Usage');

    $refs = [...($partagee ? ["contacts:{$this->marie}"] : []), "comptes:{$compte}"];
    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/lien", ['fiches' => $refs, 'empreinte' => $lu->json('empreinte')]);
    $dossier = dapDossier($remise);
    expect(array_column($dossier['comptes_crm'], 'id'))->toBe([$compte])->and(array_column($dossier['sessions_ouvertes'], 'ip_address'))->toBe(['192.0.2.78'])
        ->and($dossier['sessions_ouvertes'][0])->not->toHaveKey('user_id')->and($dossier['contacts'])->toHaveCount(1)
        ->and($remise->json('result.a_verifier.fiches'))->toBe($partagee ? 1 : 0)->and(json_encode($dossier))->not->toContain('Secret');
    $trace = last(dapMetadata($this)['designations']);
    expect($trace)->toMatchArray(['par' => $this->proprio->id, 'designees' => $refs, 'retenues' => $partagee ? 1 : 0])->toHaveKey('le')
        ->and(DB::table('audit_logs')->where('user_id', $this->proprio->id)->where('path', "api/v1/rgpd/requests/{$this->demande}/lien")->exists())->toBeTrue()
        ->and(dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->json('designees'))->toEqualCanonicalizing($refs);
})->with(['adresse partagée' => true, 'une seule fiche' => false]);

test('un compte d’un autre espace n’est ni montré ni désignable ; un compte renommé depuis la lecture : 422', function () {
    $compte = dapCompte($this, 'Paul Ailleurs', Banc::espace());
    $lu = dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->assertOk();
    expect($lu->json('fiches'))->toBe([])->and($lu->content())->not->toContain('Ailleurs');
    dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['fiches' => ["comptes:{$compte}"]])->assertStatus(422)->assertJsonPath('error', 'fiche_hors_demande');

    DB::table('user_workspaces')->insert(['user_id' => $compte, 'workspace_id' => $this->espace, 'role_slug' => 'viewer']); // membre d'ici aussi
    $lu = dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches");
    expect(array_column($lu->json('fiches'), 'nom'))->toBe(['Paul Ailleurs']);
    DB::table('users')->where('id', $compte)->update(['name' => 'Paul Renommé']);
    dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['fiches' => ["comptes:{$compte}"], 'empreinte' => $lu->json('empreinte')])->assertStatus(422);
    foreach (['admin', 'operator', 'viewer'] as $role) {
        dapAppeler(Banc::compte($this->espace, $role), 'POST', "{$this->demande}/process", ['fiches' => ["comptes:{$compte}"]])->assertForbidden();
    }
    expect(DB::table('rgpd_requests')->where('id', $this->demande)->value('status'))->toBe('pending');
});

test('compte sans nom, fiche sans nom, accents : pas de doute, le compte part', function (array $fiche, string $compte) {
    DB::table('contacts')->where('id', $this->marie)->update($fiche + ['updated_at' => now()]);
    dapCompte($this, $compte);
    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/process");
    expect(dapDossier($remise)['comptes_crm'])->toHaveCount(1)->and($remise->json('result.a_verifier'))->toBe(['fiches' => 0, 'elements' => 0]);
})->with([
    'compte sans nom' => [[], ''],
    'compte fait d’espaces' => [[], ' '],
    'fiche sans nom, compte nommé' => [['first_name' => null, 'last_name' => ''], 'Paul Autre'],
    'accents sur la fiche' => [['first_name' => 'Zoé', 'last_name' => 'Éxemple'], 'Zoe Exemple'],
    'accents sur le compte' => [['first_name' => 'Zoe', 'last_name' => 'Exemple'], 'ÉXEMPLE Zoé'],
]);

const DAP_ACCENT = 'élodie@partagee.test';

test('majuscule accentuée dans l’adresse de la demande : le dossier part, complet, quelle que soit l’écriture gardée en base', function (string $demandee, string $enBase) {
    DB::table('contacts')->where('id', $this->marie)->update(['email' => $enBase]);
    DB::table('rgpd_requests')->where('id', $this->demande)->update(['subject_email' => $demandee]);
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'email_hash' => hash('sha256', DAP_ACCENT), 'created_at' => now()]);
    DB::table('notifications')->insert(['workspace_id' => $this->espace, 'user_id' => $this->proprio->id, 'type' => 'info', 'title' => 'T', 'body' => "Voir {$enBase}.", 'created_at' => now()]);
    $empreinte = dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->assertOk()->json('empreinte');
    $dossier = dapDossier(dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['empreinte' => $empreinte])->assertOk());
    expect($dossier['subject'])->toBe(DAP_ACCENT)->and($dossier['contacts'])->toHaveCount(1)->and($dossier['rgpd_requests'])->toHaveCount(1)->and($dossier['oppositions'])->toHaveCount(1)
        ->and($dossier['notifications'])->toHaveCount(1)->and(json_encode($dossier))->not->toContain('autre personne]');
})->with(['Élodie@partagee.test', 'ÉLODIE@PARTAGEE.TEST', DAP_ACCENT])->with(['Élodie@partagee.test', DAP_ACCENT]);

test('majuscule accentuée : l’opposition et l’effacement visent la même personne, sous l’empreinte de toujours', function (string $type) {
    $id = dapAppeler($this->proprio, 'POST', '', ['type' => $type, 'subject_email' => 'Élodie@partagee.test'])->assertCreated()->json('id');
    expect(DB::table('rgpd_requests')->where('id', $id)->value('subject_email'))->toBe(DAP_ACCENT);
    DB::table('rgpd_requests')->where('id', $id)->update(['subject_email' => 'Élodie@partagee.test']); // une demande déjà en base
    DB::table('contacts')->where('id', $this->marie)->update(['email' => DAP_ACCENT]);
    DB::table('journalists')->insert(['workspace_id' => $this->espace, 'first_name' => 'Marie', 'last_name' => 'Exemple', 'email' => DAP_ACCENT, 'phone' => '0600000009', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
    dapAppeler($this->proprio, 'POST', "{$id}/process")->assertOk();
    $fiche = DB::table('contacts')->where('id', $this->marie)->first();
    expect($type === 'erasure' ? $fiche->deleted_at !== null : str_contains((string) $fiche->metadata, 'telephone_ecarte_le'))->toBeTrue()
        ->and(DB::table('opt_out')->whereNotNull('email_hash')->distinct()->pluck('email_hash')->all())->toBe([hash('sha256', DAP_ACCENT)])
        ->and($type === 'erasure' ? DB::table('journalists')->value('deleted_at') !== null : DB::table('opt_out')->where('phone', '0600000009')->exists())->toBeTrue();
})->with(['opposition', 'erasure']);

test('la note interne reste au CRM quand le dossier masque une partie sans la compter', function (string $cas) {
    match ($cas) {
        'autre version d’une transmission' => (function (): void {
            $id = Banc::file($this->espace, [], ['prenom' => 'Paul', 'nom' => 'Secret', 'email' => 'paul@ailleurs.test', 'telephone' => null]);
            DB::update('UPDATE reseau_enrichissements SET charge = charge || ?::jsonb WHERE id = ?', [json_encode(['personne_corrigee' => ['prenom' => 'Marie', 'nom' => 'Exemple', 'email' => DAP_ADRESSE]]), $id]);
        })(),
        'échange masqué' => DB::table('activities')->insert(['workspace_id' => $this->espace, 'type' => 'inbound', 'kind' => 'note', 'title' => 'Secret', 'content' => 'Voir ' . DAP_ADRESSE, 'person_key' => 'cle-paul', 'occurred_at' => now(), 'created_at' => now(), 'payload' => '{}']),
        'proposition d’un autre' => (function (): void {
            $ref = 'site:transmission:' . Str::uuid();
            Banc::file($this->espace, ['subject_ref' => $ref], ['prenom' => 'Autre', 'nom' => 'Personne', 'email' => 'ailleurs@partagee.test', 'telephone' => null]);
            DB::table('propositions_champs')->insert(['workspace_id' => $this->espace, 'entite' => 'personne', 'entite_id' => $this->marie, 'champ' => 'fonction', 'valeur_proposee' => 'Secret poste', 'origine' => AppliquerEnrichissement::ORIGINE, 'reference_externe' => $ref, 'statut' => 'en_attente', 'created_at' => now(), 'updated_at' => now()]);
        })(),
    };
    dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['note' => 'Secret du jour'])->assertOk();
    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/lien");
    expect(json_encode(dapDossier($remise)))->not->toContain('Secret')->and($remise->json('result.a_verifier'))->toBe(['fiches' => 0, 'elements' => 1]) // la note
        ->and(dapMetadata($this)['note'])->toBe('Secret du jour');
})->with(['autre version d’une transmission', 'échange masqué', 'proposition d’un autre']);

test('adresse partagée : un compte au nom de l’une des fiches est retenu lui aussi, et se désigne', function () {
    dapPaul($this, 'contacts');
    $compte = dapCompte($this, 'Marie Exemple');
    expect(array_column(dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->json('fiches'), 'ref'))->toContain("comptes:{$compte}");
    $dossier = dapDossier(dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['fiches' => ["contacts:{$this->marie}"]]));
    expect($dossier['comptes_crm'])->toBe([])->and($dossier['sessions_ouvertes'])->toBe([])->and($dossier['a_verifier']['elements'])->toBe(2);
});

test('un ancien membre de l’espace, révoqué : son compte n’est ni montré ni désignable, seulement compté', function () {
    $compte = dapCompte($this, 'Paul Ailleurs', Banc::espace());
    DB::table('user_workspaces')->insert(['user_id' => $compte, 'workspace_id' => $this->espace, 'role_slug' => 'viewer', 'revoked_at' => now()]);
    expect(dapAppeler($this->proprio, 'GET', "{$this->demande}/fiches")->json('fiches'))->toBe([]);
    dapAppeler($this->proprio, 'POST', "{$this->demande}/process", ['fiches' => ["comptes:{$compte}"]])->assertStatus(422);
    expect(dapAppeler($this->proprio, 'POST', "{$this->demande}/process")->json('result.a_verifier'))->toBe(['fiches' => 0, 'elements' => 2]); // le compte et sa session
});

test('un compte déjà fermé, d’un autre nom que la fiche, est retenu et compté comme les autres', function () {
    DB::table('users')->where('id', dapCompte($this, 'Paul Secret'))->update(['deleted_at' => now()]);
    $remise = dapAppeler($this->proprio, 'POST', "{$this->demande}/process");
    expect(json_encode(dapDossier($remise)))->not->toContain('Secret')->and($remise->json('result.a_verifier.elements'))->toBe(2);
});

test('compte du CRM à une adresse accentuée : l’effacement le ferme ; déjà fermé, il est encore dans la copie', function () {
    DB::table('contacts')->where('id', $this->marie)->update(['email' => DAP_ACCENT]);
    $compte = dapCompte($this, 'Marie Exemple');
    DB::table('users')->where('id', $compte)->update(['email' => 'Élodie@partagee.test']);
    $demande = fn (string $type): int => (int) RgpdRequest::create(['workspace_id' => $this->espace, 'type' => $type, 'status' => 'pending', 'subject_email' => DAP_ACCENT, 'requested_at' => now()])->id;
    dapAppeler($this->proprio, 'POST', $demande('erasure') . '/process')->assertOk();
    expect(DB::table('users')->where('id', $compte)->value('deleted_at'))->not->toBeNull();
    expect(array_column(dapDossier(dapAppeler($this->proprio, 'POST', $demande('access') . '/process'))['comptes_crm'], 'id'))->toBe([$compte]);
});
