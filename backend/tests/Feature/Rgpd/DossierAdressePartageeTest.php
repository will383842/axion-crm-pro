<?php

/**
 * U4, relecture : une adresse que plusieurs noms partagent (secrétariat, couple, boîte d'équipe). Au doute, rien n'est livré, et le manque se dit : à
 * l'écran avant la remise, et dans le dossier. Une personne habilitée désigne les fiches du demandeur. Sous `axion_app`, données fictives.
 */

use App\Crm\Ingest\AppliquerEnrichissement;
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
