<?php

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Sollicitations\EnsembleSollicite;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\SollicitationsFixtures as S;
use Tests\TestCase;

/* Filtres « jamais contactée », « contactée depuis moins de N jours », « a reçu la campagne X » : liste ET export. Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(fn () => Carbon::setTestNow('2026-12-15T12:00:00Z'));
afterEach(function () {
    Carbon::setTestNow();
    [EnsembleSollicite::$petit, EnsembleSollicite::$delaiPageMs, EnsembleSollicite::$grandeTable] = [50_000, 4_000, 300_000];
});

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

/** Les trois listes et l'export. */
const FSO_LISTES = ['companies', 'contacts', 'crm/contacts-hub'];

function fsoConsole(array $m): void
{
    config(['crm.console_v2' => true, 'crm.ingest.business_workspace' => DB::table('workspaces')->where('id', $m['ws'])->value('slug')]);
}

test('valeur incomprise : les listes et l\'export disent pourquoi, jamais une liste vide muette', function (string $cle, string $valeur, string $dit) {
    fsoConsole(fsoMonde($this));
    foreach (FSO_LISTES as $route) {
        $lu = $this->getJson("/api/v1/{$route}?" . http_build_query(['filter' => [$cle => $valeur]]))->assertOk()->json();
        expect($lu['data'])->toBe([])->and($lu['indice'])->toBe('filtre_refuse')->and($lu['message'])->toContain($dit)->and($lu['meta']['total'] ?? null)->toBeNull();
    }
    $this->getJson('/api/v1/companies/export?' . http_build_query(['filter' => [$cle => $valeur]]))->assertStatus(422)->assertJsonPath('message', $lu['message']);
})->with([['contactee_depuis', 'abc', 'de 1 à 730'], ['contactee_depuis', '731', 'de 1 à 730'], ['campagne', 'abc', 'campagne'], ['jamais_contactee', 'peut-être', 'Jamais contactée']]);

test('Envoi non actif pour l\'espace : un filtre d\'envoi ne lit rien et le dit', function () {
    $m = fsoMonde($this);
    fsoConsole($m);
    DB::table('workspaces')->where('id', $m['ws'])->update(['settings' => '{}']);
    $lectures = 0;
    DB::listen(function ($requete) use (&$lectures) {
        $lectures += preg_match('/envoi_(registre_envois|inscriptions|sequences|campagnes)/', $requete->sql);
    });
    foreach (FSO_LISTES as $route) {
        foreach ([['jamais_contactee' => '1'], ['contactee_depuis' => '30'], ['campagne' => $m['A']]] as $filtre) {
            $lu = $this->getJson("/api/v1/{$route}?" . http_build_query(['filter' => $filtre]))->assertOk()->json();
            expect($lu['data'])->toBe([])->and($lu['message'])->toContain('ne sont pas ouverts');
        }
        $this->getJson("/api/v1/{$route}?filter[jamais_contactee]=")->assertOk()->assertJsonMissingPath('indice');
    }
    expect($lectures)->toBe(0);
});

test('« moins de N jours » se compte au calendrier de Paris : N jours pile n\'en est pas', function (string $maintenant, string $parti, int $jours, bool $dedans) {
    Carbon::setTestNow($maintenant);
    $m = S::monde();
    $fiche = S::fiche($m);
    S::servie($m, S::sequence($m, 'Campagne ZZ'), $fiche, $parti);
    $this->actingAs(S::utilisateur($m, 'owner'));

    expect(fsoIds($this, 'companies', ['contactee_depuis' => $jours]))->toBe($dedans ? [$fiche[0]] : [])
        ->and(fsoIds($this, 'contacts', ['contactee_depuis' => $jours]))->toBe($dedans ? [$fiche[1]] : []);
})->with([
    '30 jours pile (15 nov. pour un 15 déc.)' => ['2026-12-15T12:00:00Z', '2026-11-15 12:00:00+00', 30, false],
    '29 jours, premier instant du 16 nov. à Paris' => ['2026-12-15T12:00:00Z', '2026-11-15 23:00:00+00', 30, true],
    'dernier instant du 15 nov. à Paris' => ['2026-12-15T12:00:00Z', '2026-11-15 22:59:59+00', 30, false],
    'il est déjà demain à Paris, pas encore en UTC' => ['2026-12-15T23:30:00Z', '2026-11-16 12:00:00+00', 30, false],
    'aujourd\'hui, 1 jour' => ['2026-12-15T12:00:00Z', '2026-12-15 00:30:00+01', 1, true],
    'heure d\'été traversée' => ['2026-11-01T12:00:00Z', '2026-10-03 00:30:00+02', 30, true],
]);

test('peu ou beaucoup de fiches sollicitées : les deux façons de lire rendent les mêmes fiches, liste et export', function (int $petit) {
    EnsembleSollicite::$petit = $petit;
    $m = fsoMonde($this);
    WorkspaceContext::set($m['ws']);
    // Trois fiches fusionnées de proche en proche ; seule la première absorbée a été servie, sous une personne qui a une seconde fiche.
    $chaine = [F::sansSiren($m['ws'], 'ZZ Jumelle'), F::sansSiren($m['ws'], 'ZZ Jumelle'), F::sansSiren($m['ws'], 'ZZ Jumelle')];
    $servie = S::fiche($m, $chaine[2]);
    S::servie($m, ['sequence' => DB::table('envoi_sequences')->where('campagne_id', $m['A'])->value('id'), 'campagne' => $m['A']], $servie, '2026-12-14 10:00:00+00');
    $double = S::fiche($m);
    DB::table('contacts')->whereIn('id', [$servie[1], $double[1]])->update(['person_key' => 'zz-meme']);
    app(FusionFiches::class)->fusionner($m['ws'], $chaine[1], $chaine[2], Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);
    app(FusionFiches::class)->fusionner($m['ws'], $chaine[0], $chaine[1], Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL);
    $incertaine = S::fiche($m);
    S::inscription($m, S::sequence($m, 'Campagne C ZZ'), $incertaine, 'issue_incertaine', '2026-12-10 10:00:00+00');

    expect(fsoIds($this, 'companies', ['jamais_contactee' => '1']))->toBe([$m['jamais'][0], $double[0]])
        ->and(fsoIds($this, 'companies', ['contactee_depuis' => '30']))->toBe([$m['recente'][0], $chaine[0], $incertaine[0]])
        ->and(fsoIds($this, 'companies', ['campagne' => $m['A']]))->toBe([$m['recente'][0], $chaine[0]])
        ->and(fsoIds($this, 'companies', ['campagne' => $m['A'], 'contactee_depuis' => '5']))->toBe([$chaine[0]])
        ->and(fsoIds($this, 'contacts', ['jamais_contactee' => '1']))->toBe([$m['jamais'][1]])
        ->and(fsoIds($this, 'contacts', ['contactee_depuis' => '30']))->toBe([$m['recente'][1], $servie[1], $double[1], $incertaine[1]])
        ->and(fsoIds($this, 'contacts', ['campagne' => $m['A']]))->toBe([$m['recente'][1], $servie[1], $double[1]]);

    foreach ([['jamais_contactee' => '1'], ['contactee_depuis' => '30'], ['campagne' => $m['A']]] as $filtre) {
        $noms = DB::table('companies')->whereIn('id', fsoIds($this, 'companies', $filtre))->orderBy('id')->pluck('denomination')->all();
        $lignes = array_slice(explode("\n", trim($this->get('/api/v1/companies/export?' . http_build_query(['filter' => $filtre]))->assertOk()->streamedContent())), 1);
        $exportes = array_map(static fn (string $l): string => (string) str_getcsv($l)[1], $lignes);
        sort($noms);
        sort($exportes);
        expect($exportes)->toBe($noms);
    }
})->with(['peu : par leurs numéros' => [50_000], 'beaucoup : fiche par fiche' => [0]]);

test('avec les filtres existants : tous les critères s\'appliquent', function () {
    $m = fsoMonde($this);
    DB::table('companies')->where('id', $m['ancienne'][0])->update(['department_code' => '38']);

    expect(fsoIds($this, 'companies', ['contactee_depuis' => '365', 'department_code' => '38']))->toBe([$m['ancienne'][0]])
        ->and(fsoIds($this, 'companies', ['jamais_contactee' => '1', 'department_code' => '38']))->toBe([]);
});

test('liste trop longue à lire : le délai est borné, l\'écran reçoit un conseil, pas une panne', function (string $route) {
    fsoMonde($this);
    // Table dite grande, tout l'ensemble dit nombreux : la page se lit fiche par fiche, et ici elle dépasse son délai.
    [EnsembleSollicite::$petit, EnsembleSollicite::$grandeTable] = [0, -2];
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_contains($sql, 'EXISTS (SELECT 1 FROM envoi_') && str_contains($sql, 'limit')) {
            throw new QueryException('pgsql', $sql, [], new PDOException('canceling statement due to statement timeout'));
        }
    });
    $lu = $this->getJson("/api/v1/{$route}?filter[contactee_depuis]=30")->assertOk()->json();

    expect($lu['message'])->toContain('trop longue')->and($lu['indice'])->toBe('filtre_refuse')->and($lu['meta']['total'])->toBeNull()->and($lu)->not->toHaveKey('degraded');
})->with(['companies', 'contacts']);

test('le délai court ne vaut que pour cette lecture', function () {
    EnsembleSollicite::$delaiPageMs = 50;
    $avant = DB::scalar("SELECT current_setting('statement_timeout')");
    expect(fn () => EnsembleSollicite::lirePage(true, fn () => DB::select('SELECT pg_sleep(1)')))->toThrow(QueryException::class)
        ->and(DB::scalar("SELECT current_setting('statement_timeout')"))->toBe($avant)
        ->and(EnsembleSollicite::lirePage(true, fn () => DB::scalar("SELECT current_setting('statement_timeout')")))->toBe('50ms')
        ->and(DB::scalar("SELECT current_setting('statement_timeout')"))->toBe($avant);
});
