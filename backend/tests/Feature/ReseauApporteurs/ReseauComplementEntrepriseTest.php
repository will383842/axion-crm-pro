<?php

/**
 * V3-08a — réception signée de `reseau_complement_entreprise` (« Compléter » une entreprise, liste fermée, sans personne).
 * Données fictives seulement. Drapeau fermé = 503 ; jamais d'écrasement ; type inconnu = 422 ; aucune personne.
 */

use App\Crm\Propositions\Propositions;
use App\Crm\Taxonomy;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Http\Middleware\VerificateurCanalPartners;
use App\Models\User;
use App\Providers\CanalPartnersServiceProvider;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const CPL_ROUTE = '/api/internal/partners/v1/reseau-complement-entreprise';
const CPL_KID = 'prod-2026-12';
const CPL_APPORTEUR = 'apporteur-fixture-0001';

function cplSecret(): string
{
    return hash('sha256', 'fixture-complements');
}

function cplConfigurer(bool $drapeau): void
{
    config([
        'crm.partners.mode' => 'actif',
        'crm.partners.entrant_secrets' => CPL_KID . ':' . cplSecret(),
        'crm.partners.sortant_secrets' => '',
        'crm.partners.api3_tokens' => '',
        'crm.partners.kid_essai' => '',
        'crm.partners.reseau_complement_entreprise' => $drapeau,
        'crm.ingest.max_clock_skew_seconds' => 300,
        'crm.ingest.replay_store' => 'array',
        'crm.ingest.business_workspace' => 'axion-ia',
    ]);
    (new CanalPartnersServiceProvider(app()))->boot();
}

function cplEspace(): string
{
    $id = DB::table('workspaces')->where('slug', 'axion-ia')->value('id');
    if ($id !== null) {
        return (string) $id;
    }
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function cplApporteur(string $ref = CPL_APPORTEUR): void
{
    $reseau = DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    DB::statement("SELECT set_config('app.current_workspace_id', ?, false)", [$reseau]);
    DB::table('reseau_apporteurs')->insert(['workspace_id' => $reseau, 'reference_externe' => $ref, 'type' => 'societe', 'statut' => 'actif']);
    DB::statement("SELECT set_config('app.current_workspace_id', '', false)");
}

/** @param array<string, mixed> $corps */
function cplAppel(array $corps, ?string $cle = null): TestResponse
{
    $json = json_encode($corps, JSON_THROW_ON_ERROR);
    $cle ??= 'cpl-' . Str::lower(Str::random(16));
    static $decalage = 0;
    $ts = (string) (time() + $decalage++);
    $signature = hash_hmac('sha256', $ts . '.POST ' . CPL_ROUTE . '.' . $cle . '.' . $json, cplSecret());

    return test()->call('POST', CPL_ROUTE, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PARTNERS_TIMESTAMP' => $ts, 'HTTP_X_PARTNERS_KID' => CPL_KID,
        'HTTP_IDEMPOTENCY_KEY' => $cle, 'HTTP_X_PARTNERS_SIGNATURE' => $signature,
    ], $json);
}

/** @return array<string, mixed> */
function cplCorps(array $plus = []): array
{
    return $plus + [
        'apporteur_ref' => CPL_APPORTEUR,
        'complement_ref' => 'complement-fixture-0001',
        'emis_le' => '2026-12-10T10:00:00Z',
        'siren' => '123456789',
        'complements' => [['type' => 'telephone', 'valeur' => '0102030405']],
    ];
}

function cplEntreprise(array $plus = []): int
{
    return (int) DB::table('companies')->insertGetId($plus + ['workspace_id' => cplEspace(), 'siren' => '123456789', 'siret' => '12345678900012',
        'denomination' => 'Société Fictive Test', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);
}

beforeEach(function () {
    cplConfigurer(true);
    cplEspace();
    cplApporteur();
});

test('V3-08a drapeau fermé (défaut) : 503, rien n’est écrit', function () {
    cplEntreprise();
    cplConfigurer(false);
    cplAppel(cplCorps())->assertStatus(503);
    expect(DB::table('propositions_champs')->count())->toBe(0)->and(DB::table('companies')->value('phone'))->toBeNull();
});

test('V3-08a le drapeau est fermé par défaut dans la configuration', function () {
    $defaut = (static fn () => include base_path('config/crm.php'))();
    expect($defaut['partners']['reseau_complement_entreprise'])->toBeFalse();
});

test('V3-08a sans signature : 401', function () {
    $this->postJson(CPL_ROUTE, cplCorps())->assertStatus(401);
});

test('V3-08a valeur manuelle intacte : un complément différent devient une proposition « apporteur »', function () {
    cplEntreprise(['phone' => '0499999999', 'field_origins' => json_encode(['phone' => Taxonomy::FIELD_ORIGIN_MANUELLE])]);

    cplAppel(cplCorps())->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_1_proposee');

    expect(DB::table('companies')->value('phone'))->toBe('0499999999');
    $p = DB::table('propositions_champs')->first();
    expect($p->entite)->toBe('entreprise')->and($p->champ)->toBe('phone')->and($p->origine)->toBe('apporteur')
        ->and($p->valeur_proposee)->toBe('0102030405')->and($p->valeur_actuelle)->toBe('0499999999')
        ->and($p->reference_externe)->toBe(CPL_APPORTEUR . ':complement-fixture-0001')->and($p->statut)->toBe('en_attente');
});

test('V3-08a un champ vide est rempli, un champ renseigné est remplacé (validé une fois, dans la console)', function () {
    cplEntreprise(['city' => 'Lyon', 'field_origins' => '{"city":"collected"}']);

    cplAppel(cplCorps(['complements' => [
        ['type' => 'telephone', 'valeur' => '0102030405'],
        ['type' => 'ville', 'valeur' => 'Paris'],
    ]]))->assertOk();

    expect(DB::table('companies')->value('phone'))->toBe('0102030405')->and(DB::table('companies')->value('city'))->toBe('Paris');
    expect(DB::table('propositions_champs')->where('champ', 'city')->value('valeur_actuelle'))->toBe('Lyon');
});

test('V3-08a téléphone vide : un numéro opposé n’est pas rempli, le reste du complément l’est', function (?Closure $opposer) {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $id = cplEntreprise();
    $opposer === null ? null : $opposer(cplEspace(), $id);

    cplAppel(cplCorps(['complements' => [['type' => 'telephone', 'valeur' => '0199000001'], ['type' => 'ville', 'valeur' => 'Lyon']]]))->assertOk()
        ->assertJsonPath('resultat', 'entreprise_rapprochee:' . ($opposer === null ? 2 : 1) . '_rempli_0_proposee');

    expect(DB::table('companies')->where('id', $id)->value('phone'))->toBe($opposer === null ? '0199000001' : null)
        ->and(DB::table('companies')->where('id', $id)->value('city'))->toBe('Lyon');
})->with([
    'opt_out' => [fn () => DB::table('opt_out')->insert(['scope' => 'business', 'phone' => '+33199000001', 'source' => 'zz', 'created_at' => now()])],
    'contact de la fiche' => [fn (string $ws, int $id) => F::contact($ws, $id, 'Zoe', 'ZZREFUS', ['phone' => '01 99 00 00 01', 'metadata' => json_encode(['telephone_ecarte_le' => '2026-10-01'])])],
    'contact resté sur une fiche absorbée' => [fn (string $ws, int $id) => F::refusChezUneAbsorbee($ws, $id, '01 99 00 00 01')],
    'témoin' => [null],
]);

test('V3-08a oppositions illisibles (clé d’empreinte absente) : 500, rien n’est écrit, l’émetteur renverra', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    $id = cplEntreprise();

    cplAppel(cplCorps())->assertStatus(500);

    expect(DB::table('companies')->where('id', $id)->value('phone'))->toBeNull();
});

test('V3-08a le même complément rejoué ne crée pas de seconde proposition', function () {
    cplEntreprise(['phone' => '0499999999']);
    cplAppel(cplCorps())->assertOk();
    cplAppel(cplCorps())->assertOk();

    expect(DB::table('propositions_champs')->count())->toBe(1);
});

test('V3-08a type inconnu : 422, rien n’est écrit', function (string $type) {
    cplEntreprise(['phone' => '0499999999']);
    cplAppel(cplCorps(['complements' => [['type' => $type, 'valeur' => 'x']]]))->assertStatus(422);
    expect(DB::table('propositions_champs')->count())->toBe(0);
})->with(['dirigeant', 'email', 'siren', 'iban', 'role']);

test('V3-08a aucune personne : une clé contact ou nom est refusée en 422', function (string $cle) {
    cplEntreprise();
    cplAppel(cplCorps([$cle => ['nom' => 'Exemple']]))->assertStatus(422);
    expect(DB::table('contacts')->count())->toBe(0)->and(DB::table('propositions_champs')->count())->toBe(0);
})->with(['contact', 'dirigeant', 'nom', 'commission']);

test('V3-08a un type valide mais valeur vide ou trop longue : 422', function () {
    cplEntreprise();
    cplAppel(cplCorps(['complements' => [['type' => 'telephone', 'valeur' => '']]]))->assertStatus(422);
    cplAppel(cplCorps(['complements' => [['type' => 'ville', 'valeur' => str_repeat('v', 101)]]]))->assertStatus(422);
    cplAppel(cplCorps(['complements' => []]))->assertStatus(422);
});

test('V3-08a valeur hors borne du type : 422 (jamais 500) pour chaque type', function (string $type, string $valeur) {
    cplEntreprise();
    cplAppel(cplCorps(['complements' => [['type' => $type, 'valeur' => $valeur]]]))->assertStatus(422);
    expect(DB::table('propositions_champs')->count())->toBe(0)->and(DB::table('companies')->value('phone'))->toBeNull();
})->with([
    'téléphone 41 car.' => ['telephone', str_repeat('1', 41)],
    'code postal 11 car.' => ['code_postal', '12345678901'],
    'code postal pas 5 chiffres' => ['code_postal', '7500A'],
    'ville 101 car.' => ['ville', str_repeat('v', 101)],
    'adresse 201 car.' => ['adresse', str_repeat('a', 201)],
    'page LinkedIn javascript:' => ['page_linkedin', 'javascript:alert(1)'],
    'page LinkedIn http' => ['page_linkedin', 'http://www.linkedin.com/company/exemple-sa'],
    'page LinkedIn autre domaine' => ['page_linkedin', 'https://exemple.test/company/exemple-sa'],
    'page LinkedIn domaine piégé' => ['page_linkedin', 'https://www.linkedin.com.exemple.test/company/x'],
    'page LinkedIn profil de personne' => ['page_linkedin', 'https://www.linkedin.com/in/exemple'],
]);

test('V3-08a valeurs aux bornes : acceptées et écrites', function () {
    cplEntreprise();
    cplAppel(cplCorps(['complements' => [
        ['type' => 'telephone', 'valeur' => str_repeat('1', 40)],
        ['type' => 'code_postal', 'valeur' => '75001'],
        ['type' => 'page_linkedin', 'valeur' => 'https://www.linkedin.com/company/exemple-sa'],
    ]]))->assertOk();
    expect(DB::table('companies')->value('postcode'))->toBe('75001')
        ->and(DB::table('companies')->value('linkedin_url'))->toBe('https://www.linkedin.com/company/exemple-sa');
});

test('V3-08a SIRET fourni mais inconnu : jamais rabattu sur un autre établissement du même SIREN', function () {
    $autre = cplEntreprise(['siret' => '12345678900099']);
    cplAppel(cplCorps(['siret' => '12345678900012', 'complements' => [['type' => 'adresse', 'valeur' => '1 rue Fictive']]]))
        ->assertOk()->assertJsonPath('resultat', 'entreprise_inconnue');
    expect(DB::table('companies')->where('id', $autre)->value('address'))->toBeNull()->and(DB::table('propositions_champs')->count())->toBe(0);
});

test('V3-08a SIRET fourni et identique : la fiche est complétée', function () {
    $cible = cplEntreprise(['siret' => '12345678900012']);
    cplAppel(cplCorps(['siret' => '12345678900012', 'complements' => [['type' => 'ville', 'valeur' => 'Paris']]]))
        ->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:1_rempli_0_proposee');
    expect(DB::table('companies')->where('id', $cible)->value('city'))->toBe('Paris');
});

test('V3-08a SIREN seul : la fiche du SIREN est complétée (un seul SIREN par espace)', function () {
    $fiche = cplEntreprise(['siret' => '12345678900099']);
    cplAppel(cplCorps(['complements' => [['type' => 'ville', 'valeur' => 'Paris']]]))->assertOk();
    expect(DB::table('companies')->where('id', $fiche)->value('city'))->toBe('Paris');
});

test('V3-08a le résultat compte aussi les champs remplis', function () {
    cplEntreprise(['city' => 'Lyon', 'field_origins' => '{"city":"collected"}']);
    cplAppel(cplCorps(['complements' => [
        ['type' => 'telephone', 'valeur' => '0102030405'],
        ['type' => 'ville', 'valeur' => 'Paris'],
    ]]))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:2_rempli_0_proposee');
});

test('V3-08a entreprise inconnue : aucune fiche n’est créée', function () {
    cplAppel(cplCorps())->assertOk()->assertJsonPath('resultat', 'entreprise_inconnue');
    expect(DB::table('companies')->count())->toBe(0)->and(DB::table('propositions_champs')->count())->toBe(0);
});

test('V3-08a fiche à la corbeille : ni proposition ni restauration', function () {
    cplEntreprise(['phone' => '0499999999', 'deleted_at' => now()]);
    cplAppel(cplCorps())->assertOk()->assertJsonPath('resultat', 'fiche_a_la_corbeille');
    expect(DB::table('propositions_champs')->count())->toBe(0)->and(DB::table('companies')->value('deleted_at'))->not->toBeNull();
});

test('V3-08a apporteur inconnu : 422', function () {
    cplEntreprise();
    cplAppel(cplCorps(['apporteur_ref' => 'apporteur-inconnu-9999']))->assertStatus(422);
    expect(DB::table('propositions_champs')->count())->toBe(0);
});

test('V3-08a apporteur non actif : 422 apporteur_inactif, rien n’est écrit', function (string $statut) {
    cplEntreprise(['phone' => '0499999999']);
    cplApporteur('apporteur-fixture-0002');
    $reseau = DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    DB::statement("SELECT set_config('app.current_workspace_id', ?, false)", [$reseau]);
    DB::table('reseau_apporteurs')->where('reference_externe', 'apporteur-fixture-0002')->update(['statut' => $statut]);
    DB::statement("SELECT set_config('app.current_workspace_id', '', false)");

    cplAppel(cplCorps(['apporteur_ref' => 'apporteur-fixture-0002']))->assertStatus(422)->assertJsonPath('erreur', 'apporteur_inactif');
    expect(DB::table('propositions_champs')->count())->toBe(0);
})->with(['termine', 'suspendu']);

test('V3-08a SIRET et SIREN incohérents, ou aucun des deux : 422', function () {
    cplEntreprise();
    cplAppel(cplCorps(['siret' => '99999999900012']))->assertStatus(422);
    $corps = cplCorps();
    unset($corps['siren']);
    cplAppel($corps)->assertStatus(422);
});

test('V3-08a la route du canal est enregistrée en POST, signée', function () {
    $route = collect(Route::getRoutes()->getRoutes())->first(fn ($r) => $r->uri() === 'api/internal/partners/v1/reseau-complement-entreprise');
    expect($route)->not->toBeNull()->and($route->methods())->toBe(['POST'])
        ->and($route->gatherMiddleware())->toContain(VerificateurCanalPartners::class);
});

test('V3-08a un champ donné en tableau : 422 `corps_invalide`, jamais 500', function (array $plus) {
    cplEntreprise();

    cplAppel(cplCorps($plus))->assertStatus(422)->assertJsonPath('erreur', 'corps_invalide');
})->with([
    'siret' => [['siret' => ['12345678900012'], 'siren' => '123456789']],
    'siren' => [['siret' => '12345678900012', 'siren' => ['123456789']]],
    'type' => [['complements' => [['type' => ['ville'], 'valeur' => 'Lyon'], ['type' => ['ville'], 'valeur' => 'Lyon']]]],
]);

// ── Une seule validation (décision du 27/12/2026) : le complément, validé dans la console du site, est appliqué ──

function cplVille(string $ville, array $plus = []): array
{
    return cplCorps($plus + ['complements' => [['type' => 'ville', 'valeur' => $ville]]]);
}

test('UNE VALIDATION : une valeur différente est appliquée, l’ancienne reste lisible, aucune personne n’est nommée', function () {
    $id = cplEntreprise(['city' => 'Lyon', 'field_origins' => json_encode(['city' => 'collected'])]);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:1_rempli_0_proposee');

    $fiche = DB::table('companies')->where('id', $id)->first();
    expect($fiche->city)->toBe('Paris')->and(json_decode($fiche->field_origins, true)['city'])->toBe('apporteur');
    $p = DB::table('propositions_champs')->sole();
    expect($p->statut)->toBe('acceptee')->and($p->origine)->toBe('apporteur')->and($p->valeur_actuelle)->toBe('Lyon')
        ->and($p->valeur_remplacee)->toBe('Lyon')->and($p->decidee_le)->not->toBeNull()
        ->and($p->decidee_par)->toBe('00000000-0000-0000-0000-000000000000')
        ->and(DB::table('users')->where('id', $p->decidee_par)->exists())->toBeFalse();
});

test('UNE VALIDATION : le journal dit « validée dans la console », sans utilisateur ni aucune valeur', function () {
    cplEntreprise(['city' => 'Lyon', 'field_origins' => '{"city":"collected"}']);

    cplAppel(cplVille('Paris'))->assertOk();

    $trace = DB::table('audit_logs')->where('event_type', 'proposition.acceptee')->sole();
    expect($trace->user_id)->toBeNull()->and($trace->path)->toContain('validée dans la console');
    $tout = json_encode($trace, JSON_THROW_ON_ERROR);
    expect($tout)->not->toContain('Lyon');
    expect($tout)->not->toContain('Paris');
});

test('UNE VALIDATION : un champ saisi, déclaré ou de source officielle reste en place, proposition en attente', function (array $fiche) {
    $id = cplEntreprise($fiche + ['city' => 'Lyon']);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_1_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe('Lyon')
        ->and(DB::table('propositions_champs')->value('statut'))->toBe('en_attente');
})->with([
    'corrigé à la main' => [['field_origins' => '{"city":"manual"}']],
    'déclaré' => [['field_origins' => '{"city":"declared"}']],
    'dossier client de la console' => [['field_origins' => '{"city":"console"}']],
    'INSEE' => [['field_origins' => '{"city":"insee"}']],
    'annuaire officiel' => [['field_origins' => '{"city":"annuaire-service-public"}']],
    'FINESS' => [['field_origins' => '{"city":"finess"}']],
    'adresse née de l’INSEE, sans marque' => [['discovery_source' => 'insee']],
    'adresse née de FINESS, sans marque' => [['discovery_source' => 'finess']],
    'adresse sans marque, autre provenance' => [['discovery_source' => 'france_travail']],
    'marque inconnue' => [['field_origins' => '{"city":"zz-inconnue"}']],
]);

test('UNE VALIDATION : un numéro FINESS sans marque de champ reste en place', function () {
    $id = cplEntreprise(['phone' => '0499999999', 'metadata' => '{"telephone_source":"finess_ej"}']);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);

    cplAppel(cplCorps())->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_1_proposee');

    expect(DB::table('companies')->where('id', $id)->value('phone'))->toBe('0499999999');
});

test('UNE VALIDATION : une valeur déjà refusée n’est ni reproposée ni appliquée', function (?string $enPlace) {
    $id = cplEntreprise(['city' => $enPlace, 'field_origins' => '{"city":"collected"}']);
    DB::table('propositions_champs')->insert(['workspace_id' => cplEspace(), 'entite' => 'entreprise', 'entite_id' => $id, 'champ' => 'city',
        'valeur_proposee' => 'PARIS', 'origine' => 'commercial', 'statut' => 'refusee', 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now()]);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_0_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe($enPlace)
        ->and(DB::table('propositions_champs')->count())->toBe(1);
})->with(['champ renseigné' => ['Lyon'], 'champ vide' => [null]]);

test('UNE VALIDATION : organisation opposée, rien n’est appliqué', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $id = cplEntreprise(['siren' => '732829320', 'siret' => '73282932000074', 'city' => 'Lyon', 'phone' => '0499999999', 'field_origins' => '{"city":"collected"}']);
    (new RegistreOppositionManuel)->inscrire(cplEspace(), 'organisation', '732829320', 'zz', 'zz');

    cplAppel(cplCorps(['siren' => '732829320', 'complements' => [['type' => 'telephone', 'valeur' => '0102030405'], ['type' => 'ville', 'valeur' => 'Paris']]]))
        ->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_1_proposee');

    expect(DB::table('companies')->where('id', $id)->value('phone'))->toBe('0499999999')
        ->and(DB::table('companies')->where('id', $id)->value('city'))->toBe('Lyon')
        ->and(DB::table('propositions_champs')->where('statut', 'acceptee')->count())->toBe(0);
});

test('UNE VALIDATION : un numéro opposé ne remplace jamais le numéro en place', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $id = cplEntreprise(['phone' => '0499999999']);
    DB::table('opt_out')->insert(['scope' => 'business', 'phone' => '+33199000001', 'source' => 'zz', 'created_at' => now()]);

    cplAppel(cplCorps(['complements' => [['type' => 'telephone', 'valeur' => '0199000001']]]))->assertOk();

    expect(DB::table('companies')->where('id', $id)->value('phone'))->toBe('0499999999')
        ->and(DB::table('propositions_champs')->value('statut'))->toBe('en_attente');
});

test('UNE VALIDATION : le même complément renvoyé sous une autre clé ne réécrit rien', function () {
    $id = cplEntreprise(['city' => 'Lyon', 'field_origins' => '{"city":"collected"}']);
    cplAppel(cplVille('Paris'))->assertOk();
    DB::table('companies')->where('id', $id)->update(['city' => 'Lille']);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_0_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe('Lille')
        ->and(DB::table('propositions_champs')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('event_type', 'proposition.acceptee')->count())->toBe(1);
});

test('UNE VALIDATION : une panne au milieu de plusieurs champs n’écrit rien', function () {
    $id = cplEntreprise(['city' => 'Lyon', 'phone' => '0499999999', 'field_origins' => '{"city":"collected"}']);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    DB::unprepared("CREATE FUNCTION zz_panne() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'panne fictive'; END \$\$;
        CREATE TRIGGER zz_panne BEFORE UPDATE ON companies FOR EACH ROW WHEN (NEW.city = 'Panneville') EXECUTE FUNCTION zz_panne();");

    cplAppel(cplCorps(['complements' => [['type' => 'telephone', 'valeur' => '0102030405'], ['type' => 'ville', 'valeur' => 'Panneville']]]))->assertStatus(500);

    expect(DB::table('companies')->where('id', $id)->value('phone'))->toBe('0499999999')
        ->and(DB::table('propositions_champs')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('event_type', 'proposition.acceptee')->count())->toBe(0);
});

test('UNE VALIDATION : la fiche du même SIREN dans un autre espace reste intacte', function () {
    $id = cplEntreprise(['city' => 'Lyon', 'field_origins' => '{"city":"collected"}']);
    $autre = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $autre, 'slug' => 'espace-fictif', 'name' => 'Espace fictif', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $voisine = cplEntreprise(['workspace_id' => $autre, 'city' => 'Lyon', 'field_origins' => '{"city":"collected"}']);

    cplAppel(cplVille('Paris'))->assertOk();

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe('Paris')
        ->and(DB::table('companies')->where('id', $voisine)->value('city'))->toBe('Lyon');
});

test('UNE VALIDATION : un tiers ordinaire reste soumis à validation', function () {
    $id = cplEntreprise(['city' => 'Lyon']);

    $resultat = app(Propositions::class)->proposer(cplEspace(), Propositions::ENTREPRISE, $id, 'city', 'Paris', 'apporteur', 'reference-fictive');

    expect($resultat)->toBe(Propositions::PROPOSEE)->and(DB::table('companies')->where('id', $id)->value('city'))->toBe('Lyon');
});

/** Une proposition déjà ouverte par une autre réception (déclaration…), avec la même valeur. */
function cplEnAttente(int $id, string $origine = 'apporteur'): int
{
    return (int) DB::table('propositions_champs')->insertGetId(['workspace_id' => cplEspace(), 'entite' => 'entreprise', 'entite_id' => $id, 'champ' => 'city',
        'valeur_actuelle' => 'Lyon', 'valeur_proposee' => 'Paris', 'origine' => $origine, 'reference_externe' => 'declaration-fictive', 'created_at' => now(), 'updated_at' => now()]);
}

test('UNE VALIDATION : une valeur déjà en attente est acceptée, et son renvoi ne change rien', function () {
    $id = cplEntreprise(['city' => 'Lyon', 'field_origins' => '{"city":"collected"}']);
    $p = cplEnAttente($id);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:1_rempli_0_proposee');
    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_0_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe('Paris')
        ->and(DB::table('propositions_champs')->sole()->id)->toBe($p)
        ->and(DB::table('propositions_champs')->value('statut'))->toBe('acceptee');
});

test('UNE VALIDATION : une valeur déjà en attente reste en attente quand une garde la retient', function (array $fiche, string $origine) {
    $id = cplEntreprise($fiche + ['city' => 'Lyon']);
    cplEnAttente($id, $origine);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_0_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe('Lyon')
        ->and(DB::table('propositions_champs')->value('statut'))->toBe('en_attente');
})->with([
    'corrigé à la main' => [['field_origins' => '{"city":"manual"}'], 'apporteur'],
    'autre origine : sa validation reste' => [['field_origins' => '{"city":"collected"}'], 'commercial'],
]);

test('UNE VALIDATION : une proposition écartée par une demande d’effacement n’est jamais appliquée', function (?string $enPlace) {
    $id = cplEntreprise(['city' => $enPlace, 'field_origins' => '{"city":"collected"}']);
    DB::table('propositions_champs_ecartees')->insert(['proposition_id' => cplEnAttente($id), 'workspace_id' => cplEspace(), 'motif' => 'zz']);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_0_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe($enPlace)
        ->and(DB::table('propositions_champs')->value('statut'))->toBe('en_attente');
})->with(['champ renseigné' => ['Lyon'], 'champ vide' => [null]]);

test('UNE VALIDATION : un numéro EN PLACE opposé n’est pas remplacé automatiquement', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4)]);
    $id = cplEntreprise(['phone' => '0199000001']);
    DB::table('opt_out')->insert(['scope' => 'business', 'phone' => '+33199000001', 'source' => 'zz', 'created_at' => now()]);

    cplAppel(cplCorps())->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_1_proposee');

    expect(DB::table('companies')->where('id', $id)->value('phone'))->toBe('0199000001')
        ->and(DB::table('propositions_champs')->value('statut'))->toBe('en_attente');
});

test('UNE VALIDATION : une adresse collectée sur une fiche réécrite par l’INSEE reste en attente', function (string $marque, array $metadata, bool $appliquee) {
    $id = cplEntreprise(['city' => 'Lyon', 'field_origins' => json_encode(['city' => $marque]), 'metadata' => json_encode((object) $metadata)]);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:' . ($appliquee ? '1_rempli_0' : '0_rempli_1') . '_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe($appliquee ? 'Paris' : 'Lyon');
})->with([
    'collected, SIRET INSEE' => ['collected', ['siret' => '12345678900012'], false],
    'scraped, SIRET INSEE' => ['scraped', ['siret' => '12345678900012'], false],
    'collected, sans SIRET' => ['collected', [], true],
]);

test('espace à la corbeille : 503 espace_absent, rien n’est écrit', function (string $slug) {
    cplEntreprise();
    DB::table('workspaces')->where('slug', $slug)->update(['deleted_at' => now()]);

    cplAppel(cplCorps())->assertStatus(503)->assertExactJson(['erreur' => 'espace_absent']);

    expect(DB::table('companies')->value('phone'))->toBeNull()->and(DB::table('propositions_champs')->count())->toBe(0);
})->with(['réseau' => ['reseau-apporteurs'], 'entreprises' => ['axion-ia']]);

/** Une fusion passée dont le journal n'a gardé AUCUNE marque d'origine pour ce champ. */
function cplFusionSansMarque(int $garde, string $champ): int
{
    $absorbee = cplEntreprise(['siren' => null, 'siret' => null, 'foreign_id' => 'evt:zz-' . Str::random(8), 'deleted_at' => now()]);
    DB::table('fusions_fiches')->insert(['workspace_id' => cplEspace(), 'garde_id' => $garde, 'absorbee_id' => $absorbee, 'motif' => 'nom_cp',
        'mode' => 'manuel', 'absorbee_supprimee_le' => now(), 'journal' => json_encode(['champs' => [$champ => ['avant' => null]]])]);

    return $absorbee;
}

test('une valeur venue d’une fusion sans marque d’origine n’est jamais tenue pour sûre : elle reste, proposition en attente', function (string $champ, string $type, string $enPlace, string $recue) {
    $id = cplEntreprise([$champ => $enPlace]);
    cplFusionSansMarque($id, $champ);

    cplAppel(cplCorps(['complements' => [['type' => $type, 'valeur' => $recue]]]))->assertOk()
        ->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_1_proposee');

    expect(DB::table('companies')->where('id', $id)->value($champ))->toBe($enPlace)
        ->and(DB::table('propositions_champs')->value('statut'))->toBe('en_attente');
})->with([
    'téléphone' => ['phone', 'telephone', '0499999999', '0102030405'],
    'page LinkedIn' => ['linkedin_url', 'page_linkedin', 'https://www.linkedin.com/company/ancienne', 'https://www.linkedin.com/company/neuve'],
]);

test('une valeur venue d’une fusion AVEC sa marque d’apporteur se remplace comme avant', function () {
    $id = cplEntreprise(['phone' => '0499999999', 'field_origins' => '{"phone":"apporteur"}']);
    cplFusionSansMarque($id, 'phone');

    cplAppel(cplCorps())->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:1_rempli_0_proposee');
});

test('le refus prononcé sur une fiche absorbée suit la fiche gardée : la valeur n’est ni reproposée ni appliquée', function (?string $enPlace) {
    $id = cplEntreprise(['city' => $enPlace, 'field_origins' => '{"city":"collected"}']);
    $absorbee = cplFusionSansMarque($id, 'website');
    DB::table('propositions_champs')->insert(['workspace_id' => cplEspace(), 'entite' => 'entreprise', 'entite_id' => $absorbee, 'champ' => 'city',
        'valeur_proposee' => 'PARIS', 'origine' => 'commercial', 'statut' => 'refusee', 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now()]);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_0_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe($enPlace)
        ->and(DB::table('propositions_champs')->count())->toBe(1);
})->with(['champ renseigné' => ['Lyon'], 'champ vide' => [null]]);

test('un complément plus ancien, arrivé après, n’écrase pas le plus récent : il attend une décision', function () {
    $id = cplEntreprise(['city' => 'Lyon', 'field_origins' => '{"city":"collected"}']);
    cplAppel(cplVille('Paris'))->assertOk();
    cplAppel(cplCorps(['complement_ref' => 'complement-fixture-0002', 'emis_le' => '2026-12-09T10:00:00Z', 'complements' => [['type' => 'ville', 'valeur' => 'Lille']]]))
        ->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_1_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe('Paris')
        ->and(DB::table('propositions_champs')->where('valeur_proposee', 'Lille')->value('statut'))->toBe('en_attente');
});

test('témoin : un complément plus récent remplace toujours', function () {
    $id = cplEntreprise(['city' => 'Lyon', 'field_origins' => '{"city":"collected"}']);
    cplAppel(cplVille('Paris'))->assertOk();
    cplAppel(cplCorps(['complement_ref' => 'complement-fixture-0002', 'emis_le' => '2026-12-11T10:00:00+01:00', 'complements' => [['type' => 'ville', 'valeur' => 'Lille']]]))
        ->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:1_rempli_0_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe('Lille');
});

test('la date du plus récent suit aussi la fiche absorbée', function () {
    $id = cplEntreprise(['city' => 'Lyon', 'field_origins' => '{"city":"collected"}']);
    $absorbee = cplFusionSansMarque($id, 'website');
    DB::table('companies')->where('id', $absorbee)->update(['metadata' => '{"complements_emis_le":{"city":"2026-12-20T00:00:00.000000Z"}}']);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_1_proposee');
});

test('la commune affichée suit la ville reçue', function () {
    $id = cplEntreprise(['city' => 'Lyon', 'city_name' => 'Lyon', 'field_origins' => '{"city":"collected"}']);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:1_rempli_0_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city_name'))->toBe('Paris');
});

test('ville vide mais commune déjà affichée, sans marque : elle reste, proposition en attente', function () {
    $id = cplEntreprise(['city' => null, 'city_name' => 'Lyon']);

    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_1_proposee');

    expect(DB::table('companies')->where('id', $id)->value('city'))->toBeNull()
        ->and(DB::table('companies')->where('id', $id)->value('city_name'))->toBe('Lyon');
});

test('une date d’émission à plus d’un jour dans le futur : 422, rien n’est écrit ; en deçà elle est admise', function () {
    cplEntreprise();
    $dans = static fn (int $heures): string => now()->addHours($heures)->format('Y-m-d\TH:i:sP');

    cplAppel(cplCorps(['emis_le' => $dans(48)]))->assertStatus(422)->assertJsonPath('erreur', 'corps_invalide');
    expect(DB::table('companies')->value('phone'))->toBeNull()->and(DB::table('propositions_champs')->count())->toBe(0);

    cplAppel(cplCorps(['emis_le' => $dans(12)]))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:1_rempli_0_proposee');
});

test('ville vide, commune affichée : à l’acceptation, la proposition garde la commune remplacée', function () {
    $id = cplEntreprise(['city' => null, 'city_name' => 'Lyon']);
    cplAppel(cplVille('Paris'))->assertOk()->assertJsonPath('resultat', 'entreprise_rapprochee:0_rempli_1_proposee');
    $p = DB::table('propositions_champs')->where('entite_id', $id)->first();
    $fiche = DB::table('companies')->where('id', $id)->first();
    $par = User::create(['id' => (string) Str::uuid(), 'email' => 'decideur@exemple.test', 'name' => 'Décideur', 'password_hash' => 'x', 'current_workspace_id' => cplEspace()]);

    app(Propositions::class)->accepter(cplEspace(), (int) $p->id, $par, Propositions::empreinte(Propositions::ENTREPRISE, $fiche, 'city'));

    expect(DB::table('propositions_champs')->where('id', $p->id)->value('valeur_remplacee'))->toBe('Lyon')
        ->and(DB::table('companies')->where('id', $id)->value('city_name'))->toBe('Paris');
});

// Plafond par apporteur (même modèle que les contacts transmis) : 429 jamais mémorisé, un rejeu ne compte pas.

function cplProprietaire(): string
{
    DB::table('users')->insert(['id' => $id = (string) Str::uuid(), 'email' => 'proprietaire@cpl.example.test', 'name' => 'Proprietaire Fictif', 'current_workspace_id' => cplEspace(), 'created_at' => now(), 'updated_at' => now()]);
    $role = (int) DB::table('roles')->where('name', 'owner')->value('id');
    if ($role === 0) {
        $role = (int) DB::table('roles')->insertGetId(['name' => 'owner', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table('model_has_roles')->insert(['role_id' => $role, 'model_type' => User::class, 'model_id' => $id, 'team_id' => cplEspace()]);

    return $id;
}

function cplAlertes(): int
{
    return WorkspaceContext::run(cplEspace(), fn (): int => DB::table('notifications')->where('type', 'partners.plafond_complements')->count());
}

test('plafond : 100 par jour et par apporteur par défaut', function () {
    $defaut = (static fn () => include base_path('config/crm.php'))();
    expect((int) $defaut['partners']['reseau_complement_plafond'])->toBe(100);
});

test('plafond : atteint, 429 sans rien écrire ni mémoriser ; la même clé repasse ensuite', function () {
    cplEntreprise();
    config(['crm.partners.reseau_complement_plafond' => 2]);
    cplAppel(cplCorps(), 'cpl-cle-plafond-1')->assertOk();
    cplAppel(cplCorps(['complement_ref' => 'c2']), 'cpl-cle-plafond-2')->assertOk();

    $corps = cplCorps(['complement_ref' => 'c3', 'complements' => [['type' => 'ville', 'valeur' => 'Lyon']]]);
    cplAppel($corps, 'cpl-cle-plafond-3')->assertStatus(429)->assertExactJson(['erreur' => 'plafond']);
    expect(DB::table('companies')->value('city'))->toBeNull()
        ->and(DB::table('partners_idempotence')->where('cle_idempotence', 'cpl-cle-plafond-3')->exists())->toBeFalse();

    config(['crm.partners.reseau_complement_plafond' => 3]);
    cplAppel($corps, 'cpl-cle-plafond-3')->assertOk();
    expect(DB::table('companies')->value('city'))->toBe('Lyon');
});

test('plafond : un rejeu ne compte pas, et reste servi une fois le plafond atteint', function () {
    cplEntreprise();
    config(['crm.partners.reseau_complement_plafond' => 2]);
    cplAppel(cplCorps(), 'cpl-cle-rejeu-1')->assertOk();
    cplAppel(cplCorps(), 'cpl-cle-rejeu-1')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    cplAppel(cplCorps(), 'cpl-cle-rejeu-1')->assertOk();
    cplAppel(cplCorps(['complement_ref' => 'c2']), 'cpl-cle-rejeu-2')->assertOk();
    cplAppel(cplCorps(), 'cpl-cle-rejeu-1')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    cplAppel(cplCorps(['complement_ref' => 'c3']), 'cpl-cle-rejeu-3')->assertStatus(429);
});

test('plafond : propre à chaque apporteur, et remis à zéro un jour après', function () {
    cplEntreprise();
    cplApporteur('apporteur-fixture-0002');
    config(['crm.partners.reseau_complement_plafond' => 1]);
    cplAppel(cplCorps())->assertOk();
    cplAppel(cplCorps(['complement_ref' => 'c2']))->assertStatus(429);
    cplAppel(cplCorps(['apporteur_ref' => 'apporteur-fixture-0002']))->assertOk();

    $this->travel(25)->hours();
    cplAppel(cplCorps(['complement_ref' => 'c3', 'emis_le' => '2026-12-10T11:00:00Z']))->assertOk();
});

test('plafond : la cloche prévient le propriétaire une seule fois quand il est atteint', function () {
    cplEntreprise();
    cplProprietaire();
    config(['crm.partners.reseau_complement_plafond' => 2]);
    cplAppel(cplCorps())->assertOk();
    expect(cplAlertes())->toBe(0);
    cplAppel(cplCorps(['complement_ref' => 'c2']))->assertOk();
    expect(cplAlertes())->toBe(1);
    cplAppel(cplCorps(['complement_ref' => 'c3']))->assertStatus(429);
    expect(cplAlertes())->toBe(1);

    // Réglage relevé puis atteint de nouveau dans les mêmes 24 heures : pas de seconde alerte.
    config(['crm.partners.reseau_complement_plafond' => 3]);
    cplAppel(cplCorps(['complement_ref' => 'c4']))->assertOk();
    expect(cplAlertes())->toBe(1);

    $n = WorkspaceContext::run(cplEspace(), fn () => DB::table('notifications')->where('type', 'partners.plafond_complements')->first());
    expect($n->body)->toContain(CPL_APPORTEUR)->not->toContain('0102030405');
});

test('plafond : atteint plus vite le lendemain, la cloche prévient de nouveau', function () {
    cplEntreprise();
    cplProprietaire();
    config(['crm.partners.reseau_complement_plafond' => 2]);
    cplAppel(cplCorps())->assertOk();
    $this->travel(20)->hours();
    cplAppel(cplCorps(['complement_ref' => 'c2']))->assertOk();
    expect(cplAlertes())->toBe(1);

    $this->travel(5)->hours(); // le compteur est reparti, 5 heures après l'alerte
    cplAppel(cplCorps(['complement_ref' => 'c3']))->assertOk();
    cplAppel(cplCorps(['complement_ref' => 'c4']))->assertOk();
    expect(cplAlertes())->toBe(2);
});
