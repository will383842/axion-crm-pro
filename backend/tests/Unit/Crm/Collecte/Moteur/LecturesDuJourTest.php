<?php

/**
 * Jeton du passage dans le verrou de lecture d'un site : posé par le vrai code (`sous`), jamais à la main.
 */

use App\Crm\Collecte\Moteur\LecturesDuJour;
use Illuminate\Support\Facades\Cache;

test('sous() pose le jeton du passage pendant la lecture, puis l\'efface', function () {
    $site = 'site-jeton-1';
    expect(LecturesDuJour::tenuPar($site, 'p1'))->toBeFalse();

    $pendant = LecturesDuJour::sous($site, fn () => LecturesDuJour::tenuPar($site, 'p1'), 'p1');

    expect($pendant)->toBeTrue()->and(LecturesDuJour::tenuPar($site, 'p1'))->toBeFalse();
});

test('sous() sans passage (analyse, création assistée) ne pose aucun jeton', function () {
    $site = 'site-jeton-2';
    $pendant = LecturesDuJour::sous($site, fn () => LecturesDuJour::tenuPar($site, 'p1'));

    expect($pendant)->toBeFalse();
});

test('sous() n\'efface pas le jeton d\'un autre passage (verrou expiré puis repris)', function () {
    $site = 'site-jeton-3';
    LecturesDuJour::sous($site, function () use ($site) {
        Cache::put('collecte:site-lecture-passage:' . $site, 'p2', 60); // un autre passage a repris le site
    }, 'p1');

    expect(LecturesDuJour::tenuPar($site, 'p2'))->toBeTrue();
    Cache::forget('collecte:site-lecture-passage:' . $site);
});
