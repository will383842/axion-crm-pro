<?php

/**
 * `produits:envoi` — le chemin du workflow manuel `envoi-produit.yml`. L'espace n'est jamais saisi ; la sortie ne porte que
 * l'état du produit et « éteint » ou « refusé ».
 */

use App\Socle\Produits\ProduitsEspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AuteurRegistre;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

function peEspace(): string
{
    $ws = AuteurRegistre::espace('zz-entreprises');
    config(['crm.ingest.business_workspace' => DB::table('workspaces')->where('id', $ws)->value('slug'), 'envoi.reel_actif' => false, 'envoi.releve_actif' => false]);

    return $ws;
}

/** @return array{0: int, 1: list<string>} code de sortie et lignes affichées */
function produitEnvoiLancer(string $action): array
{
    $code = Artisan::call('produits:envoi', ['action' => $action]);

    return [$code, array_values(array_filter(array_map('trim', explode("\n", Artisan::output()))))];
}

const PE_ETEINTS = ['envoi réel : éteint', 'relève des réponses : éteint'];

test('etat, activer puis suspendre : seules les trois lignes attendues', function () {
    $ws = peEspace();

    expect(produitEnvoiLancer('etat'))->toBe([0, ['produit envoi : absent', ...PE_ETEINTS]])
        ->and(produitEnvoiLancer('activer'))->toBe([0, ['produit envoi : actif', ...PE_ETEINTS]])
        ->and(ProduitsEspace::etat($ws, 'envoi'))->toBe('actif')
        ->and(produitEnvoiLancer('suspendre'))->toBe([0, ['produit envoi : suspendu', ...PE_ETEINTS]]);
});

test('activer est refusé, sans rien changer, si un réglage est allumé, absent ou illisible', function (string $cle, mixed $valeur, string $ligne) {
    $ws = peEspace();
    config([$cle => $valeur]);
    [$code, $lignes] = produitEnvoiLancer('activer');

    expect($code)->toBe(1)->and($lignes)->toContain($ligne, 'produit envoi : absent')
        ->and(ProduitsEspace::etat($ws, 'envoi'))->toBe('absent');
})->with([
    'envoi allumé' => ['envoi.reel_actif', true, 'envoi réel : refusé'],
    'envoi absent' => ['envoi.reel_actif', null, 'envoi réel : refusé'],
    'envoi illisible' => ['envoi.reel_actif', 'non', 'envoi réel : refusé'],
    'relève allumée' => ['envoi.releve_actif', true, 'relève des réponses : refusé'],
    'relève absente' => ['envoi.releve_actif', null, 'relève des réponses : refusé'],
]);

test('suspendre reste possible envoi allumé, mais sort en échec', function () {
    $ws = peEspace();
    produitEnvoiLancer('activer');
    config(['envoi.reel_actif' => true]);

    expect(produitEnvoiLancer('suspendre'))->toBe([1, ['produit envoi : suspendu', 'envoi réel : refusé', 'relève des réponses : éteint']])
        ->and(ProduitsEspace::etat($ws, 'envoi'))->toBe('suspendu');
});

test('sans exactement un espace des entreprises, ou action inconnue : « refusé », rien d\'autre', function () {
    $ws = peEspace();
    expect(produitEnvoiLancer('resilier'))->toBe([1, ['refusé']]);

    $slug = config('crm.ingest.business_workspace');
    config(['crm.ingest.business_workspace' => 'zz-aucun']);
    expect(produitEnvoiLancer('activer'))->toBe([1, ['refusé']]);

    config(['crm.ingest.business_workspace' => $slug]);
    DB::table('workspaces')->where('id', $ws)->update(['deleted_at' => now()]);
    expect(produitEnvoiLancer('activer'))->toBe([1, ['refusé']]);
});

test('suspendre un produit jamais activé : refusé', function () {
    peEspace();

    expect(produitEnvoiLancer('suspendre'))->toBe([1, ['produit envoi : absent', ...PE_ETEINTS, 'refusé']]);
});
