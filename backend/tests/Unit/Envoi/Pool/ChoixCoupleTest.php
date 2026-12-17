<?php

use App\Envoi\Pool\ChoixCouple;
use App\Envoi\Pool\CoupleEnvoi;

it('choisit le couple qui a le plus de marge (min domaine, IP)', function () {
    $a = new CoupleEnvoi('a.example.test', 'ip-1', 'actif', 20, 100, 15, 0);   // marge 5
    $b = new CoupleEnvoi('b.example.test', 'ip-2', 'actif', 50, 30, 10, 5);    // marge min(40,25)=25
    $c = new CoupleEnvoi('c.example.test', 'ip-3', 'actif', 50, 50, 40, 0);    // marge 10
    expect(ChoixCouple::choisir([$a, $b, $c]))->toBe($b);
});

it('sort du tour un couple en pause, retiré, sans marge ou sans plafond', function () {
    $pause = new CoupleEnvoi('a.example.test', 'ip-1', 'pause', 100, 100);
    $retire = new CoupleEnvoi('b.example.test', 'ip-2', 'retire', 100, 100);
    $plein = new CoupleEnvoi('c.example.test', 'ip-3', 'actif', 10, 10, 10, 0);
    $inconnu = new CoupleEnvoi('d.example.test', 'ip-4', 'actif', null, 10);
    expect(ChoixCouple::choisir([$pause, $retire, $plein, $inconnu]))->toBeNull();
    $ok = new CoupleEnvoi('e.example.test', 'ip-5', 'actif', 5, 5);
    expect(ChoixCouple::choisir([$pause, $ok]))->toBe($ok);
});

it('départage les égalités de façon stable', function () {
    $x = new CoupleEnvoi('b.example.test', 'ip-1', 'actif', 10, 10);
    $y = new CoupleEnvoi('a.example.test', 'ip-2', 'actif', 10, 10);
    expect(ChoixCouple::choisir([$x, $y]))->toBe($y)->and(ChoixCouple::choisir([$y, $x]))->toBe($y);
});

it('fige l\'expéditeur de la conversation même si son couple passe en pause', function () {
    $fixe = ['domaine' => 'a.example.test', 'ip_id' => 'ip-1'];
    $pause = new CoupleEnvoi('a.example.test', 'ip-1', 'pause', 100, 100);
    $autre = new CoupleEnvoi('b.example.test', 'ip-2', 'actif', 100, 100);
    expect(ChoixCouple::expediteur($fixe, [$pause, $autre]))->toBe($fixe)
        ->and(ChoixCouple::expediteur(null, [$pause, $autre]))->toBe(['domaine' => 'b.example.test', 'ip_id' => 'ip-2'])
        ->and(ChoixCouple::expediteur(null, [$pause]))->toBeNull();
});
