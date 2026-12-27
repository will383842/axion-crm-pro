<?php

/**
 * LENTEURS DE LA LISTE DES CONTACTS ET DES STATISTIQUES MÉDIAS (1,3 M de contacts).
 *
 * La page profonde lisait et triait des lignes entières avant d'en sauter des milliers. La liste choisit désormais
 * les identifiants de la page (servis par un index couvrant), puis lit ces seules lignes. Ces essais tiennent la
 * forme des requêtes et, surtout, que les lignes rendues sont les MÊMES. Aucun ne dépend d'une durée. Données inventées.
 */

use App\Models\Company;
use App\Models\Contact;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    [$this->espace, $this->autre] = array_map(fn (string $slug): string => Workspace::create([
        'id' => (string) Str::uuid(), 'slug' => $slug, 'name' => $slug, 'settings' => [],
    ])->id, ['ws-lenteurs', 'ws-lenteurs-autre']);
    $this->actingAs(accorderLectureEspace(User::create([
        'id' => (string) Str::uuid(), 'email' => 'lenteurs@example.test', 'name' => 'U',
        'password_hash' => Hash::make('PasswordTest12345!'),
        'current_workspace_id' => $this->espace,
        'first_login_completed_at' => now(),
    ])));
});

function lenteursFiche(string $espace, ?string $fermeeLe = null): int
{
    $fiche = Company::create([
        'workspace_id' => $espace, 'siren' => (string) random_int(100000000, 999999999),
        'denomination' => 'Société inventée', 'signals' => [], 'metadata' => [],
    ]);
    if ($fermeeLe !== null) {
        DB::table('companies')->where('id', $fiche->id)->update(['insee_ferme_le' => $fermeeLe]);
    }

    return $fiche->id;
}

function lenteursPersonne(string $espace, int $fiche, string $nom, string $prenom): int
{
    return Contact::create([
        'workspace_id' => $espace, 'company_id' => $fiche, 'last_name' => $nom, 'first_name' => $prenom,
        'sources' => [], 'metadata' => [],
    ])->id;
}

/** @return array{ouverts: list<int>, fermes: list<int>, noms: list<int>} identifiants, du plus récent au plus ancien */
function lenteursJeu(string $espace, string $autre): array
{
    $ouverte = lenteursFiche($espace);
    $fermee = lenteursFiche($espace, '2026-01-01');
    $ailleurs = lenteursFiche($autre);
    $jeu = ['ouverts' => [], 'fermes' => [], 'noms' => []];
    for ($i = 0; $i < 12; $i++) {
        $ferme = $i % 4 === 3;
        $martin = $i % 3 === 0;
        $id = lenteursPersonne($espace, $ferme ? $fermee : $ouverte, $martin ? 'Martinet' : 'Durand', 'P' . $i);
        $jeu[$ferme ? 'fermes' : 'ouverts'][] = $id;
        if ($martin && ! $ferme) {
            $jeu['noms'][] = $id;
        }
        lenteursPersonne($autre, $ailleurs, 'Martinet', 'Ailleurs' . $i);
    }

    return array_map(static fn (array $ids): array => array_reverse($ids), $jeu);
}

test('plusieurs pages : mêmes lignes, même ordre, sans les fiches fermées ni l’autre espace', function () {
    $jeu = lenteursJeu($this->espace, $this->autre);

    foreach (array_chunk($jeu['ouverts'], 4) as $i => $attendus) {
        $r = $this->getJson('/api/v1/contacts?per_page=4&page=' . ($i + 1))->assertOk();
        expect(array_column($r->json('data'), 'id'))->toBe($attendus)
            ->and($r->json('meta.total'))->toBe(9)
            ->and($r->json('meta.last_page'))->toBe(3)
            ->and($r->json('data.0.company.denomination'))->toBe('Société inventée');
    }
    expect($this->getJson('/api/v1/contacts?per_page=4&page=4')->json('data'))->toBe([]);
});

test('filtre par nom et vues des fermées : mêmes lignes et même ordre', function () {
    $jeu = lenteursJeu($this->espace, $this->autre);

    $r = $this->getJson('/api/v1/contacts?per_page=100&filter[last_name]=martin')->assertOk();
    expect(array_column($r->json('data'), 'id'))->toBe($jeu['noms'])
        ->and($r->json('meta.total'))->toBe(count($jeu['noms']));

    $seules = $this->getJson('/api/v1/contacts?per_page=100&fermees=seules')->assertOk();
    expect(array_column($seules->json('data'), 'id'))->toBe($jeu['fermes']);
    expect($this->getJson('/api/v1/contacts?per_page=100&fermees=inclure')->json('meta.total'))->toBe(12);
});

test('un tri demandé est respecté d’une page à l’autre', function () {
    $fiche = lenteursFiche($this->espace);
    foreach (['Cc', 'Aa', 'Dd', 'Bb'] as $i => $nom) {
        lenteursPersonne($this->espace, $fiche, $nom, 'T' . $i);
    }
    $noms = [];
    foreach ([1, 2] as $page) {
        $noms = [...$noms, ...array_column($this->getJson('/api/v1/contacts?per_page=2&sort=-last_name&page=' . $page)->json('data'), 'last_name')];
    }

    expect($noms)->toBe(['Dd', 'Cc', 'Bb', 'Aa']);
});

test('la page saute des identifiants, pas des lignes entières', function () {
    lenteursJeu($this->espace, $this->autre);
    DB::enableQueryLog();
    $this->getJson('/api/v1/contacts?per_page=4&page=2')->assertOk();

    $sautent = array_values(array_filter(
        array_column(DB::getQueryLog(), 'query'),
        static fn (string $sql): bool => str_contains($sql, 'from "contacts"') && str_contains($sql, 'offset'),
    ));
    DB::disableQueryLog();

    expect($sautent)->toHaveCount(1)
        ->and($sautent[0])->toStartWith('select "contacts"."id" from "contacts"');
});

test('les deux index des lenteurs existent et sont valides', function () {
    $lire = static fn (string $nom): string => (string) DB::scalar(
        'SELECT pg_get_indexdef(i.indexrelid) FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ? AND i.indisvalid',
        [$nom],
    );

    expect($lire('idx_contacts_ws_id_desc_couvrant'))->toContain('(workspace_id, id DESC) INCLUDE (company_id, last_name)')
        ->and($lire('idx_companies_ws_site_media_verifie'))->toContain('(workspace_id, id)')->toContain('site_media');
});

test('statistiques médias : le décompte des sites vérifiés ne relit pas la fiche de chaque média', function () {
    $verifiee = lenteursFiche($this->espace);
    DB::table('companies')->where('id', $verifiee)->update(['metadata' => json_encode(['site_media' => ['statut' => 'verifie']])]);
    $ailleurs = lenteursFiche($this->autre);
    DB::table('companies')->where('id', $ailleurs)->update(['metadata' => json_encode(['site_media' => ['statut' => 'verifie']])]);
    // Le dernier média, de l'espace courant, pointe une fiche d'un AUTRE espace : elle ne compte pas.
    foreach ([[$this->espace, $verifiee], [$this->espace, $verifiee], [$this->espace, lenteursFiche($this->espace)], [$this->espace, null], [$this->autre, $ailleurs], [$this->espace, $ailleurs]] as $i => [$espace, $fiche]) {
        DB::table('media')->insert([
            'workspace_id' => $espace, 'company_id' => $fiche, 'name' => 'Média inventé ' . $i, 'media_type' => 'radio',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    DB::enableQueryLog();
    $s = $this->getJson('/api/v1/media/stats')->assertOk();
    $requetes = implode("\n", array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();

    expect($s->json('total'))->toBe(5)
        ->and($s->json('avec_site_fiable'))->toBe(2)
        ->and($requetes)->not->toContain('FILTER (WHERE EXISTS');
});
