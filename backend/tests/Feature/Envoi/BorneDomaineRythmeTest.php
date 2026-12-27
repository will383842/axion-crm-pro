<?php

/**
 * Suites de #1328 : le rythme annoncé compte le plafond global et celui de l'IP, n'est pas relu pour chaque boîte et chaque jour,
 * et une lecture en échec rend « inconnu » sans faire tomber l'écran. Données inventées.
 */

use App\Envoi\Campagnes\BorneDomaine;
use App\Envoi\Chauffe\DepotIps;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-11-10 09:00:00');
    config(['envoi.plafond_jour' => 300, 'envoi.plafond_global_jour' => 300]);
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'Rythme', 'slug' => 'rythme-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    AccordFeuVert::sortirDesTemoins($this->ws);
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => 'exemple.test', 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
    $this->boites = array_map(function (string $nom): string {
        $id = (string) Str::uuid();
        WorkspaceContext::run($this->ws, fn () => DB::table('envoi_boites')->insert(['id' => $id, 'workspace_id' => $this->ws, 'adresse' => "{$nom}@exemple.test",
            'hote' => 'smtp.exemple.test', 'port' => 587, 'identifiants_chiffres' => 'x', 'limite_jour' => 20]));

        return $id;
    }, ['a', 'b', 'c']);
});

afterEach(fn () => Carbon::setTestNow());

function bdrRythme(string $ws, array $boites, int $nombre = 20): ?array
{
    return app(BorneDomaine::class)->rythme($ws, $boites, now()->toDateTimeImmutable(), $nombre);
}

test('trois boîtes neuves : 30 par jour sans autre borne', function () {
    expect(bdrRythme($this->ws, $this->boites)['par_jour'])->toBe(30);
});

test('le plafond global borne le rythme', function () {
    config(['envoi.plafond_global_jour' => 7]);

    expect(bdrRythme($this->ws, $this->boites)['par_jour'])->toBe(7);
});

test('le plafond de l’IP du domaine borne le rythme', function () {
    $depot = app(DepotIps::class);
    $depot->ajouter($this->ws, '192.0.2.10', 'prospection', 'test');
    $depot->lier($this->ws, 'exemple.test', '192.0.2.10', 'test');
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_chauffe_reculs')->insert([
        'workspace_id' => $this->ws, 'ressource_type' => 'ip', 'ressource' => '192.0.2.10', 'motif' => 'test', 'auteur' => 'test', 'date_recul' => '2026-11-10',
    ]));

    expect(bdrRythme($this->ws, $this->boites)['par_jour'])->toBe(20);
});

test('les lectures ne se répètent pas à chaque jour estimé', function () {
    $compter = function (int $nombre): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        bdrRythme($this->ws, $this->boites, $nombre);
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    $compter(1); // mémoires chaudes

    expect($compter(20))->toBe($compter(1));
});

test('une lecture en échec rend « inconnu », sans erreur', function () {
    DB::listen(function ($q) {
        if (str_contains($q->sql, 'envoi_chauffe_reculs')) {
            throw new RuntimeException('panne simulée');
        }
    });

    expect(bdrRythme($this->ws, $this->boites))->toBeNull();
});
