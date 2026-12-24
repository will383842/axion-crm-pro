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

function rlFichier(string $nom): string
{
    return (string) file_get_contents(dirname(__DIR__, 4) . '/docs/requetes/' . $nom);
}

/** @return array<string, int> */
function rlCompter(): array
{
    return array_map('intval', (array) DB::selectOne(rlFichier('ne-pas-demarcher-levees.sql')));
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
    if ($levee === 1 || $verifier === 1) {
        expect(NePasDemarcher::exclues($this->ws, [$siren]) === [])->toBe($ouverte === 1 || $verifier === 1);
    }
})->with([
    'STOP seul' => [[['stop', null, '2026-12-01']], [0, 0, 0, 0]],
    'STOP puis levée du site : encore fermée' => [[['stop', null, '2026-12-01'], ['site', RL_LEVEE, '2026-12-02']], [1, 1, 0, 0]],
    'site puis sa levée : ouverte, rien à vérifier' => [[['site', null, '2026-12-01'], ['site', RL_LEVEE, '2026-12-02']], [1, 0, 1, 0]],
    'avant la colonne, exclusion puis levée : à vérifier' => [[['stop', null, '2026-12-01'], ['stop', RL_LEVEE, '2026-12-02']], [1, 0, 1, 1]],
    'A. STOP, puis avant la colonne une fin datée, dépassée depuis : à vérifier, sans être une levée' => [[['stop', null, '2026-11-01'], ['stop', '2026-11-30', '2026-11-02']], [0, 0, 0, 1]],
    'B. STOP levé avant la colonne, puis le site exclut et lève de nouveau : à vérifier' => [[['stop', null, '2026-11-01'], ['stop', RL_LEVEE, '2026-11-02'], ['site', null, '2026-12-01'], ['site', RL_LEVEE, '2026-12-02']], [1, 0, 1, 1]],
    'C. STOP, puis avant la colonne une fin au jour même de la réception : à vérifier' => [[['stop', null, '2026-11-01'], ['stop', '2026-11-02', '2026-11-02']], [0, 0, 0, 1]],
    'STOP levé avant la colonne, puis étendu de nouveau : plus rien à vérifier' => [[['stop', null, '2026-11-01'], ['stop', RL_LEVEE, '2026-11-02'], ['stop', null, '2026-12-01'], ['site', RL_LEVEE, '2026-12-02']], [1, 1, 0, 0]],
    'levée puis STOP : la dernière ligne n’est pas une levée' => [[['stop', RL_LEVEE, '2026-12-01'], ['stop', null, '2026-12-02']], [0, 0, 0, 0]],
    'exclusion datée arrivée à son terme : pas une levée' => [[['site', '2026-01-31', '2026-01-01']], [0, 0, 0, 0]],
    'fin le jour même de la réception : pas une levée' => [[['site', '2026-01-01', '2026-01-01']], [0, 0, 0, 0]],
    'levée du SIREN, un établissement ferme encore' => [[['site', null, '2026-12-01', '00011'], ['site', RL_LEVEE, '2026-12-02']], [1, 1, 0, 0]],
]);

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
    expect(rlFichier('ne-pas-demarcher-levees-MODE-D-EMPLOI.md'))->toContain('BEGIN READ ONLY;')->toContain('SET LOCAL row_security = off;')->toContain('ON_ERROR_STOP on');
});
