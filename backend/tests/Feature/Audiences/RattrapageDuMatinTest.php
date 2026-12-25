<?php

use App\Models\EmailAudience;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/* Mise à jour de nuit des segments : un échec n'arrête pas les autres, et le rattrapage de 08:30. Données fictives. */
uses(TestCase::class, RefreshDatabase::class);

const RATTRAPAGE = ['--non-rafraichis-depuis' => 20];

beforeEach(function () {
    $this->espace = (string) Str::uuid();
    DB::table('workspaces')->insert([
        'id' => $this->espace, 'slug' => 'zz-rattrapage', 'name' => 'ZZ', 'settings' => '{}', 'cost_cap_eur' => 100,
        'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
});

/** @param  array<string, mixed>  $plus */
function segmentRattrapage(string $espace, ?int $heures, array $plus = []): EmailAudience
{
    return EmailAudience::create($plus + [
        'workspace_id' => $espace, 'name' => 'ZZ segment ' . Str::random(6),
        'criteria' => ['all' => [['field' => 'region_code', 'op' => 'eq', 'value' => '84']]],
        'is_active' => true, 'auto_refresh' => true, 'refreshed_at' => $heures === null ? null : now()->subHours($heures),
    ]);
}

function vientDEtreRafraichi(EmailAudience $segment): bool
{
    $le = $segment->fresh()?->refreshed_at;

    return $le !== null && $le->greaterThan(now()->subHour());
}

test('un segment en échec n\'arrête pas les autres, et la commande sort en échec', function () {
    $avant = segmentRattrapage($this->espace, 28);
    $casse = segmentRattrapage($this->espace, 28, ['criteria' => ['all' => [['field' => 'champ_inconnu', 'op' => 'eq', 'value' => 'x']]]]);
    $apres = segmentRattrapage($this->espace, 28);

    expect(Artisan::call('audiences:full-refresh'))->toBe(1)
        ->and(vientDEtreRafraichi($avant))->toBeTrue()
        ->and(vientDEtreRafraichi($casse))->toBeFalse()
        ->and(vientDEtreRafraichi($apres))->toBeTrue();
});

test('le rattrapage ne traite QUE les segments actifs, automatiques, non rafraîchis depuis plus de 20 heures', function () {
    $ancien = segmentRattrapage($this->espace, 28);
    $jamais = segmentRattrapage($this->espace, null);
    $recent = segmentRattrapage($this->espace, 19);
    $inactif = segmentRattrapage($this->espace, 28, ['is_active' => false]);
    $manuel = segmentRattrapage($this->espace, 28, ['auto_refresh' => false]);

    expect(Artisan::call('audiences:full-refresh', RATTRAPAGE))->toBe(0)
        ->and(array_map(vientDEtreRafraichi(...), [$ancien, $jamais, $recent, $inactif, $manuel]))->toBe([true, true, false, false, false]);
});

test('jamais deux mises à jour en même temps : le verrou tenu ailleurs fait passer son tour, puis se libère', function () {
    $segment = segmentRattrapage($this->espace, 28);
    $autre = DB::connection('pgsql_owner');
    $autre->select("SELECT pg_advisory_lock(hashtext('audiences:full-refresh'))");
    try {
        foreach ([[], RATTRAPAGE] as $options) {
            Artisan::call('audiences:full-refresh', $options);
            expect(Artisan::output())->toContain('déjà en cours')->and(vientDEtreRafraichi($segment))->toBeFalse();
        }
    } finally {
        $autre->select("SELECT pg_advisory_unlock(hashtext('audiences:full-refresh'))");
    }

    Artisan::call('audiences:full-refresh', RATTRAPAGE);
    expect(vientDEtreRafraichi($segment))->toBeTrue()
        ->and($autre->selectOne("SELECT pg_try_advisory_lock(hashtext('audiences:full-refresh')) AS ok")->ok)->toBeTrue();
    $autre->disconnect();
});

test('un grand segment encore en cours de calcul dans la file n\'est pas relancé ; un lot fini en échec l\'est', function () {
    $lot = static fn (EmailAudience $s, int $enAttente, int $echecs, int $heures = 4) => DB::table('job_batches')->insert([
        'id' => (string) Str::uuid(), 'name' => 'audience-refresh-' . $s->id, 'total_jobs' => 3, 'pending_jobs' => $enAttente,
        'failed_jobs' => $echecs, 'failed_job_ids' => '[]', 'created_at' => now()->subHours($heures)->getTimestamp(),
    ]);
    [$enCours, $enEchec, $abandonne] = [segmentRattrapage($this->espace, null), segmentRattrapage($this->espace, null), segmentRattrapage($this->espace, null)];
    $lot($enCours, 2, 1);
    $lot($enEchec, 1, 1);
    $lot($abandonne, 3, 0, 26);

    Artisan::call('audiences:full-refresh', RATTRAPAGE);

    expect(array_map(vientDEtreRafraichi(...), [$enCours, $enEchec, $abandonne]))->toBe([false, true, true]);
});

test('un nombre d\'heures illisible est refusé, sans rien rafraîchir', function (string $heures) {
    $segment = segmentRattrapage($this->espace, 28);

    expect(Artisan::call('audiences:full-refresh', ['--non-rafraichis-depuis' => $heures]))->toBe(1)
        ->and(vientDEtreRafraichi($segment))->toBeFalse();
})->with(['abc', '0', '-3', '']);
