<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/* Index du registre des départs (`2026_12_30_000904`) : lecture par entreprise et par campagne. Pose rejouable, retour réel. */
const FICHIER_INDEX_REGISTRE = 'migrations/2026_12_30_000904_index_registre_sollicitations.php';

const INDEX_REGISTRE = [
    'idx_envoi_registre_entreprise' => ['(workspace_id, entreprise_id, parti_le DESC) INCLUDE (campagne_id)', 'WHERE (entreprise_id IS NOT NULL)'],
    'idx_envoi_registre_campagne' => ['(workspace_id, campagne_id, entreprise_id)', 'WHERE (campagne_id IS NOT NULL)'],
];

function idxRegistre(string $nom): ?stdClass
{
    return DB::selectOne('SELECT indisvalid AS ok, pg_get_indexdef(indexrelid) AS def FROM pg_index WHERE indexrelid = to_regclass(?)', [$nom]);
}

it('pose les deux index, partiels et valides, et la pose se rejoue', function () {
    $migration = require database_path(FICHIER_INDEX_REGISTRE);

    $migration->up();
    $migration->up();

    foreach (INDEX_REGISTRE as $nom => [$colonnes, $condition]) {
        $index = idxRegistre($nom);
        expect($index)->not->toBeNull()->and((bool) $index->ok)->toBeTrue()->and($index->def)->toContain($colonnes)->toContain($condition);
    }
});

it('reconstruit un index resté invalide', function () {
    DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = to_regclass('idx_envoi_registre_entreprise')");

    (require database_path(FICHIER_INDEX_REGISTRE))->up();

    expect((bool) idxRegistre('idx_envoi_registre_entreprise')->ok)->toBeTrue();
});

it('rend le délai de la connexion ; le retour ne retire que ces deux index', function () {
    $avant = DB::selectOne('SHOW lock_timeout')->lock_timeout;
    $migration = require database_path(FICHIER_INDEX_REGISTRE);
    $migration->up();
    expect(DB::selectOne('SHOW lock_timeout')->lock_timeout)->toBe($avant);

    $migration->down();

    foreach (array_keys(INDEX_REGISTRE) as $nom) {
        expect(idxRegistre($nom))->toBeNull();
    }
    expect(idxRegistre('envoi_registre_envois_dest_idx'))->not->toBeNull();
});
