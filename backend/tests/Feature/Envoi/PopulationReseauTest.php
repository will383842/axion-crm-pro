<?php

/**
 * V2-36m — `envoi_inscriptions.population` admet « reseau » et `reseau_apporteur_id` (nullable) apparaît.
 * Migration seule : populations existantes inchangées, aucune ligne réécrite.
 */

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function defContrainteInscription(string $nom): string
{
    $ligne = DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = ? AND conrelid = 'envoi_inscriptions'::regclass", [$nom]);
    expect($ligne)->not->toBeNull();

    return (string) $ligne->def;
}

test('population admet reseau en plus de entreprises et personnes', function () {
    $def = defContrainteInscription('envoi_inscriptions_population_valeur');
    preg_match_all("/'([^']*)'::/", $def, $m);
    $valeurs = array_values(array_unique($m[1]));
    sort($valeurs);
    expect($valeurs)->toBe(['entreprises', 'personnes', 'reseau']);
});

test('reseau_apporteur_id existe, nullable, sans défaut', function () {
    $col = DB::selectOne("SELECT is_nullable, column_default, data_type FROM information_schema.columns WHERE table_name = 'envoi_inscriptions' AND column_name = 'reseau_apporteur_id'");
    expect($col)->not->toBeNull();
    expect($col->is_nullable)->toBe('YES');
    expect($col->column_default)->toBeNull();
    expect($col->data_type)->toBe('uuid');
});

test('la cohérence exige un apporteur pour reseau et n\'en tolère aucun ailleurs', function () {
    $def = defContrainteInscription('envoi_inscriptions_population_coherence');
    expect($def)->toContain("'reseau'")->toContain('reseau_apporteur_id IS NOT NULL')->toContain('reseau_apporteur_id IS NULL');
});

test('l\'apporteur référencé est celui du même espace (clé composite)', function () {
    $n = DB::selectOne("SELECT count(*) AS n FROM pg_constraint WHERE conname = 'envoi_inscriptions_reseau_apporteur_fk' AND contype = 'f' AND confrelid = 'reseau_apporteurs'::regclass")->n;
    expect((int) $n)->toBe(1);
});
