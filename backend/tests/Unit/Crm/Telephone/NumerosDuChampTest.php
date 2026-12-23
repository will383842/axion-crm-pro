<?php

use App\Crm\Telephone\NumerosDuChamp;

/** V4-15 — ce qu'un champ libre porte vraiment : tous ses numéros, sans en inventer. Numéros fictifs. */
it('lit tous les numéros du champ, et eux seuls', function (string $champ, array $attendus) {
    $lus = NumerosDuChamp::lire($champ);
    sort($lus);
    sort($attendus);
    expect($lus)->toBe($attendus);
})->with([
    ['01 99 00 00 70', ['+33199000070']],
    ['01 99 00 00 70 / 00 71', ['+33199000070', '+33199000071']],
    ['01 99 00 30 30 / 30 31', ['+33199003030', '+33199003031']],
    ['01 99 00 00 70 / 71', ['+33199000070', '+33199000071']],
    ['01 99 00 00 70 / 1 99 00 00 71', ['+33199000070', '+33199000071']],
    ['01 99 00 00 70 / 99 00 00 71', ['+33199000070', '+33199000071']],
    ['01 99 00 00 70 - 71 - 72', ['+33199000070', '+33199000071', '+33199000072']],
    ['+376 800 070 / 800 071', ['+376800070', '+376800071', '+376800070800']], // une barre peut aussi séparer les groupes d'un seul numéro
    ['01 99 00 00 70 poste 12', ['+33199000070']],
    ['01 99 00 00 70 (75)', ['+33199000070']],
    ['01 99 00 00 70 12', ['+33199000070']],
    ['199000070', ['+33199000070', '+199000070']], // l'indicatif étranger reste possible
    ['6 12 34 56 78', ['+33612345678', '+612345678']],
    ['+6 12 34 56 78', ['+33612345678', '+612345678']],
    ['06 12 34 56 78 / 6 12 34 56 79', ['+33612345678', '+33612345679']],
    ['32 2 000 00 70', ['+3220000070']],
    ['+32 2 000 00 71 / 00 70', ['+3220000070', '+3220000071']],
    ['33 1 99 00 00 70', ['+33199000070']],
    ['0331990000', ['+33331990000']], // un numéro du Nord-Est, pas un indicatif
    ['3949', []], ['', []], ['voir le standard', []], ['+33 1 99 00 00 7', []],
]);

it('garde séparés les numéros d’un champ double, et tel quel un numéro seul ou illisible', function (string $champ, array $attendus) {
    expect(NumerosDuChamp::separes($champ))->toBe($attendus);
})->with([
    ['01 99 00 00 70', ['01 99 00 00 70']], ['3949', ['3949']], ['01 99 00 00 72 - 70', ['+33199000072', '+33199000070']],
]);

it('connaît l’écriture sans le 0 de tête', fn () => expect(NumerosDuChamp::chiffres('+33199000070'))->toContain('199000070')
    ->and(NumerosDuChamp::chiffres('+262692000070'))->toContain('692000070'));
