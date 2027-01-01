<?php

use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * `crm:ne-pas-demarcher:compter` — lecture seule, des nombres et des dates seulement. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

function cnpEspace(string $slug): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Cnp', 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function cnpLigne(string $ws, string $siren, string $origine, string $recu): void
{
    WorkspaceContext::run($ws, fn () => DB::table('entreprises_ne_pas_demarcher')->insert([
        'workspace_id' => $ws, 'siren' => $siren, 'origine' => $origine, 'recu_le' => $recu,
        'empreinte' => hash('sha256', $siren . $origine . $recu),
    ]));
}

/** @return list<string> */
function cnpSortie(): array
{
    expect(Artisan::call('crm:ne-pas-demarcher:compter'))->toBe(0);

    return array_values(array_filter(explode("\n", Artisan::output())));
}

beforeEach(function () {
    config(['crm.ingest.business_workspace' => 'cnp-commercial']);
    DB::table('workspaces')->update(['deleted_at' => now()]); // seuls les espaces de l'essai sont vivants
});

it('par espace : lignes reçues, entreprises distinctes, dernière réception, lignes d\'un STOP à part, aucun SIREN ni nom d\'espace', function () {
    $commercial = cnpEspace('cnp-commercial');
    $autre = cnpEspace('cnp-nom-a-taire');
    cnpLigne($commercial, '123456782', 'site', '2026-03-01 10:00:00+00');
    cnpLigne($commercial, '123456782', 'site', '2026-03-04 23:30:00+00');
    cnpLigne($commercial, '987654324', 'site', '2026-03-02 10:00:00+00');
    cnpLigne($commercial, '555555556', 'stop', '2026-05-01 10:00:00+00');
    $avant = DB::table('entreprises_ne_pas_demarcher')->count();

    $lignes = cnpSortie();

    expect($lignes)->toBe([
        'espace commercial : lignes reçues : 3',
        'espace commercial : entreprises distinctes : 2',
        'espace commercial : dernière réception : 2026-03-04',
        'espace commercial : lignes issues d\'un STOP : 1',
        'autre espace 1 : lignes reçues : 0',
        'autre espace 1 : entreprises distinctes : 0',
        'autre espace 1 : dernière réception : aucune',
        'autre espace 1 : lignes issues d\'un STOP : 0',
    ])->and(implode("\n", $lignes))->not->toMatch('/123456782|987654324|555555556|cnp-/')
        ->and(DB::table('entreprises_ne_pas_demarcher')->count())->toBe($avant);
});

it('sous le rôle applicatif (cloisonnement actif), chaque espace est compté', function () {
    $commercial = cnpEspace('cnp-commercial');
    cnpLigne($commercial, '123456782', 'site', '2026-03-01 10:00:00+00');

    DB::statement('SET LOCAL ROLE axion_app');
    try {
        expect(cnpSortie()[0])->toBe('espace commercial : lignes reçues : 1');
    } finally {
        DB::statement('RESET ROLE');
    }
});
