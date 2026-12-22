<?php

/**
 * V1-13 — relevé d'allumage v3 : LECTURE SEULE, comptes et booléens seulement
 * (jamais une valeur de secret). Éteint partout = « pas encore », code de sortie 0.
 */

use App\Crm\Collecte\RegistreCollectes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\OriginesJeu;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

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

test('RA 4 — la commande est au registre des collectes (hors collecte, avec sa raison)', function () {
    expect(RegistreCollectes::HORS_COLLECTE)->toHaveKey('origines:releve-allumage')
        ->and(RegistreCollectes::systemeDeLaCommande('origines:releve-allumage'))->toBeNull();
});

test('RA 5 — avec la base : colonne et table présentes, comptes 0 puis 1', function () {
    config(['origines.v3_enabled' => false]);
    Artisan::call('origines:releve-allumage');
    expect(Artisan::output())->toContain('colonne personnes.origines : presente')
        ->toContain('table personne_origines_archive : presente')
        ->toContain('personnes avec origines : 0')
        ->toContain("lignes d'archive : 0");

    $espace = OriginesJeu::espace('axion-ia');
    $id = OriginesJeu::personne($espace->id, 'ra.un@example.invalid', [OriginesJeu::entree()]);
    OriginesJeu::archive($espace->id, $id, OriginesJeu::entree(['mot' => 'ia']));

    Artisan::call('origines:releve-allumage');
    expect(Artisan::output())->toContain('personnes avec origines : 1')->toContain("lignes d'archive : 1");
});

test('RA 6 — v3 allumé mais table d archive ABSENTE : INCOHERENT, sortie 0', function () {
    config(['origines.v3_enabled' => true, 'origines.cle_hmac' => 'x']);
    Schema::drop('personne_origines_archive');

    expect(Artisan::call('origines:releve-allumage'))->toBe(0);
    $sortie = Artisan::output();
    expect($sortie)->toContain('table personne_origines_archive : ABSENTE')
        ->toContain('VERDICT=INCOHERENT')
        ->not->toContain('VERDICT=ALLUME');
});

test('RA 7 — v3 allumé mais colonne origines ABSENTE : INCOHERENT', function () {
    config(['origines.v3_enabled' => true, 'origines.cle_hmac' => 'x']);
    DB::statement('ALTER TABLE personnes DROP COLUMN origines CASCADE');

    Artisan::call('origines:releve-allumage');
    expect(Artisan::output())->toContain('colonne personnes.origines : ABSENTE')->toContain('VERDICT=INCOHERENT');
});

test('RA 8 — v3 éteint et table absente : pas d incohérence (état d origine), sortie 0', function () {
    config(['origines.v3_enabled' => false]);
    Schema::drop('personne_origines_archive');

    expect(Artisan::call('origines:releve-allumage'))->toBe(0);
    expect(Artisan::output())->toContain('VERDICT=ETEINT');
});

test('RA 9 — jamais APP_KEY dans la sortie (clé dédiée vide)', function () {
    config(['app.key' => 'base64:cle-application-de-test-0123456789abcdefghij=', 'origines.cle_hmac' => '']);

    Artisan::call('origines:releve-allumage');
    expect(Artisan::output())->not->toContain('cle-application-de-test')->toContain('absent (repli APP_KEY)');
});

test('RA 10 — lecture seule : aucune requête d écriture', function () {
    config(['origines.v3_enabled' => true]);
    $ecritures = [];
    DB::listen(function ($requete) use (&$ecritures) {
        if (preg_match('/^\s*(insert|update|delete|alter|drop|create|truncate)\b/i', $requete->sql)) {
            $ecritures[] = $requete->sql;
        }
    });

    Artisan::call('origines:releve-allumage');

    expect($ecritures)->toBe([]);
});
