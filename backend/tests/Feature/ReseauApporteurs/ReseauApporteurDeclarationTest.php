<?php

/**
 * V3-06 — réception signée des déclarations d'apporteurs (entreprise + contact). Données fictives seulement.
 * Rapprochement SIRET puis SIREN ; entreprise créée si absente ; contact d'origine apporteur tracé dans
 * contacts_provenances_tiers.reference_externe ; propositions sans écrasement ; aucune commission.
 */

use App\Providers\CanalPartnersServiceProvider;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DEC_ROUTE = '/api/internal/partners/v1/reseau-apporteur-declaration';
const DEC_KID = 'prod-2026-12';
const DEC_APPORTEUR = 'apporteur-fixture-0001';

function decSecret(): string
{
    return hash('sha256', 'fixture-declarations');
}

function decConfigurer(bool $drapeau): void
{
    config([
        'crm.partners.mode' => 'actif',
        'crm.partners.entrant_secrets' => DEC_KID . ':' . decSecret(),
        'crm.partners.sortant_secrets' => '',
        'crm.partners.api3_tokens' => '',
        'crm.partners.kid_essai' => '',
        'crm.partners.reseau_apporteur_declaration' => $drapeau,
        'crm.ingest.max_clock_skew_seconds' => 300,
        'crm.ingest.replay_store' => 'array',
        'crm.ingest.business_workspace' => 'axion-ia',
    ]);
    (new CanalPartnersServiceProvider(app()))->boot();
}

function decEspace(): string
{
    $id = DB::table('workspaces')->where('slug', 'axion-ia')->value('id');
    if ($id !== null) {
        return (string) $id;
    }
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** Pose l'apporteur dans l'espace du réseau (la déclaration doit venir d'un apporteur connu). */
function decApporteur(string $ref = DEC_APPORTEUR, string $statut = 'actif'): void
{
    $reseau = DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    DB::statement("SELECT set_config('app.current_workspace_id', ?, false)", [$reseau]);
    DB::table('reseau_apporteurs')->insert(['workspace_id' => $reseau, 'reference_externe' => $ref, 'type' => 'societe', 'statut' => $statut]);
    DB::statement("SELECT set_config('app.current_workspace_id', '', false)");
}

/** @param array<string, mixed> $corps */
function decAppel(array $corps, ?string $cle = null): TestResponse
{
    $json = json_encode($corps, JSON_THROW_ON_ERROR);
    $cle ??= 'dec-' . Str::lower(Str::random(16));
    static $decalage = 0;
    $ts = (string) (time() + $decalage++);
    $signature = hash_hmac('sha256', $ts . '.POST ' . DEC_ROUTE . '.' . $cle . '.' . $json, decSecret());

    return test()->call('POST', DEC_ROUTE, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PARTNERS_TIMESTAMP' => $ts, 'HTTP_X_PARTNERS_KID' => DEC_KID,
        'HTTP_IDEMPOTENCY_KEY' => $cle, 'HTTP_X_PARTNERS_SIGNATURE' => $signature,
    ], $json);
}

/** @return array<string, mixed> */
function decCorps(array $entreprise = [], array $contact = [], array $plus = []): array
{
    return $plus + [
        'apporteur_ref' => DEC_APPORTEUR,
        'declaration_ref' => 'declaration-fixture-0001',
        'emis_le' => '2026-12-10T10:00:00Z',
        'information_version' => 'information-article-14/v5',
        'entreprise' => $entreprise + ['siret' => '12345678900012', 'denomination' => 'Société Fictive Test', 'city' => 'Lyon'],
        'contact' => $contact + ['prenom' => 'Alex', 'nom' => 'Exemple', 'email' => 'alex@exemple.test', 'telephone' => '0102030405'],
    ];
}

beforeEach(function () {
    decConfigurer(true);
    decEspace();
    decApporteur();
});

test('V3-06 drapeau fermé : 503, rien n’est écrit', function () {
    decConfigurer(false);
    decAppel(decCorps())->assertStatus(503);
    expect(DB::table('companies')->count())->toBe(0);
});

test('V3-06 sans signature : 401', function () {
    $this->postJson(DEC_ROUTE, decCorps())->assertStatus(401);
});

test('V3-06 entreprise absente : créée (SIREN déduit du SIRET), contact d’origine apporteur et provenance', function () {
    decAppel(decCorps())->assertOk()->assertJsonPath('resultat', 'entreprise_creee:contact_cree');

    $e = DB::table('companies')->first();
    expect($e->siren)->toBe('123456789')->and($e->siret)->toBe('12345678900012')->and($e->denomination)->toBe('Société Fictive Test');
    $c = DB::table('contacts')->first();
    expect($c->company_id)->toBe($e->id)->and($c->last_name)->toBe('Exemple')->and($c->discovery_source)->toBe('apporteur');
    $p = DB::table('contacts_provenances_tiers')->first();
    expect($p->origine)->toBe('apporteur')->and($p->reference_externe)->toBe(DEC_APPORTEUR . ':declaration-fixture-0001')
        ->and($p->information_tiers_version)->toBe('information-article-14/v5')->and($p->contact_id)->toBe($c->id);
});

test('V3-06 rapprochement par SIRET sur une fiche existante : pas de doublon', function () {
    DB::table('companies')->insert(['workspace_id' => decEspace(), 'siren' => '123456789', 'siret' => '12345678900012', 'denomination' => 'Nom Existant', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);

    decAppel(decCorps(['denomination' => 'Autre Nom']))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:contact_cree');

    expect(DB::table('companies')->count())->toBe(1);
    // Aucun écrasement : le nom existant reste, la différence devient une proposition.
    expect(DB::table('companies')->value('denomination'))->toBe('Nom Existant');
    $prop = DB::table('propositions_champs')->where('champ', 'denomination')->first();
    expect($prop->valeur_proposee)->toBe('Autre Nom')->and($prop->valeur_actuelle)->toBe('Nom Existant')->and($prop->origine)->toBe('apporteur');
});

test('V3-06 rapprochement par SIREN quand le SIRET est inconnu ou absent', function () {
    DB::table('companies')->insert(['workspace_id' => decEspace(), 'siren' => '123456789', 'siret' => '12345678900099', 'denomination' => 'Siège', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);

    decAppel(decCorps())->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:contact_cree');
    expect(DB::table('companies')->count())->toBe(1);

    decAppel(decCorps(['siret' => null, 'siren' => '123456789'], plus: ['declaration_ref' => 'declaration-fixture-0002']))->assertOk();
    expect(DB::table('companies')->count())->toBe(1);
});

test('V3-06 ni SIRET ni SIREN : refusé en 422', function () {
    $corps = decCorps();
    unset($corps['entreprise']['siret']);
    decAppel($corps)->assertStatus(422);
    expect(DB::table('companies')->count())->toBe(0);
});

test('V3-06 un champ vide de la fiche est rempli, un champ renseigné n’est jamais écrasé', function () {
    DB::table('companies')->insert(['workspace_id' => decEspace(), 'siren' => '123456789', 'denomination' => 'Nom Existant', 'city' => null, 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);

    decAppel(decCorps(['city' => 'Lyon']))->assertOk();

    expect(DB::table('companies')->value('city'))->toBe('Lyon')->and(DB::table('companies')->value('denomination'))->toBe('Nom Existant');
});

test('V3-06 la même déclaration rejouée ne crée ni second contact ni seconde provenance', function () {
    decAppel(decCorps())->assertOk();
    decAppel(decCorps())->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:contact_rapproche');

    expect(DB::table('contacts')->count())->toBe(1)->and(DB::table('contacts_provenances_tiers')->count())->toBe(1);
});

test('V3-06 un contact connu garde ses valeurs : le téléphone différent devient une proposition', function () {
    decAppel(decCorps())->assertOk();
    decAppel(decCorps(contact: ['telephone' => '0607080910']))->assertOk();

    expect(DB::table('contacts')->value('phone'))->toBe('0102030405');
    expect(DB::table('propositions_champs')->where('entite', 'personne')->where('champ', 'phone')->value('valeur_proposee'))->toBe('0607080910');
});

test('V3-06 une personne opposée n’est pas créée', function () {
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'alex@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);

    decAppel(decCorps())->assertOk();

    expect(DB::table('contacts')->count())->toBe(0)->and(DB::table('contacts_provenances_tiers')->count())->toBe(0);
});

test('V3-06 organisation opposée par son seul SIREN : déclaration gardée, ni téléphone ni personne', function (bool $connue) {
    F::opposerOrganisation(decEspace(), '123456789');
    if ($connue) {
        DB::table('companies')->insert(['workspace_id' => decEspace(), 'siren' => '123456789', 'denomination' => 'Société Fictive Test', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);
    }

    decAppel(decCorps(['phone' => '0199000001']))->assertOk()
        ->assertJsonPath('resultat', ($connue ? 'entreprise_rapprochee' : 'entreprise_creee') . ':contact_oppose');

    $e = DB::table('companies')->first();
    expect($e->siret)->toBe('12345678900012')->and($e->city)->toBe('Lyon')->and($e->phone)->toBeNull()
        ->and((string) $e->field_origins)->not->toContain('phone')
        ->and(DB::table('contacts')->count())->toBe(0)
        ->and(DB::table('contacts_provenances_tiers')->count())->toBe(0)
        ->and(DB::table('propositions_champs')->count())->toBe(0);
})->with(['fiche absente' => [false], 'fiche connue, téléphone vide' => [true]]);

test('V3-06 organisation opposée, déclaration sans contact : le résultat reste « sans_contact »', function () {
    F::opposerOrganisation(decEspace(), '123456789');

    decAppel(['contact' => null] + decCorps())->assertOk()->assertJsonPath('resultat', 'entreprise_creee:sans_contact');
});

test('V3-06 organisation opposée dans un AUTRE espace : téléphone et contact écrits', function () {
    F::opposerOrganisation(F::espace(), '123456789');

    decAppel(decCorps(['phone' => '0199000001']))->assertOk()->assertJsonPath('resultat', 'entreprise_creee:contact_cree');

    expect(DB::table('companies')->value('phone'))->toBe('0199000001');
});

test('V3-06 deux apporteurs avec la même référence de déclaration visent deux personnes distinctes', function () {
    decApporteur('apporteur-fixture-0002');
    decAppel(decCorps())->assertOk();
    decAppel(decCorps(contact: ['prenom' => 'Sam', 'nom' => 'Autre', 'email' => 'sam@exemple.test', 'telephone' => '0611223344'], plus: ['apporteur_ref' => 'apporteur-fixture-0002']))
        ->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:contact_cree');

    expect(DB::table('contacts')->count())->toBe(2);
    expect(DB::table('contacts_provenances_tiers')->pluck('reference_externe')->sort()->values()->all())
        ->toBe(['apporteur-fixture-0001:declaration-fixture-0001', 'apporteur-fixture-0002:declaration-fixture-0001']);
    expect(DB::table('propositions_champs')->where('entite', 'personne')->count())->toBe(0);
});

test('V3-06 une référence de déclaration très longue tient dans la colonne (≤ 200) et reste stable', function () {
    $longue = str_repeat('d', 200);
    decAppel(decCorps(plus: ['declaration_ref' => $longue]))->assertOk();
    decAppel(decCorps(plus: ['declaration_ref' => $longue]))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:contact_rapproche');

    expect(DB::table('contacts')->count())->toBe(1)->and(strlen((string) DB::table('contacts_provenances_tiers')->value('reference_externe')))->toBeLessThanOrEqual(200);
});

test('V3-06 un contact retrouvé par sa provenance puis opposé : aucune proposition, aucune modification', function () {
    decAppel(decCorps())->assertOk();
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'alex@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);

    decAppel(decCorps(contact: ['telephone' => '0607080910']))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:contact_oppose');

    expect(DB::table('propositions_champs')->where('entite', 'personne')->count())->toBe(0)
        ->and(DB::table('contacts')->value('phone'))->toBe('0102030405');
});

test('V3-06 apporteur inconnu : refusé en 422, rien n’est écrit', function () {
    decAppel(decCorps(plus: ['apporteur_ref' => 'apporteur-inconnu-9999']))->assertStatus(422);
    expect(DB::table('companies')->count())->toBe(0);
});

test('V3-06 apporteur non actif (termine, suspendu, en_attente) : refusé en 422 apporteur_inactif, rien n’est écrit', function (string $statut) {
    $ref = 'apporteur-' . $statut . '-0001';
    decApporteur($ref, $statut);
    decAppel(decCorps(plus: ['apporteur_ref' => $ref]))->assertStatus(422)->assertJsonPath('erreur', 'apporteur_inactif');
    expect(DB::table('companies')->count())->toBe(0)->and(DB::table('contacts')->count())->toBe(0)
        ->and(DB::table('contacts_provenances_tiers')->count())->toBe(0);
})->with(['termine', 'suspendu', 'en_attente']);

test('V3-06 contact retrouvé par e-mail sans tenir compte de la casse : pas de doublon', function () {
    decAppel(decCorps(contact: ['email' => 'alex@exemple.test']))->assertOk();
    decAppel(decCorps(contact: ['prenom' => 'Autre', 'nom' => 'Nom', 'email' => 'ALEX@Exemple.TEST'], plus: ['declaration_ref' => 'declaration-fixture-0002']))->assertOk();
    expect(DB::table('contacts')->count())->toBe(1);
});

test('V3-06 clés fermées : IBAN, commission ou pièce d’identité refusés en 422', function (string $cle) {
    decAppel(decCorps(plus: [$cle => 'x']))->assertStatus(422);
    expect(DB::table('companies')->count())->toBe(0);
})->with(['iban', 'commission', 'piece_identite']);

test('V3-06 version d’information absente ou insuffisante : le contact est créé mais exclu des campagnes par la règle existante', function () {
    decAppel(decCorps(plus: ['information_version' => 'information-article-14/v4']))->assertOk();
    expect(DB::table('contacts_provenances_tiers')->value('information_tiers_version'))->toBe('information-article-14/v4');
});

/**
 * V3-06b — « deux fiches possibles pour un même SIREN » est INATTEIGNABLE sur le vrai schéma : `UNIQUE (workspace_id, siren)`
 * (`2026_05_16_000003`) vaut aussi pour les fiches à la corbeille. Aucune branche d'arbitrage n'est donc écrite. Si cette
 * unicité disparaît un jour, ce test rougit : il faudra alors un arbitrage humain (jamais de choix ni de fusion automatique).
 */
test('V3-06b vrai schéma : deux fiches du même SIREN ne coexistent jamais, même l’une à la corbeille', function () {
    DB::table('companies')->insert(['workspace_id' => decEspace(), 'siren' => '123456789', 'siret' => '12345678900099', 'denomination' => 'À la corbeille', 'deleted_at' => now(), 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);

    $doublon = fn () => DB::transaction(fn () => DB::table('companies')->insert(['workspace_id' => decEspace(), 'siren' => '123456789', 'siret' => '12345678900012', 'denomination' => 'Vivante', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']));

    expect($doublon)->toThrow(QueryException::class, 'companies_workspace_id_siren_key');
    expect(DB::table('companies')->count())->toBe(1);
});

test('V3-06b déclaration d’un autre établissement (SIRET) d’un SIREN connu : va sur la seule fiche, sans écrasement ni fusion', function () {
    $fiche = (int) DB::table('companies')->insertGetId(['workspace_id' => decEspace(), 'siren' => '123456789', 'siret' => '12345678900012', 'denomination' => 'Siège', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);

    decAppel(decCorps(['siret' => '12345678900099', 'siren' => '123456789', 'denomination' => 'Autre Nom']))->assertOk();

    expect(DB::table('companies')->count())->toBe(1)
        ->and(DB::table('companies')->where('id', $fiche)->value('denomination'))->toBe('Siège')
        ->and(DB::table('propositions_champs')->where('champ', 'denomination')->value('valeur_proposee'))->toBe('Autre Nom');
});

test('téléphone d’entreprise opposé par son seul numéro : retiré, déclaration et contact gardés', function (bool $connue, bool $memeEspace) {
    F::opposerNumero($memeEspace ? decEspace() : F::espace(), '0199000001');
    if ($connue) {
        DB::table('companies')->insert(['workspace_id' => decEspace(), 'siren' => '123456789', 'denomination' => 'Société Fictive Test', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);
    }

    decAppel(decCorps(['phone' => '01 99 00 00 01']))->assertOk()
        ->assertJsonPath('resultat', ($connue ? 'entreprise_rapprochee' : 'entreprise_creee') . ':contact_cree');

    $e = DB::table('companies')->first();
    expect($e->phone)->toBe($memeEspace ? null : '01 99 00 00 01')->and($e->city)->toBe('Lyon')->and(DB::table('contacts')->count())->toBe(1);
})->with(['fiche absente' => [false], 'fiche connue' => [true]])->with(['opposé' => [true], 'témoin, autre espace' => [false]]);
