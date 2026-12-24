<?php

/**
 * Un espace désigné par son NOM (réseau d'apporteurs, vivier) n'est lu que par un membre de CET espace qui y a le droit `companies.view`, ou
 * par le propriétaire de l'espace principal (`crm.ingest.business_workspace`).
 * Sinon : exactement la réponse rendue quand l'espace n'existe pas. Références et adresses inventées.
 */

use App\Crm\Taxonomy;
use App\Models\User;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const LEN_UUID = '00000000-0000-4000-8000-0000000000b1';
const LEN_CLE = 'ab00000000000000000000000000000000000000000000000000000000000001';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config(['crm.console_v2' => true]);
    $this->axion = OriginesJeu::espace('axion-ia')->id;
    $this->reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    $this->vivier = (string) DB::table('workspaces')->where('slug', Taxonomy::VIVIER_WORKSPACE_SLUG)->value('id');
    $this->apporteur = DB::table('reseau_apporteurs')->insertGetId(['workspace_id' => $this->reseau, 'reference_externe' => 'site:apporteur:' . LEN_UUID, 'type' => 'societe', 'statut' => 'actif', 'contrat_signe_le' => '2026-01-10'], 'id');
    $this->autre = OriginesJeu::espace('zz-autre')->id;
    $this->entreprise = array_map(fn (string $ws): int => DB::table('companies')->insertGetId(['workspace_id' => $ws, 'siren' => '123456782', 'denomination' => 'ZZ FICTIVE', 'discovery_source' => 'test', 'created_at' => now(), 'updated_at' => now()]), ['axion' => $this->axion, 'autre' => $this->autre]);
    DB::table('reseau_apporteur_historique')->insert(['workspace_id' => $this->reseau, 'siren' => '123456782', 'apporteur_ref' => 'site:apporteur:' . LEN_UUID, 'etat' => 'declaree', 'survenu_le' => '2026-12-01T09:00:00Z', 'event_id' => 'zz-len-0001']);
    DB::table('candidates')->insert(['workspace_id' => $this->vivier, 'last_name' => 'ZZ CANDIDAT', 'email' => 'zz.candidat@example.invalid', 'person_key' => LEN_CLE, 'relation_type' => 'candidat_video', 'lifecycle_stage' => 'nouveau', 'created_at' => now(), 'updated_at' => now()]);
});

/** Sauf mention, un compte propriétaire d'un AUTRE espace, son espace courant : ce qu'il lit ailleurs ne lui vient que de son rattachement. */
function lenCompte(string $cas): User
{
    $courant = in_array($cas, ['propriétaire principal', 'membre principal non propriétaire'], true) ? test()->axion : test()->autre;
    $u = OriginesJeu::utilisateur($courant, $cas === 'membre principal non propriétaire' ? 'admin' : 'owner', Str::slug($cas) . '@example.invalid');
    foreach ([test()->reseau, test()->vivier] as $espace) {
        match ($cas) {
            'membre avec droit' => OriginesJeu::rattacher($u, $espace, 'viewer'),
            'membre sans droit' => OriginesJeu::rattacher($u, $espace, null),
            'rattachement révoqué' => OriginesJeu::rattacher($u, $espace, 'viewer', revoque: true),
            'droit sans rattachement' => OriginesJeu::rattacher($u, $espace, 'viewer', membre: false),
            default => null, // non-membre
        };
    }
    match ($cas) {
        'propriétaire principal révoqué' => OriginesJeu::rattacher($u, test()->axion, 'owner', revoque: true),
        'propriétaire principal sans rôle actif' => OriginesJeu::rattacher($u, test()->axion, null),
        'propriétaire principal, autre espace courant' => OriginesJeu::rattacher($u, test()->axion, 'owner'),
        default => null,
    };
    setPermissionsTeamId($courant);

    return $u->fresh();
}

/** @return array<string, array{int, mixed}> chaque lecture : statut, corps */
function lenLire(User $u): array
{
    test()->actingAs($u);
    $lire = static fn ($r): array => [$r->status(), $r->json()];

    return [
        'liste' => $lire(test()->getJson('/api/v1/crm/reseau-apporteurs')),
        'fiche' => $lire(test()->getJson('/api/v1/crm/reseau-apporteurs/' . test()->apporteur)),
        'lien' => $lire(test()->getJson('/api/v1/crm/reseau/lien/' . LEN_UUID)),
        'historique' => [($h = test()->getJson('/api/v1/companies/' . test()->entreprise[$u->current_workspace_id === test()->axion ? 'axion' : 'autre'] . '/historique-apporteurs'))->status(), $h->json('data')],
        'recherche' => [200, test()->getJson('/api/v1/search?q=' . LEN_UUID)->assertOk()->json('apporteurs')],
        'segments' => [($s = test()->postJson('/api/v1/crm/reseau-segments/apercu', []))->status(), $s->json('message')],
        'candidats' => array_slice($lire(test()->getJson('/api/v1/crm/candidates')), 0, 1),
        'parcours' => [200, test()->getJson('/api/v1/crm/persons/' . LEN_CLE . '/timeline')->assertOk()->json('subjects')],
        'menu' => [200, test()->getJson('/api/v1/config/features')->assertOk()->json('universes.vivier')],
        'menu apporteurs' => [200, test()->getJson('/api/v1/config/features')->assertOk()->json('universes.apporteurs')],
    ];
}

test('membre avec le droit, ou propriétaire de l’espace principal : tout se lit', function (string $cas) {
    $r = lenLire($u = lenCompte($cas));

    expect($r['liste'][0])->toBe(200)->and($r['liste'][1]['meta']['total'])->toBe(1)->and($r['liste'][1]['meta'])->not->toHaveKey('lisible')
        ->and($r['fiche'][1]['data']['id'] ?? null)->toBe($this->apporteur)
        ->and($r['lien'])->toBe([200, ['data' => ['id' => $this->apporteur]]])
        ->and($r['historique'][1])->toHaveCount(1)
        ->and($r['recherche'][1])->toHaveCount(1)
        ->and($r['segments'][0])->toBe(200)->and($r['candidats'])->toBe([200])
        ->and($r['parcours'][1])->toHaveCount(1)->and($r['menu'][1])->toBeTrue()
        ->and($r['menu apporteurs'][1])->toBeTrue();
    // Le droit lu ailleurs ne change pas celui de l'espace courant.
    expect(getPermissionsTeamId())->toBe($u->current_workspace_id);
})->with(['membre avec droit', 'propriétaire principal', 'propriétaire principal, autre espace courant']);

test('console fermée : le droit de lire les apporteurs n’est annoncé à personne', function () {
    config(['crm.console_v2' => false]);
    $this->actingAs(lenCompte('propriétaire principal'))->getJson('/api/v1/config/features')->assertOk()->assertJsonPath('universes.apporteurs', false);
});

test('espace principal absent ou non désigné : son propriétaire ne lit plus par ce titre', function (string $cas) {
    $u = lenCompte('propriétaire principal, autre espace courant');
    $cas === 'absent' ? DB::table('workspaces')->where('id', $this->axion)->update(['deleted_at' => now()]) : config(['crm.ingest.business_workspace' => $cas === 'vide' ? '' : 'zz-inconnu']);

    expect(lenLire($u)['liste'][1]['meta']['total'])->toBe(0)->and(lenLire($u)['candidats'])->toBe([403]);
})->with(['absent', 'vide', 'inconnu']);

test('sinon : la même réponse que si l’espace n’existait pas', function (string $cas) {
    $u = lenCompte($cas);
    $refus = lenLire($u);
    DB::table('workspaces')->where('id', $this->reseau)->update(['deleted_at' => now()]);
    $absent = lenLire($u);

    expect(array_slice($refus, 0, 6))->toBe(array_slice($absent, 0, 6))
        ->and($refus['liste'])->toBe([200, ['data' => [], 'meta' => ['total' => 0, 'lisible' => false]]])
        ->and($refus['fiche'])->toBe([404, ['erreur' => 'introuvable']])
        ->and($refus['lien'])->toBe([404, ['erreur' => 'introuvable']])
        ->and($refus['historique'])->toBe($cas === 'membre principal non propriétaire' ? [403, null] : [200, []])
        ->and($refus['recherche'])->toBe([200, []])
        ->and($refus['segments'])->toBe([503, 'Espace du réseau absent.'])
        // Le vivier garde sa réponse : un refus franc, et rien de lui dans le parcours ni au menu.
        ->and($refus['candidats'])->toBe([403])
        ->and($refus['parcours'])->toBe([200, []])->and($refus['menu'])->toBe([200, false])
        ->and($refus['menu apporteurs'])->toBe([200, false]);
})->with([
    'membre sans droit', 'propriétaire d’un autre espace', 'rattachement révoqué', 'droit sans rattachement',
    'membre principal non propriétaire', 'propriétaire principal révoqué', 'propriétaire principal sans rôle actif',
]);

test('le titre de propriétaire principal ouvre la lecture, pas l’écriture : l’action de masse sur les candidats reste aux membres', function (string $cas, int $attendu) {
    $u = lenCompte('propriétaire principal');
    if ($cas === 'membre') {
        OriginesJeu::rattacher($u, $this->vivier, 'admin');
    }
    $this->actingAs($u);
    $id = DB::table('candidates')->where('person_key', LEN_CLE)->value('id');

    $this->getJson('/api/v1/crm/candidates')->assertOk();
    $this->postJson('/api/v1/crm/bulk', ['entity' => 'candidate', 'ids' => [$id], 'action' => 'set_lifecycle', 'params' => ['stage' => 'nouveau']])->assertStatus($attendu);
})->with([['non membre', 403], ['membre', 200]]);
