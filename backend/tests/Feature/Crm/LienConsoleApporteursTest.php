<?php

/**
 * V3-09 — lien « Voir l'historique des apporteurs » de la fiche entreprise vers la console du site.
 * Le serveur construit l'adresse, le propriétaire seul la reçoit. Données et adresses fictives (dépôt PUBLIC).
 */

use App\Crm\Entreprises\LienConsoleApporteurs;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const LCA_BASE = 'https://console.example.invalid';
const LCA_SIREN = '123456782';

function lcaEntreprise(string $espace, ?string $siren = LCA_SIREN): int
{
    return (int) DB::table('companies')->insertGetId([
        'workspace_id' => $espace, 'siren' => $siren, 'denomination' => 'Entreprise fictive',
        // Sans SIREN, la base exige un identifiant étranger (`companies_identity_anchor_check`).
        'foreign_id' => $siren === null ? 'FICTIF-1' : null,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Connecte un compte du rôle donné et rend l'identifiant d'une entreprise fictive de son espace. */
function lcaConnecter(string $role = 'owner', ?string $siren = LCA_SIREN): int
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $espace = OriginesJeu::espace('axion-ia');
    test()->actingAs(OriginesJeu::utilisateur($espace->id, $role, "lca.{$role}@example.invalid"));

    return lcaEntreprise($espace->id, $siren);
}

beforeEach(function () {
    config(['crm.console_v2' => true, 'crm.console_site_url' => LCA_BASE]);
    Http::preventStrayRequests();
});

test('V3-09 propriétaire, variable posée : l’adresse complète, avec le SIREN seul, sans appel réseau', function () {
    Http::fake();
    $id = lcaConnecter();

    $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertOk()
        ->assertExactJson(['data' => [], 'lien_console' => LCA_BASE . '/apporteurs/entreprises?siren=' . LCA_SIREN]);
    Http::assertNothingSent();
});

test('V3-09 le lien ne dépend pas de l’espace du réseau : il reste rendu s’il est absent', function () {
    $id = lcaConnecter();
    DB::table('workspaces')->where('slug', 'reseau-apporteurs')->update(['deleted_at' => now()]);

    $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertOk()
        ->assertJsonPath('lien_console', LCA_BASE . '/apporteurs/entreprises?siren=' . LCA_SIREN);
});

test('V3-09 variable vide : pas de lien, aucune erreur', function (?string $base) {
    $id = lcaConnecter();
    config(['crm.console_site_url' => $base]);

    $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertOk()->assertExactJson(['data' => []]);
})->with(['vide' => [''], 'absente' => [null]]);

test('V3-09 la variable est vide par défaut', function () {
    expect((string) file_get_contents(config_path('crm.php')))->toContain("env('CONSOLE_SITE_URL', '')");
    expect((string) file_get_contents(base_path('../.env.example')))->toMatch('/^CONSOLE_SITE_URL=$/m');
});

test('V3-09 SIREN absent ou à la clé fausse : pas de lien, aucune erreur', function (?string $siren) {
    $id = lcaConnecter('owner', $siren);

    $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertOk()->assertExactJson(['data' => []]);
})->with(['absent' => [null], 'clé de Luhn fausse' => ['123456789']]);

test('V3-09 rôle non autorisé : 403, et l’adresse ne sort nulle part, fiche comprise', function (string $role) {
    $id = lcaConnecter($role);

    $refus = $this->getJson("/api/v1/companies/{$id}/historique-apporteurs")->assertStatus(403);
    $fiche = $this->getJson("/api/v1/companies/{$id}")->assertOk();
    foreach ([$refus, $fiche] as $r) {
        expect($r->getContent())->not->toContain('console.example.invalid')->not->toContain('lien_console');
    }
})->with(['admin', 'operator', 'viewer']);

test('V3-09 entreprise d’un autre espace : 404 sans adresse', function () {
    lcaConnecter();
    $ailleurs = lcaEntreprise(OriginesJeu::espace('espace-voisin')->id);

    $r = $this->getJson("/api/v1/companies/{$ailleurs}/historique-apporteurs")->assertStatus(404);
    expect($r->getContent())->not->toContain('console.example.invalid');
});

test('V3-09 adresse de base : https obligatoire, chemin gardé, barre finale tolérée', function (?string $base, ?string $attendu) {
    config(['crm.console_site_url' => $base]);

    expect(LienConsoleApporteurs::pour(LCA_SIREN))->toBe($attendu);
})->with([
    'barre finale' => [LCA_BASE . '/', LCA_BASE . '/apporteurs/entreprises?siren=' . LCA_SIREN],
    'chemin de base' => [LCA_BASE . '/fr/admin/', LCA_BASE . '/fr/admin/apporteurs/entreprises?siren=' . LCA_SIREN],
    'port' => [LCA_BASE . ':8443', LCA_BASE . ':8443/apporteurs/entreprises?siren=' . LCA_SIREN],
    'espaces autour' => [' ' . LCA_BASE . ' ', LCA_BASE . '/apporteurs/entreprises?siren=' . LCA_SIREN],
    'http' => ['http://console.example.invalid', null],
    'javascript' => ['javascript:alert(1)', null],
    'sans schéma' => ['console.example.invalid', null],
    'sans hôte' => ['https://', null],
    'identifiants' => ['https://compte:secret@console.example.invalid', null],
    'paramètre' => [LCA_BASE . '/?a=1', null],
    'fragment' => [LCA_BASE . '/#a', null],
    'espace au milieu' => ['https://console.example.invalid/a b', null],
    'vide' => ['', null],
    'absente' => [null, null],
]);

test('V3-09 SIREN : exactement 9 chiffres et une clé juste, rien n’est corrigé', function (?string $siren) {
    expect(LienConsoleApporteurs::pour($siren))->toBeNull();
})->with([
    'absent' => [null], 'vide' => [''], 'court' => ['12345678'], 'SIRET' => ['12345678200010'], 'lettre' => ['12345678A'],
    'espaces' => ['123 456 782'], 'saut de ligne' => ["123456782\n"], 'zéros' => ['000000000'], 'clé fausse' => ['123456789'],
    'injection' => ['123456782&a=1'],
]);
