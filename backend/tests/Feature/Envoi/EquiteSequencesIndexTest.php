<?php

/** Envoi E1b — index de l'équité entre séquences : définition exacte, rejeu, nettoyage d'un index INVALIDE, retour. Pas d'EXPLAIN (instable sur petite base). */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const E1B_INDEX = 'idx_envoi_inscriptions_sequence_echeance';
const E1B_MIGRATION = 'migrations/2026_12_26_000891_envoi_inscriptions_sequence_echeance_index.php';

test('index_equite_definition_exacte', function () {
    $def = DB::selectOne("SELECT indexdef AS d FROM pg_indexes WHERE schemaname = 'public' AND indexname = ?", [E1B_INDEX]);

    expect($def)->not->toBeNull()
        ->and($def->d)->toContain('ON public.envoi_inscriptions USING btree (workspace_id, sequence_id, prochaine_echeance, id)')
        ->toContain("WHERE ((statut = 'active'::text) AND (population = 'entreprises'::text))");
});

test('index_equite_rejouable_et_repare_un_index_invalide', function () {
    DB::statement("UPDATE pg_index SET indisvalid = false WHERE indexrelid = 'public." . E1B_INDEX . "'::regclass");
    $migration = require database_path(E1B_MIGRATION);
    $migration->up();
    $migration->up();

    expect((bool) DB::selectOne("SELECT indisvalid AS v FROM pg_index WHERE indexrelid = 'public." . E1B_INDEX . "'::regclass")->v)->toBeTrue();
});

test('index_equite_retour_ne_retire_que_lui', function () {
    $noms = fn (): array => array_column(DB::select("SELECT indexname AS n FROM pg_indexes WHERE tablename = 'envoi_inscriptions' ORDER BY 1"), 'n');
    $avant = $noms();
    $migration = require database_path(E1B_MIGRATION);
    $migration->down();

    expect(array_values(array_diff($avant, $noms())))->toBe([E1B_INDEX]);
    $migration->up();
    expect($noms())->toBe($avant);
});
