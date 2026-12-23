<?php

use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Telephone\NormaliseurTelephone as N;

beforeEach(function () {
    config()->set('crm.provenance_tiers.cle_empreinte_telephone', str_repeat('k', 32));
});

it('normalise toutes les écritures d\'un mobile vers la forme nationale', function (string $brut) {
    expect(N::normaliser($brut))->toBe('0612345678');
})->with([
    '0612345678', '06 12 34 56 78', '06.12.34.56.78', '06-12-34-56-78', ' 06 12 34 56 78 ',
    '+33612345678', '+33 6 12 34 56 78', '+33 (0)6 12 34 56 78', '+33 (0) 6.12.34.56.78',
    '0033 6 12 34 56 78', '0033612345678', '0033 (0)6 12 34 56 78', '+33 0612345678',
    '06/12/34/56/78', "06\u{00A0}12\u{00A0}34\u{00A0}56\u{00A0}78",
]);

it('donne la même empreinte que EmpreinteTelephone::de() sur la forme nationale', function (string $brut) {
    expect(N::empreinte($brut))->toBe(EmpreinteTelephone::de('0612345678'));
})->with(['06 12 34 56 78', '+33 6 12 34 56 78', '0033 6 12 34 56 78', '+33 (0)6 12 34 56 78']);

it('ne change pas l\'empreinte existante d\'un numéro national déjà stocké', function () {
    expect(N::empreinte('01 23 45 67 89'))->toBe(EmpreinteTelephone::de('01 23 45 67 89'));
});

it('gère les fixes métropolitains', function () {
    expect(N::normaliser('+33 1 23 45 67 89'))->toBe('0123456789');
});

it('convertit l\'outre-mer', function (string $brut, string $attendu) {
    expect(N::normaliser($brut))->toBe($attendu);
})->with([
    ['+262 692 12 34 56', '0692123456'],
    ['00262 262 12 34 56', '0262123456'],
    ['+590 690 12 34 56', '0690123456'],
    ['+594 694 12 34 56', '0694123456'],
    ['+596 696 12 34 56', '0696123456'],
    ['+590 590 12 34 56', '0590123456'],
]);

it('rejette les valeurs invalides', function (?string $brut) {
    expect(N::normaliser($brut))->toBeNull()
        ->and(N::empreinte($brut))->toBeNull();
})->with([
    null, '', '   ', 'abc', '06 12 34 56 7a', '0612', '06123', '061234567', '06123456789',
    '+33 12 34', '+33 6 12 34 56', '+33 6 12 34 56 78 9', '+44 7911 123456', '+1 202 555 0100',
    '0012 34 56 78 90', '00 00 00 00 00', '+33 0 0 12 34 56 78', '06+12345678', '++33612345678',
]);

it('rejette l\'indicatif 269 (Comores)', function (string $brut) {
    expect(N::normaliser($brut))->toBeNull()
        ->and(N::empreinte($brut))->toBeNull();
})->with(['+269 639 12 34 56', '00269 639 12 34 56', '+269639123456']);

it('retrouve une opposition stockée sous +33… depuis toutes les écritures', function (string $brut) {
    $stockee = EmpreinteTelephone::de('+33612345678');
    expect(N::empreintesARechercher($brut))->toContain($stockee);
})->with([
    '06 12 34 56 78', '0033 6 12 34 56 78', '+33 (0)6 12 34 56 78',
    '06/12/34/56/78', "06\u{00A0}12\u{00A0}34\u{00A0}56\u{00A0}78", '+33612345678',
]);

it('retrouve aussi une opposition stockée en forme nationale ou brute', function () {
    $liste = N::empreintesARechercher('06 12 34 56 78');
    expect($liste)->toContain(EmpreinteTelephone::de('0612345678'))
        ->toContain(EmpreinteTelephone::de('06 12 34 56 78'));
});

it('retrouve une opposition outre-mer stockée sous +262…', function () {
    expect(N::empreintesARechercher('0692 12 34 56'))->toContain(EmpreinteTelephone::de('+262692123456'));
});

it('dédoublonne les empreintes et ne change pas les existantes', function () {
    $liste = N::empreintesARechercher('0612345678');
    expect($liste)->toBe(array_values(array_unique($liste)))
        ->and($liste)->toHaveCount(2)
        ->and(EmpreinteTelephone::de('0612345678'))->toBe(hash_hmac('sha256', '0612345678', str_repeat('k', 32)));
});

it('ne rend aucune empreinte pour une saisie vide', function () {
    expect(N::empreintesARechercher(null))->toBe([])->and(N::empreintesARechercher('  '))->toBe([]);
});

it('V4-15 : un numéro trop long pour son pays n\'est jamais lu, ni en national ni en international', function (string $brut) {
    expect(N::internationale($brut))->toBeNull()->and(N::normaliser($brut))->toBeNull();
})->with([
    '+33 1 99 00 00 71 / 72', '+33 1 99 00 00 71 12', '0033 1 99 00 00 71 / 72', '+33 1 99 00', '+262 692 00 00 70 1', '+262 0692 00 00 70 1', '+590 690 00 00 70 12', '+594 694 00 00 70 12', '+596 696 00 00 70 12',
    '+508 41 00 70 1', '+508 508 41 00 70 12', '+687 25 00 70 1', '+689 40 00 00 70 1', '+262 692 00 00', '+687 25 00', '+689 40 00 00',
    '+32 2 000 00 71 / 72', '+44 20 7946 0958 12', '+376 800 070 / 071', '+376 800 070 / 800 071', '+376 800 070 - 071', '+49 30 1234567 / 68',
]);

it('V4-15 : le 0 est toléré après l\'indicatif, outre-mer et pays où il ne fait pas partie du numéro', function (string $brut, string $attendu) {
    expect(N::internationale($brut))->toBe($attendu);
})->with([
    ['+262 0692 00 00 70', '+262692000070'], ['00262 (0)692 00 00 70', '+262692000070'], ['+590 0690 00 00 70', '+590690000070'], ['+594 0694 00 00 70', '+594694000070'], ['+596 0696 00 00 70', '+596696000070'],
    ['+508 0508 41 00 70', '+508508410070'], ['+508 0 41 00 70', '+508410070'], ['+687 0 25 00 70', '+687250070'], ['+689 0 40 00 00 70', '+68940000070'], ['+32 (0)2 000 00 70', '+3220000070'], ['+39 02 0000 0070', '+390200000070'],
]);

it('V4-15 : un numéro étranger déjà bien lu garde sa valeur', function (string $brut, string $attendu) {
    expect(N::internationale($brut))->toBe($attendu);
})->with([
    ['+44 20 7946 0958', '+442079460958'], ['+44 20 7946 - 0958', '+442079460958'], ['+1 202-555-0100', '+12025550100'], ['+32 2/000 00 70', '+3220000070'], ['+32/470/00/00/70', '+32470000070'], ['+49 30 123456-78', '+493012345678'],
    ['+376 800 070', '+376800070'], ['+687 25 00 70', '+687250070'], ['+689 40 00 00 70', '+68940000070'], ['+508 41 00 70', '+508410070'], ['+65 6000 0070', '+6560000070'], ['+269 700 00 70', '+2697000070'],
]);

it('V4-15 : la valeur rendue par la lecture d\'avant reste parmi les formes cherchées', function (string $brut, string $ancienne) {
    expect(N::formesInternationales($brut))->toContain($ancienne)
        ->and(N::empreintesARechercher($brut))->toContain(EmpreinteTelephone::de($ancienne));
})->with([['+33 1 99 00 00 71 / 72', '+3319900007172'], ['+262 0692 00 00 70', '+2620692000070'], ['0692 00 00 70', '+2620692000070'], ['+32 02 000 00 70', '+32020000070'], ['+687 25 00 70 12', '+68725007012']]);
