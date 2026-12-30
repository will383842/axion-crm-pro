<?php

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\SollicitationsFixtures as S;
use Tests\TestCase;

/* Filtres « jamais contactée », « contactée depuis moins de N jours », « a reçu la campagne X » : liste ET export. Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-15T12:00:00Z'));
afterEach(fn () => Carbon::setTestNow());

/** Trois fiches : servie il y a 10 jours (campagne A), servie il y a 200 jours (campagne B), jamais sollicitée. */
function fsoMonde(object $test): array
{
    $m = S::monde();
    $m['recente'] = S::fiche($m);
    $m['ancienne'] = S::fiche($m);
    $m['jamais'] = S::fiche($m);
    $a = S::sequence($m, 'Campagne A ZZ');
    $b = S::sequence($m, 'Campagne B ZZ');
    S::servie($m, $a, $m['recente'], '2026-12-05 10:00:00+00');
    S::servie($m, $b, $m['ancienne'], '2026-05-29 10:00:00+00');
    $m += ['A' => $a['campagne'], 'B' => $b['campagne']];
    $test->actingAs(S::utilisateur($m, 'owner'));

    return $m;
}

/** @return list<int> */
function fsoIds(object $test, string $route, array $filtre): array
{
    $ids = array_column($test->getJson("/api/v1/{$route}?" . http_build_query(['filter' => $filtre]))->assertOk()->json('data'), 'id');
    sort($ids);

    return $ids;
}

test('entreprises : jamais contactée, depuis moins de N jours, a reçu la campagne', function () {
    $m = fsoMonde($this);

    expect(fsoIds($this, 'companies', ['jamais_contactee' => '1']))->toBe([$m['jamais'][0]])
        ->and(fsoIds($this, 'companies', ['contactee_depuis' => '30']))->toBe([$m['recente'][0]])
        ->and(fsoIds($this, 'companies', ['contactee_depuis' => '365']))->toBe([$m['recente'][0], $m['ancienne'][0]])
        ->and(fsoIds($this, 'companies', ['campagne' => $m['B']]))->toBe([$m['ancienne'][0]])
        ->and(fsoIds($this, 'companies', ['jamais_contactee' => '0']))->toHaveCount(3);
});

test('contacts : les mêmes filtres, au niveau de la personne', function () {
    $m = fsoMonde($this);

    expect(fsoIds($this, 'contacts', ['jamais_contactee' => '1']))->toBe([$m['jamais'][1]])
        ->and(fsoIds($this, 'contacts', ['contactee_depuis' => '30']))->toBe([$m['recente'][1]])
        ->and(fsoIds($this, 'contacts', ['campagne' => $m['A']]))->toBe([$m['recente'][1]]);
});

test('valeur incomprise : aucune fiche, jamais un filtre ignoré', function (string $cle, string $valeur) {
    fsoMonde($this);

    expect(fsoIds($this, 'companies', [$cle => $valeur]))->toBe([])->and(fsoIds($this, 'contacts', [$cle => $valeur]))->toBe([]);
})->with([['contactee_depuis', '0'], ['contactee_depuis', '731'], ['contactee_depuis', 'abc'], ['campagne', 'abc']]);

test('un départ au sort incertain compte, et une fiche fusionnée n\'est pas « jamais contactée »', function () {
    $m = fsoMonde($this);
    $incertaine = S::fiche($m);
    S::inscription($m, S::sequence($m, 'Campagne C ZZ'), $incertaine, 'issue_incertaine', '2026-12-10 10:00:00+00');
    WorkspaceContext::set($m['ws']);
    $gardee = F::sansSiren($m['ws'], 'ZZ Jumelle');
    $absorbee = S::fiche($m, F::sansSiren($m['ws'], 'ZZ Jumelle'));
    S::servie($m, S::sequence($m, 'Campagne D ZZ'), $absorbee, '2026-12-01 10:00:00+00');
    app(FusionFiches::class)->fusionner($m['ws'], $gardee, $absorbee[0], Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);

    expect(fsoIds($this, 'companies', ['jamais_contactee' => '1']))->toBe([$m['jamais'][0]])
        ->and(fsoIds($this, 'companies', ['contactee_depuis' => '30']))->toContain($gardee, $incertaine[0], $m['recente'][0]);
});

test('l\'export applique le même filtre que la liste', function () {
    $m = fsoMonde($this);
    $nom = fn (int $id): string => (string) DB::table('companies')->where('id', $id)->value('denomination');
    $csv = $this->get('/api/v1/companies/export?filter[jamais_contactee]=1')->assertOk()->streamedContent();

    expect($csv)->toContain($nom($m['jamais'][0]))->not->toContain($nom($m['recente'][0]))->not->toContain($nom($m['ancienne'][0]));
});

test('les envois d\'un autre espace ne comptent pas', function () {
    $autre = S::monde();
    $loin = S::fiche($autre);
    $seq = S::sequence($autre, 'Campagne X ZZ');
    S::servie($autre, $seq, $loin, '2026-12-05 10:00:00+00');
    $m = fsoMonde($this);

    expect(fsoIds($this, 'companies', ['campagne' => $seq['campagne']]))->toBe([])
        ->and(fsoIds($this, 'companies', ['jamais_contactee' => '1']))->toBe([$m['jamais'][0]]);
});

test('la même personne sous deux fiches est rapprochée, comme dans la colonne « Dernier message »', function () {
    $m = fsoMonde($this);
    $double = S::fiche($m);
    DB::table('contacts')->whereIn('id', [$m['recente'][1], $double[1]])->update(['person_key' => 'zz-meme-personne']);

    expect(fsoIds($this, 'contacts', ['jamais_contactee' => '1']))->toBe([$m['jamais'][1]])
        ->and(fsoIds($this, 'contacts', ['campagne' => $m['A']]))->toContain($m['recente'][1], $double[1]);
});
