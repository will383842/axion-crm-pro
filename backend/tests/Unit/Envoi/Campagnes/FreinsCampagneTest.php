<?php

use App\Envoi\Campagnes\FreinsCampagne;

/* Décision pure du frein par campagne. L'« écart » est le nombre de personnes (rangs) que couvre la plus courte série atteignant le seuil ; nul = jamais atteint. */

function fcuMesure(array $plus = []): array
{
    return $plus + ['personnes_premier' => 0, 'personnes_recues' => 0, 'ecart_rebonds' => null, 'ecart_oppositions' => null, 'ecart_plaintes' => null];
}

test('3_rebonds_des_la_3e_personne_pause : aucun minimum de personnes', function () {
    expect(FreinsCampagne::decider(fcuMesure(['personnes_premier' => 3, 'personnes_recues' => 3, 'ecart_rebonds' => 3])))->toBe('frein:rebonds_durs:3/3');
});

test('fenêtres : la série doit tenir dans 100, 200 et 500 personnes', function (string $cle, int $fenetre, string $motif) {
    $m = fcuMesure(['personnes_premier' => 900, 'personnes_recues' => 900]);
    expect(FreinsCampagne::decider([$cle => $fenetre] + $m))->toBe($motif)
        ->and(FreinsCampagne::decider([$cle => $fenetre + 1] + $m))->toBeNull();
})->with([
    ['ecart_rebonds', 100, 'frein:rebonds_durs:3/100'],
    ['ecart_oppositions', 200, 'frein:oppositions:4/200'],
    ['ecart_plaintes', 500, 'frein:plaintes:2/500'],
]);

test('priorité : plaintes, puis rebonds, puis oppositions ; une seule raison', function () {
    $m = fcuMesure(['personnes_premier' => 50, 'personnes_recues' => 50, 'ecart_rebonds' => 10, 'ecart_oppositions' => 10]);
    expect(FreinsCampagne::decider($m))->toBe('frein:rebonds_durs:3/50')
        ->and(FreinsCampagne::decider(['ecart_plaintes' => 10] + $m))->toBe('frein:plaintes:2/50');
});

test('le motif se lit en français ; un motif humain ne rend rien', function () {
    expect(FreinsCampagne::lire('frein:rebonds_durs:3/62'))->toBe(['code' => 'rebonds_durs', 'message' => 'Mise en pause par le frein : 3 adresses mortes sur 62 personnes. Vérifiez la liste avant de reprendre.'])
        ->and(FreinsCampagne::lire('frein:oppositions:4/200')['message'])->toContain('4 oppositions sur 200 personnes')
        ->and(FreinsCampagne::lire('frein:plaintes:2/80')['message'])->toContain('2 plaintes sur 80 personnes')
        ->and(FreinsCampagne::lire('pause'))->toBeNull();
});
