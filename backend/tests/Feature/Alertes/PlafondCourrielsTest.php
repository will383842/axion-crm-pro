<?php

/** Une rafale d'alertes de titres différents ne donne pas une rafale de courriels : plafond par heure, la cloche garde tout. */

use App\Socle\Alertes\Alerte;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AlertesE5;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    AlertesE5::allumer(F::espace('zz-plafond'));
    config(['mail.default' => 'array']);
});

it('au-delà du plafond, plus de courriel mais la cloche sonne encore ; l’heure suivante, ça repart', function () {
    $alerte = app(Alerte::class);
    foreach (range(1, Alerte::PLAFOND_COURRIELS_HEURE + 5) as $i) {
        expect($alerte->envoyer("Alerte {$i}", 'corps'))->toBeTrue();
    }
    expect(AlertesE5::courriels())->toBe(Alerte::PLAFOND_COURRIELS_HEURE)->and(AlertesE5::cloche())->toHaveCount(Alerte::PLAFOND_COURRIELS_HEURE + 5);

    // Qui attend le courriel n'est pas acquitté ; l'alerte de test n'est jamais retenue.
    expect($alerte->envoyerJusquAuCourriel('Retenue', 'corps', 'crm', 'critique', null, [], null))->toBeFalse()
        ->and($alerte->envoyer('Essai', 'corps', test: true))->toBeTrue()
        ->and(AlertesE5::courriels())->toBe(Alerte::PLAFOND_COURRIELS_HEURE + 1);

    $this->travel(61)->minutes();
    expect($alerte->envoyerJusquAuCourriel('Retenue', 'corps', 'crm', 'critique', null, [], null))->toBeTrue()
        ->and(AlertesE5::courriels())->toBe(Alerte::PLAFOND_COURRIELS_HEURE + 2);
});

it('un courriel qui échoue ne consomme pas le plafond', function () {
    config(['mail.default' => 'log']);
    $alerte = app(Alerte::class);
    foreach (range(1, Alerte::PLAFOND_COURRIELS_HEURE + 5) as $i) {
        $alerte->envoyer("Perdue {$i}", 'corps');
    }
    config(['mail.default' => 'array']);

    expect($alerte->envoyerJusquAuCourriel('Enfin', 'corps', 'crm', 'critique', null, [], null))->toBeTrue();
});
