<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * Pose des deux index de `2026_12_27_000893` : rejouable après un déploiement interrompu, et elle attend assez
 * longtemps une tâche de fond déjà ouverte (30 s ont arrêté deux déploiements le 27/12).
 */
const FICHIER_INDEX_LENTEURS = 'migrations/2026_12_27_000893_index_lenteurs_contacts_medias.php';

it('rejoue la pose sans erreur et laisse les deux index valides', function () {
    $migration = require database_path(FICHIER_INDEX_LENTEURS);

    $migration->up();
    $migration->up();

    foreach (['idx_contacts_ws_id_desc_couvrant', 'idx_companies_ws_site_media_verifie'] as $nom) {
        $index = DB::selectOne('SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom]);
        expect($index)->not->toBeNull()->and((bool) $index->ok)->toBeTrue();
    }
});

it('attend plusieurs minutes, puis rend le délai de la connexion', function () {
    $avant = DB::selectOne('SHOW lock_timeout')->lock_timeout;
    $delais = [];
    DB::listen(function ($requete) use (&$delais) {
        if (str_starts_with($requete->sql, 'SET lock_timeout')) {
            $delais[] = $requete->sql;
        }
    });

    (require database_path(FICHIER_INDEX_LENTEURS))->up();

    expect($delais)->toBe(["SET lock_timeout = '8min'"])
        ->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe($avant);
});
