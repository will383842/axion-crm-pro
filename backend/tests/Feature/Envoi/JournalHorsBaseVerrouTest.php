<?php

/** Verrou du journal hors base, entre VRAIS processus : un processus figé ne bloque pas les envois sans fin, et aucune ligne n'est perdue. */

use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Restauration\JournalOccupe;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class)->group('envoi');

const JV_SIGSTOP = 19;
const JV_SIGCONT = 18;
const JV_SIGKILL = 9;

beforeEach(function () {
    $this->dossier = sys_get_temp_dir() . '/axion-verrou-' . Str::random(12);
    mkdir($this->dossier);
    config(['envoi.hors_base_dossier' => $this->dossier, 'envoi.journal_verrou_secondes' => 1]);
    $this->procs = [];
});

afterEach(function () {
    foreach ($this->procs as $p) {
        if (is_resource($p[0])) {
            proc_terminate($p[0], JV_SIGKILL);
            proc_close($p[0]);
        }
    }
    array_map(unlink(...), glob($this->dossier . '/*') ?: []);
    rmdir($this->dossier);
});

/** @return array{0: resource, 1: array<int, resource>} */
function jvLancer(object $t, string ...$arguments): array
{
    $p = proc_open([PHP_BINARY, base_path('tests/Support/verrou-journal.php'), ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path(), array_merge(getenv(), ['APP_ENV' => 'testing']));

    return $t->procs[] = [$p, $tubes];
}

/** Un processus prend le verrou du journal ; rendu une fois le verrou tenu. */
function jvTenir(object $t, string $secondes = '600'): mixed
{
    $p = jvLancer($t, 'tenir', $t->dossier, $secondes);
    for ($i = 0; $i < 1000 && ! file_exists($t->dossier . '/tenu'); $i++) {
        usleep(10_000);
        clearstatcache();
    }
    expect(file_exists($t->dossier . '/tenu'))->toBeTrue();

    return $p[0];
}

/** @return array{notees: int, erreur: ?string, message: ?string, secondes: float}|null null : toujours bloqué après 15 s */
function jvFinir(array $proc): ?array
{
    for ($i = 0; $i < 1500 && proc_get_status($proc[0])['running']; $i++) {
        usleep(10_000);
    }
    if (proc_get_status($proc[0])['running']) {
        return null;
    }

    return json_decode((string) stream_get_contents($proc[1][1]), true);
}

/** @return list<string> tentatives lisibles du journal */
function jvLues(): array
{
    $lues = [];
    $illisibles = app(JournalHorsBase::class)->lire(function (string $type, array $d) use (&$lues): void {
        $type === 'refus' && $lues[] = $d['tentative'];
    });
    expect($illisibles)->toBe(0);

    return $lues;
}

test('un processus figé garde le verrou : l’autre s’arrête au délai, erreur claire, rien d’écrit ; le figé tué, tout repart', function () {
    $tenant = jvTenir($this);
    proc_terminate($tenant, JV_SIGSTOP); // ni mort ni vivant : le système ne rend pas son verrou
    $r = jvFinir(jvLancer($this, 'noter', $this->dossier, '1', '1', 'bloque'));
    expect($r)->not->toBeNull('toujours bloqué')->and($r['erreur'])->toBe(JournalOccupe::class)->and($r['message'])->toContain('occupé depuis plus de 1 s')->toContain('rien n\'est envoyé')
        ->and($r['notees'])->toBe(0)->and($r['secondes'])->toBeGreaterThanOrEqual(1.0)->toBeLessThan(4.0)
        ->and(filesize($this->dossier . '/' . JournalHorsBase::FICHIER))->toBe(0);

    proc_terminate($tenant, JV_SIGCONT);
    proc_terminate($tenant, JV_SIGKILL);
    proc_close($tenant);
    $r = jvFinir(jvLancer($this, 'noter', $this->dossier, '1', '1', 'ensuite'));
    expect($r['erreur'] ?? null)->toBeNull()->and($r['notees'])->toBe(1)->and(jvLues())->toBe(['ensuite-0']);
});

test('un verrou rendu avant le délai est attendu : la ligne est écrite, pas refusée', function () {
    jvTenir($this, '0.5');
    config(['envoi.journal_verrou_secondes' => 10]);
    app(JournalHorsBase::class)->noter('refus', ['tentative' => 'patiente']);
    expect(jvLues())->toBe(['patiente']);
});

test('quatre processus écrivent ensemble : aucune ligne perdue, coupée ni doublée', function () {
    $procs = array_map(fn (string $m) => jvLancer($this, 'noter', $this->dossier, '10', '50', $m), ['a', 'b', 'c', 'd']);
    foreach ($procs as $p) {
        expect(jvFinir($p)['notees'] ?? null)->toBe(50);
    }
    $lues = jvLues();
    $attendues = array_merge(...array_map(fn (string $m) => array_map(fn (int $i) => "{$m}-{$i}", range(0, 49)), ['a', 'b', 'c', 'd']));
    sort($lues);
    sort($attendues);
    expect($lues)->toBe($attendues);
});

test('délai toujours borné : ni nul ou négatif, ni sans fin ; une seule alerte par heure', function () {
    jvTenir($this);
    Log::spy();
    foreach ([0, -5] as $secondes) {
        config(['envoi.journal_verrou_secondes' => $secondes]);
        $debut = hrtime(true);
        expect(fn () => app(JournalHorsBase::class)->noter('refus', ['tentative' => 'x']))->toThrow(JournalOccupe::class, 'plus de 1 s');
        expect((hrtime(true) - $debut) / 1e9)->toBeGreaterThanOrEqual(1.0);
    }
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m): bool => str_contains($m, 'aucun message ne part'))->once();
    expect((new ReflectionClassConstant(JournalHorsBase::class, 'VERROU_MAX_SECONDES'))->getValue())->toBe(30)->and(config('envoi.journal_verrou_secondes'))->toBe(-5);
});
