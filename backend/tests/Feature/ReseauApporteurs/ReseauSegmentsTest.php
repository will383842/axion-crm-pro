<?php

/**
 * V2-36c — réception des indicateurs, registre de critères et constructeur de segments (K-quater). Références inventées.
 */

use App\Crm\ReseauSegments\Criteres;
use App\Providers\CanalPartnersServiceProvider;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\BancMicroCrm as Banc;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RS_ROUTE = '/api/internal/partners/v1/reseau-apporteur-indicateurs';
const RS_API = '/api/v1/crm/reseau-segments';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config([
        'crm.console_v2' => true,
        'crm.partners.mode' => 'actif',
        'crm.partners.entrant_secrets' => 'prod-2026-12:' . hash('sha256', 'fixture-segments'),
        'crm.partners.sortant_secrets' => '',
        'crm.partners.api3_tokens' => '',
        'crm.partners.kid_essai' => '',
        'crm.partners.reseau_apporteur_indicateurs' => true,
        'crm.ingest.max_clock_skew_seconds' => 300,
        'crm.ingest.replay_store' => 'array',
    ]);
    (new CanalPartnersServiceProvider(app()))->boot();
    $this->axion = OriginesJeu::espace('axion-ia');
    $this->espace = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    rsApporteur('zz-ref-aaaa-0001', 'actif');
    rsApporteur('zz-ref-bbbb-0002', 'actif');
    rsApporteur('zz-ref-cccc-0003', 'termine');
});

function rsApporteur(string $ref, string $statut): void
{
    $ws = test()->espace;
    WorkspaceContext::run($ws, fn () => DB::table('reseau_apporteurs')->insert(['workspace_id' => $ws, 'reference_externe' => $ref, 'type' => 'societe', 'statut' => $statut, 'contrat_signe_le' => '2026-01-10']));
}

/** @param array<string, mixed> $plus */
function rsRecevoir(array $plus = []): TestResponse
{
    $corps = $plus + ['reference_externe' => 'zz-ref-aaaa-0001', 'departement' => '38', 'cooptations' => 2, 'emis_le' => '2026-12-10T10:00:00Z',
        'ventes' => [['jour' => '2026-03-15', 'nombre' => 2, 'ca_centimes' => 150000], ['jour' => '2026-09-01', 'nombre' => 1, 'ca_centimes' => 50000]]];
    $json = json_encode($corps, JSON_THROW_ON_ERROR);
    $cle = 'rs-' . Str::lower(Str::random(16));
    static $decalage = 0;
    $ts = (string) (time() + $decalage++);

    return test()->call('POST', RS_ROUTE, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_PARTNERS_TIMESTAMP' => $ts,
        'HTTP_X_PARTNERS_KID' => 'prod-2026-12', 'HTTP_IDEMPOTENCY_KEY' => $cle,
        'HTTP_X_PARTNERS_SIGNATURE' => hash_hmac('sha256', $ts . '.POST ' . RS_ROUTE . '.' . $cle . '.' . $json, hash('sha256', 'fixture-segments')),
    ], $json);
}

function rsConnecter(string $role): void
{
    $u = OriginesJeu::utilisateur(test()->axion->id, $role, 'rs.' . $role . '@example.invalid');
    OriginesJeu::rattacher($u, test()->espace, $role);
    test()->actingAs($u);
}

/** @param array<string, mixed> $criteres */
function rsCompte(array $criteres, ?array $periode = ['du' => '2026-01-01', 'au' => '2026-06-30']): int
{
    return (int) test()->postJson(RS_API . '/apercu', array_filter(['criteres' => $criteres, 'periode' => $periode]))->assertOk()->json('data.compte');
}

test('drapeau fermé : 503, rien n’est écrit', function () {
    config(['crm.partners.reseau_apporteur_indicateurs' => false]);
    rsRecevoir()->assertStatus(503);
    expect(DB::table('reseau_apporteurs_indicateurs')->count())->toBe(0);
});

test('réception : crée, remplace par plus récent, ignore plus ancien', function () {
    rsRecevoir()->assertOk()->assertJson(['resultat' => 'cree']);
    rsRecevoir(['cooptations' => 5, 'emis_le' => '2026-12-11T10:00:00Z'])->assertOk()->assertJson(['resultat' => 'mis_a_jour']);
    rsRecevoir(['cooptations' => 9, 'emis_le' => '2026-12-09T10:00:00Z'])->assertOk()->assertJson(['resultat' => 'ignore']);
    expect(DB::table('reseau_apporteurs_indicateurs')->count())->toBe(1)
        ->and(DB::table('reseau_apporteurs_indicateurs')->value('cooptations'))->toBe(5);
});

test('réception : clés fermées (G17), référence inconnue, valeurs invalides => 422', function (array $plus) {
    rsRecevoir($plus)->assertStatus(422);
    expect(DB::table('reseau_apporteurs_indicateurs')->count())->toBe(0);
})->with([
    [['iban' => 'fictif']], [['taux' => 10]], [['palier' => 1]], [['commissions' => []]],
    [['ventes' => [['jour' => '2026-03-15', 'nombre' => 1, 'ca_centimes' => 1, 'taux' => 5]]]],
    [['ventes' => [['jour' => '2026-02-31', 'nombre' => 1, 'ca_centimes' => 1]]]],
    [['ventes' => [['jour' => '2026-03-15', 'nombre' => 1, 'ca_centimes' => 1], ['jour' => '2026-03-15', 'nombre' => 1, 'ca_centimes' => 1]]]],
    [['reference_externe' => 'zz-ref-inconnue']], [['cooptations' => -1]],
    // Booléens : la règle `integer` les accepte, la conversion SQL échoue ensuite.
    [['cooptations' => true]],
    [['ventes' => [['jour' => '2026-03-15', 'nombre' => true, 'ca_centimes' => 1]]]],
    [['ventes' => [['jour' => '2026-03-15', 'nombre' => 1, 'ca_centimes' => true]]]],
    [['ventes' => [['jour' => '2026-03-15', 'nombre' => '1', 'ca_centimes' => 1]]]],
]);

test('le registre est exposé et aucun critère ne lit l’usage de l’espace (G16)', function () {
    rsConnecter('viewer');
    $noms = array_column($this->getJson(RS_API . '/criteres')->assertOk()->json('data'), 'nom');
    expect($noms)->toBe(array_keys(Criteres::REGISTRE));
    foreach (Criteres::REGISTRE as $nom => $c) {
        expect($c)->toHaveKeys(['type', 'source', 'sql'])
            ->and(Criteres::estInterdit($nom . ' ' . $c['source'] . ' ' . $c['sql']))->toBeFalse();
    }
});

test('critères combinables sur la période, population au contrat seulement', function () {
    rsRecevoir()->assertOk();
    rsRecevoir(['reference_externe' => 'zz-ref-bbbb-0002', 'departement' => '69', 'cooptations' => 0, 'ventes' => []])->assertOk();
    rsRecevoir(['reference_externe' => 'zz-ref-cccc-0003'])->assertOk(); // contrat terminé : jamais compté
    rsConnecter('admin');

    expect(rsCompte([], null))->toBe(2)
        ->and(rsCompte(['ca_periode' => ['min' => 1000, 'max' => 1500]]))->toBe(1)
        ->and(rsCompte(['ca_periode' => ['min' => 0, 'max' => 0]]))->toBe(1)
        ->and(rsCompte(['nombre_ventes' => ['min' => 3]], ['du' => '2026-01-01', 'au' => '2026-12-31']))->toBe(1)
        ->and(rsCompte(['actif' => true]))->toBe(1)
        ->and(rsCompte(['actif' => false]))->toBe(1)
        ->and(rsCompte(['cooptations' => ['min' => 1]], null))->toBe(1)
        ->and(rsCompte(['departement' => ['69']], null))->toBe(1)
        ->and(rsCompte(['departement' => ['69'], 'actif' => true]))->toBe(0)
        ->and(rsCompte(['contresignature' => ['du' => '2026-01-01', 'au' => '2026-01-31']], null))->toBe(2)
        ->and(rsCompte(['etat_contrat' => ['termine']], null))->toBe(0);
});

test('sans indicateurs reçus, un apporteur n’est jamais compté à 0 €', function () {
    rsConnecter('admin');
    expect(rsCompte(['ca_periode' => ['max' => 0]]))->toBe(0);
});

test('critère interdit ou inconnu, ou période manquante : 422', function (array $corps) {
    rsConnecter('admin');
    $this->postJson(RS_API . '/apercu', $corps)->assertStatus(422);
})->with([
    [['criteres' => ['derniere_connexion' => ['min' => 1]]]], [['criteres' => ['inconnu' => true]]],
    [['criteres' => ['ca_periode' => ['min' => 0]]]], [['criteres' => ['cooptations' => ['min' => 3, 'max' => 1]]]],
    // Borne vide : sans refus, le segment s'élargit à tout le monde sans le dire.
    [['criteres' => ['ca_periode' => ['min' => '']], 'periode' => ['du' => '2026-01-01', 'au' => '2026-06-30']]],
    [['criteres' => ['ca_periode' => ['min' => null, 'max' => null]], 'periode' => ['du' => '2026-01-01', 'au' => '2026-06-30']]],
    [['criteres' => ['contresignature' => ['du' => '']]]],
    [['criteres' => ['cooptations' => ['max' => null]]]],
]);

test('validation journalisée (G5), avertissement sous 10 (G11), aucun envoi (G15)', function () {
    Queue::fake();
    rsConnecter('owner');
    $corps = ['nom' => 'Lettre de mars', 'objet' => 'Nouvelles', 'texte' => 'Voici les nouvelles du réseau.', 'criteres' => ['etat_contrat' => ['actif']]];

    $this->postJson(RS_API . '/validations', $corps)->assertStatus(201)->assertJsonPath('data.avertissement', 'moins_de_10_destinataires');

    $ligne = WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->first());
    expect($ligne->texte)->toBe($corps['texte'])->and($ligne->valide_par)->not->toBeNull()->and($ligne->destinataires)->toBe(2)
        ->and($ligne->flux)->toBe('reseau')->and(DB::table('envoi_inscriptions')->count())->toBe(0);
    Queue::assertNothingPushed();
});

test('garde de contenu (G1, G2, G12, G17) : texte refusé, rien n’est journalisé', function (string $texte) {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => 'Nouvelles', 'texte' => $texte, 'criteres' => []])->assertStatus(422);
    expect(WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->count()))->toBe(0);
})->with([
    'Votre objectif : 500 €', 'Vous devez vendre', 'Il faut relancer', 'Un minimum de 2 ventes', 'Une prime vous attend', 'Votre taux évolue', 'Passez au palier 2',
    // Montant ou nombre présenté comme un but.
    'Visez 500 € ce mois-ci', 'Réalisez 500 € de ventes avant le 31 mars', 'Votre but : 3 ventes', 'Vendez trois formations en avril', 'Gagnez 100 € de plus',
    // Obligation, y compris découpée par des espaces, des retours à la ligne ou des balises.
    "Vous\u{00A0}devez vendre", 'Vous  devez vendre', "Vous\ndevez vendre", 'Vous <b>devez</b> vendre', 'Vous de<b>vez</b> vendre', 'Vous&nbsp;devez vendre',
    "Vous de\u{00AD}vez vendre", 'Devez-vous vendre ?', 'Vous êtes obligé de vendre', 'Votre ob<i>jec</i>tif', "Visez\u{202F}<strong>500</strong> €",
    // Tournures sans impératif, ou avec un accent saisi à part (Unicode décomposé).
    'Faites 500 € de ventes en mars', '500 € à réaliser ce mois-ci', '3 ventes sont attendues de vous', 'Vous êtes tenu de vendre',
    "Re\u{0301}alisez 500 €",
]);

test('garde de contenu : un fait passé ou une nouvelle reste accepté', function (string $texte) {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => 'Nouvelles', 'texte' => $texte, 'criteres' => []])->assertStatus(201);
})->with([
    'Le réseau a réalisé 500 € de ventes', 'Compte tenu de la saison, le réseau se retrouve en mars.', '<p>Bonjour,</p><p>Le réseau compte 3 nouveaux membres.</p>',
    // Faux refus relevés par le VERDICT de la relecture : « faire » ou « tenu de » sans montant ni vente attendue.
    'Nous allons faire une pause du 24 au 31 décembre.',
    'Vous pouvez nous faire part de vos remarques avant le 15 mars.',
    'N’hésitez pas à nous faire signe avant le 15 mars.',
    'La réunion est tenue de 14 h à 16 h.',
    'La permanence est tenue de 9h30 à 12h.',
]);

// Contre-épreuve : les mêmes tournures restent refusées dès qu'un montant ou des ventes suivent.
test('garde de contenu : « faire » et « tenu de » restent refusés devant un montant ou des ventes', function (string $texte) {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => 'Nouvelles', 'texte' => $texte, 'criteres' => []])->assertStatus(422);
})->with([
    'Faites 500 € de ventes en mars', 'Vous allez faire 3 ventes avant le 15 mars', 'Faisons trois nouvelles ventes', 'Vous ferez 5 000 euros en avril',
    'Faire 500 de chiffre d’affaires', 'Vous êtes tenu de 3 ventes', 'Vous êtes tenu de participer', 'La cotisation est tenue d’être payée',
]);

// Relecture du 23/12 : « faire » suivi d'un nombre est refusé par défaut ; « tenu de » n'excepte qu'une vraie plage horaire.
test('garde de contenu : phrase du verdict refusée', function (string $texte) {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => 'Nouvelles', 'texte' => $texte, 'criteres' => []])->assertStatus(422);
})->with([
    // Tableau du verdict, phrase par phrase.
    'Vous êtes tenu de 10 heures de présence par mois', 'Vous êtes tenus de 35 heures par semaine', 'Faites 1 000 EUR en avril',
    'Faites 10 signatures', 'Faites 3 parrainages', 'Vous ferez 500 en mars', 'Faites-en 10 ce mois-ci', 'Faites 500 ce mois-ci',
    // Passaient déjà avant : même famille.
    'Faites soixante euros', 'Faites une vente', 'Fais 500 ce mois-ci',
    // Une date, une heure ou une plage à côté ne couvre pas le nombre demandé.
    'Faites 500 avant le 15 mars', 'Avant le 15 mars, faites 500', 'Faites le 15 mars 500 €', 'Faites le 15 mars 2000 euros', 'Faites-en 2000 !',
    'Du 24 au 31 décembre, faites 10 rendez-vous', 'Faites 10 appels de 14 h à 16 h', 'Faire passer vos ventes du 10 au 20 %', 'Faites 3/4 de vos ventes',
    // Une durée n'est ni une heure ni une plage horaire.
    'Faites 10 heures de présence', 'Vous ferez de 10 h à 20 h par semaine', 'Vous ferez de 10 h à 20 h', 'Faites jusqu’à 10 heures par mois', 'Faites 35 h',
    'Vous êtes tenu de 10 h à 20 h de présence', 'Vous êtes tenu de 14 h à 16 h', 'L’apporteur est tenu de 10 h à 12 h par semaine',
    'L’apporteur est tenu de 10 h à 12 h 30 de présence', 'La présence est tenue de 10 à 20 heures', 'L’apporteur est tenu de 10 h', 'Il est tenu de 40 h à 50 h', 'Il est tenu de 14 h à 16 h',
]);

test('garde de contenu : date, heure ou plage horaire acceptée', function (string $texte) {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => 'Nouvelles', 'texte' => $texte, 'criteres' => []])->assertStatus(201);
})->with([
    'Nous allons faire une pause du 24 au 31.', 'Nous allons faire une pause du 24 décembre au 2 janvier 2027.', 'Nous allons faire une pause du 24 au 31 pour les fêtes.',
    'Venez faire connaissance le 1er mars 2027.', 'Faites-nous signe avant le 15.', 'Vous pouvez nous faire signe avant le 15/03/2027.', 'Faire une pause les 3 et 4 mars.', 'Nous allons faire une pause du lundi 24 au vendredi 28 décembre.',
    'Nous allons faire le point mardi 15 mars à 14 h 30.', 'Nous allons faire une réunion de 14 h à 16 h.', 'Nous allons faire une réunion entre 9h30 et 12h.', 'Venez faire connaissance à dix heures.',
    'La réunion est tenue de 14 h à midi.', 'Les réunions sont tenues de 9:30 à 12:00.', 'La réunion sera tenue de 14 heures à 16 heures, en ligne.',
]);

test('contrôle en direct : le passage refusé est rendu, rien n’est journalisé', function () {
    rsConnecter('admin');
    $this->postJson(RS_API . '/controle-contenu', ['texte' => 'Vous devez vendre'])->assertOk()->assertJsonPath('data.refus', 'devez');
    $this->postJson(RS_API . '/controle-contenu', ['texte' => 'Des nouvelles du réseau.'])->assertOk()->assertJsonPath('data.refus', null);
    $this->postJson(RS_API . '/controle-contenu', ['texte' => ''])->assertOk()->assertJsonPath('data.refus', null);
    expect(WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->count()))->toBe(0);
    rsConnecter('viewer');
    $this->postJson(RS_API . '/controle-contenu', ['texte' => 'x'])->assertStatus(403);
});

test('l’aperçu annonce le flux « reseau », choisi par le serveur', function () {
    rsConnecter('admin');
    $this->postJson(RS_API . '/apercu', ['criteres' => []])->assertOk()->assertJsonPath('data.flux', 'reseau');
});

test('le journal des validations refuse UPDATE même au rôle propriétaire (G5)', function () {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => 'Nouvelles', 'texte' => 'Bonjour.', 'criteres' => []])->assertStatus(201);

    WorkspaceContext::run($this->espace, function () {
        expect(fn () => DB::transaction(fn () => DB::table('reseau_campagnes_validations')->update(['texte' => 'réécrit', 'valide_par' => (string) Str::uuid()])))
            ->toThrow(QueryException::class, 'ajout seulement');
        expect(DB::table('reseau_campagnes_validations')->value('texte'))->toBe('Bonjour.');
    });
});

test('la validation est réservée à qui gère l’espace', function () {
    rsConnecter('viewer');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => 'Nouvelles', 'texte' => 'Bonjour.', 'criteres' => []])->assertStatus(403);
});

test('n9 : valider deux fois au double clic n’écrit qu’une validation, la même est rendue ; tout changement en écrit une autre', function () {
    rsConnecter('owner');
    $corps = ['nom' => 'Lettre de mars', 'objet' => 'Nouvelles', 'texte' => 'Voici les nouvelles du réseau.', 'criteres' => ['etat_contrat' => ['actif']]];
    $clic = fn (array $plus = []): string => (string) Banc::sousRls(fn () => $this->postJson(RS_API . '/validations', $plus + $corps))->assertStatus(201)->assertJsonPath('data.compte', $plus['compte'] ?? 2)->json('data.id');
    $n = fn (): int => WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->count());

    $premiere = $clic();
    expect($clic())->toBe($premiere)->and($n())->toBe(1);
    foreach ([['nom' => 'Lettre d’avril'], ['texte' => 'Un autre texte.'], ['criteres' => []]] as $i => $plus) {
        expect($clic($plus))->not->toBe($premiere)->and($n())->toBe($i + 2);
    }
    // Un apporteur de plus : ce n'est plus ce qui a été validé.
    rsApporteur('zz-ref-dddd-0004', 'actif');
    expect($clic(['compte' => 3]))->not->toBe($premiere)->and($n())->toBe(5);
    // Une autre personne valide pour elle-même.
    $autre = OriginesJeu::utilisateur($this->axion->id, 'owner', 'rs.autre@example.invalid');
    OriginesJeu::rattacher($autre, $this->espace, 'owner');
    $this->actingAs($autre);
    $clic(['compte' => 3]);
    expect($n())->toBe(6);
});

test('n9 : la même validation refaite plus tard est une nouvelle validation', function () {
    rsConnecter('owner');
    $corps = ['nom' => 'n', 'objet' => 'Nouvelles', 'texte' => 'Bonjour.', 'criteres' => []];
    WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->insert(['workspace_id' => $this->espace, 'nom' => 'n', 'objet' => 'Nouvelles', 'texte' => 'Bonjour.', 'valide_par' => auth()->id(),
        'criteres' => '{"criteres": {}, "periode": null}', 'destinataires' => 2, 'valide_le' => now()->subMinutes(2)]));
    $this->postJson(RS_API . '/validations', $corps)->assertStatus(201);
    expect(WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->count()))->toBe(2);
});

test('n9 : deux clics vraiment simultanés : le second attend le premier', function () {
    rsConnecter('owner');
    $verrou = 'reseau_campagnes_validations|' . $this->espace . '|' . auth()->id();
    $autre = DB::connection('pgsql_owner');
    $autre->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$verrou]);
    try {
        DB::statement("SET LOCAL lock_timeout = '200ms'");
        $r = DB::transaction(fn () => $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => 'Nouvelles', 'texte' => 'Bonjour.', 'criteres' => []]));
        expect($r->status())->toBe(500)->and($r->exception?->getMessage())->toContain('lock timeout');
    } finally {
        $autre->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$verrou]);
    }
});

test('n7 : un département qui n’existe pas est refusé et nommé ; la casse et le zéro oublié sont compris', function () {
    rsRecevoir()->assertOk();
    rsRecevoir(['reference_externe' => 'zz-ref-bbbb-0002', 'departement' => '2A'])->assertOk();
    rsConnecter('operator');

    $r = $this->postJson(RS_API . '/apercu', ['criteres' => ['departement' => ['38', '99Z', '20']]])->assertStatus(422);
    expect($r->json('message'))->toBe('Départements inconnus : 99Z, 20. Exemples : 38, 2A, 971.');
    expect(rsCompte(['departement' => ['2a']], null))->toBe(1)->and(rsCompte(['departement' => ['38']], null))->toBe(1);
    foreach (['1', '01', '69', '975', '976'] as $existe) {
        expect(rsCompte(['departement' => [$existe]], null))->toBe(0);
    }
});

// R1-H : l'objet de l'e-mail est saisi, gardé comme le texte, et enregistré avec la validation.
test('objet_absent_422 : sans objet, ou objet vide, trop long ou sur deux lignes, rien n’est journalisé', function (array $objet) {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', $objet + ['nom' => 'n', 'texte' => 'Bonjour.', 'criteres' => []])
        ->assertStatus(422)->assertJsonValidationErrors(['objet']);
    expect(WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->count()))->toBe(0);
})->with([
    'absent' => [[]], 'vide' => [['objet' => '']], 'espaces' => [['objet' => '   ']],
    'trop long' => [['objet' => str_repeat('a', 301)]], 'deux lignes' => [['objet' => "Nouvelles\r\nBcc: x"]],
]);

test('objet_avec_objectif_chiffre_422 : l’objet passe la même garde de contenu que le texte', function (string $objet) {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => $objet, 'texte' => 'Bonjour.', 'criteres' => []])
        ->assertStatus(422)->assertJsonValidationErrors(['objet']);
    expect(WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->count()))->toBe(0);
})->with(['Votre objectif : 500 €', 'Visez 3 ventes en mars', 'Une prime vous attend']);

test('objet avec un caractère de contrôle : 422 en français, rien n’est journalisé', function (string $objet) {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => $objet, 'texte' => 'Bonjour.', 'criteres' => []])
        ->assertStatus(422)->assertJsonPath('errors.objet.0', 'L’objet tient sur une seule ligne, sans tabulation ni autre caractère de contrôle.');
    expect(WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->count()))->toBe(0);
})->with([
    'tabulation' => ["Des\tnouvelles"], 'retour à la ligne' => ["Des\nnouvelles"], 'nul' => ["Des\0nouvelles"],
    'échappement' => ["Des\x1Bnouvelles"], 'effacement' => ["Des\x7Fnouvelles"], 'ligne suivante (C1)' => ["Des\u{85}nouvelles"],
]);

test('l’objet est aussi gardé tel quel : ce qui est entre chevrons reste lu', function (string $objet) {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => $objet, 'texte' => 'Bonjour.', 'criteres' => []])
        ->assertStatus(422)->assertJsonValidationErrors(['objet']);
    expect(WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->count()))->toBe(0);
})->with(['Nouvelles <objectif : 500 €>', '<Une prime vous attend>', 'Mars <visez 3 ventes>']);

test('séparateurs de ligne ou de paragraphe dans l’objet : 422 en français, rien n’est journalisé', function (string $objet) {
    rsConnecter('owner');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => $objet, 'texte' => 'Bonjour.', 'criteres' => []])
        ->assertStatus(422)->assertJsonPath('errors.objet.0', 'L’objet tient sur une seule ligne, sans tabulation ni autre caractère de contrôle.');
    expect(WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->count()))->toBe(0);
})->with(['U+2028' => ["Des\u{2028}nouvelles"], 'U+2029' => ["Des\u{2029}nouvelles"]]);

test('pendant la saisie, l’objet suit la règle de la validation : texte brut et une seule ligne', function (string $objet, bool $uneLigne) {
    rsConnecter('owner');
    $reponse = $this->postJson(RS_API . '/controle-contenu', ['champ' => 'objet', 'texte' => $objet])->assertOk();
    expect($reponse->json('data.refus'))->toBeString();
    expect($reponse->json('data.motif'))->toBe($uneLigne ? null : 'L’objet tient sur une seule ligne, sans tabulation ni autre caractère de contrôle.');
    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => $objet, 'texte' => 'Bonjour.', 'criteres' => []])
        ->assertStatus(422)->assertJsonValidationErrors(['objet']);
})->with([
    'chevrons' => ['Nouvelles <objectif : 500 €>', true],
    'chevrons seuls' => ['<Une prime vous attend>', true],
    'hors chevrons' => ['Votre objectif en mars', true],
    'balise au milieu d’un mot' => ['Vous de<b>vez</b> venir', true],
    'tabulation' => ["Des\tnouvelles", false],
    'U+2028' => ["Des\u{2028}nouvelles", false],
    'U+2029' => ["Des\u{2029}nouvelles", false],
]);

test('pendant la saisie : un objet permis passe, et le texte de la lettre garde sa lecture', function () {
    rsConnecter('owner');
    $this->postJson(RS_API . '/controle-contenu', ['champ' => 'objet', 'texte' => 'Des nouvelles de mars'])->assertOk()->assertJsonPath('data.refus', null);
    // Sans `champ` : la lettre, où une balise n'est pas du texte et où les retours à la ligne sont permis.
    $this->postJson(RS_API . '/controle-contenu', ['texte' => "<p title=\"prime\">Bonjour.</p>\nÀ bientôt."])->assertOk()->assertJsonPath('data.refus', null);
    $this->postJson(RS_API . '/controle-contenu', ['champ' => 'autre', 'texte' => 'x'])->assertStatus(422);
});

test('contrat : la description du 503 de la validation est entière, sans clé parasite', function () {
    // La ligne du 503 seule : un autre passage du fichier n'est pas lisible par ce lecteur (défaut antérieur).
    preg_match("/^ *'503': .*Rien.*$/m", (string) file_get_contents(base_path('openapi/crm/reseau-segments.yaml')), $ligne);
    expect(Yaml::parse(trim($ligne[0] ?? '')))
        ->toBe(['503' => ['description' => 'Espace du réseau absent, ou mise à jour de la base pas encore passée. Rien n\'est écrit.']]);
});

test('la validation enregistrée porte son objet ; le changer en écrit une autre', function () {
    rsConnecter('owner');
    $corps = ['nom' => 'n', 'objet' => 'Des nouvelles de mars', 'texte' => 'Bonjour.', 'criteres' => []];
    $id = fn (array $plus = []) => $this->postJson(RS_API . '/validations', $plus + $corps)->assertStatus(201)->json('data.id');

    $premiere = $id();
    expect(WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->value('objet')))->toBe($corps['objet'])
        ->and($id())->toBe($premiere)
        ->and($id(['objet' => 'Des nouvelles d’avril']))->not->toBe($premiere);
});

test('colonne_absente_refus_propre : migration pas encore passée, 503 et rien n’est journalisé', function () {
    rsConnecter('owner');
    DB::statement('ALTER TABLE reseau_campagnes_validations DROP COLUMN objet');

    $this->postJson(RS_API . '/validations', ['nom' => 'n', 'objet' => 'Nouvelles', 'texte' => 'Bonjour.', 'criteres' => []])
        ->assertStatus(503)->assertJsonPath('message', 'Mise à jour de la base en attente : rien n’est validé.');
    expect(WorkspaceContext::run($this->espace, fn () => DB::table('reseau_campagnes_validations')->count()))->toBe(0);
});
