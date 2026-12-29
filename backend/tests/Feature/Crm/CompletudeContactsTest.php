<?php

/**
 * Suites de la recette des écrans (28/12/2026) : ce que le serveur doit rendre ou accepter pour que les écrans Entreprises, Contacts et
 * Newsletter tiennent leur promesse. Une adresse ou un numéro saisi à la main ne rouvre jamais une personne opposée, et une adresse
 * construite recopiée à la main le reste. Données fictives.
 */

use App\Crm\Contacts\ImportContacts;
use App\Crm\Emails\AdresseConstruite;
use App\Crm\Identite\CleDePersonne;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.console_v2' => true, 'crm.ingest.business_workspace' => 'axion-ia', 'crm.person_key.secret' => 'secret-fictif-de-test']);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => []])->id;
    $this->fiche = ccEntreprise($this->espace, '900000801', 'ZZ Alpha', 'Lyon');
    $this->actingAs(ccCompte($this->espace, 'admin'));
});

function ccCompte(string $espace, string $role): User
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => "cc.{$role}@example.invalid", 'name' => 'Compte fictif', 'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $espace, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);
    DB::table('user_workspaces')->insertOrIgnore(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role, 'invited_at' => now(), 'joined_at' => now()]);

    return $u;
}

function ccEntreprise(string $espace, string $siren, string $nom, ?string $ville = null, array $plus = []): int
{
    return (int) DB::table('companies')->insertGetId($plus + ['workspace_id' => $espace, 'siren' => $siren, 'denomination' => $nom, 'city' => $ville, 'discovery_source' => 'site', 'quality_score' => 0,
        'signals' => '{}', 'metadata' => '{}', 'field_origins' => '{}', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]);
}

function ccContact(string $espace, int $fiche, string $nom, ?string $email, array $plus = []): int
{
    return (int) DB::table('contacts')->insertGetId($plus + ['workspace_id' => $espace, 'company_id' => $fiche, 'first_name' => 'Zoé', 'last_name' => $nom, 'email' => $email, 'person_key' => CleDePersonne::pour($email),
        'discovery_source' => 'site', 'sources' => '["site"]', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]);
}

/** @return array<string, mixed> */
function ccSaisie(array $plus = []): array
{
    return $plus + ['first_name' => 'Zoé', 'last_name' => 'ZZNouvelle', 'email' => 'zoe.nouvelle@example.test', 'company_id' => test()->fiche, 'provenance' => 'salon'];
}

function ccNumeroOppose(string $numero): void
{
    DB::table('opt_out')->insert(['email' => null, 'phone' => $numero, 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
}

test('CA6 — « Terminer » clôt un rappel posé sur la fiche contact ; jamais la tâche d’une autre personne', function () {
    $e = 'zoe.lettre@example.test';
    $cle = CleDePersonne::pour($e);
    $contact = ccContact($this->espace, $this->fiche, 'ZZLettre', $e);
    $personne = (int) DB::table('personnes')->insertGetId(['workspace_id' => $this->espace, 'person_key' => $cle, 'email' => $e, 'email_hash' => hash('sha256', $e), 'email_nature' => 'pro', 'premiere_source' => 'guide-ia',
        'premiere_source_at' => now(), 'derniere_interaction_at' => now(), 'legal_basis' => 'consent', 'created_at' => now(), 'updated_at' => now()]);
    $rappel = $this->postJson("/api/v1/crm/persons/{$cle}/rappel", ['le' => '2027-02-01'])->assertCreated()->json('activity_id');
    $autre = (int) DB::table('activities')->insertGetId(['workspace_id' => $this->espace, 'type' => 'task', 'kind' => 'task', 'title' => 'Autre', 'person_key' => str_repeat('b', 64), 'subject_type' => 'contact', 'subject_id' => $contact, 'occurred_at' => now(), 'created_at' => now()]);

    $this->postJson("/api/v1/crm/personnes/{$personne}/taches/{$rappel}/terminer")->assertOk();
    $this->postJson("/api/v1/crm/personnes/{$personne}/taches/{$rappel}/terminer")->assertNotFound();
    $this->postJson("/api/v1/crm/personnes/{$personne}/taches/{$autre}/terminer")->assertNotFound();
    expect(DB::table('activities')->whereNotNull('done_at')->pluck('id')->all())->toBe([$rappel]);
});

test('CA8 — un contact sans e-mail s’ajoute et s’importe', function () {
    $this->postJson('/api/v1/crm/contacts', ccSaisie(['email' => '']))->assertCreated();
    $bilan = WorkspaceContext::run($this->espace, fn () => (new ImportContacts)->importer($this->espace, [['ligne' => 2, 'prenom' => 'Ada', 'nom' => 'ZZImport', 'email' => '', 'organisation' => 'ZZ Alpha', 'fonction' => '', 'provenance' => 'salon']], (string) auth()->id()));
    expect($bilan['crees'])->toBe(1)->and(DB::table('contacts')->whereNull('email')->count())->toBe(2);
});

test('CA9 — la fiche relit la provenance choisie ; une fiche découverte autrement garde la sienne, même complétée à la main', function () {
    $lire = fn (string $e): string => (string) $this->getJson('/api/v1/crm/persons/' . CleDePersonne::pour($e) . '/timeline')->assertOk()->json('fiche.provenance');
    $this->postJson('/api/v1/crm/contacts', ccSaisie())->assertCreated();
    ccContact($this->espace, $this->fiche, 'ZZSite', 'zoe.site@example.test', ['sources' => '["site","console:salon"]']);
    ccContact($this->espace, $this->fiche, 'ZZVide', 'zoe.vide@example.test', ['discovery_source' => 'console', 'sources' => '[]']);

    expect($lire('zoe.nouvelle@example.test'))->toBe('salon')->and($lire('zoe.site@example.test'))->toBe('site')->and($lire('zoe.vide@example.test'))->toBe('console');
});

test('CA10 — le téléphone s’ajoute, se relit (masqué sans le droit) et se corrige', function () {
    $id = $this->postJson('/api/v1/crm/contacts', ccSaisie(['phone' => '01 99 00 08 01']))->assertCreated()->json('fiche.id');
    $cle = CleDePersonne::pour('zoe.nouvelle@example.test');
    $fiche = fn (): array => $this->getJson("/api/v1/crm/persons/{$cle}/timeline")->assertOk()->json('fiche');
    expect($fiche())->toMatchArray(['telephone' => '01 99 00 08 01', 'telephone_masque' => false, 'etat_telephone' => 'ouvert']);

    $this->patchJson("/api/v1/crm/contacts/{$id}", ['phone' => '01 99 00 08 02'])->assertOk()->assertJsonPath('etat_telephone', 'ouvert');
    ccNumeroOppose('+33199000803');
    $this->patchJson("/api/v1/crm/contacts/{$id}", ['phone' => '01 99 00 08 03'])->assertOk()->assertJsonPath('etat_telephone', 'oppose');
    $this->postJson("/api/v1/crm/persons/{$cle}/appels", ['compte_rendu' => 'x'])->assertStatus(409);

    $this->actingAs(ccCompte($this->espace, 'viewer'));
    expect($fiche()['telephone'])->not->toContain('99')->and($fiche()['telephone_masque'])->toBeTrue();
});

test('CA10 — un numéro opposé n’est jamais ajouté à la main, seul ou parmi d’autres ; ni par une fusion', function () {
    ccNumeroOppose('+33199000804');
    $avant = DB::table('contacts')->count();
    foreach (['01 99 00 08 04', '+33 1 99 00 08 04', '01 99 00 08 05 / 01 99 00 08 04'] as $numero) {
        $this->postJson('/api/v1/crm/contacts', ccSaisie(['phone' => $numero]))->assertStatus(422)->assertJsonPath('error', 'telephone_oppose');
    }
    expect(DB::table('contacts')->count())->toBe($avant);

    $cible = ccContact($this->espace, $this->fiche, 'ZZCible', 'zoe.cible@example.test');
    $fusion = ['email' => 'zoe.cible@example.test', 'doublon' => 'fusionner', 'fusionner_avec' => $cible];
    $this->postJson('/api/v1/crm/contacts', ccSaisie($fusion + ['phone' => '01 99 00 08 04']))->assertStatus(422);
    expect(DB::table('contacts')->where('id', $cible)->value('phone'))->toBeNull();
    $this->postJson('/api/v1/crm/contacts', ccSaisie($fusion + ['phone' => '01 99 00 08 05']))->assertOk();
    expect(DB::table('contacts')->where('id', $cible)->value('phone'))->toBe('01 99 00 08 05');
});

test('CA10 — la personne a refusé les appels sur une autre fiche : la nouvelle naît fermée, quel que soit le numéro', function () {
    $e = 'zoe.refus@example.test';
    ccContact($this->espace, ccEntreprise($this->espace, '900000802', 'ZZ Beta'), 'ZZRefus', $e, ['phone' => '01 99 00 08 06', 'metadata' => '{"telephone_ecarte_le":"2026-12-01"}']);
    $this->postJson('/api/v1/crm/contacts', ccSaisie(['email' => $e, 'phone' => '01 99 00 08 07', 'doublon' => 'garder']))->assertCreated();
    expect($this->getJson('/api/v1/crm/persons/' . CleDePersonne::pour($e) . '/timeline')->json('fiche.etat_telephone'))->toBe('oppose');
});

test('« ne pas démarcher » : la fiche de la personne dit de ne pas lui écrire', function () {
    ccContact($this->espace, $this->fiche, 'ZZNpd', 'zoe.npd@example.test');
    $droit = fn (): array => $this->getJson('/api/v1/crm/persons/' . CleDePersonne::pour('zoe.npd@example.test') . '/timeline')->json('fiche.droit_ecrire');
    expect($droit()['verdict'])->toBe('prudence');
    NePasDemarcher::recevoir($this->espace, [['siren' => '900000801', 'siret' => null, 'fin_le' => null]]);
    expect($droit())->toBe(['verdict' => 'non', 'raison' => 'ne_pas_demarcher']);
});

test('une adresse construite recopiée à la main le reste : ajout, fusion, correction', function () {
    $construite = 'ada.zz@zz-prouve.example.test';
    $source = ccContact($this->espace, $this->fiche, 'ZZAda', $construite, ['email_pattern' => $construite]);
    // La règle que lisent la sélection, le départ, les segments et les exports.
    $retenue = fn (int $id): bool => WorkspaceContext::run($this->espace, fn (): bool => (bool) DB::table('contacts')->where('id', $id)->selectRaw(AdresseConstruite::jamaisLueSql('contacts') . ' AS r')->value('r'));

    $copie = $this->postJson('/api/v1/crm/contacts', ccSaisie(['email' => $construite, 'doublon' => 'garder']))->assertCreated()->json('fiche.id');
    $vide = ccContact($this->espace, $this->fiche, 'ZZVide', null);
    $this->postJson('/api/v1/crm/contacts', ccSaisie(['email' => $construite, 'doublon' => 'fusionner', 'fusionner_avec' => $vide]))->assertOk();
    $corrige = ccContact($this->espace, $this->fiche, 'ZZCorrige', 'autre@example.test');
    $this->patchJson("/api/v1/crm/contacts/{$corrige}", ['email' => mb_strtoupper($construite)])->assertOk();

    foreach ([$source, $copie, $vide, $corrige] as $id) {
        expect($retenue((int) $id))->toBeTrue();
    }
    // TÉMOIN : une adresse que rien ne dit construite n'est pas marquée.
    $libre = $this->postJson('/api/v1/crm/contacts', ccSaisie(['last_name' => 'ZZLibre', 'email' => 'libre@example.test']))->assertCreated()->json('fiche.id');
    expect($retenue((int) $libre))->toBeFalse();
});

test('une adresse construite le reste : source à la corbeille, ou remise sur la fiche pour laquelle elle a été construite', function () {
    $retenue = fn (int $id): bool => WorkspaceContext::run($this->espace, fn (): bool => (bool) DB::table('contacts')->where('id', $id)->selectRaw(AdresseConstruite::jamaisLueSql('contacts') . ' AS r')->value('r'));
    $jetee = 'ada.jetee@zz-prouve.example.test';
    ccContact($this->espace, $this->fiche, 'ZZJetee', $jetee, ['email_pattern' => $jetee, 'deleted_at' => now()]);
    $copie = $this->postJson('/api/v1/crm/contacts', ccSaisie(['email' => $jetee, 'doublon' => 'garder']))->assertCreated()->json('fiche.id');
    expect($retenue((int) $copie))->toBeTrue();

    $remise = 'ada.remise@zz-prouve.example.test';
    $vide = ccContact($this->espace, $this->fiche, 'ZZRemise', null, ['email_pattern' => $remise]);
    $this->postJson('/api/v1/crm/contacts', ccSaisie(['email' => $remise, 'doublon' => 'fusionner', 'fusionner_avec' => $vide]))->assertOk();
    expect(DB::table('contacts')->where('id', $vide)->value('email'))->toBe($remise)->and($retenue($vide))->toBeTrue();

    // Vidée ou corrigée depuis, la fiche d'origine ne porte plus l'adresse que dans `email_pattern` : saisie ailleurs, elle reste construite.
    $partie = 'ada.partie@zz-prouve.example.test';
    ccContact($this->espace, $this->fiche, 'ZZPartie', 'ada.corrigee@example.test', ['email_pattern' => $partie]);
    $ailleurs = $this->postJson('/api/v1/crm/contacts', ccSaisie(['last_name' => 'ZZAilleurs', 'email' => mb_strtoupper($partie), 'doublon' => 'garder']))->assertCreated()->json('fiche.id');
    expect($retenue((int) $ailleurs))->toBeTrue();

    // TÉMOIN : construite sur une fiche à la corbeille, mais lue sur une fiche vivante, elle est libre.
    $lue = 'ada.lue@zz-prouve.example.test';
    ccContact($this->espace, $this->fiche, 'ZZLueJetee', $lue, ['email_pattern' => $lue, 'deleted_at' => now()]);
    ccContact($this->espace, $this->fiche, 'ZZLue', $lue);
    $libre = $this->postJson('/api/v1/crm/contacts', ccSaisie(['last_name' => 'ZZLibreLue', 'email' => $lue, 'doublon' => 'garder']))->assertCreated()->json('fiche.id');
    expect($retenue((int) $libre))->toBeFalse();

    // TÉMOIN : une autre adresse donnée sur cette même fiche n'est pas retenue par l'ancien motif.
    $autre = ccContact($this->espace, $this->fiche, 'ZZAutre', null, ['email_pattern' => 'ada.ancienne@zz-prouve.example.test']);
    $this->postJson('/api/v1/crm/contacts', ccSaisie(['email' => 'ada.donnee@example.test', 'doublon' => 'fusionner', 'fusionner_avec' => $autre]))->assertOk();
    expect($retenue($autre))->toBeFalse();
});

test('une adresse qui ne survit que dans le motif, mais réellement lue sur une page, est libre à la saisie', function () {
    $lue = 'ada.page@zz-prouve.example.test';
    ccContact($this->espace, $this->fiche, 'ZZPageAncienne', null, ['email_pattern' => $lue]);
    ccEntreprise($this->espace, '900000805', 'ZZ Page', 'Lyon', ['email_generic' => $lue]);
    $libre = $this->postJson('/api/v1/crm/contacts', ccSaisie(['email' => $lue, 'doublon' => 'garder']))->assertCreated()->json('fiche.id');
    expect(DB::table('contacts')->where('id', $libre)->value('email_pattern'))->toBeNull();
});

test('fusion et correction sans motif : l’ancien motif de la fiche n’est pas effacé', function () {
    $ancienne = 'ada.ancienne@zz-prouve.example.test';
    $vide = ccContact($this->espace, $this->fiche, 'ZZFusion', null, ['email_pattern' => $ancienne]);
    $this->postJson('/api/v1/crm/contacts', ccSaisie(['email' => 'ada.neuve@example.test', 'doublon' => 'fusionner', 'fusionner_avec' => $vide]))->assertOk();
    $corrige = ccContact($this->espace, $this->fiche, 'ZZCorrection', 'avant@example.test', ['email_pattern' => $ancienne]);
    $this->patchJson("/api/v1/crm/contacts/{$corrige}", ['email' => 'apres@example.test'])->assertOk();

    expect(DB::table('contacts')->whereIn('id', [$vide, $corrige])->orderBy('id')->pluck('email_pattern')->all())->toBe([$ancienne, $ancienne]);
});

test('choisir une entreprise : un nom de deux lettres tapé en entier est proposé', function () {
    $hp = ccEntreprise($this->espace, '900000803', 'HP', 'Lyon');
    ccEntreprise($this->espace, '900000804', 'HP Conseil', 'Lyon');
    $chercher = fn (string $q) => $this->getJson('/api/v1/crm/entreprises/choix?q=' . urlencode($q))->assertOk();
    expect(array_column($chercher('hp')->json('data'), 'id'))->toBe([$hp])
        ->and($chercher('h')->json())->toMatchArray(['data' => [], 'indice' => 'trop_court'])
        ->and($chercher('zq')->json())->toMatchArray(['data' => [], 'indice' => 'trop_court']);
});

test('choisir une entreprise : « HP SARL » trouve le nom très court, avec ou sans sa forme juridique', function () {
    $hp = ccEntreprise($this->espace, '900000811', 'HP', 'Lyon');
    $sarl = ccEntreprise($this->espace, '900000812', 'AB SARL', 'Lyon');
    ccEntreprise($this->espace, '900000813', 'HP Conseil', 'Lyon');
    $chercher = fn (string $q) => $this->getJson('/api/v1/crm/entreprises/choix?q=' . urlencode($q))->assertOk();

    expect(array_column($chercher('HP SARL')->json('data'), 'id'))->toBe([$hp])
        ->and(array_column($chercher('AB SARL')->json('data'), 'id'))->toBe([$sarl])
        ->and($chercher('ZQ SARL')->json())->toMatchArray(['data' => [], 'indice' => 'mots_vides'])
        ->and($chercher('les SARL')->json())->toMatchArray(['data' => [], 'indice' => 'mots_vides']);
});

test('choisir une entreprise : le code postal tapé après un nom très court filtre', function () {
    $paris = ccEntreprise($this->espace, '900000821', 'HP', 'Paris', ['postcode' => '75001']);
    ccEntreprise($this->espace, '900000822', 'HP', 'Lyon', ['postcode' => '69003']);
    $chercher = fn (string $q) => array_column($this->getJson('/api/v1/crm/entreprises/choix?q=' . urlencode($q))->assertOk()->json('data'), 'id');

    expect($chercher('HP 75001'))->toBe([$paris])
        ->and($chercher('HP SARL 75001'))->toBe([$paris]);
});
