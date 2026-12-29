<?php

use App\Envoi\Creation\ErreurCreation;
use App\Envoi\FeuVert\CatalogueManuels;
use App\Http\Controllers\Api\EnvoiInfrastructureEcrituresController;
use App\Http\Controllers\Api\EnvoiSanteController;
use Tests\TestCase;

uses(TestCase::class)->group('envoi');

/** Codes de travail (fiches, scénarios, normes, réglages serveur) qui n'ont rien à faire dans un texte lu à l'écran. */
const LSC_CODE_INTERNE = '/\bK\d{1,2}\b|\bS\d{2}\b|RFC ?\d|ENVOI_|palier \d|\bV0\b/iu';

test('les libellés du feu vert ne montrent aucun code interne', function () {
    $libelles = array_column(CatalogueManuels::POINTS, 'libelle');

    expect($libelles)->not->toBeEmpty()
        ->and(array_values(preg_grep(LSC_CODE_INTERNE, $libelles)))->toBe([]);
});

test('les refus « envois fermés » ne montrent aucun code interne', function () {
    $infra = new ReflectionMethod(EnvoiInfrastructureEcrituresController::class, 'ferme');
    $messages = [
        ErreurCreation::envoiFerme()->getMessage(),
        (string) app(EnvoiSanteController::class)->test()->getData(true)['message'],
        (string) $infra->invoke(app(EnvoiInfrastructureEcrituresController::class))->getData(true)['message'],
    ];

    expect(array_values(preg_grep(LSC_CODE_INTERNE, $messages)))->toBe([]);
});
