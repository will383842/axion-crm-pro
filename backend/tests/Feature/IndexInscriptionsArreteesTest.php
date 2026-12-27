<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/* Index `idx_envoi_inscriptions_arretees` (`2026_12_27_000894`) : posé comme ceux de `000893`, rejouable, et relancé sur un index invalide. */
const FICHIER_INDEX_ARRETEES = 'migrations/2026_12_27_000894_index_envoi_inscriptions_arretees.php';

it('est posé, valide, partiel sur les inscriptions arrêtées, et la pose se rejoue', function () {
    $migration = require database_path(FICHIER_INDEX_ARRETEES);

    $migration->up();
    $migration->up();

    $index = DB::selectOne("SELECT indisvalid AS ok, pg_get_indexdef(indexrelid) AS def FROM pg_index WHERE indexrelid = to_regclass('idx_envoi_inscriptions_arretees')");
    expect($index)->not->toBeNull()->and((bool) $index->ok)->toBeTrue()
        ->and($index->def)->toContain('(workspace_id, empreinte_adresse)')->toContain("WHERE (statut = 'arretee'::text)");
});

it('reconstruit un index resté invalide', function () {
    DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = to_regclass('idx_envoi_inscriptions_arretees')");

    (require database_path(FICHIER_INDEX_ARRETEES))->up();

    expect((bool) DB::selectOne("SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass('idx_envoi_inscriptions_arretees')")->ok)->toBeTrue();
});

it('attend plusieurs minutes, puis rend le délai de la connexion ; le retour ne retire que cet index', function () {
    $avant = DB::selectOne('SHOW lock_timeout')->lock_timeout;
    $delais = [];
    DB::listen(function ($requete) use (&$delais) {
        if (str_starts_with($requete->sql, 'SET lock_timeout')) {
            $delais[] = $requete->sql;
        }
    });
    $migration = require database_path(FICHIER_INDEX_ARRETEES);
    $migration->up();
    expect($delais)->toBe(["SET lock_timeout = '8min'"])->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe($avant);

    $migration->down();
    expect(DB::selectOne("SELECT to_regclass('idx_envoi_inscriptions_arretees') AS i")->i)->toBeNull();
});
