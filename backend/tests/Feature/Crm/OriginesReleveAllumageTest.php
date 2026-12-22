<?php

/**
 * V1-13 — relevé d'allumage v3 : LECTURE SEULE, comptes et booléens seulement
 * (jamais une valeur de secret). Éteint partout = « pas encore », code de sortie 0.
 */

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

uses(TestCase::class);

test('RA 1 — tout éteint par défaut : verdict ETEINT, sortie 0', function () {
    config(['origines.v3_enabled' => false, 'origines.lecture_enabled' => false, 'origines.masquage_commentaire_ref_enabled' => false]);

    expect(Artisan::call('origines:releve-allumage'))->toBe(0);
    $sortie = Artisan::output();

    expect($sortie)->toContain('ORIGINES_V3_ENABLED | false')
        ->toContain('ORIGINES_LECTURE_ENABLED | false')
        ->toContain('ORIGINES_MASQUAGE_COMMENTAIRE_REF_ENABLED | false')
        ->toContain('VERDICT=ETEINT')
        ->not->toContain('VERDICT=ALLUME');
});

test('RA 2 — jamais de valeur de clé dans la sortie', function () {
    config(['origines.cle_hmac' => 'valeur-secrete-de-test-0123456789abcdef0123456789']);

    Artisan::call('origines:releve-allumage');
    $sortie = Artisan::output();

    expect($sortie)->not->toContain('valeur-secrete-de-test')
        ->toContain('ORIGINES_HMAC_KEY | pose');
});

test('RA 3 — v3 allumé sans clé dédiée : avertissement, et lecture sans v3 : incohérent', function () {
    config(['origines.v3_enabled' => true, 'origines.cle_hmac' => '']);
    Artisan::call('origines:releve-allumage');
    expect(Artisan::output())->toContain('VERDICT=ALLUME')->toContain('ATTENTION : ORIGINES_HMAC_KEY absente');

    config(['origines.v3_enabled' => false, 'origines.lecture_enabled' => true]);
    Artisan::call('origines:releve-allumage');
    expect(Artisan::output())->toContain('VERDICT=INCOHERENT');
});
