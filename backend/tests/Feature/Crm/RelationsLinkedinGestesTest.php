<?php

/**
 * Relations LinkedIn (lot C) — les gestes du propriétaire sur une relation (rattacher, trancher, ne plus garder, opposition),
 * l'export, la notice préalable à l'import, l'effacement et la portabilité. Personnes et profils entièrement fictifs.
 */

use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Rgpd\GdprErasureService;
use App\Services\Rgpd\GdprPortabilityService;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RLG = '/api/v1/crm/relations-linkedin';

beforeEach(function () {
    config([
        'crm.console_v2' => true,
        'notice.responsable' => 'Société Fictive', 'notice.adresse' => '1 rue Fictive, 00000 Ville', 'notice.contact' => 'contact@example.test', 'notice.valide' => true,
    ]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-rlg', 'name' => 'Espace RLG', 'settings' => []])->id;
    $this->entreprise = rlgEntreprise($this->ws, '900000901', 'ZZ Atelier');
    $this->owner = rlgActeur($this->ws, 'owner');
    $this->actingAs($this->owner);
});

function rlgEntreprise(string $ws, string $siren, string $nom): int
{
    return (int) DB::table('companies')->insertGetId([
        'workspace_id' => $ws, 'siren' => $siren, 'denomination' => $nom, 'discovery_source' => 'site', 'quality_score' => 0,
        'signals' => '{}', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b', 'field_origins' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function rlgActeur(string $ws, string $role): User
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

/** @param array<string, mixed> $plus */
function rlgContact(string $ws, int $entreprise, string $prenom, string $nom, ?string $lien = null, array $plus = []): int
{
    return (int) DB::table('contacts')->insertGetId($plus + [
        'workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => $prenom, 'last_name' => $nom, 'linkedin_url' => $lien,
        'discovery_source' => 'site', 'sources' => '["site"]', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function rlgLigne(int $n, string $prenom, string $nom, string $slug): array
{
    return ['ligne' => $n, 'prenom' => $prenom, 'nom' => $nom, 'url' => $slug === '' ? '' : "https://www.linkedin.com/in/{$slug}", 'date' => '30 Dec 2025'];
}

/** Importe par les routes et rend les identifiants par prénom. @return array<string, int> */
function rlgImporter(object $t, array $lignes): array
{
    $c = $t->postJson(RLG . '/controle', ['lignes' => $lignes])->assertOk()->json();
    $t->postJson(RLG . '/importer', ['lignes' => $lignes, 'empreinte' => $c['empreinte'], 'comptes' => $c['comptes']])->assertOk();

    return DB::table('relations_linkedin')->whereNotNull('prenom')->pluck('id', 'prenom')->map(static fn ($i): int => (int) $i)->all();
}

function rlgRelation(int $id): object
{
    return DB::table('relations_linkedin')->where('id', $id)->first();
}

test('rattacher : un contact ordinaire est créé, avec son lien et sa provenance, et la relation ne garde plus le nom', function () {
    $id = rlgImporter($this, [rlgLigne(2, 'Nadia', 'Neuve', 'nadia-neuve')])['Nadia'];
    $this->postJson(RLG . "/{$id}/rattacher", ['company_id' => $this->entreprise, 'fonction' => 'Gérante'])->assertOk()->assertJsonPath('etat', 'rattachee');

    $c = DB::table('contacts')->where('last_name', 'Neuve')->first();
    expect($c)->not->toBeNull()->and($c->company_id)->toBe($this->entreprise)->and($c->role)->toBe('Gérante')->and($c->email)->toBeNull()
        ->and($c->linkedin_url)->toBe('https://www.linkedin.com/in/nadia-neuve')->and($c->sources)->toContain('console:linkedin');
    $r = rlgRelation($id);
    expect($r->etat)->toBe('rattachee')->and((int) $r->contact_id)->toBe((int) $c->id)->and($r->prenom)->toBeNull()->and($r->nom)->toBeNull();
    $this->getJson(RLG . '?etat=rattachee')->assertOk()->assertJsonPath('data.0.organisation', 'ZZ Atelier')->assertJsonPath('data.0.company_id', $this->entreprise);

    // Un second clic ne crée rien.
    $this->postJson(RLG . "/{$id}/rattacher", ['company_id' => $this->entreprise])->assertStatus(409);
    expect(DB::table('contacts')->count())->toBe(1);
    $journal = json_encode(DB::table('business_events')->where('action', 'like', 'relations_linkedin.%')->get(), JSON_THROW_ON_ERROR);
    expect($journal)->toContain('relations_linkedin.rattachee')->not->toContain('Neuve')->not->toContain('nadia-neuve');
});

test('rattacher : même nom dans la même entreprise = la fiche existante est proposée, jamais fusionnée seule', function () {
    $id = rlgImporter($this, [rlgLigne(2, 'Nadia', 'Neuve', 'nadia-neuve')])['Nadia'];
    $fiche = rlgContact($this->ws, $this->entreprise, 'Nadia', 'Neuve');

    $this->postJson(RLG . "/{$id}/rattacher", ['company_id' => $this->entreprise])->assertStatus(409)
        ->assertJsonPath('error', 'doublons')->assertJsonPath('doublons.0.id', $fiche);
    expect(rlgRelation($id)->etat)->toBe('a_rattacher')->and(DB::table('contacts')->count())->toBe(1);
    // Une fiche qui n'a pas été proposée n'est pas acceptée.
    $autre = rlgContact($this->ws, rlgEntreprise($this->ws, '900000902', 'ZZ Autre'), 'Luc', 'Ailleurs');
    $this->postJson(RLG . "/{$id}/rattacher", ['company_id' => $this->entreprise, 'fusionner_avec' => $autre])->assertStatus(422);

    $this->postJson(RLG . "/{$id}/rattacher", ['company_id' => $this->entreprise, 'fusionner_avec' => $fiche])->assertOk();
    expect(DB::table('contacts')->where('id', $fiche)->value('linkedin_url'))->toBe('https://www.linkedin.com/in/nadia-neuve')
        ->and((int) rlgRelation($id)->contact_id)->toBe($fiche)->and(DB::table('contacts')->count())->toBe(2);
});

test('rattacher : refusé si le profil est porté par une fiche retirée ou au registre des refus', function () {
    $ids = rlgImporter($this, [rlgLigne(2, 'Nadia', 'Neuve', 'nadia-neuve'), rlgLigne(3, 'Noe', 'Nouveau', 'noe-nouveau')]);
    rlgContact($this->ws, rlgEntreprise($this->ws, '900000903', 'ZZ Autre'), 'N', 'Autrenom', 'https://www.linkedin.com/in/nadia-neuve', ['deleted_at' => now()]);
    $this->postJson(RLG . "/{$ids['Nadia']}/rattacher", ['company_id' => $this->entreprise])->assertStatus(409)->assertJsonPath('error', 'opposition');

    (new RegistreOppositionLinkedin)->inscrire($this->ws, 'https://www.linkedin.com/in/noe-nouveau', 'demande de la personne', 'essai', 'manuel');
    $this->postJson(RLG . "/{$ids['Noe']}/rattacher", ['company_id' => $this->entreprise])->assertNotFound();
    expect(DB::table('contacts')->where('last_name', 'Nouveau')->count())->toBe(0);
});

test('à vérifier : « c’est la même personne » ajoute le lien à la fiche sans rien écraser ; « ce n’est pas elle » la remet à rattacher', function () {
    $fiche = rlgContact($this->ws, $this->entreprise, 'Paul', 'Sanslien', null, ['role' => 'Directeur']);
    $autre = rlgContact($this->ws, $this->entreprise, 'Zoe', 'Seconde');
    $ids = rlgImporter($this, [rlgLigne(2, 'Paul', 'Sanslien', 'paul-zz'), rlgLigne(3, 'Zoe', 'Seconde', 'zoe-zz')]);

    $this->getJson(RLG . "/{$ids['Paul']}/fiches")->assertOk()->assertJsonPath('fiches.0.id', $fiche)->assertJsonPath('fiches.0.organisation', 'ZZ Atelier')
        ->assertJsonPath('fiches.0.profil', 'aucun')->assertJsonCount(1, 'fiches');
    $this->postJson(RLG . "/{$ids['Paul']}/meme-personne", ['contact_id' => $autre])->assertStatus(422);
    $this->postJson(RLG . "/{$ids['Paul']}/meme-personne", ['contact_id' => $fiche])->assertOk();
    $c = DB::table('contacts')->where('id', $fiche)->first();
    expect($c->linkedin_url)->toBe('https://www.linkedin.com/in/paul-zz')->and($c->role)->toBe('Directeur')
        ->and(rlgRelation($ids['Paul'])->etat)->toBe('rattachee')->and(rlgRelation($ids['Paul'])->nom)->toBeNull();

    $this->postJson(RLG . "/{$ids['Zoe']}/autre-personne")->assertOk();
    expect(rlgRelation($ids['Zoe'])->etat)->toBe('a_rattacher')->and(DB::table('contacts')->where('id', $autre)->value('linkedin_url'))->toBeNull();
});

test('un lien existant n’est jamais écrasé', function () {
    $fiche = rlgContact($this->ws, $this->entreprise, 'Paul', 'Sanslien', 'https://www.linkedin.com/company/zz');
    $id = rlgImporter($this, [rlgLigne(2, 'Paul', 'Sanslien', 'paul-zz')])['Paul'];
    $this->postJson(RLG . "/{$id}/meme-personne", ['contact_id' => $fiche])->assertOk();
    expect(DB::table('contacts')->where('id', $fiche)->value('linkedin_url'))->toBe('https://www.linkedin.com/company/zz');
});

test('ne plus garder : aucune ligne effacée, relation vidée, profil au registre, jamais réimportée, même sous un autre lien ou sans lien', function () {
    $lignes = [rlgLigne(2, 'Nadia', 'Neuve', 'nadia-neuve')];
    $id = rlgImporter($this, $lignes)['Nadia'];
    $this->postJson(RLG . "/{$id}/retirer", ['motif' => 'ne_plus_garder'])->assertOk();

    $r = rlgRelation($id);
    expect($r->etat)->toBe('retiree')->and($r->prenom)->toBeNull()->and($r->nom)->toBeNull()->and($r->profil)->toBeNull()
        ->and(DB::table('envoi_oppositions_linkedin')->count())->toBe(1);
    $this->getJson(RLG)->assertOk()->assertJsonPath('total', 0);
    $this->postJson(RLG . "/{$id}/retirer", ['motif' => 'ne_plus_garder'])->assertNotFound();

    foreach (['nadia-neuve', 'nadia-nouveau-lien', ''] as $slug) {
        $c = $this->postJson(RLG . '/controle', ['lignes' => [rlgLigne(2, 'Nadia', 'Neuve', $slug)]])->assertOk()->json('comptes');
        expect($c['nouvelles'] + $c['a_verifier'])->toBe(0, $slug);
    }
    expect((bool) DB::selectOne("SELECT has_table_privilege('axion_app', 'relations_linkedin', 'DELETE') AS oui")->oui)->toBeFalse();
});

test('retirer une relation rattachée garde la fiche ; l’opposition ferme aussi son adresse', function () {
    $fiche = rlgContact($this->ws, $this->entreprise, 'Ines', 'Connue', 'https://www.linkedin.com/in/ines-connue', ['email' => 'ines@example.test']);
    rlgImporter($this, [rlgLigne(2, 'Ines', 'Connue', 'ines-connue')]);
    $id = (int) DB::table('relations_linkedin')->where('contact_id', $fiche)->value('id');

    $this->postJson(RLG . "/{$id}/retirer", ['motif' => 'opposition'])->assertOk();
    expect(rlgRelation($id)->etat)->toBe('retiree')->and(DB::table('contacts')->where('id', $fiche)->whereNull('deleted_at')->count())->toBe(1)
        ->and(DB::table('opt_out')->where('email_hash', hash('sha256', 'ines@example.test'))->count())->toBeGreaterThan(0)
        ->and(DB::table('envoi_oppositions_linkedin')->count())->toBe(1);
});

test('« ne plus garder » sans opposition ne ferme pas l’adresse', function () {
    $fiche = rlgContact($this->ws, $this->entreprise, 'Ines', 'Connue', 'https://www.linkedin.com/in/ines-connue', ['email' => 'ines@example.test']);
    rlgImporter($this, [rlgLigne(2, 'Ines', 'Connue', 'ines-connue')]);
    $id = (int) DB::table('relations_linkedin')->where('contact_id', $fiche)->value('id');
    $this->postJson(RLG . "/{$id}/retirer", ['motif' => 'ne_plus_garder'])->assertOk();
    expect(DB::table('opt_out')->count())->toBe(0);
});

test('chacun ne touche que SES relations, et seul le propriétaire : aucun autre rôle', function () {
    $id = rlgImporter($this, [rlgLigne(2, 'Nadia', 'Neuve', 'nadia-neuve')])['Nadia'];
    $gestes = [['post', 'rattacher', ['company_id' => $this->entreprise]], ['post', 'meme-personne', ['contact_id' => 1]], ['post', 'autre-personne', []],
        ['post', 'retirer', ['motif' => 'ne_plus_garder']]];
    $this->actingAs(rlgActeur($this->ws, 'owner'));
    foreach ($gestes as [, $geste, $corps]) {
        $this->postJson(RLG . "/{$id}/{$geste}", $corps)->assertNotFound();
    }
    $this->getJson(RLG . "/{$id}/fiches")->assertNotFound();
    expect($this->get(RLG . '/export')->assertOk()->streamedContent())->not->toContain('Neuve');
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->actingAs(rlgActeur($this->ws, $role));
        foreach ($gestes as [, $geste, $corps]) {
            $this->postJson(RLG . "/{$id}/{$geste}", $corps)->assertForbidden();
        }
        $this->getJson(RLG . "/{$id}/fiches")->assertForbidden();
        $this->getJson(RLG . '/export')->assertForbidden();
    }
    expect(rlgRelation($id)->etat)->toBe('a_rattacher');
});

test('export : mes relations gardées, formules neutralisées, journal sans nom', function () {
    $ids = rlgImporter($this, [rlgLigne(2, 'Nadia', 'Neuve', 'nadia-neuve'), rlgLigne(3, '=1+1', 'Formule', 'formule-zz'), rlgLigne(4, 'Retiree', 'Disparue', 'retiree-zz')]);
    $this->postJson(RLG . "/{$ids['Retiree']}/retirer", ['motif' => 'ne_plus_garder'])->assertOk();

    $csv = $this->get(RLG . '/export')->assertOk()->assertDownload('relations-linkedin.csv')->streamedContent();
    expect($csv)->toContain('Neuve')->toContain('https://www.linkedin.com/in/nadia-neuve')->toContain('30/12/2025')->toContain("'=1+1")->not->toContain('Disparue');
    $journal = json_encode(DB::table('business_events')->where('action', 'relations_linkedin.exportees')->get(), JSON_THROW_ON_ERROR);
    expect($journal)->toContain('exportees')->not->toContain('Neuve');
});

test('notice incomplète : la liste le dit en mots simples, et l’import réel est fermé (le contrôle reste possible)', function () {
    config(['notice.valide' => false, 'notice.adresse' => '']);
    $n = $this->getJson(RLG)->assertOk()->json('notice');
    expect($n['pret'])->toBeFalse()->and($n['manques'])->toHaveCount(2)->and(implode(' ', $n['manques']))->not->toContain('NOTICE_')
        ->and($n['page'])->toEndWith('/notice-collecte');

    $lignes = [rlgLigne(2, 'Nadia', 'Neuve', 'nadia-neuve')];
    $c = $this->postJson(RLG . '/controle', ['lignes' => $lignes])->assertOk()->json();
    $this->postJson(RLG . '/importer', ['lignes' => $lignes, 'empreinte' => $c['empreinte'], 'comptes' => $c['comptes']])
        ->assertStatus(409)->assertJsonPath('error', 'notice_incomplete');
    expect(DB::table('relations_linkedin')->count())->toBe(0);
});

test('la page publique informe les relations LinkedIn', function () {
    $this->get('/notice-collecte')->assertOk()->assertSee('relations LinkedIn', false)->assertSee('date de mise en relation', false);
});

test('effacement d’une personne : sa relation est vidée et ne revient pas', function () {
    rlgContact($this->ws, $this->entreprise, 'Ines', 'Connue', 'https://www.linkedin.com/in/ines-connue', ['email' => 'ines@example.test']);
    rlgImporter($this, [rlgLigne(2, 'Ines', 'Connue', 'ines-connue')]);

    app(GdprErasureService::class)->erase('ines@example.test');

    $r = DB::table('relations_linkedin')->whereNotNull('contact_id')->first();
    expect($r->etat)->toBe('retiree')->and($r->profil)->toBeNull()->and(DB::table('envoi_oppositions_linkedin')->count())->toBe(1);
});

test('portabilité : le dossier d’une personne porte sa relation', function () {
    Storage::fake('local');
    rlgContact($this->ws, $this->entreprise, 'Ines', 'Connue', 'https://www.linkedin.com/in/ines-connue', ['email' => 'ines@example.test']);
    rlgImporter($this, [rlgLigne(2, 'Ines', 'Connue', 'ines-connue')]);

    WorkspaceContext::run($this->ws, fn () => DB::transaction(fn () => app(GdprPortabilityService::class)->export('ines@example.test')));

    $fichiers = Storage::disk('local')->allFiles();
    $dossier = json_decode(Crypt::decryptString(Storage::disk('local')->get($fichiers[0])), true, 512, JSON_THROW_ON_ERROR);
    expect($dossier['relations_linkedin'])->toHaveCount(1)->and($dossier['relations_linkedin'][0]['en_relation_depuis'])->toBe('2025-12-30')
        ->and($dossier['relations_linkedin'][0]['profil'])->toBe('https://www.linkedin.com/in/ines-connue');
});
