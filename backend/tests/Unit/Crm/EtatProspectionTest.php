<?php

/**
 * Lot 3 F7 — état de prospection : fonction pure (entrées → état), dérivée, jamais stockée (§2.5).
 */

use App\Crm\Fiche\EtatProspection;

function f7Etat(array $faits): string
{
    return EtatProspection::pour(...array_merge([
        'efface' => false, 'ecarte' => false, 'cliente' => false, 'demande' => false,
        'repondu' => false, 'contacte' => false, 'enFile' => false,
    ], $faits));
}

test('table de vérité : les 8 états', function (array $faits, string $attendu) {
    expect(f7Etat($faits))->toBe($attendu);
})->with([
    'efface' => [['efface' => true], 'efface'],
    'ecarte' => [['ecarte' => true], 'ecarte'],
    'cliente' => [['cliente' => true], 'cliente'],
    'demande' => [['demande' => true], 'demande'],
    'repondu' => [['repondu' => true], 'repondu'],
    'contacte' => [['contacte' => true], 'contacte'],
    'en_file' => [['enFile' => true], 'en_file'],
    'a_contacter' => [[], 'a_contacter'],
]);

test('priorités : efface > ecarte > cliente > demande > repondu > contacte > en_file', function () {
    $tous = ['efface' => true, 'ecarte' => true, 'cliente' => true, 'demande' => true, 'repondu' => true, 'contacte' => true, 'enFile' => true];
    $ordre = ['efface', 'ecarte', 'cliente', 'demande', 'repondu', 'contacte', 'enFile'];
    $attendus = ['efface', 'ecarte', 'cliente', 'demande', 'repondu', 'contacte', 'en_file'];
    foreach ($ordre as $i => $cle) {
        $faits = array_intersect_key($tous, array_flip(array_slice($ordre, $i)));
        expect(f7Etat($faits))->toBe($attendus[$i]);
    }
});

test('la liste des états est celle du contrat', function () {
    expect(EtatProspection::ETATS)->toBe(['efface', 'ecarte', 'cliente', 'demande', 'repondu', 'contacte', 'en_file', 'a_contacter']);
});
