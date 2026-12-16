<?php

use App\Envoi\Depot\DepotSocleDb;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** ENV-PLAFOND — butée en base v2 : plafond dur lu dans `envoi_reglages`, défaut 300, jamais plus de 5000. Base réelle ; aucun envoi. */
beforeEach(function () {
    $this->ws = F::espace('zz-dur');
    $this->depot = new DepotSocleDb;
    $this->jour = new DateTimeImmutable('2026-11-17 12:00:00', new DateTimeZone('Europe/Paris'));
    WorkspaceContext::set($this->ws);
    $this->poserDur = fn (string $v) => DB::table('envoi_reglages')->insert(['workspace_id' => $this->ws, 'cle' => 'plafond.dur_max', 'valeur' => $v, 'auteur' => 'test']);
    $this->place = fn (): int => (int) (DB::table('envoi_compteur_espace')->where('workspace_id', $this->ws)->where('jour', '2026-11-17')->value('n') ?? 0);
    $this->semer = fn (int $n) => DB::table('envoi_compteur_espace')->insert(['workspace_id' => $this->ws, 'jour' => '2026-11-17', 'n' => $n]);
});

afterEach(function () {
    try {
        WorkspaceContext::clear();
    } catch (Throwable) {
    }
});

test('sans ligne : la base refuse la 301e réservation même si le code demande 5000 (défaut inchangé)', function () {
    ($this->semer)(300);
    expect($this->depot->plafondDur($this->ws))->toBe(300)
        ->and($this->depot->reserverPlaceEspace($this->ws, $this->jour, 5000))->toBeFalse()
        ->and(($this->place)())->toBe(300);
});

test('plafond dur posé à 5000 : la 301e passe, la 5001e est refusée par la base', function () {
    ($this->poserDur)('5000');
    ($this->semer)(300);
    expect($this->depot->plafondDur($this->ws))->toBe(5000)
        ->and($this->depot->reserverPlaceEspace($this->ws, $this->jour, 5000))->toBeTrue()
        ->and(($this->place)())->toBe(301);
    DB::table('envoi_compteur_espace')->where('workspace_id', $this->ws)->update(['n' => 5000]);
    expect($this->depot->reserverPlaceEspace($this->ws, $this->jour, 5000))->toBeFalse()->and(($this->place)())->toBe(5000);
});

test('ligne à 99999 : la butée reste 5000', function () {
    ($this->poserDur)('99999');
    ($this->semer)(5000);
    expect($this->depot->plafondDur($this->ws))->toBe(5000)->and($this->depot->reserverPlaceEspace($this->ws, $this->jour, 99999))->toBeFalse();
});

test('ligne illisible, nulle ou négative : retour à 300', function (string $v) {
    ($this->poserDur)($v);
    ($this->semer)(300);
    expect($this->depot->plafondDur($this->ws))->toBe(300)->and($this->depot->reserverPlaceEspace($this->ws, $this->jour, 5000))->toBeFalse();
})->with(['abc', '0', '-5', '12.5', '']);

test('le plafond demandé resserre : plafond 10 sur dur 5000 = 11e refusée', function () {
    ($this->poserDur)('5000');
    ($this->semer)(10);
    expect($this->depot->reserverPlaceEspace($this->ws, $this->jour, 10))->toBeFalse();
});

test('l\'ancienne fonction reste intacte : butée fixe à 300 malgré une ligne à 5000', function () {
    ($this->poserDur)('5000');
    ($this->semer)(300);
    $r = DB::selectOne('SELECT envoi_compteur_espace_reserver(?::uuid, ?::date, ?::int) AS r', [$this->ws, '2026-11-17', 5000]);
    expect((bool) $r->r)->toBeFalse();
});
