<?php

/**
 * V4-13 — historique des apporteurs : réception signée (`reseau_attribution_historique`, schéma 4) puis lecture
 * sur la fiche entreprise, propriétaire seul. Données fictives seulement (dépôt PUBLIC).
 */

use App\Crm\Ingest\ReseauAttributionIngest;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RAT_SECRET = 'secret-de-test-attribution-0123456789abcdef';
const RAT_REF_A = 'site:apporteur:00000000-0000-4000-8000-00000000000a';
const RAT_REF_B = 'site:apporteur:00000000-0000-4000-8000-00000000000b';
const RAT_SIREN = '123456782';

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, mixed>  $enveloppe
 * @return array<string, mixed>
 */
function ratCharge(array $payload = [], array $enveloppe = []): array
{
    return array_replace([
        'schema_version' => 4,
        'event_id' => 'presentation-0001:declaree',
        'event_type' => 'reseau_attribution_historique',
        'occurred_at' => '2026-12-20T10:00:05Z',
        'subject_ref' => 'site:presentation:0001',
        'payload' => array_replace([
            'siren' => RAT_SIREN, 'siret' => '12345678200010', 'etat' => 'declaree',
            'le' => '2026-12-20T10:00:00Z', 'apporteur_ref' => RAT_REF_A,
        ], $payload),
    ], $enveloppe);
}

/** @param  array<string, mixed>  $charge */
function ratPoster(array $charge, string $secret = RAT_SECRET): TestResponse
{
    $corps = json_encode($charge, JSON_THROW_ON_ERROR);
    $ts = (string) time();

    return test()->call('POST', '/api/internal/site-sync', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SITE_TIMESTAMP' => $ts,
        'HTTP_X_SITE_SIGNATURE' => hash_hmac('sha256', $ts . '.' . $corps, $secret),
    ], content: $corps);
}

function ratReseau(): string
{
    return (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
}

/** @param  array<string, mixed>  $plus */
function ratLigne(array $plus = []): void
{
    DB::table('reseau_apporteur_historique')->insert($plus + [
        'workspace_id' => ratReseau(), 'event_id' => 'presentation-' . bin2hex(random_bytes(6)), 'apporteur_ref' => RAT_REF_A,
        'siren' => RAT_SIREN, 'etat' => 'declaree', 'survenu_le' => '2026-12-01T09:00:00Z',
    ]);
}

function ratEntreprise(string $espace, string $siren = RAT_SIREN): int
{
    return (int) DB::table('companies')->insertGetId([
        'workspace_id' => $espace, 'siren' => $siren, 'denomination' => 'Entreprise fictive',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

beforeEach(function () {
    config([
        'crm.ingest.enabled' => true,
        'crm.ingest.reseau_enabled' => true,
        'crm.ingest.hmac_secret' => RAT_SECRET,
        'crm.ingest.max_clock_skew_seconds' => 300,
        'crm.console_v2' => true,
    ]);
});

// ── Réception ───────────────────────────────────────────────────────────────

test('V4-13 réception : la ligne arrive dans l’espace du réseau, même sans fiche d’apporteur', function () {
    ratPoster(ratCharge())->assertOk()->assertJsonPath('result.status', 'created');

    $l = DB::table('reseau_apporteur_historique')->sole();
    expect($l->workspace_id)->toBe(ratReseau())
        ->and([$l->event_id, $l->siren, $l->siret, $l->etat, $l->apporteur_ref])
        ->toBe(['presentation-0001:declaree', RAT_SIREN, '12345678200010', 'declaree', RAT_REF_A])
        ->and(strtotime($l->survenu_le))->toBe(strtotime('2026-12-20T10:00:00Z'))
        ->and(DB::table('activities')->count())->toBe(0)
        ->and(DB::table('companies')->count())->toBe(0);
});

test('V4-13 réception : SIRET facultatif et date sans heure (jour de Paris)', function () {
    $charge = ratCharge(['le' => '2026-12-20']);
    unset($charge['payload']['siret']);
    ratPoster($charge)->assertOk();

    $l = DB::table('reseau_apporteur_historique')->sole();
    expect($l->siret)->toBeNull()->and(strtotime($l->survenu_le))->toBe(strtotime('2026-12-20T00:00:00+01:00'));
});

test('V4-13 réception : un rejeu est sans effet, un contenu différent est refusé visiblement', function (array $change) {
    ratPoster(ratCharge())->assertOk();
    ratPoster(ratCharge())->assertOk()->assertJsonPath('result.status', 'noop_idempotent');
    ratPoster(ratCharge($change))->assertStatus(422)->assertJsonPath('error', 'event_id_contenu_different');

    expect(DB::table('reseau_apporteur_historique')->count())->toBe(1)
        ->and(DB::table('reseau_apporteur_historique')->value('etat'))->toBe('declaree');
})->with([
    'état' => [['etat' => 'reservee']],
    'date' => [['le' => '2026-12-21T10:00:00Z']],
    'apporteur' => [['apporteur_ref' => RAT_REF_B]],
    'SIRET retiré' => [['siret' => null]],
    'entreprise' => [['siren' => '987654321', 'siret' => null]],
]);

test('V4-13 réception : interrupteur fermé = 503, rien n’est écrit ; rouvert, la même ligne passe', function (string $cle, string $code) {
    config([$cle => false]);
    ratPoster(ratCharge())->assertStatus(503)->assertJsonPath('error', $code);
    expect(DB::table('reseau_apporteur_historique')->count())->toBe(0);

    config([$cle => true]);
    ratPoster(ratCharge())->assertOk();
})->with([['crm.ingest.reseau_enabled', 'reseau_ingest_disabled'], ['crm.ingest.enabled', 'ingest_disabled']]);

test('V4-13 réception : l’interrupteur est fermé par défaut', function () {
    expect((require config_path('crm.php'))['ingest']['reseau_enabled'])->toBeFalse();
});

test('V4-13 réception : signature fausse = 401', function () {
    ratPoster(ratCharge(), 'mauvais-secret')->assertStatus(401);
    expect(DB::table('reseau_apporteur_historique')->count())->toBe(0);
});

test('V4-13 réception : liste fermée, tout champ en trop est refusé, montant compris', function (array $charge) {
    ratPoster($charge)->assertStatus(422)->assertJsonPath('error', 'unknown_field');
    expect(DB::table('reseau_apporteur_historique')->count())->toBe(0);
})->with([
    'montant dans le contenu' => [fn () => ratCharge(['montant' => 1200])],
    'nom dans le contenu' => [fn () => ratCharge(['nom' => 'Exemple'])],
    'montant dans l’enveloppe' => [fn () => ratCharge([], ['montant' => 1200])],
    'personne dans l’enveloppe' => [fn () => ratCharge([], ['person' => []])],
]);

test('V4-13 réception : valeurs hors contrat refusées en 422', function (array $charge, string $code) {
    ratPoster($charge)->assertStatus(422)->assertJsonPath('error', $code);
    expect(DB::table('reseau_apporteur_historique')->count())->toBe(0);
})->with([
    'version 3' => [fn () => ratCharge([], ['schema_version' => 3]), 'unsupported_schema_version'],
    'version en texte' => [fn () => ratCharge([], ['schema_version' => '4']), 'unsupported_schema_version'],
    'version 4 pour un autre événement' => [fn () => ratCharge([], ['event_type' => 'opt_out']), 'unsupported_schema_version'],
    'event_id trop court' => [fn () => ratCharge([], ['event_id' => 'abc']), 'invalid_event_id'],
    'event_id avec saut de ligne' => [fn () => ratCharge([], ['event_id' => "presentation\n-0001"]), 'invalid_event_id'],
    'subject_ref' => [fn () => ratCharge([], ['subject_ref' => 'autre:1']), 'invalid_subject_ref'],
    'occurred_at' => [fn () => ratCharge([], ['occurred_at' => 'hier']), 'invalid_date'],
    'payload absent' => [fn () => ratCharge([], ['payload' => 'x']), 'invalid_type'],
    'SIREN' => [fn () => ratCharge(['siren' => '1234']), 'invalid_siren'],
    'SIRET d’une autre entreprise' => [fn () => ratCharge(['siret' => '98765432100010']), 'invalid_siret'],
    'état inconnu' => [fn () => ratCharge(['etat' => 'payee']), 'unknown_etat'],
    'état absent' => [fn () => ratCharge(['etat' => null]), 'unknown_etat'],
    'date impossible' => [fn () => ratCharge(['le' => '2026-02-31']), 'invalid_date'],
    'heure impossible' => [fn () => ratCharge(['le' => '2026-02-20T25:00:00Z']), 'invalid_date'],
    'date sans fuseau' => [fn () => ratCharge(['le' => '2026-02-20T10:00:00']), 'invalid_date'],
    'référence d’apporteur' => [fn () => ratCharge(['apporteur_ref' => 'Prénom Nom']), 'invalid_apporteur_ref'],
]);

test('V4-13 réception : le rôle applicatif (RLS active) écrit et reconnaît le rejeu', function () {
    DB::statement('SET LOCAL ROLE axion_app');
    try {
        ratPoster(ratCharge())->assertOk()->assertJsonPath('result.status', 'created');
        ratPoster(ratCharge())->assertOk()->assertJsonPath('result.status', 'noop_idempotent');
        expect(DB::table('reseau_apporteur_historique')->count())->toBe(0) // hors contexte : invisible
            ->and(WorkspaceContext::run(ratReseau(), fn (): int => DB::table('reseau_apporteur_historique')->count()))->toBe(1);
    } finally {
        DB::statement('RESET ROLE');
    }
});

// ── Lecture sur la fiche ────────────────────────────────────────────────────

/** Connecte un compte du rôle donné dans l'espace commercial et rend l'identifiant de l'entreprise fictive. */
function ratConnecter(string $role = 'owner'): int
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $espace = OriginesJeu::espace('axion-ia');
    $u = OriginesJeu::utilisateur($espace->id, $role, "rat.{$role}@example.invalid");
    OriginesJeu::rattacher($u, ratReseau(), $role);
    test()->actingAs($u);

    return ratEntreprise($espace->id);
}

test('V4-13 lecture : périodes par ordre de date, nom par jointure, « apporteur inconnu » sinon', function () {
    $id = ratConnecter();
    $apporteur = DB::table('reseau_apporteurs')->insertGetId(['workspace_id' => ratReseau(), 'reference_externe' => RAT_REF_A, 'type' => 'societe'], 'id');
    ratLigne(['etat' => 'echue', 'survenu_le' => '2026-12-10T09:00:00Z']);
    ratLigne(['etat' => 'reservee', 'survenu_le' => '2026-12-05T09:00:00Z', 'apporteur_ref' => RAT_REF_B, 'siret' => '12345678200010']);
    ratLigne(['etat' => 'declaree', 'survenu_le' => '2026-12-01T09:00:00Z']);
    ratLigne(['siren' => '987654321']);

    $r = $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertOk();
    expect($r->json())->toBe(['data' => [
        ['etat' => 'declaree', 'du' => '2026-12-01T09:00:00Z', 'au' => '2026-12-10T09:00:00Z', 'siret' => null, 'apporteur' => ['id' => $apporteur, 'nom' => 'Apporteur ' . RAT_REF_A, 'reference' => RAT_REF_A]],
        ['etat' => 'reservee', 'du' => '2026-12-05T09:00:00Z', 'au' => null, 'siret' => '12345678200010', 'apporteur' => ['id' => null, 'nom' => 'apporteur inconnu', 'reference' => RAT_REF_B]],
        ['etat' => 'echue', 'du' => '2026-12-10T09:00:00Z', 'au' => null, 'siret' => null, 'apporteur' => ['id' => $apporteur, 'nom' => 'Apporteur ' . RAT_REF_A, 'reference' => RAT_REF_A]],
    ]]);
});

const RAT_SIRET_1 = '12345678200010';
const RAT_SIRET_2 = '12345678200028';

/**
 * Envoie chaque ligne `[état, date, SIRET, référence]` par la vraie route signée, dans l'ordre donné, puis rend les
 * périodes lues sur la fiche : `[état, du, au, SIRET]`, dates réduites au jour UTC.
 *
 * @param  list<array{0: string, 1: string, 2?: ?string, 3?: string}>  $lignes
 * @return list<array{0: string, 1: string, 2: ?string, 3: ?string}>
 */
function ratPeriodes(array $lignes): array
{
    $id = ratConnecter();
    foreach ($lignes as $i => $l) {
        ratPoster(ratCharge(
            ['etat' => $l[0], 'le' => $l[1], 'siret' => $l[2] ?? null, 'apporteur_ref' => $l[3] ?? RAT_REF_A],
            ['event_id' => "presentation-{$i}:{$l[0]}"],
        ))->assertOk()->assertJsonPath('result.status', 'created');
    }

    return array_map(
        static fn (array $p): array => [$p['etat'], substr($p['du'], 0, 10), $p['au'] === null ? null : substr($p['au'], 0, 10), $p['siret']],
        test()->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertOk()->json('data'),
    );
}

test('V4-13 périodes : le SIRET qui manque d’un côté ne laisse jamais une période ouverte', function (array $lignes, array $attendu) {
    expect(ratPeriodes($lignes))->toBe($attendu);
})->with([
    'absent puis présent' => [
        [['declaree', '2026-12-01T09:00:00Z'], ['reservee', '2026-12-05T09:00:00Z', RAT_SIRET_1], ['echue', '2026-12-10T09:00:00Z', RAT_SIRET_1]],
        [['declaree', '2026-12-01', '2026-12-05', null], ['reservee', '2026-12-05', '2026-12-10', RAT_SIRET_1], ['echue', '2026-12-10', null, RAT_SIRET_1]],
    ],
    'présent puis absent' => [
        [['reservee', '2026-12-01T09:00:00Z', RAT_SIRET_1], ['echue', '2026-12-10T09:00:00Z']],
        [['reservee', '2026-12-01', '2026-12-10', RAT_SIRET_1], ['echue', '2026-12-10', null, null]],
    ],
    'une ligne sans SIRET ferme les deux établissements' => [
        [['reservee', '2026-12-01T09:00:00Z', RAT_SIRET_1], ['reservee', '2026-12-02T09:00:00Z', RAT_SIRET_2], ['echue', '2026-12-10T09:00:00Z']],
        [['reservee', '2026-12-01', '2026-12-10', RAT_SIRET_1], ['reservee', '2026-12-02', '2026-12-10', RAT_SIRET_2], ['echue', '2026-12-10', null, null]],
    ],
    'une ligne sans SIRET se ferme au premier des deux établissements' => [
        [['declaree', '2026-12-01T09:00:00Z'], ['reservee', '2026-12-04T09:00:00Z', RAT_SIRET_2], ['reservee', '2026-12-06T09:00:00Z', RAT_SIRET_1]],
        [['declaree', '2026-12-01', '2026-12-04', null], ['reservee', '2026-12-04', null, RAT_SIRET_2], ['reservee', '2026-12-06', null, RAT_SIRET_1]],
    ],
]);

test('V4-13 périodes : deux SIRET différents restent séparés', function () {
    expect(ratPeriodes([
        ['reservee', '2026-12-01T09:00:00Z', RAT_SIRET_1],
        ['reservee', '2026-12-03T09:00:00Z', RAT_SIRET_2],
        ['echue', '2026-12-08T09:00:00Z', RAT_SIRET_1],
    ]))->toBe([
        ['reservee', '2026-12-01', '2026-12-08', RAT_SIRET_1],
        ['reservee', '2026-12-03', null, RAT_SIRET_2],
        ['echue', '2026-12-08', null, RAT_SIRET_1],
    ]);
});

test('V4-13 périodes : deux apporteurs entrelacés sur le même établissement ne se ferment pas l’un l’autre', function (?string $siret) {
    expect(ratPeriodes([
        ['declaree', '2026-12-01T09:00:00Z', $siret, RAT_REF_A],
        ['declaree', '2026-12-02T09:00:00Z', $siret, RAT_REF_B],
        ['echue', '2026-12-06T09:00:00Z', $siret, RAT_REF_A],
        ['reservee', '2026-12-07T09:00:00Z', $siret, RAT_REF_B],
    ]))->toBe([
        ['declaree', '2026-12-01', '2026-12-06', $siret],
        ['declaree', '2026-12-02', '2026-12-07', $siret],
        ['echue', '2026-12-06', null, $siret],
        ['reservee', '2026-12-07', null, $siret],
    ]);
})->with(['avec SIRET' => [RAT_SIRET_1], 'sans SIRET' => [null]]);

test('V4-13 périodes : même date reçue dans le désordre, le rang de l’état départage', function (array $lignes, array $attendu) {
    expect(ratPeriodes($lignes))->toBe($attendu);
})->with([
    'réservée reçue avant déclarée' => [
        [['reservee', '2026-12-01'], ['declaree', '2026-12-01']],
        [['declaree', '2026-11-30', '2026-11-30', null], ['reservee', '2026-11-30', null, null]],
    ],
    'échue reçue avant réservée' => [
        [['echue', '2026-12-01'], ['reservee', '2026-12-01']],
        [['reservee', '2026-11-30', '2026-11-30', null], ['echue', '2026-11-30', null, null]],
    ],
    // Le tri seul ne suffit pas : ici c'est la fin de la période qui dépend du rang.
    'la suite d’un jour partagé ferme le dernier état, pas le premier' => [
        [['reservee', '2026-12-01'], ['declaree', '2026-12-01'], ['echue', '2026-12-10']],
        [['declaree', '2026-11-30', '2026-11-30', null], ['reservee', '2026-11-30', '2026-12-09', null], ['echue', '2026-12-09', null, null]],
    ],
    'SIRET absent d’un côté, le même jour' => [
        [['echue', '2026-12-01'], ['reservee', '2026-12-01', RAT_SIRET_1]],
        [['reservee', '2026-11-30', '2026-11-30', RAT_SIRET_1], ['echue', '2026-11-30', null, null]],
    ],
]);

test('V4-13 périodes : les 8 états du même jour, reçus à l’envers, sortent dans l’ordre du cycle de vie', function () {
    $lus = ratPeriodes(array_map(static fn (string $e): array => [$e, '2026-12-01T09:00:00Z'], array_reverse(ReseauAttributionIngest::ETATS)));

    expect(array_column($lus, 0))->toBe(['declaree', 'reservee', 'validee', 'etendue', 'affectee', 'forcee', 'echue', 'reprise'])
        // Seul le dernier état reste sans fin.
        ->and(array_column($lus, 2))->toBe([...array_fill(0, 7, '2026-12-01'), null]);
});

test('V4-13 périodes : même date et même état, l’ordre d’arrivée départage', function () {
    expect(ratPeriodes([['etendue', '2026-12-01T09:00:00Z', RAT_SIRET_1], ['etendue', '2026-12-01T09:00:00Z']]))->toBe([
        ['etendue', '2026-12-01', '2026-12-01', RAT_SIRET_1],
        ['etendue', '2026-12-01', null, null],
    ]);
});

test('V4-13 contrat : le rang des états écrit dans la documentation est celui du code', function () {
    $contrat = (string) file_get_contents(base_path('../docs/contrats/synchro-site-crm.md'));
    expect($contrat)->toContain('`' . implode('` < `', ReseauAttributionIngest::ETATS) . '`')
        ->toContain('à confirmer avec le site');
});

test('V4-13 lecture : une référence d’apporteur d’une autre forme reste lisible, sans erreur', function (string $forme) {
    $id = ratConnecter();
    // La fiche existe, mais Partners l'a envoyée sous une autre forme : la jointure ne trouve rien.
    DB::table('reseau_apporteurs')->insert(['workspace_id' => ratReseau(), 'reference_externe' => $forme, 'type' => 'societe']);
    ratLigne();

    $r = $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertOk();
    expect($r->json('data.0.apporteur'))->toBe(['id' => null, 'nom' => 'apporteur inconnu', 'reference' => RAT_REF_A]);
})->with([
    'texte libre' => ['ref-fixture-0001'],
    'UUID nu' => ['00000000-0000-4000-8000-00000000000a'],
    'casse différente' => ['site:apporteur:00000000-0000-4000-8000-00000000000A'],
]);

test('V4-13 lecture : une ligne d’historique dont la référence a une autre forme est rendue telle quelle', function () {
    $id = ratConnecter();
    // La table refuse cette forme aujourd'hui ; la lecture ne doit pas en dépendre (transaction du test, annulée).
    DB::statement('ALTER TABLE reseau_apporteur_historique DROP CONSTRAINT reseau_apporteur_historique_apporteur_ref_check');
    ratLigne(['apporteur_ref' => 'ref-fixture-0001']);

    $r = $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertOk();
    expect($r->json('data.0.apporteur'))->toBe(['id' => null, 'nom' => 'apporteur inconnu', 'reference' => 'ref-fixture-0001']);
});

test('V4-13 lecture : 403 pour tout autre rôle, sans rien révéler', function (string $role) {
    $id = ratConnecter($role);
    ratLigne();

    $r = $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertStatus(403);
    expect($r->getContent())->not->toContain('declaree')->not->toContain('site:apporteur');
    // Même réponse pour une fiche absente : le refus ne dit pas si elle existe.
    $this->getJson('/api/v1/companies/999999999/historique-apporteurs')->assertStatus(403);
})->with(['admin', 'operator', 'viewer']);

test('V4-13 lecture : sans connexion = 401', function () {
    $this->getJson('/api/v1/companies/1/historique-apporteurs')->assertStatus(401);
});

test('V4-13 lecture : fiche absente, d’un autre espace ou à la corbeille = 404', function () {
    $id = ratConnecter();
    ratLigne();
    $ailleurs = ratEntreprise(OriginesJeu::espace('espace-voisin')->id);
    DB::table('companies')->where('id', $id)->update(['deleted_at' => now()]);

    foreach ([$id, $ailleurs, 999999999] as $cible) {
        $this->getJson("/api/v1/companies/{$cible}/historique-apporteurs")->assertStatus(404);
    }
});

test('V4-13 lecture : aucune ligne = liste vide', function () {
    $id = ratConnecter();
    $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertOk()->assertExactJson(['data' => []]);
});

test('V4-13 lecture : sous le rôle applicatif (RLS active), et le contexte de la fiche est rendu', function () {
    $id = ratConnecter();
    ratLigne();
    $espace = (string) DB::table('companies')->where('id', $id)->value('workspace_id');

    DB::statement('SET LOCAL ROLE axion_app');
    try {
        $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertOk()->assertJsonCount(1, 'data');
        // La RLS n'est pas affaiblie : depuis l'espace de la fiche, l'historique reste invisible.
        expect(WorkspaceContext::run($espace, fn (): int => DB::table('reseau_apporteur_historique')->count()))->toBe(0);
    } finally {
        DB::statement('RESET ROLE');
    }
});

test('V4-13 aucune route de liste ni de compte par apporteur', function () {
    $routes = collect(app('router')->getRoutes()->getRoutes())->map(fn ($r) => $r->uri())
        ->filter(fn (string $u): bool => str_contains($u, 'historique-apporteur'))->unique()->values()->all();
    expect($routes)->toBe(['api/v1/companies/{company}/historique-apporteurs']);
});
