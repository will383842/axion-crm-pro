<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/* Index `idx_contacts_adresse_construite` (`2026_12_28_000902`) : posé comme ceux de `000893`, rejouable, et relancé sur un index invalide. */
const FICHIER_INDEX_CONSTRUITES = 'migrations/2026_12_28_000902_index_contacts_adresse_construite.php';

it('est posé, valide, partiel sur les adresses construites, et la pose se rejoue', function () {
    $migration = require database_path(FICHIER_INDEX_CONSTRUITES);

    $migration->up();
    $migration->up();

    $index = DB::selectOne("SELECT indisvalid AS ok, pg_get_indexdef(indexrelid) AS def FROM pg_index WHERE indexrelid = to_regclass('idx_contacts_adresse_construite')");
    expect($index)->not->toBeNull()->and((bool) $index->ok)->toBeTrue()
        ->and($index->def)->toContain('(workspace_id, email_pattern)')->toContain('WHERE (email_pattern IS NOT NULL)');
});

it('reconstruit un index resté invalide', function () {
    DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = to_regclass('idx_contacts_adresse_construite')");

    (require database_path(FICHIER_INDEX_CONSTRUITES))->up();

    expect((bool) DB::selectOne("SELECT indisvalid AS ok FROM pg_index WHERE indexrelid = to_regclass('idx_contacts_adresse_construite')")->ok)->toBeTrue();
});

it('attend plusieurs minutes, puis rend le délai de la connexion ; le retour ne retire que cet index', function () {
    $avant = DB::selectOne('SHOW lock_timeout')->lock_timeout;
    $delais = [];
    DB::listen(function ($requete) use (&$delais) {
        if (str_starts_with($requete->sql, 'SET lock_timeout')) {
            $delais[] = $requete->sql;
        }
    });
    $migration = require database_path(FICHIER_INDEX_CONSTRUITES);
    $migration->up();
    expect($delais)->toBe(["SET lock_timeout = '8min'"])->and(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe($avant);

    $migration->down();
    expect(DB::selectOne("SELECT to_regclass('idx_contacts_adresse_construite') AS i")->i)->toBeNull();
});
