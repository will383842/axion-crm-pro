<?php

/**
 * Un effacement est en train de s'écrire quand l'opposition arrive : le motif est lu dans la ligne au moment d'écrire, pas avant, donc le refus n'est pas perdu.
 * La course est JOUÉE par un second processus, sans `RefreshDatabase` : les deux sessions doivent voir des données validées. Données fictives, retirées à la fin.
 */

use App\Crm\Rgpd\MiseAEcart;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class);

const OPE_ADRESSE = 'zoe.pendant@zz-course.example.test';

beforeEach(function () {
    $this->ws = F::espace('zz-opposition-course');
    $this->id = WorkspaceContext::run($this->ws, fn (): int => (int) DB::table('personnes')->insertGetId(['workspace_id' => $this->ws, 'person_key' => 'zz-course', 'email' => OPE_ADRESSE, 'email_hash' => ListeSuppression::empreinte(OPE_ADRESSE),
        'premiere_source' => 'test', 'premiere_source_at' => now(), 'legal_basis' => 'consent']));
});

afterEach(function () {
    WorkspaceContext::run($this->ws, fn () => DB::table('personnes')->where('workspace_id', $this->ws)->delete());
    DB::table('workspaces')->where('id', $this->ws)->delete();
});

test('effacement validé pendant que l’opposition attend la ligne : elle le voit', function (Closure $opposer) {
    $c = config('database.connections.pgsql');
    $signal = 7300887;
    $script = (string) tempnam(sys_get_temp_dir(), 'zz-course-');
    file_put_contents($script, sprintf(
        '<?php $p = new PDO(%s, %s, %s, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $p->beginTransaction();
        $p->exec("UPDATE personnes SET opposition_at = now(), opposition_motif = \'%s\' WHERE id = %d"); $p->query("SELECT pg_advisory_xact_lock(%d)"); usleep(1500000); $p->commit();',
        var_export(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), true),
        var_export((string) $c['username'], true),
        var_export((string) $c['password'], true),
        MiseAEcart::MOTIF_EFFACEMENT,
        $this->id,
        $signal,
    ));
    $tubes = [];
    $processus = proc_open([PHP_BINARY, $script], [2 => ['pipe', 'w']], $tubes);
    $tient = false;
    for ($i = 0; $i < 200 && ! $tient; $i++) {
        usleep(20000);
        $tient = DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND objid = ? AND granted AND pid <> pg_backend_pid()", [$signal])->n > 0;
    }
    expect($tient)->toBeTrue('Le second processus ne tient pas la ligne.');

    $opposer($this->ws, ListeSuppression::empreinte(OPE_ADRESSE));
    proc_close($processus);
    unlink($script);

    expect(DB::table('personnes')->where('id', $this->id)->value('opposition_motif'))->toBe(MiseAEcart::MOTIF_OPPOSEE_EFFACEE);
})->with(['dans son espace' => [fn (string $ws, string $e) => WorkspaceContext::run($ws, fn () => MiseAEcart::retenirOpposition($ws, $e))], 'partout' => [fn (string $ws, string $e) => MiseAEcart::retenirOppositionPartout($e)]]);
