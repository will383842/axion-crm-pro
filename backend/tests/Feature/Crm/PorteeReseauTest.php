<?php

/**
 * V2-26m — la portée « reseau » (réseau d'apporteurs, ADR V2-18) est admise par les CHECK de
 * `opt_out.scope` et de `crm_outbound_events.scope`. Les portées déjà admises le restent.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function porteesAdmises(string $contrainte): array
{
    $ligne = DB::selectOne('SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = ?', [$contrainte]);
    expect($ligne)->not->toBeNull();
    preg_match_all("/'([^']*)'::/", (string) $ligne->def, $m);
    $valeurs = array_values(array_unique($m[1]));
    sort($valeurs);

    return $valeurs;
}

test('opt_out.scope admet reseau en plus des portées existantes', function () {
    expect(porteesAdmises('opt_out_scope_check'))->toBe(['business', 'lettre', 'reseau', 'vivier']);
});

test('crm_outbound_events.scope admet reseau en plus des portées existantes', function () {
    expect(porteesAdmises('crm_outbound_events_scope_check'))->toBe(['business', 'reseau', 'vivier']);
});

test('une portée inconnue reste refusée', function () {
    $refus = false;
    DB::beginTransaction();
    try {
        DB::statement("INSERT INTO opt_out (email_hash, scope, source) VALUES ('h-test-reseau', 'inconnue', 'test')");
    } catch (Throwable) {
        $refus = true;
    }
    DB::rollBack();
    expect($refus)->toBeTrue();
});
