<?php

/*
 * V4-03 — annuaire de l'espace apporteur, par le canal signé. Données entièrement fictives ; secret de fixture calculé.
 */

use App\Crm\Collecte\OppositionParCanal;
use App\Crm\Telephone\NormaliseurTelephone;
use App\Support\EspaceApporteur\VoisinsDepartements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const V403_RECHERCHE = '/api/internal/espace-apporteur/v1/annuaire/recherche';
const V403_FICHE = '/api/internal/espace-apporteur/v1/annuaire/fiche';

beforeEach(function () {
    $this->ws = v403Espace();
    config([
        'crm.espace_apporteur.mode' => 'actif',
        'crm.espace_apporteur.entrant_secrets' => 'k1:' . hash('sha256', 'v403'),
        'crm.ingest.business_workspace' => 'v403-' . substr($this->ws, 0, 8),
        'crm.provenance_tiers.cle_empreinte_telephone' => hash('sha256', 'v403-telephone'),
    ]);
});

function v403Espace(): string
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'V403', 'slug' => 'v403-' . substr($ws, 0, 8)]);

    return $ws;
}

/** @param array<string, mixed> $valeurs */
function v403Fiche(array $valeurs = []): int
{
    static $n = 100000000;
    $siren = (string) ++$n;

    return (int) DB::table('companies')->insertGetId($valeurs + [
        'workspace_id' => test()->ws, 'siren' => $siren, 'siret' => $siren . '00011', 'denomination' => 'FICTIVE ' . $siren,
        'naf' => '62.01Z', 'legal_form' => '5710', 'department_code' => '38', 'postcode' => '38000', 'city' => 'Ville Fictive',
    ]);
}

/** @param array<mixed>|string $corps */
function v403Appeler(string $route, array|string $corps, ?string $nonce = null, ?string $secret = null): TestResponse
{
    $corps = is_string($corps) ? $corps : (string) json_encode($corps === [] ? new stdClass : $corps);
    $ts = (string) time();
    $nonce ??= (string) Str::uuid();
    $signature = hash_hmac('sha256', $ts . '.POST ' . $route . '.' . $nonce . '.' . $corps, $secret ?? hash('sha256', 'v403'));

    return test()->call('POST', $route, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_ESPACE_KID' => 'k1', 'HTTP_X_ESPACE_TIMESTAMP' => $ts,
        'HTTP_X_ESPACE_NONCE' => $nonce, 'HTTP_X_ESPACE_SIGNATURE' => $signature,
    ], $corps);
}

/** @return list<string> */
function v403Sirens(TestResponse $r): array
{
    return array_column($r->assertOk()->json('resultats'), 'siren');
}

function v403Siren(int $id): string
{
    return (string) DB::table('companies')->where('id', $id)->value('siren');
}

test('V4-03 — signature fausse, rejeu et mode off : le canal protège les deux routes', function (string $route) {
    v403Appeler($route, ['naf' => '62.01Z'], secret: 'faux')->assertStatus(404)->assertContent('');
    $nonce = (string) Str::uuid();
    $corps = $route === V403_FICHE ? ['siren' => v403Siren(v403Fiche())] : ['naf' => '62.01Z'];
    v403Appeler($route, $corps, $nonce)->assertOk();
    v403Appeler($route, $corps, $nonce)->assertStatus(409);
    config(['crm.espace_apporteur.mode' => 'off']);
    v403Appeler($route, $corps)->assertStatus(404)->assertContent('');
    expect(DB::table('espace_apporteur_journal')->count())->toBe(1);
})->with([V403_RECHERCHE, V403_FICHE]);

test('V4-03 — sans filtre, filtre mal formé ou champ inconnu : 400, journalisé, rien n’est renvoyé', function (string $route, array|string $corps) {
    v403Fiche();
    $r = v403Appeler($route, $corps)->assertStatus(400);
    expect($r->json())->toBe(['error' => 'requete_invalide']);
    $j = DB::table('espace_apporteur_journal')->sole();
    expect([(int) $j->statut, $j->naf, $j->departement, $j->code_postal])->toBe([400, null, null, null]);
})->with([
    'aucun filtre' => [V403_RECHERCHE, []],
    'page seule' => [V403_RECHERCHE, ['page' => 2]],
    'identifiant d’apporteur' => [V403_RECHERCHE, ['naf' => '62.01Z', 'apporteur' => 'x']],
    'naf' => [V403_RECHERCHE, ['naf' => '62']],
    'département' => [V403_RECHERCHE, ['departement' => '99']],
    'code postal' => [V403_RECHERCHE, ['code_postal' => '38']],
    'page 0' => [V403_RECHERCHE, ['naf' => '62.01Z', 'page' => 0]],
    'page 21' => [V403_RECHERCHE, ['naf' => '62.01Z', 'page' => 21]],
    'page en texte' => [V403_RECHERCHE, ['naf' => '62.01Z', 'page' => '2']],
    'pas du JSON' => [V403_RECHERCHE, 'naf=62.01Z'],
    'fiche vide' => [V403_FICHE, []],
    'fiche siret court' => [V403_FICHE, ['siret' => '123']],
    'fiche deux clés' => [V403_FICHE, ['siren' => '100000001', 'siret' => '10000000100011']],
]);

test('V4-03 — tri : le département demandé puis ses voisins ; les autres sont absents', function () {
    $voisin = v403Siren(v403Fiche(['department_code' => '01', 'postcode' => '01000']));
    v403Fiche(['department_code' => '75', 'postcode' => '75001']);
    v403Fiche(['naf' => '56.10A']);
    $ici = v403Siren(v403Fiche());

    expect(v403Sirens(v403Appeler(V403_RECHERCHE, ['naf' => '62.01Z', 'departement' => '38'])))->toBe([$ici, $voisin]);
    expect(v403Sirens(v403Appeler(V403_RECHERCHE, ['code_postal' => '01000'])))->toBe([$voisin]);
});

test('V4-03 — la table des voisins est symétrique et couvre les 101 départements', function () {
    expect(VoisinsDepartements::codes())->toHaveCount(101);
    foreach (VoisinsDepartements::codes() as $d) {
        foreach (VoisinsDepartements::de($d) as $v) {
            expect(VoisinsDepartements::de($v))->toContain($d);
        }
    }
});

test('V4-03 — écartées de la recherche ET de la fiche', function (array $valeurs, ?Closure $opposer) {
    $id = v403Fiche($valeurs);
    $siren = v403Siren($id);
    $opposer?->call($this, $siren);

    expect(v403Sirens(v403Appeler(V403_RECHERCHE, ['naf' => '62.01Z'])))->toBe([]);
    v403Appeler(V403_FICHE, ['siren' => $siren])->assertStatus(404)->assertExactJson(['error' => 'introuvable']);
})->with([
    'entreprise individuelle' => [['legal_form' => '1000'], null],
    'forme juridique inconnue' => [['legal_form' => null], null],
    'personne physique' => [['metadata' => '{"personne_physique":true}'], null],
    'non diffusible' => [['insee_non_diffusible_le' => '2026-01-01'], null],
    'fermée' => [['insee_ferme_le' => '2026-01-01'], null],
    'supprimée' => [['deleted_at' => '2026-01-01'], null],
    'radiée' => [['archive_reason' => 'entreprise_radiee'], null],
    'à ne pas démarcher' => [[], fn (string $siren) => DB::table('entreprises_ne_pas_demarcher')->insert(['workspace_id' => $this->ws, 'siren' => $siren, 'empreinte' => hash('sha256', $siren)])],
    'SIREN au registre' => [[], fn (string $siren) => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'organisation', 'empreinte' => hash('sha256', $siren), 'valeur' => $siren, 'motif' => 'fictif', 'auteur' => 'test'])],
    'domaine du site au registre' => [['website' => 'https://www.oppose.example/contact'], fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'domaine', 'empreinte' => hash('sha256', 'oppose.example'), 'valeur' => 'oppose.example', 'motif' => 'fictif', 'auteur' => 'test'])],
    'adresse opposée' => [['email_generic' => 'contact@societe.example'], fn () => DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'contact@societe.example'), 'scope' => 'business', 'source' => 'test'])],
    'téléphone opposé en clair' => [['phone' => '01 99 00 00 04'], fn () => DB::table('opt_out')->insert(['phone' => '+33199000004', 'scope' => 'business', 'source' => 'test'])],
    'téléphone au registre' => [['phone' => '01 99 00 00 05'], fn () => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->ws, 'portee' => 'telephone', 'empreinte' => OppositionParCanal::empreinteTelephone('+33199000005'), 'valeur_chiffree' => 'fictif', 'motif' => 'fictif', 'auteur' => 'test'])],
    'téléphone opposé' => [['phone' => '01 99 00 00 01'], fn () => DB::table('opt_out')->insert(['phone_hash' => NormaliseurTelephone::empreinte('0199000001'), 'scope' => 'business', 'source' => 'test'])],
]);

test('V4-03 — sans la clé des empreintes de téléphone, les oppositions sont invérifiables : 503, rien n’est rendu', function () {
    v403Fiche(['phone' => '0199000003']);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);

    v403Appeler(V403_RECHERCHE, ['naf' => '62.01Z'])->assertStatus(503)->assertExactJson(['error' => 'indisponible']);
});

test('V4-03 — liste blanche : une colonne ajoutée au modèle ne fuit pas, aucune donnée de personne', function () {
    Schema::table('companies', fn ($t) => $t->string('dirigeant_fictif')->nullable());
    $id = v403Fiche(['dirigeant_fictif' => 'Personne Fictive', 'email_generic' => 'x@societe.example', 'phone' => '0199000002',
        'address' => 'chez Personne Fictive', 'effectif_range' => '11', 'lat' => 45.1, 'lon' => 5.7]);
    DB::table('contacts')->insert(['workspace_id' => $this->ws, 'company_id' => $id, 'last_name' => 'Personne Fictive']);

    $recherche = v403Appeler(V403_RECHERCHE, ['naf' => '62.01Z'])->assertOk();
    $fiche = v403Appeler(V403_FICHE, ['siret' => v403Siren($id) . '00011'])->assertOk();

    expect(array_keys($recherche->json()))->toBe(['resultats', 'page', 'page_suivante'])
        ->and(array_keys($recherche->json('resultats.0')))->toBe(['siren', 'siret', 'nom', 'ville', 'departement', 'naf'])
        ->and(array_keys($fiche->json()))->toBe(['fiche'])
        ->and(array_keys($fiche->json('fiche')))->toBe(['siren', 'siret', 'nom', 'ville', 'departement', 'naf', 'code_postal', 'effectif', 'forme_juridique']);
    foreach (['Personne Fictive', 'x@societe.example', '0199000002', '45.1'] as $interdit) {
        expect($recherche->getContent() . $fiche->getContent())->not->toContain($interdit);
    }
});

test('V4-03 — cloisonnement : les fiches d’un autre espace n’existent pas', function () {
    $autre = v403Siren(v403Fiche(['workspace_id' => v403Espace()]));

    expect(v403Sirens(v403Appeler(V403_RECHERCHE, ['naf' => '62.01Z'])))->toBe([]);
    v403Appeler(V403_FICHE, ['siren' => $autre])->assertStatus(404);
    expect(DB::table('espace_apporteur_journal')->pluck('workspace_id')->unique()->all())->toBe([$this->ws]);
});

test('V4-03 — pagination bornée à 25, et chaque appel au journal', function () {
    foreach (range(1, 26) as $i) {
        v403Fiche();
    }
    $un = v403Appeler(V403_RECHERCHE, ['departement' => '38']);
    $deux = v403Appeler(V403_RECHERCHE, ['departement' => '38', 'page' => 2]);

    expect([count(v403Sirens($un)), $un->json('page_suivante')])->toBe([25, true])
        ->and([count(v403Sirens($deux)), $deux->json('page_suivante')])->toBe([1, false])
        ->and(DB::table('espace_apporteur_journal')->orderBy('page')->get(['geste', 'statut', 'nb_resultats', 'page', 'departement'])->map(fn ($l) => array_values((array) $l))->all())
        ->toBe([['recherche', 200, 25, 1, '38'], ['recherche', 200, 1, 2, '38']]);
});

test('V4-03 — le SIRET n’entre ni dans l’URL ni dans un journal applicatif', function () {
    $siret = v403Siren(v403Fiche()) . '00011';
    $messages = [];
    Event::listen(MessageLogged::class, function ($e) use (&$messages) {
        $messages[] = $e->message . json_encode($e->context);
    });

    test()->get(V403_FICHE . '/' . $siret)->assertStatus(404);
    test()->get(V403_FICHE . '?siret=' . $siret)->assertStatus(404);
    v403Appeler(V403_FICHE, ['siret' => $siret])->assertOk();
    v403Appeler(V403_FICHE, ['siret' => $siret], secret: 'faux')->assertStatus(404);
    // Panne SQL pendant la lecture : 503, et le message (qui porterait les valeurs liées) n'est pas journalisé.
    DB::statement('ALTER TABLE companies RENAME COLUMN effectif_range TO effectif_parti');
    v403Appeler(V403_FICHE, ['siret' => $siret])->assertStatus(503);

    expect($messages)->not->toBeEmpty()->and(implode(' ', $messages))->not->toContain(substr($siret, 0, 9));
});
