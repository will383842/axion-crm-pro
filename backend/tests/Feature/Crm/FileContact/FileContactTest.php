<?php

use App\Crm\FileContact\FileContact;
use App\Crm\FileContact\ReglagesFileContact;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** V4-15 — lecture des affaires, réglages par rôle. Données inventées (exemple.test, numéros fictifs). */
beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32)]);
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-12-22 10:00', 'UTC')); // mardi 11:00 à Paris
});
afterEach(fn () => Carbon\Carbon::setTestNow());

function v415Espace(bool $actif = true): Workspace
{
    return Workspace::create([
        'id' => (string) Str::uuid(), 'slug' => 'v415-' . Str::random(8), 'name' => 'Espace V4-15',
        'settings' => $actif ? ['file_contact' => array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true])] : [],
    ]);
}

function v415Membre(Workspace $espace, string $role): User
{
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => $role . '-' . Str::random(6) . '@exemple.test', 'name' => 'Compte Test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace->id, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace->id);
    $user->assignRole($role);

    return $user;
}

/** @return int identifiant de l'affaire */
function v415Affaire(Workspace $espace, string $telephone, array $contact = [], array $affaire = [], array $societe = []): int
{
    $cie = DB::table('companies')->insertGetId(array_merge([
        'workspace_id' => $espace->id, 'denomination' => 'Société fictive ' . Str::random(5), 'siren' => (string) random_int(100000000, 999999999),
    ], $societe));
    $personne = DB::table('contacts')->insertGetId(array_merge([
        'workspace_id' => $espace->id, 'company_id' => $cie, 'last_name' => 'Fictif' . Str::random(5),
        'phone' => $telephone, 'email' => Str::random(6) . '@exemple.test', 'legal_basis' => 'legitimate_interest_b2b',
    ], $contact));

    return DB::table('deals')->insertGetId(array_merge([
        'workspace_id' => $espace->id, 'company_id' => $cie, 'primary_contact_id' => $personne,
    ], $affaire));
}

test('propose l’affaire saine ; écarte opposition au téléphone, à l’adresse et refus ancien', function () {
    $espace = v415Espace();
    $saine = v415Affaire($espace, '+33199000001');
    $tel = v415Affaire($espace, '+33199000002');
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'phone' => '+33199000002', 'reason' => 'gdpr_art21']);
    $mail = v415Affaire($espace, '+33199000003', ['email' => 'refus@exemple.test']);
    DB::table('opt_out')->insert(['scope' => 'business', 'source' => 'test', 'email_hash' => ListeSuppression::empreinte('refus@exemple.test'), 'reason' => 'gdpr_art21']);
    $refus = v415Affaire($espace, '+33199000004', [], ['derniere_tentative_resultat' => 'refus', 'derniere_tentative_le' => now()->subYear(), 'status' => 'lost']);
    $encore = v415Affaire($espace, '+33199000004'); // même numéro : le refus suit la personne

    $r = (new FileContact)->construire((string) $espace->id);

    expect($r['proposables'])->toBe([$saine])
        ->and($r['ecartes'][$tel])->toContain('opposition')
        ->and($r['ecartes'][$mail])->toContain('opposition')
        ->and($r['ecartes'][$encore])->toContain('refus')
        ->and($r['ecartes'])->not->toHaveKey($refus);
});

test('plafond sur 30 jours par personne, toutes affaires confondues', function () {
    $espace = v415Espace();
    v415Affaire($espace, '+33199000005', [], ['nb_tentatives_contact' => 3, 'derniere_tentative_le' => now()->subDays(10), 'status' => 'lost']);
    v415Affaire($espace, '+33199000005', [], ['nb_tentatives_contact' => 1, 'derniere_tentative_le' => now()->subDays(29), 'status' => 'lost']);
    $courante = v415Affaire($espace, '+33199000005');

    expect((new FileContact)->construire((string) $espace->id)['ecartes'][$courante])->toContain('plafond_personne');
});

test('cloisonnement : les affaires et les tentatives d’un autre espace ne comptent pas', function () {
    $a = v415Espace();
    $b = v415Espace();
    $deA = v415Affaire($a, '+33199000006');
    v415Affaire($b, '+33199000006', [], ['nb_tentatives_contact' => 9, 'derniere_tentative_le' => now()]);
    v415Affaire($b, '+33199000007');

    $r = (new FileContact)->construire((string) $a->id);
    expect($r['proposables'])->toBe([$deA])->and($r['ecartes'])->toBe([]);
});

test('éteint par défaut, hors horaires, ou espace inconnu : rien', function () {
    $eteint = v415Espace(false);
    v415Affaire($eteint, '+33199000008');
    expect((new FileContact)->construire((string) $eteint->id)['proposables'])->toBe([]);

    $allume = v415Espace();
    v415Affaire($allume, '+33199000009');
    $nuit = (new FileContact)->construire((string) $allume->id, CarbonImmutable::parse('2026-12-22 22:00', 'UTC'));
    expect($nuit['proposables'])->toBe([])->and($nuit['fermeture'])->toBe('hors_horaire');
});

test('réglages : seul le propriétaire lit et écrit', function (string $role) {
    $espace = v415Espace(false);
    $this->actingAs(v415Membre($espace, $role))->getJson('/api/v1/reglages/file-contact')->assertForbidden();
    $this->putJson('/api/v1/reglages/file-contact', ReglagesFileContact::DEFAUTS)->assertForbidden();
})->with(['admin', 'operator', 'viewer']);

test('propriétaire : écrit, chaque changement au journal avec avant et après ; rejeu identique muet', function () {
    $espace = v415Espace(false);
    $this->actingAs(v415Membre($espace, 'owner'));
    $voulus = array_merge(ReglagesFileContact::DEFAUTS, ['actif' => true, 'plafond_jour' => 5]);

    $this->getJson('/api/v1/reglages/file-contact')->assertOk()->assertJsonPath('actif', false);
    $this->putJson('/api/v1/reglages/file-contact', $voulus)->assertOk()->assertJsonPath('plafond_jour', 5);
    $this->putJson('/api/v1/reglages/file-contact', $voulus)->assertOk();

    $lignes = DB::table('business_events')->where('workspace_id', $espace->id)->where('action', 'file_contact.reglages_modifies')->get();
    expect($lignes)->toHaveCount(1);
    $contexte = json_decode((string) $lignes[0]->context, true);
    expect($contexte['avant']['actif'])->toBeFalse()->and($contexte['apres']['plafond_jour'])->toBe(5);
});

test('réglages hors bornes refusés (422) ; PUT /workspace ne les écrit ni ne les efface', function () {
    $espace = v415Espace();
    $this->actingAs(v415Membre($espace, 'owner'));

    $this->putJson('/api/v1/reglages/file-contact', array_merge(ReglagesFileContact::DEFAUTS, ['jours' => [7]]))->assertStatus(422);
    $this->putJson('/api/v1/workspace', ['settings' => ['file_contact' => ['actif' => true]]])->assertStatus(422);
    $this->putJson('/api/v1/workspace', ['settings' => ['autre' => 1]])->assertOk();

    expect(ReglagesFileContact::lire((string) $espace->id)['actif'])->toBeTrue();
});
