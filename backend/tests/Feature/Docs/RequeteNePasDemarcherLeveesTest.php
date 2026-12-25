<?php

/**
 * Requête de lecture « dernière ligne = levée » de la liste à ne pas démarcher : exécutée sur des lignes fictives, comparée à la règle
 * réelle (`NePasDemarcher::exclues`), et incapable d'écrire.
 */

use App\Crm\NePasDemarcher\NePasDemarcher;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RL_LEVEE = '2020-01-01';

/** Les histoires où un STOP a été annulé : [origine, fin, jour de réception]. D, E et F restent fermées pour l'instant. */
const RL_ANNULES = [
    'A. fin datée d’avant la colonne, dépassée depuis' => [['stop', null, '2026-11-01'], ['stop', '2026-11-30', '2026-11-02']],
    'B. levé, puis le site exclut et lève de nouveau' => [['stop', null, '2026-11-01'], ['stop', RL_LEVEE, '2026-11-02'], ['site', null, '2026-12-01'], ['site', RL_LEVEE, '2026-12-02']],
    'C. fin au jour même de la réception' => [['stop', null, '2026-11-01'], ['stop', '2026-11-02', '2026-11-02']],
    'D. fin datée d’avant la colonne, encore à venir' => [['stop', null, '2026-11-01'], ['stop', '2099-01-31', '2026-11-02']],
    'E. levé, puis exclu par le site jusqu’à une date' => [['stop', null, '2026-11-01'], ['stop', RL_LEVEE, '2026-11-02'], ['site', '2099-01-31', '2026-12-01']],
    'F. levé, puis exclu par le site sans fin' => [['stop', null, '2026-11-01'], ['stop', RL_LEVEE, '2026-11-02'], ['site', null, '2026-12-01']],
];

function rlFichier(string $nom): string
{
    return (string) file_get_contents(dirname(__DIR__, 4) . '/docs/requetes/' . $nom);
}

/** @return array<string, int> */
function rlCompter(): array
{
    return array_map('intval', (array) DB::selectOne(rlFichier('ne-pas-demarcher-levees.sql')));
}

/** @return list<string> les SIREN à regarder, par le `SELECT` de remplacement donné dans le mode d'emploi */
function rlListe(): array
{
    $sql = rlFichier('ne-pas-demarcher-levees.sql');
    expect(preg_match('/^SELECT siren FROM par_siren .*;$/m', rlFichier('ne-pas-demarcher-levees-MODE-D-EMPLOI.md'), $m))->toBe(1);

    return array_map(static fn (stdClass $l): string => (string) $l->siren, DB::select(substr($sql, 0, (int) strrpos($sql, 'SELECT count(*)')) . $m[0]));
}

/**
 * Toutes les suites de 1 à `$max` éléments.
 *
 * @template T
 *
 * @param  list<T>  $elements
 * @return list<list<T>>
 */
function rlSuites(array $elements, int $max): array
{
    $toutes = $rang = array_map(static fn (mixed $e): array => [$e], $elements);
    for ($i = 1; $i < $max; $i++) {
        $suivant = [];
        foreach ($rang as $debut) {
            foreach ($elements as $e) {
                $suivant[] = [...$debut, $e];
            }
        }
        $toutes = [...$toutes, ...$rang = $suivant];
    }

    return $toutes;
}

/** Écrit des lignes [origine, fin, jour de réception, SIRET facultatif] pour un SIREN, dans l'ordre donné. */
function rlLignes(string $ws, string $siren, array $lignes): void
{
    foreach ($lignes as [$origine, $fin, $recu, $siret]) {
        DB::table('entreprises_ne_pas_demarcher')->insert(['workspace_id' => $ws, 'siren' => $siren, 'siret' => $siret, 'fin_le' => $fin,
            'origine' => $origine, 'recu_le' => $recu . ' 12:00:00+00', 'empreinte' => NePasDemarcher::empreinte($siren, $siret, $fin)]);
    }
}

beforeEach(function () {
    $this->ws = F::espace('zz-levees');
    $this->autre = F::espace('zz-levees-autre');
});

test('table vide : des zéros, pas une erreur', function () {
    expect(rlCompter())->toBe(['sirens_connus' => 0, 'derniere_ligne_levee' => 0, 'dont_encore_fermees' => 0, 'dont_ouvertes' => 0, 'a_verifier' => 0]);
});

test('chaque histoire tombe dans le bon compte, et « ouverte » dit la même chose que la règle réelle', function (array $lignes, array $attendu) {
    $siren = '123456782';
    rlLignes($this->ws, $siren, array_map(static fn (array $l): array => [$l[0], $l[1], $l[2], isset($l[3]) ? $siren . $l[3] : null], $lignes));
    [$levee, $fermee, $ouverte, $verifier] = $attendu;
    expect(rlCompter())->toBe(['sirens_connus' => 1, 'derniere_ligne_levee' => $levee, 'dont_encore_fermees' => $fermee, 'dont_ouvertes' => $ouverte, 'a_verifier' => $verifier]);
    if ($levee === 1) {
        expect(NePasDemarcher::exclues($this->ws, [$siren]) === [])->toBe($ouverte === 1);
    }
    expect(NePasDemarcher::stopEnVigueur($siren))->toBe($verifier === 0 && in_array(['stop', null], array_map(static fn (array $l): array => [$l[0], $l[1]], $lignes), true));
})->with([
    'STOP seul' => [[['stop', null, '2026-12-01']], [0, 0, 0, 0]],
    'STOP puis levée du site : encore fermée' => [[['stop', null, '2026-12-01'], ['site', RL_LEVEE, '2026-12-02']], [1, 1, 0, 0]],
    'site puis sa levée : ouverte, rien à vérifier' => [[['site', null, '2026-12-01'], ['site', RL_LEVEE, '2026-12-02']], [1, 0, 1, 0]],
    'avant la colonne, exclusion puis levée : à vérifier' => [[['stop', null, '2026-12-01'], ['stop', RL_LEVEE, '2026-12-02']], [1, 0, 1, 1]],
    'STOP levé avant la colonne, puis étendu de nouveau : plus rien à vérifier' => [[['stop', null, '2026-11-01'], ['stop', RL_LEVEE, '2026-11-02'], ['stop', null, '2026-12-01'], ['site', RL_LEVEE, '2026-12-02']], [1, 1, 0, 0]],
    'levée puis STOP : la dernière ligne n’est pas une levée' => [[['stop', RL_LEVEE, '2026-12-01'], ['stop', null, '2026-12-02']], [0, 0, 0, 0]],
    'exclusion datée arrivée à son terme : pas une levée' => [[['site', '2026-01-31', '2026-01-01']], [0, 0, 0, 0]],
    'fin le jour même de la réception : pas une levée' => [[['site', '2026-01-01', '2026-01-01']], [0, 0, 0, 0]],
    'levée du SIREN, un établissement ferme encore' => [[['site', null, '2026-12-01', '00011'], ['site', RL_LEVEE, '2026-12-02']], [1, 1, 0, 0]],
]);

test('STOP annulé : à vérifier, même si l’entreprise est encore fermée aujourd’hui', function (array $lignes) {
    rlLignes($this->ws, '123456782', array_map(static fn (array $l): array => [...$l, null], $lignes));
    expect(rlCompter()['a_verifier'])->toBe(1)->and(rlListe())->toBe(['123456782'])
        ->and(NePasDemarcher::stopEnVigueur('123456782'))->toBeFalse();
})->with(array_map(static fn (array $l): array => [$l], RL_ANNULES));

test('famille entière : la requête suit `stopEnVigueur` sur toutes les suites de lignes et toutes les combinaisons de A à F', function (bool $memeInstant) {
    // Chaque sorte de ligne possible, puis toutes leurs suites de 1 à 3 lignes ; et A à F, seules ou enchaînées par 2 et par 3.
    $sortes = [];
    foreach (['stop', 'site'] as $origine) {
        foreach ([null, RL_LEVEE, '2026-11-15', '2099-01-31'] as $fin) {
            $sortes[] = [$origine, $fin, false];
        }
    }
    array_push($sortes, ['site', null, true], ['site', RL_LEVEE, true], ['stop', null, true], ['stop', RL_LEVEE, true]);
    $histoires = [...rlSuites($sortes, 3), ...array_map(static fn (array $s): array => array_merge(...$s), rlSuites(array_values(RL_ANNULES), 3))];

    $lignes = $avecStop = [];
    foreach ($histoires as $n => $histoire) {
        $siren = (string) (100000000 + $n);
        foreach ($histoire as $rang => $l) {
            $siret = $l[2] === true ? $siren . '00011' : null;
            // Un espace sur deux : la règle vaut tous espaces confondus. Au même instant, seul l'identifiant départage.
            // Il est tiré de l'histoire et du rang : il départage dans les deux sens, et les comptes sont les mêmes à chaque passage.
            $lignes[] = ['id' => md5("{$n}-{$rang}"), 'workspace_id' => $rang % 2 === 0 ? $this->ws : $this->autre, 'siren' => $siren, 'siret' => $siret, 'fin_le' => $l[1], 'origine' => $l[0],
                'recu_le' => '2026-11-15 12:00:' . sprintf('%02d', $memeInstant ? 0 : $rang) . '+00', 'empreinte' => NePasDemarcher::empreinte($siren, $siret, $l[1])];
            if ($l[0] === 'stop' && $l[1] === null && $siret === null) {
                $avecStop[$siren] = true;
            }
        }
    }
    foreach (array_chunk($lignes, 1000) as $lot) {
        DB::table('entreprises_ne_pas_demarcher')->insert($lot);
    }

    $avecStop = array_map('strval', array_keys($avecStop));
    $enVigueur = array_map('strval', array_keys(NePasDemarcher::stopsEnVigueur($avecStop)));
    $attendus = array_values(array_diff($avecStop, $enVigueur));
    $liste = rlListe();
    expect($liste)->toBe($attendus)->and(rlCompter()['a_verifier'])->toBe(count($attendus))
        ->and(count($attendus))->toBeGreaterThan(200)->and(count($enVigueur))->toBeGreaterThan(200);
    // Ce que vaut un zéro : une entreprise qui a eu un STOP et n'est pas dans la liste reste fermée, à n'importe quelle date.
    expect(array_diff($avecStop, $liste, array_map('strval', array_keys(NePasDemarcher::exclues($this->ws, $avecStop, '2999-01-01')))))->toBe([]);
})->with(['dans l’ordre' => [false], 'au même instant' => [true]]);

test('tous espaces confondus, un SIREN compte une fois', function () {
    rlLignes($this->ws, '123456782', [['stop', null, '2026-12-01', null]]);
    rlLignes($this->autre, '123456782', [['stop', RL_LEVEE, '2026-12-02', null]]);
    rlLignes($this->autre, '222222226', [['stop', null, '2026-12-01', null]]);
    expect(rlCompter())->toBe(['sirens_connus' => 2, 'derniere_ligne_levee' => 1, 'dont_encore_fermees' => 0, 'dont_ouvertes' => 1, 'a_verifier' => 1]);
});

test('lecture seule : elle passe en transaction READ ONLY', function () {
    DB::statement('SET TRANSACTION READ ONLY');
    expect(rlCompter()['sirens_connus'])->toBe(0);
});

test('avec row_security = off, le rôle cloisonné reçoit une erreur, jamais un faux zéro', function () {
    rlLignes($this->ws, '123456782', [['stop', null, '2026-12-01', null]]);
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    expect(rlCompter()['sirens_connus'])->toBe(0);
    DB::statement('SET LOCAL row_security = off');
    expect(fn () => DB::transaction(fn () => rlCompter()))->toThrow(QueryException::class, 'row-level security');
    expect(rlFichier('ne-pas-demarcher-levees-MODE-D-EMPLOI.md'))->toContain('BEGIN READ ONLY;')->toContain('SET LOCAL row_security = off;')->toContain('ON_ERROR_STOP on')->toContain("SET LOCAL statement_timeout = '60s';");
});
