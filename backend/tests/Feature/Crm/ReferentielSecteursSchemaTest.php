<?php

use App\Crm\Taxonomy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * V2-05m — schéma de `referentiel_secteurs` : colonnes, amorçage, RLS, jamais de suppression.
 */
test('la table porte code, libelle, actif, ordre', function () {
    $colonnes = collect(DB::select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'referentiel_secteurs' ORDER BY ordinal_position",
    ))->pluck('column_name')->all();

    expect($colonnes)->toBe(['code', 'libelle', 'actif', 'ordre']);
});

test('elle est amorcée avec tous les secteurs de Taxonomy, plus ia, tous actifs', function () {
    $lignes = DB::table('referentiel_secteurs')->pluck('libelle', 'code')->all();

    foreach (Taxonomy::SECTEURS as $code => $libelle) {
        expect($lignes)->toHaveKey($code);
        expect($lignes[$code])->toBe($libelle);
    }
    expect($lignes)->toHaveKey('ia');
    expect(DB::table('referentiel_secteurs')->where('actif', false)->count())->toBe(0);
    expect(DB::table('referentiel_secteurs')->count())->toBe(count(array_unique([...array_keys(Taxonomy::SECTEURS), 'ia'])));
});

test('la RLS est posée et forcée', function () {
    $r = DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = 'referentiel_secteurs'");

    expect($r->relrowsecurity)->toBeTrue()->and($r->relforcerowsecurity)->toBeTrue();
});

test('DELETE et TRUNCATE sont refusés ; retirer un secteur = le passer inactif', function () {
    expect(fn () => DB::transaction(fn () => DB::table('referentiel_secteurs')->where('code', 'btp')->delete()))->toThrow(Exception::class);
    expect(fn () => DB::transaction(fn () => DB::statement('TRUNCATE referentiel_secteurs')))->toThrow(Exception::class);

    DB::table('referentiel_secteurs')->where('code', 'btp')->update(['actif' => false]);
    expect((bool) DB::table('referentiel_secteurs')->where('code', 'btp')->value('actif'))->toBeFalse();
});

test('rejouer la migration ne crée aucun doublon', function () {
    $avant = DB::table('referentiel_secteurs')->count();
    (require database_path('migrations/2026_12_16_000100_referentiel_secteurs.php'))->up();

    expect(DB::table('referentiel_secteurs')->count())->toBe($avant);
});
