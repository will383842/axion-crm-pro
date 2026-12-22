<?php

use App\Envoi\Campagnes\Destinataire;
use App\Envoi\Campagnes\LotDestinataires;
use App\Envoi\Campagnes\PopulationsDemandees;
use App\Support\ListeSuppression;

/*
 * V2-36b — compteurs après le retrait inter-flux. Sans base : adresses fictives (*.example.test), empreintes seules.
 */
function cptDest(int $id, string $email, bool $repli = false): Destinataire
{
    return new Destinataire('entreprises', $id, $id, null, ListeSuppression::empreinte($email), $repli);
}

test('V2-36b retrait d un repli générique : sous-compte décrémenté, invariant tenu, cause distincte', function () {
    $lot = new LotDestinataires(
        [cptDest(1, 'a@cpt.example.test'), cptDest(2, 'repli@cpt.example.test', true), cptDest(3, 'b@cpt.example.test', true)],
        ['membres' => 3, 'retenus' => 3, 'doublon' => 0, 'retenus_repli_generique' => 2],
        null,
    );

    $net = PopulationsDemandees::sansDoublonInterFlux($lot, [ListeSuppression::empreinte('Repli@cpt.example.test')]);
    $c = $net->compteurs;

    expect($c['retenus'])->toBe(2)
        ->and($c['retenus_repli_generique'])->toBe(1)
        ->and($c['retenus_repli_generique'])->toBeLessThanOrEqual($c['retenus'])
        ->and($c['doublon'])->toBe(1)
        ->and($c['doublon_inter_flux'])->toBe(1)
        ->and($c['membres'])->toBe($c['retenus'] + $c['doublon']);
});

test('V2-36b sans sous-compte repli dans le lot, la clé n est pas inventée', function () {
    $lot = new LotDestinataires([cptDest(1, 'a@cpt.example.test')], ['membres' => 1, 'retenus' => 1, 'doublon' => 0], null);

    $net = PopulationsDemandees::sansDoublonInterFlux($lot, [ListeSuppression::empreinte('a@cpt.example.test')]);

    expect($net->compteurs)->not->toHaveKey('retenus_repli_generique')
        ->and($net->compteurs['retenus'])->toBe(0)->and($net->compteurs['doublon_inter_flux'])->toBe(1);
});
