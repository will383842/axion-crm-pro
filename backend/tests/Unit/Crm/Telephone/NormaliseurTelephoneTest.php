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
