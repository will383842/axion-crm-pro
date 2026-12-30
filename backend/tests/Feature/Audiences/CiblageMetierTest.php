<?php

/**
 * Le métier au plus juste : code d'activité, nom de l'entreprise, tranche
 * d'effectif, mots usuels, et la recherche d'une commune pour l'écran.
 *
 * Données FICTIVES ; communes du fichier d'essai.
 */

use App\Crm\Campagnes\ReglageDestinataires;
use App\Crm\Referentiels\Communes;
use App\Crm\Referentiels\Metiers;
use App\Models\Company;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audiences\AudienceBuilderService;
use App\Services\Audiences\CritereAudienceInvalide;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @param  array<mixed>  $criteria */
function ciblageMetierMembres(string $workspaceId, array $criteria): array
{
    $noms = app(AudienceBuilderService::class)->buildPublicQuery($workspaceId, $criteria)->pluck('denomination')->all();
    sort($noms);

    return $noms;
}

beforeEach(function () {
    $this->ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-metier', 'name' => 'WS métier', 'settings' => []])->id;
    // nom => [naf, naf_rev2, nomenclature, effectif]
    foreach ([
        'Cabinet d’Avocats Durand' => ['69.10Z', '69.10Z', 'naf_rev2', '02'],
        'Étude Notariale Martin' => ['69.10Z', '69.10Z', 'naf_rev2', '11'],
        'Maçonnerie Petit' => ['43.99C', '43.99C', 'naf_rev2', '01'],
        'Ancienne Peinture' => ['45.4J', '43.34Z', 'naf_rev1', '12'],
        'Restaurant ancien code' => ['55.3A', null, 'naf_rev1', null],
        'Plomberie non classée' => ['43.22A', null, null, 'NN'],
        'SCI de la Gare' => [null, null, null, null],
    ] as $nom => [$naf, $rev2, $nomenclature, $effectif]) {
        $fiche = Company::create([
            'workspace_id' => $this->ws, 'siren' => (string) random_int(100000000, 999999999),
            'denomination' => $nom, 'naf' => $naf, 'effectif_range' => $effectif, 'signals' => [], 'metadata' => [],
        ]);
        $fiche->forceFill(['naf_rev2' => $rev2, 'naf_nomenclature' => $nomenclature])->save();
    }
});

test('naf_rev2 : code exact ou début de code, avec ou sans point', function () {
    $filtre = fn (string $op, array $v, string $bloc = 'all'): array => ciblageMetierMembres($this->ws, [$bloc => [['field' => 'naf_rev2', 'op' => $op, 'value' => $v]]]);

    expect($filtre('in', ['43']))->toBe(['Ancienne Peinture', 'Maçonnerie Petit', 'Plomberie non classée'])
        ->and($filtre('in', ['4399c']))->toBe(['Maçonnerie Petit'])
        ->and($filtre('in', ['43.3', '69.10Z']))->toBe(['Ancienne Peinture', 'Cabinet d’Avocats Durand', 'Étude Notariale Martin']);
    // Un code d'une ancienne nomenclature jamais converti n'est pas pris pour un code actuel.
    expect($filtre('in', ['55']))->toBe([])
        ->and($filtre('in', ['45']))->toBe([]);
    expect($filtre('not_in', ['43']))->toHaveCount(4)
        ->and($filtre('in', ['43'], 'not'))->toBe($filtre('not_in', ['43']));
});

test('nom_contient : mots cherchés dans le nom normalisé, SAUF compris', function () {
    $sauf = ciblageMetierMembres($this->ws, [
        'all' => [['field' => 'naf_rev2', 'op' => 'in', 'value' => ['6910Z']]],
        'not' => [['field' => 'nom_contient', 'op' => 'contains_any', 'value' => ['NOTAIRE', 'notariale']]],
    ]);
    expect($sauf)->toBe(['Cabinet d’Avocats Durand']);
    expect(ciblageMetierMembres($this->ws, ['all' => [['field' => 'nom_contient', 'op' => 'contains_any', 'value' => ['macon']]]]))
        ->toBe(['Maçonnerie Petit']);
    // Les caractères spéciaux de recherche sont du texte ordinaire.
    expect(ciblageMetierMembres($this->ws, ['all' => [['field' => 'nom_contient', 'op' => 'contains_any', 'value' => ['%%%']]]]))->toBe([]);
});

test('effectif_range : tranches de l’INSEE', function () {
    $filtre = fn (string $op, array $v): array => ciblageMetierMembres($this->ws, ['all' => [['field' => 'effectif_range', 'op' => $op, 'value' => $v]]]);

    expect($filtre('in', ['01', '02']))->toBe(['Cabinet d’Avocats Durand', 'Maçonnerie Petit'])
        ->and($filtre('not_in', ['01', '02', '11', '12']))->toBe(['Plomberie non classée', 'Restaurant ancien code', 'SCI de la Gare']);
});

test('un critère de métier mal formé est refusé, jamais ignoré', function (string $champ, string $op, mixed $valeur) {
    expect(fn () => AudienceBuilderService::validerCriteres(['not' => [['field' => $champ, 'op' => $op, 'value' => $valeur]]]))
        ->toThrow(CritereAudienceInvalide::class);
})->with([
    'naf vide' => ['naf_rev2', 'in', []],
    'naf en lettres' => ['naf_rev2', 'in', ['boulanger']],
    'naf d’un chiffre' => ['naf_rev2', 'in', ['4']],
    'naf nombre' => ['naf_rev2', 'in', [43]],
    'naf eq' => ['naf_rev2', 'eq', '43'],
    'nom trop court' => ['nom_contient', 'contains_any', ['ab']],
    'nom réduit à un article' => ['nom_contient', 'contains_any', ['de la ']],
    'nom vide' => ['nom_contient', 'contains_any', []],
    'nom en texte' => ['nom_contient', 'contains_any', 'avocat'],
    'nom in' => ['nom_contient', 'in', ['avocat']],
    'tranche inconnue' => ['effectif_range', 'in', ['99']],
    'tranche nombre' => ['effectif_range', 'in', [11]],
    'tranche eq' => ['effectif_range', 'eq', '11'],
]);

test('les métiers ont des mots usuels, tous rattachés à un métier connu', function () {
    $mots = Metiers::motsUsuels();

    expect($mots['boulangeries-patisseries'])->toContain('boulanger')
        ->and($mots['plombiers-chauffagistes'])->toContain('chauffagiste')
        ->and($mots['restaurants'])->toContain('resto')
        ->and($mots['professions-juridiques'])->toContain('avocat');
    foreach (array_keys($mots) as $cle) {
        expect(Metiers::existe($cle))->toBeTrue();
    }
});

test('la recherche de commune : par nom, par code postal, et le compte du rayon', function () {
    Artisan::call('crm:communes:charger', ['--fichier' => base_path('tests/fixtures/communes-essai.json')]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $user = User::create([
        'id' => (string) Str::uuid(), 'email' => 'viewer-' . Str::random(6) . '@example.invalid', 'name' => 'ZZ viewer',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($this->ws);
    $user->assignRole('viewer');
    $this->actingAs($user);

    $this->getJson('/api/v1/audiences/communes?q=essai a di')->assertOk()->assertJsonPath('data.0.code', '99002');
    $this->getJson('/api/v1/audiences/communes?q=9921')->assertOk()->assertJsonPath('data.0.code', '99002')
        ->assertJsonPath('data.0.codes_postaux.1', '99210');
    $this->getJson('/api/v1/audiences/communes?code=99001')->assertOk()->assertJsonPath('data.0.code', '99001');
    $this->getJson('/api/v1/audiences/communes?code=99001&km=15')->assertOk()->assertJsonPath('autres', 1);
    $this->getJson('/api/v1/audiences/communes?q=a')->assertStatus(422);
    $this->getJson('/api/v1/audiences/communes?code=99001&km=500')->assertStatus(422);
});

test('la recherche de commune, vrai fichier : la grande ville d’abord, les noms qui commencent avant les autres', function () {
    Artisan::call('crm:communes:charger');
    $noms = fn (string $q): array => array_column(Communes::chercher($q), 'nom');

    foreach ([
        'gren' => 'Grenoble', 'GRENO' => 'Grenoble', 'lyo' => 'Lyon', 'pari' => 'Paris', 'nan' => 'Nantes', 'tou' => 'Toulouse', 'bor' => 'Bordeaux',
        'st etienne' => 'Saint-Étienne', 'saint-é' => 'Saint-Étienne', 'aix en' => 'Aix-en-Provence', 'le h' => 'Le Havre', '38000' => 'Grenoble', '69003' => 'Lyon', '13008' => 'Marseille',
    ] as $saisie => $attendu) {
        expect($noms((string) $saisie)[0] ?? null)->toBe($attendu, "« {$saisie} »");
    }
    // Un mot au milieu du nom se trouve aussi, mais après les noms qui commencent par lui.
    expect($noms('heres'))->toContain('Saint-Martin-d\'Hères');
    $etienne = $noms('etienne');
    expect($etienne[0])->toBe('Saint-Étienne');
    $havre = $noms('havre');
    expect($havre[0])->toBe('Le Havre');
    $rochelle = $noms('mans');
    $commence = array_map(fn (string $n): bool => str_starts_with(strtolower($n), 'mans'), $rochelle);
    expect($commence)->toBe(array_merge(array_filter($commence), array_values(array_filter($commence, fn (bool $c): bool => ! $c))))
        ->and($rochelle)->toContain('Le Mans')->and(count($noms('sa')))->toBe(20);
    // Une saisie réduite à des signes ne rend rien ; les signes de recherche ne sont pas interprétés.
    expect($noms('%%'))->toBe([])->and($noms('__'))->toBe([]);
});

test('la recherche de commune est réservée aux comptes qui voient les entreprises', function () {
    $this->getJson('/api/v1/audiences/communes?q=essai')->assertUnauthorized();

    $this->seed(PermissionsAndRolesSeeder::class);
    $sansDroit = User::create([
        'id' => (string) Str::uuid(), 'email' => 'sans-droit-' . Str::random(6) . '@example.invalid', 'name' => 'ZZ sans droit',
        'password_hash' => Hash::make('PasswordTest12345!'), 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now(),
    ]);
    $this->actingAs($sansDroit)->getJson('/api/v1/audiences/communes?q=essai')->assertForbidden();
    expect(DB::table('communes')->count())->toBe(0);
});

test('une fonction choisie trouve ses intitulés usuels, et seulement eux', function (string $choix, array $oui, array $non) {
    $reglage = new ReglageDestinataires(ReglageDestinataires::NOMINATIVES, [$choix]);
    foreach ($oui as $role) {
        expect($reglage->retientFonction($role))->toBeTrue("« {$choix} » doit trouver « {$role} »");
    }
    foreach ($non as $role) {
        expect($reglage->retientFonction($role))->toBeFalse("« {$choix} » ne doit pas trouver « {$role} »");
    }
})->with([
    'ressources humaines' => ['Ressources humaines',
        ['Directrice des ressources humaines', 'DRH', 'D.R.H.', 'RRH', 'Responsable RH', 'Chargée R.H.', 'Directeur RH/Paie', 'Ressources  Humaines'],
        ['Directeur commercial', 'Responsable Rhône-Alpes', 'Directeur RHD', 'Commerciale', 'Acheteur', 'Directeur des ressources']],
    'achats' => ['Achats',
        ['Responsable des achats', 'Directrice Achats', 'Acheteur', 'Acheteuse', 'Acheteurs', 'Responsable achat', 'ACHETEUR-LOGISTIQUE'],
        ['Directeur commercial', 'DRH', 'Rachat d’entreprises', 'Commercial']],
    'commercial' => ['Commercial',
        ['Commercial', 'Commerciale', 'Commerciaux terrain', 'Business developer', 'Business Developper', 'Responsable des ventes', 'Directrice des ventes',
            'Directeur commercial', 'Technico-commerciale', 'Attaché commercial'],
        ['Administration des ventes', 'Directeur général', 'Acheteuse', 'DRH', 'Développeur', 'Responsable après-vente']],
    'directeur général ne prend pas un commercial' => ['Directeur général', ['Directeur général', 'Directeur général adjoint'], ['Directeur commercial', 'DRH']],
    'un mot libre reste cherché tel quel' => ['Trésorier', ['Trésorière adjointe', 'tresorier'], ['Acheteur', 'DRH']],
]);
