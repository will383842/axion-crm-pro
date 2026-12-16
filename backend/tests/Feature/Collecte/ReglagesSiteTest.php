<?php

use App\Crm\Collecte\ReglagesSite;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-40 — réglages PAR SITE sur collecte_sites (V1-35). Données inventées (exemple.test).
 * Les écritures sont rejouées sous le rôle applicatif (RLS) ET sous le propriétaire.
 */
uses(TestCase::class, RefreshDatabase::class);

function rsEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Rs', 'slug' => 'rs-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function rsSite(string $ws): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => $ws, 'domaine' => 'site-' . Str::lower(Str::random(8)) . '.exemple.test']);

    return $id;
}

/** Exécute $f sous le rôle applicatif (mode `app`) ou propriétaire, dans une transaction validée. */
function rsSous(string $mode, string $ws, Closure $f): mixed
{
    return DB::transaction(function () use ($mode, $ws, $f) {
        if ($mode === 'app') {
            WorkspaceContext::set($ws);
            DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
        }

        try {
            return $f();
        } finally {
            // RefreshDatabase garde tout dans une transaction : SET LOCAL ROLE survivrait au point de sauvegarde.
            DB::statement('RESET ROLE');
        }
    });
}

test('1 un site neuf respecte robots.txt par défaut, sans clic', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $r = (new ReglagesSite)->lire($ws, $site);

    expect($r['respect_robots'])->toBeTrue()
        ->and($r['clic_autorise'])->toBeFalse()
        ->and($r['jours'])->toBe([1, 2, 3, 4, 5])
        ->and(ReglagesSite::DEFAUTS['respect_robots'])->toBeTrue();
    foreach (ReglagesSite::DEFAUTS as $champ => $valeur) {
        expect($r[$champ])->toBe($valeur, $champ);
    }
});

test('2 un changement écrit le réglage ET une ligne audit_logs avec avant/après', function (string $mode) {
    $ws = rsEspace();
    $site = rsSite($ws);
    $avantAudit = DB::table('audit_logs')->count();

    $res = rsSous($mode, $ws, fn () => (new ReglagesSite)->modifier($ws, $site, ['respect_robots' => false, 'delai_ms' => 5000, 'jours' => [6, 1]]));

    expect($res['statut'])->toBe('modifie')
        ->and($res['avant'])->toBe(['respect_robots' => true, 'delai_ms' => 3000, 'jours' => [1, 2, 3, 4, 5]])
        ->and($res['apres'])->toBe(['respect_robots' => false, 'delai_ms' => 5000, 'jours' => [1, 6]])
        ->and(DB::table('audit_logs')->count())->toBe($avantAudit + 1);

    $ligne = DB::table('audit_logs')->where('id', $res['audit_id'])->first();
    expect($ligne->workspace_id)->toBe($ws)
        ->and($ligne->event_type)->toBe('REGLAGES_SITE')
        ->and($ligne->path)->toContain('collecte/sites/' . $site . '/reglages')
        ->and($ligne->path)->toContain('respect_robots: true -> false')
        ->and($ligne->path)->toContain('delai_ms: 3000 -> 5000')
        ->and($ligne->payload_hash)->toMatch('/^[0-9a-f]{64}$/');

    $relu = (new ReglagesSite)->lire($ws, $site);
    expect($relu['respect_robots'])->toBeFalse()->and($relu['delai_ms'])->toBe(5000)->and($relu['jours'])->toBe([1, 6]);
})->with(['app', 'proprio']);

test('3 sans changement réel : rien écrit, aucun audit', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $n = DB::table('audit_logs')->count();

    $res = (new ReglagesSite)->modifier($ws, $site, ['respect_robots' => true, 'jours' => [5, 4, 3, 2, 1]]);

    expect($res['statut'])->toBe('inchange')->and(DB::table('audit_logs')->count())->toBe($n);
});

test('4 valeur hors bornes : motif PAR CHAMP, jamais de verdict rouge, rien écrit', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $n = DB::table('audit_logs')->count();

    $res = (new ReglagesSite)->modifier($ws, $site, [
        'delai_ms' => 500, 'concurrence' => 3, 'plage_horaire' => '19:00-09:00', 'jours' => [0, 8],
        'statut' => 'rouge', 'respect_robots' => 'non', 'cgu_lues_le' => '2026-02-30', 'actif' => true, 'decision_ref' => 'D1',
    ]);

    expect($res['statut'])->toBe('invalide')
        ->and(array_keys($res['erreurs']))->toEqualCanonicalizing(['delai_ms', 'concurrence', 'plage_horaire', 'jours', 'statut', 'respect_robots', 'cgu_lues_le', 'actif', 'decision_ref'])
        ->and(json_encode($res))->not->toContain('"rouge"')
        ->and(ReglagesSite::STATUTS)->not->toContain('rouge')
        ->and(DB::table('audit_logs')->count())->toBe($n)
        ->and((new ReglagesSite)->lire($ws, $site)['delai_ms'])->toBe(3000);
});

test('5 site d\'un autre espace : introuvable, rien écrit', function (string $mode) {
    $ws = rsEspace();
    $autre = rsEspace();
    $site = rsSite($autre);

    $res = rsSous($mode, $ws, fn () => (new ReglagesSite)->modifier($ws, $site, ['respect_robots' => false]));

    expect($res['statut'])->toBe('introuvable')
        ->and((new ReglagesSite)->lire($autre, $site)['respect_robots'])->toBeTrue();
})->with(['app', 'proprio']);

test('6 si l\'audit échoue, le changement de réglage est annulé', function () {
    $ws = rsEspace();
    $site = rsSite($ws);
    $panne = new class extends AuditHashChain
    {
        public function record(array $row): int
        {
            throw new RuntimeException('audit indisponible');
        }
    };

    expect(fn () => (new ReglagesSite($panne))->modifier($ws, $site, ['respect_robots' => false]))
        ->toThrow(RuntimeException::class, 'audit indisponible');
    expect((new ReglagesSite)->lire($ws, $site)['respect_robots'])->toBeTrue();
});
