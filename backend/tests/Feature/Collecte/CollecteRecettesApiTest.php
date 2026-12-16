<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-44 — recette courante, versions et import d'une recette par l'écran. Données inventées (exemple.test), aucun appel réseau.
 * Aussi : recherche et pagination côté serveur de la liste des sites (plus de limite muette).
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
});

/** @return array{0: string, 1: Workspace} */
function crEspace(): array
{
    $e = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'cr-' . Str::random(8), 'name' => 'Cr']);

    return [(string) $e->id, $e];
}

function crCompte(string $espace, string $role): User
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);

    return $u;
}

function crSite(string $espace, ?string $domaine = null, ?string $nom = null): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => $espace, 'domaine' => $domaine ?? 's-' . Str::lower(Str::random(8)) . '.exemple.test', 'nom' => $nom]);

    return $id;
}

/** @param array<string,mixed> $def */
function crRecette(string $espace, string $site, int $version, array $def = ['format' => 'recette.v2'], string $etat = 'brouillon', string $origine = 'developpeur'): void
{
    DB::table('collecte_recettes')->insert([
        'id' => (string) Str::uuid(), 'workspace_id' => $espace, 'site_id' => $site, 'version' => $version,
        'definition' => json_encode($def), 'empreinte' => hash('sha256', json_encode($def) . $version), 'moteur' => 'http',
        'etat' => $etat, 'origine' => $origine, 'auteur' => 'test',
    ]);
}

test('R1 sans session : 401 ; chaque route de recette porte une permission et le filtre d\'espace', function () {
    $s = (string) Str::uuid();
    $this->getJson("/api/v1/collecte/sites/{$s}/recette")->assertStatus(401);
    $this->getJson("/api/v1/collecte/sites/{$s}/recettes")->assertStatus(401);
    $this->postJson("/api/v1/collecte/sites/{$s}/recettes", [])->assertStatus(401);
    $vues = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (preg_match('#^api/v1/collecte/sites/\{site\}/recettes?$#', $route->uri())) {
            $vues++;
            expect(collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'permission:')), $route->uri())->toBeTrue();
            expect($route->gatherMiddleware())->toContain('workspace');
        }
    }
    expect($vues)->toBe(3);
});

test('R2 recette courante : la plus haute version non retirée ; null sans recette ; viewer lit', function () {
    [$e] = crEspace();
    $v = crCompte($e, 'viewer');
    $s = crSite($e);

    $this->actingAs($v)->getJson("/api/v1/collecte/sites/{$s}/recette")->assertOk()->assertExactJson(['data' => null]);

    crRecette($e, $s, 1);
    crRecette($e, $s, 2, ['format' => 'recette.v2', 'site' => 'x'], 'validee', 'claude');
    crRecette($e, $s, 3, ['format' => 'recette.v2'], 'retiree');
    $this->actingAs($v)->getJson("/api/v1/collecte/sites/{$s}/recette")->assertOk()
        ->assertJsonPath('data.version', 2)->assertJsonPath('data.origine', 'claude')->assertJsonPath('data.etat', 'validee')
        ->assertJsonPath('data.moteur', 'http')->assertJsonPath('data.definition.site', 'x');
});

test('R3 versions : plus récente d\'abord, sans la définition, sans l\'empreinte', function () {
    [$e] = crEspace();
    $v = crCompte($e, 'viewer');
    $s = crSite($e);
    crRecette($e, $s, 1);
    crRecette($e, $s, 2);

    $r = $this->actingAs($v)->getJson("/api/v1/collecte/sites/{$s}/recettes")->assertOk();
    expect(array_column($r->json('data'), 'version'))->toBe([2, 1]);
    expect(array_keys($r->json('data.0')))->toEqualCanonicalizing(['version', 'etat', 'moteur', 'origine', 'auteur', 'cree_le', 'cout_claude_micro']);
});

/** @return array<string,mixed> recette.v2 valide pour le domaine donné (fictif). */
function crDefinitionValide(string $domaine): array
{
    return [
        'format' => 'recette.v2', 'site' => $domaine, 'moteur' => 'http',
        'decouverte' => ['mode' => 'sitemap', 'depart' => "https://{$domaine}/sitemap.xml"],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1']], 'email' => [['css' => '.contact']]]],
        'controle' => ['champs_attendus' => ['nom', 'email'], 'seuil_casse_pct' => 50],
    ];
}

test('R4 import par le propriétaire : version suivante, origine ecran, auteur, parente et audit', function () {
    [$e] = crEspace();
    $p = crCompte($e, 'owner');
    $s = crSite($e, 'exemple.test');
    crRecette($e, $s, 1);

    $def = crDefinitionValide('exemple.test');
    $this->actingAs($p)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['definition' => $def])
        ->assertCreated()->assertJsonPath('data.version', 2)->assertJsonPath('data.origine', 'ecran')->assertJsonPath('data.etat', 'brouillon');
    $ligne = DB::table('collecte_recettes')->where('site_id', $s)->where('version', 2)->first();
    expect($ligne->auteur)->toBe((string) $p->id)->and($ligne->version_parente)->toBe(1)->and($ligne->empreinte)->toMatch('/^[0-9a-f]{64}$/');
    expect(DB::table('audit_logs')->where('workspace_id', $e)->where('event_type', 'COLLECTE_RECETTE_IMPORT')->count())->toBe(1);

    $this->actingAs($p)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['definition' => $def])->assertCreated()->assertJsonPath('data.version', 3);
});

test('R5 import refusé : viewer et opérateur 403 ; définition invalide 422 ; site archivé 409 ; rien écrit', function () {
    [$e] = crEspace();
    $v = crCompte($e, 'viewer');
    $o = crCompte($e, 'operator');
    $a = crCompte($e, 'admin');
    $s = crSite($e);
    $def = ['format' => 'recette.v2', 'moteur' => 'http'];

    $this->actingAs($v)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['definition' => $def])->assertForbidden();
    $this->actingAs($o)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['definition' => $def])->assertForbidden();
    foreach ([['definition' => 'texte'], ['definition' => [1, 2]], ['definition' => ['format' => 'autre']], ['definition' => ['format' => 'recette.v2', 'moteur' => 'x']], []] as $corps) {
        $this->actingAs($a)->postJson("/api/v1/collecte/sites/{$s}/recettes", $corps)->assertStatus(422);
    }
    expect(DB::table('collecte_recettes')->count())->toBe(0);

    DB::table('collecte_sites')->where('id', $s)->update(['statut' => 'archive']);
    $this->actingAs($a)->postJson("/api/v1/collecte/sites/{$s}/recettes", ['definition' => $def])->assertStatus(409);
    expect(DB::table('collecte_recettes')->count())->toBe(0);
});

test('R6 cloisonnement : le site d\'un autre espace est introuvable (404) sur les trois routes', function () {
    [$e1] = crEspace();
    [$e2] = crEspace();
    $p = crCompte($e1, 'owner');
    $autre = crSite($e2);
    crRecette($e2, $autre, 1);

    $this->actingAs($p)->getJson("/api/v1/collecte/sites/{$autre}/recette")->assertNotFound();
    $this->actingAs($p)->getJson("/api/v1/collecte/sites/{$autre}/recettes")->assertNotFound();
    $this->actingAs($p)->postJson("/api/v1/collecte/sites/{$autre}/recettes", ['definition' => ['format' => 'recette.v2']])->assertNotFound();
    expect(DB::table('collecte_recettes')->where('site_id', $autre)->count())->toBe(1);
});

test('R7 liste des sites : recherche côté serveur (domaine ou nom), total, pages ; pas de limite muette', function () {
    [$e] = crEspace();
    $v = crCompte($e, 'viewer');
    foreach (range(1, 7) as $i) {
        crSite($e, sprintf('site%02d.exemple.test', $i), $i === 5 ? 'Annuaire Spécial' : null);
    }
    crSite($e, 'rare.exemple.test');

    $r = $this->actingAs($v)->getJson('/api/v1/collecte/sites?limite=3&page=1')->assertOk();
    expect($r->json('total'))->toBe(8)->and(count($r->json('data')))->toBe(3)->and($r->json('limite'))->toBe(3);
    $r = $this->actingAs($v)->getJson('/api/v1/collecte/sites?limite=3&page=3')->assertOk();
    expect(count($r->json('data')))->toBe(2);

    $r = $this->actingAs($v)->getJson('/api/v1/collecte/sites?q=rare')->assertOk();
    expect($r->json('total'))->toBe(1)->and($r->json('data.0.domaine'))->toBe('rare.exemple.test');
    $r = $this->actingAs($v)->getJson('/api/v1/collecte/sites?q=' . rawurlencode('annuaire'))->assertOk();
    expect($r->json('total'))->toBe(1);
    // Les jokers du LIKE sont du texte : « % » ne ramène pas tout.
    $r = $this->actingAs($v)->getJson('/api/v1/collecte/sites?q=' . rawurlencode('%'))->assertOk();
    expect($r->json('total'))->toBe(0);
});

test(
    'R8 import validé par ValidateurRecette : domaine du site, clic, définition ; 422 avec erreurs {chemin: message} ; rien écrit',
    function () {
        [$e] = crEspace();
        $a = crCompte($e, 'admin');
        $s = crSite($e, 'exemple.test');
        $url = "/api/v1/collecte/sites/{$s}/recettes";

        // Domaine de la recette différent du site enregistré.
        $r = $this->actingAs($a)->postJson($url, ['definition' => crDefinitionValide('autre.exemple.test')])->assertStatus(422);
        expect($r->json('erreurs'))->toBeArray()->toHaveKey('site');
        expect($r->json('erreurs.site'))->toBeString();

        // URL de découverte hors du domaine du site.
        $hors = crDefinitionValide('exemple.test');
        $hors['decouverte']['depart'] = 'https://ailleurs.example.net/sitemap.xml';
        // La clé « decouverte.depart » contient un point : on la lit dans le tableau (assertJsonPath la prendrait pour un chemin imbriqué).
        $rh = $this->actingAs($a)->postJson($url, ['definition' => $hors])->assertStatus(422);
        expect($rh->json('erreurs'))->toHaveKey('decouverte.depart');
        expect($rh->json('erreurs')['decouverte.depart'])->toBeString();

        // Étape de clic alors que le site ne l'autorise pas.
        $clic = crDefinitionValide('exemple.test');
        $clic['moteur'] = 'navigateur';
        $clic['decouverte'] = ['mode' => 'listes', 'depart' => 'https://exemple.test/liste', 'etapes_liste' => [['action' => 'cliquer', 'selecteur' => '.plus']]];
        $r = $this->actingAs($a)->postJson($url, ['definition' => $clic])->assertStatus(422);
        expect(array_keys($r->json('erreurs')))->toContain('decouverte.etapes_liste.0');
        expect(DB::table('collecte_recettes')->count())->toBe(0);

        // Le même clic passe quand le site l'autorise ; une définition valide est enregistrée.
        DB::table('collecte_sites')->where('id', $s)->update(['clic_autorise' => true]);
        $this->actingAs($a)->postJson($url, ['definition' => $clic])->assertCreated();
        expect(DB::table('collecte_recettes')->count())->toBe(1);

        // Plus de plafond de 200 000 octets propre au contrôleur : le validateur borne la taille (32 Ko).
        $gros = crDefinitionValide('exemple.test');
        $gros['fiche']['champs']['nom'] = array_fill(0, 3000, ['css' => 'h1']);
        $r = $this->actingAs($a)->postJson($url, ['definition' => $gros])->assertStatus(422);
        expect($r->json('erreurs'))->toHaveKey('definition');
    },
);
