<?php

/**
 * V2-20 et V2-21 — espace « reseau-apporteurs », table `reseau_apporteurs` et réception signée
 * `reseau_apporteur_synchro` (ADR V2-18). Données fictives seulement (références inventées, aucune personne).
 * Nécessite la base de test (comme tout le dossier Feature).
 */

use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Providers\CanalPartnersServiceProvider;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RA_ROUTE = '/api/internal/partners/v1/reseau-apporteur-synchro';
const RA_KID = 'prod-2026-12';

function raSecret(): string
{
    return hash('sha256', 'fixture-reseau-apporteurs');
}

function raConfigurer(bool $drapeau): void
{
    config([
        'crm.partners.mode' => 'actif',
        'crm.partners.entrant_secrets' => RA_KID . ':' . raSecret(),
        'crm.partners.sortant_secrets' => '',
        'crm.partners.api3_tokens' => '',
        'crm.partners.kid_essai' => '',
        'crm.partners.reseau_apporteur_synchro' => $drapeau,
        'crm.ingest.max_clock_skew_seconds' => 300,
        'crm.ingest.replay_store' => 'array',
    ]);
    (new CanalPartnersServiceProvider(app()))->boot();
}

/** @param array<string, mixed> $corps */
function raAppel(array $corps, ?string $cle = null): TestResponse
{
    $json = json_encode($corps, JSON_THROW_ON_ERROR);
    $cle ??= 'ra-' . Str::lower(Str::random(16));
    static $decalage = 0;
    // Un horodatage distinct par appel (dans la fenêtre anti-rejeu) : deux appels dans la même seconde
    // porteraient la même signature et seraient refusés comme un rejeu.
    $ts = (string) (time() + $decalage++);
    $signature = hash_hmac('sha256', $ts . '.POST ' . RA_ROUTE . '.' . $cle . '.' . $json, raSecret());

    return test()->call('POST', RA_ROUTE, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PARTNERS_TIMESTAMP' => $ts,
        'HTTP_X_PARTNERS_KID' => RA_KID,
        'HTTP_IDEMPOTENCY_KEY' => $cle,
        'HTTP_X_PARTNERS_SIGNATURE' => $signature,
    ], $json);
}

function raEspace(): string
{
    return (string) DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->value('id');
}

/** @return array<string, mixed> */
function raCorps(array $plus = []): array
{
    return $plus + ['reference_externe' => 'ref-fixture-0001', 'type' => 'societe', 'statut' => 'actif', 'contrat_signe_le' => '2026-12-01', 'emis_le' => '2026-12-10T10:00:00Z'];
}

test('V2-20 l’espace reseau-apporteurs existe et la table n’a aucune colonne bancaire ni d’identité ni de commission', function () {
    expect(raEspace())->not->toBe('');

    $colonnes = DB::table('information_schema.columns')->where('table_name', 'reseau_apporteurs')->pluck('column_name')->all();
    expect($colonnes)->toContain('workspace_id', 'reference_externe', 'statut');
    // ADR « apporteurs par étape » (28/12/2026) : le prénom et le nom, sous ces deux noms exacts, sont les SEULES exceptions.
    foreach (array_diff($colonnes, ['prenom', 'nom']) as $c) {
        expect($c)->not->toMatch('/iban|bic|rib|piece|identite|passeport|adresse|commission|montant|nom|email|mail|telephone|phone|siren|siret/i');
    }
});

test('V2-20 RLS forcée et jamais supprimé', function () {
    $r = DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = to_regclass('public.reseau_apporteurs')");
    expect((bool) $r->relrowsecurity)->toBeTrue()->and((bool) $r->relforcerowsecurity)->toBeTrue();

    $ws = raEspace();
    WorkspaceContext::run($ws, function () use ($ws) {
        DB::table('reseau_apporteurs')->insert(['workspace_id' => $ws, 'reference_externe' => 'ref-fixture-9999', 'type' => 'societe']);
        // Point de sauvegarde : l'échec ne doit pas faire avorter la transaction du test.
        expect(fn () => DB::transaction(fn () => DB::table('reseau_apporteurs')->delete()))->toThrow(QueryException::class);
    });
});

test('V2-21 drapeau fermé : 503, rien n’est écrit', function () {
    raConfigurer(false);

    raAppel(raCorps())->assertStatus(503);

    expect(DB::table('reseau_apporteurs')->count())->toBe(0);
});

test('V2-21 drapeau ouvert : crée puis met à jour, sans doublon', function () {
    raConfigurer(true);

    raAppel(raCorps())->assertOk()->assertJson(['ok' => true, 'resultat' => 'cree']);
    raAppel(raCorps(['statut' => 'termine', 'contrat_fin_le' => '2026-12-15', 'emis_le' => '2026-12-11T10:00:00Z']))->assertOk()->assertJson(['resultat' => 'mis_a_jour']);

    $lignes = DB::table('reseau_apporteurs')->get();
    expect($lignes)->toHaveCount(1)->and($lignes[0]->statut)->toBe('termine');
});

test('V2-21 clés fermées : IBAN, pièce d’identité ou commission refusés en 422', function (string $cle) {
    raConfigurer(true);

    raAppel(raCorps([$cle => 'valeur-fictive']))->assertStatus(422);

    expect(DB::table('reseau_apporteurs')->count())->toBe(0);
})->with(['iban', 'piece_identite', 'commission', 'montant', 'email', 'telephone', 'adresse', 'nom_complet']);

test('V2-21 sans signature : 401, même drapeau ouvert', function () {
    raConfigurer(true);

    $this->postJson(RA_ROUTE, raCorps())->assertStatus(401);
});

test('V2-21 la même clé d’idempotence rejoue la réponse sans réécrire', function () {
    raConfigurer(true);

    raAppel(raCorps(), 'ra-cle-rejeu-0001')->assertOk();
    raAppel(raCorps(), 'ra-cle-rejeu-0001')->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    expect(DB::table('reseau_apporteurs')->count())->toBe(1);
});

test('V2-21 un message plus ancien que celui déjà stocké est ignoré', function () {
    raConfigurer(true);

    raAppel(raCorps(['statut' => 'actif', 'emis_le' => '2026-12-10T10:00:00Z']))->assertOk()->assertJson(['resultat' => 'cree']);
    raAppel(raCorps(['statut' => 'termine', 'emis_le' => '2026-12-09T10:00:00Z']))->assertOk()->assertJson(['ok' => true, 'resultat' => 'ignore']);

    $ligne = DB::table('reseau_apporteurs')->first();
    expect(DB::table('reseau_apporteurs')->count())->toBe(1)
        ->and($ligne->statut)->toBe('actif')
        ->and(Carbon\Carbon::parse($ligne->emis_le)->toIso8601ZuluString())->toBe('2026-12-10T10:00:00Z');
});

test('V2-21 un message émis au même instant est ignoré, un message plus récent s’applique', function () {
    raConfigurer(true);

    raAppel(raCorps(['emis_le' => '2026-12-10T10:00:00Z']))->assertOk();
    raAppel(raCorps(['statut' => 'suspendu', 'emis_le' => '2026-12-10T10:00:00Z']))->assertOk()->assertJson(['resultat' => 'ignore']);
    expect(DB::table('reseau_apporteurs')->value('statut'))->toBe('actif');

    raAppel(raCorps(['statut' => 'suspendu', 'emis_le' => '2026-12-12T10:00:00+01:00']))->assertOk()->assertJson(['resultat' => 'mis_a_jour']);
    expect(DB::table('reseau_apporteurs')->value('statut'))->toBe('suspendu');
});

test('V2-21 emis_le est obligatoire et doit être une date-heure valide', function (mixed $valeur) {
    raConfigurer(true);

    $corps = raCorps();
    unset($corps['emis_le']);
    if ($valeur !== null) {
        $corps['emis_le'] = $valeur;
    }
    raAppel($corps)->assertStatus(422);

    expect(DB::table('reseau_apporteurs')->count())->toBe(0);
})->with([null, 'pas-une-date', '2026-12-10', 12345]);

test('V2-21 l’écriture est un seul INSERT … ON CONFLICT, sans lecture préalable', function () {
    $source = (string) file_get_contents(base_path('app/Http/Controllers/Internal/ReseauApporteurSynchroController.php'));

    expect($source)->toContain('ON CONFLICT (workspace_id, reference_externe) DO UPDATE')
        ->and($source)->not->toContain('->exists()');
});

test('V2-20 l’espace reseau-apporteurs est créé inactif : aucune tâche d’espace actif ne le parcourt', function () {
    expect(DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->value('is_active'))->toBeFalse();

    // La réception, elle, ne dépend pas de ce drapeau.
    raConfigurer(true);
    raAppel(raCorps())->assertOk()->assertJson(['resultat' => 'cree']);
});

test('V2-21 une date de fin sans date de signature est acceptée (règle de la base)', function () {
    raConfigurer(true);

    raAppel(raCorps(['contrat_signe_le' => null, 'contrat_fin_le' => '2026-12-15']))->assertOk()->assertJson(['resultat' => 'cree']);

    expect(DB::table('reseau_apporteurs')->whereNull('contrat_signe_le')->whereNotNull('contrat_fin_le')->count())->toBe(1);
});

test('V2-21 une date impossible (2026-02-31) ou une fin avant la signature est refusée en 422', function (array $dates) {
    raConfigurer(true);

    raAppel(raCorps($dates))->assertStatus(422);

    expect(DB::table('reseau_apporteurs')->count())->toBe(0);
})->with([
    'signature impossible' => [['contrat_signe_le' => '2026-02-31']],
    'fin impossible' => [['contrat_fin_le' => '2026-02-31']],
    'fin avant signature' => [['contrat_signe_le' => '2026-12-15', 'contrat_fin_le' => '2026-12-01']],
]);
