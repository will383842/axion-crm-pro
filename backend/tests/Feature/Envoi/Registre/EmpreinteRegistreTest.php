<?php

use App\Envoi\Registre\EmpreinteRegistre;
use App\Support\ListeSuppression;
use Tests\TestCase;

/* Décision du pilote (verdict #978, point 1) : l'empreinte du destinataire du registre est un HMAC à clé dédiée par espace, jamais un sha256 nu. */
uses(TestCase::class)->group('envoi');

const EMPREG_WS_A = '00000000-0000-4000-8000-00000000000a';
const EMPREG_WS_B = '00000000-0000-4000-8000-00000000000b';

beforeEach(fn () => config(['envoi.cle_empreinte_personnes' => 'cle-fictive-de-test-0123456789-abcdef']));

test('HMAC à clé dédiée : 64 hexadécimaux, jamais le sha256 nu de l\'adresse', function () {
    $e = EmpreinteRegistre::calculer(EMPREG_WS_A, 'personne@exemple.test');
    expect($e)->toMatch('/^[0-9a-f]{64}$/')
        ->not->toBe(ListeSuppression::empreinte('personne@exemple.test'))
        ->not->toBe(hash('sha256', 'personne@exemple.test'));
});

test('une empreinte par espace : la même adresse donne deux empreintes différentes dans deux espaces', function () {
    expect(EmpreinteRegistre::calculer(EMPREG_WS_A, 'personne@exemple.test'))
        ->not->toBe(EmpreinteRegistre::calculer(EMPREG_WS_B, 'personne@exemple.test'));
});

test('adresse normalisée : casse et espaces ne changent pas l\'empreinte', function () {
    expect(EmpreinteRegistre::calculer(EMPREG_WS_A, '  Personne@Exemple.TEST '))
        ->toBe(EmpreinteRegistre::calculer(EMPREG_WS_A, 'personne@exemple.test'));
});

test('la clé compte : une autre clé dédiée donne une autre empreinte', function () {
    $avant = EmpreinteRegistre::calculer(EMPREG_WS_A, 'personne@exemple.test');
    config(['envoi.cle_empreinte_personnes' => 'une-autre-cle-fictive-0123456789-xyz']);
    expect(EmpreinteRegistre::calculer(EMPREG_WS_A, 'personne@exemple.test'))->not->toBe($avant);
});

test('sans clé dédiée valable : refus (fermé), jamais de repli sur un sha256 nu', function (string $cle) {
    config(['envoi.cle_empreinte_personnes' => $cle]);
    expect(fn () => EmpreinteRegistre::calculer(EMPREG_WS_A, 'personne@exemple.test'))->toThrow(RuntimeException::class, 'ENVOI_CLE_EMPREINTE_PERSONNES');
})->with(['vide' => '', 'trop courte' => 'courte']);
