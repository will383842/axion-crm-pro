<?php

use App\Envoi\Chauffe\BudgetChauffe;
use App\Envoi\Chauffe\CourbeChauffe;
use App\Envoi\Chauffe\PlafondsChauffe;

/** ENV-COURBE — au-delà de 300 : domaine jusqu'à ~500, IP jusqu'à ~2500. HYPOTHÈSES à confirmer au banc. Pur calcul. */
function jourHaut(string $d): DateTimeImmutable
{
    return new DateTimeImmutable($d, new DateTimeZone('Europe/Paris'));
}

test('courbe domaine : P8 = 300 inchangé, puis 350 / 400 / 450 / 500, jamais au-delà du réglage', function () {
    foreach ([36 => 300, 40 => 300, 41 => 350, 46 => 400, 51 => 450, 56 => 500, 9999 => 500] as $jc => $total) {
        expect(CourbeChauffe::quotaDomaineHaut($jc, 500))->toBe($total);
    }
    expect(CourbeChauffe::quotaDomaineHaut(9999, 400))->toBe(400)->and(CourbeChauffe::quotaDomaineHaut(9999, 300))->toBe(300);
    // jamais au-delà de 500 même si le réglage demande plus
    expect(CourbeChauffe::quotaDomaineHaut(9999, 5000))->toBe(500);
});

test('courbe IP : propre à l\'IP, 500 / 750 / 1000 / 1500 / 2000 / 2500 après P8', function () {
    foreach ([36 => 300, 41 => 500, 46 => 750, 51 => 1000, 56 => 1500, 61 => 2000, 66 => 2500, 9999 => 2500] as $jc => $total) {
        expect(CourbeChauffe::quotaIpHaut($jc, 2500))->toBe($total);
    }
    expect(CourbeChauffe::quotaIpHaut(9999, 1000))->toBe(1000)->and(CourbeChauffe::quotaIpHaut(9999, 300))->toBe(300);
    expect(CourbeChauffe::quotaIpHaut(9999, 999999))->toBe(2500);
    // P1-P8 inchangés pour l'IP et le domaine
    expect(CourbeChauffe::quotaIpHaut(1, 2500))->toBe(20)->and(CourbeChauffe::quotaDomaineHaut(11, 500))->toBe(50);
});

test('réglage du propriétaire : défaut 300 inchangé, borné à [300, 500] (domaine) et [300, 2500] (IP)', function () {
    expect(PlafondsChauffe::domaine())->toBe(300)->and(PlafondsChauffe::ip())->toBe(300);
    config(['envoi.chauffe_plafond_domaine_jour' => 450, 'envoi.chauffe_plafond_ip_jour' => 2000]);
    expect(PlafondsChauffe::domaine())->toBe(450)->and(PlafondsChauffe::ip())->toBe(2000);
    config(['envoi.chauffe_plafond_domaine_jour' => 9000, 'envoi.chauffe_plafond_ip_jour' => 90000]);
    expect(PlafondsChauffe::domaine())->toBe(500)->and(PlafondsChauffe::ip())->toBe(2500);
    config(['envoi.chauffe_plafond_domaine_jour' => 10, 'envoi.chauffe_plafond_ip_jour' => -4]);
    expect(PlafondsChauffe::domaine())->toBe(300)->and(PlafondsChauffe::ip())->toBe(300);
    config(['envoi.chauffe_plafond_domaine_jour' => 'abc', 'envoi.chauffe_plafond_ip_jour' => null]);
    expect(PlafondsChauffe::domaine())->toBe(300)->and(PlafondsChauffe::ip())->toBe(300);
});

test('budget du jour : défaut inchangé (300), puis monte avec les réglages ; le domaine freine l\'IP', function () {
    $j = jourHaut('2027-03-01');
    $vieux = [];
    for ($i = 80; $i >= 1; $i--) {
        $vieux[] = $j->modify("-{$i} days");
    }
    $defaut = BudgetChauffe::duJourComplet($vieux, [], $vieux, [], $j, 10);
    expect($defaut->budget)->toBe(300);
    $haut = BudgetChauffe::duJourComplet($vieux, [], $vieux, [], $j, 100, null, 500, 2500);
    expect($haut->budget)->toBe(500)->and($haut->goulot)->toBe(BudgetChauffe::RESSOURCE_DOMAINE);
    // domaine jeune (P1 = 20) : il freine, quelle que soit l'IP
    $jeune = BudgetChauffe::duJourComplet($vieux, [], [], [], $j, 100, null, 500, 2500);
    expect($jeune->budget)->toBe(20);
});
