<?php

/**
 * V2-36dm — `envoi_domaines.flux` admet « reseau ». Migration seule : les flux existants restent admis, rien d'autre ne l'est.
 */

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function fluxEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'slug' => 'flux-' . substr($id, 0, 8), 'name' => 'Flux test', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    DB::statement("SELECT set_config('app.current_workspace_id', ?, false)", [$id]);

    return $id;
}

function fluxPoser(string $ws, string $nom, ?string $flux): void
{
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $nom, 'achete_le' => '2026-01-01', 'flux' => $flux]);
}

test('V2-36dm la contrainte du flux liste exactement prospection, lettre et reseau', function () {
    $def = (string) DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'envoi_domaines_flux_valide' AND conrelid = 'envoi_domaines'::regclass")->def;
    preg_match_all("/'([^']*)'::/", $def, $m);
    $valeurs = array_values(array_unique($m[1]));
    sort($valeurs);
    expect($valeurs)->toBe(['lettre', 'prospection', 'reseau']);
});

test('V2-36dm un domaine « reseau » est accepté, comme prospection, lettre et non étiqueté', function () {
    $ws = fluxEspace();
    foreach (['prospection', 'lettre', 'reseau', null] as $i => $flux) {
        fluxPoser($ws, "domaine-{$i}.exemple.test", $flux);
    }
    expect(DB::table('envoi_domaines')->pluck('flux')->map(fn ($f) => $f ?? 'null')->sort()->values()->all())
        ->toBe(['lettre', 'null', 'prospection', 'reseau']);
});

test('V2-36dm un flux inconnu reste refusé par la base', function (string $flux) {
    $ws = fluxEspace();
    expect(fn () => fluxPoser($ws, 'domaine-x.exemple.test', $flux))->toThrow(QueryException::class);
})->with(['Reseau', 'reseaux', 'courrier', '']);

test('V2-36dm aucune ligne réécrite : une ligne antérieure garde son flux et la migration se rejoue', function () {
    $ws = fluxEspace();
    fluxPoser($ws, 'ancien.exemple.test', 'lettre');
    $avant = DB::table('envoi_domaines')->first();

    $migration = require database_path('migrations/2026_12_17_130100_envoi_flux_reseau.php');
    $migration->up();
    $migration->up(); // rejouable
    $migration->down(); // inerte

    $apres = DB::table('envoi_domaines')->first();
    expect($apres)->toEqual($avant)->and(DB::table('envoi_domaines')->count())->toBe(1);
    fluxPoser($ws, 'reseau.exemple.test', 'reseau');
    expect(DB::table('envoi_domaines')->where('flux', 'reseau')->count())->toBe(1);
});
