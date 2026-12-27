<?php

namespace Tests\Feature\Envoi;

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\JourEnvoi;
use App\Envoi\Reglages\DepotReglages;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Envoi\Routes\BaseRoutesEnvoi;

/**
 * Réserve n7 bis — le mode absence attend sa date de début (heure de Paris). Au moindre doute, l'envoi reste en pause.
 */
uses(BaseRoutesEnvoi::class)->group('envoi');

/** Jour de Paris, décalé de $n jours. */
function absJour(int $n): string
{
    return JourEnvoi::de()->modify(sprintf('%+d days', $n))->format('Y-m-d');
}

/** Un instant de Paris. */
function absInstant(string $jour, string $heure = '10:00:00'): DateTimeImmutable
{
    return new DateTimeImmutable("{$jour} {$heure}", new DateTimeZone(JourEnvoi::FUSEAU));
}

/** Les motifs des pauses qui retiennent l'envoi à cet instant. @return list<string> */
function absMotifs(string $ws, ?DateTimeImmutable $instant = null): array
{
    return array_map(static fn (object $p): string => (string) $p->motif, app(DepotChauffe::class)->pausesActives($ws, $instant ?? now()->toDateTimeImmutable()));
}

function absRegler($t, bool $actif, ?string $du = null, ?string $au = null): void
{
    $t->actingAs($t->owner)->putJson('/api/v1/envoi/reglages/absence', ['actif' => $actif, 'du' => $du, 'au' => $au])->assertOk()->assertJson(['actif' => $actif, 'du' => $du, 'au' => $au]);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-18 09:00:00', 'UTC'));
    $this->ws = $this->espace(true);
    $this->owner = $this->compte($this->ws, 'owner');
});

afterEach(fn () => Carbon::setTestNow());

test('une absence prévue plus tard ne coupe pas l’envoi avant sa date de début, puis le coupe ce jour-là', function () {
    absRegler($this, true, absJour(3), absJour(8));
    expect(absMotifs($this->ws->id))->toBe([])
        ->and(absMotifs($this->ws->id, absInstant(absJour(2), '23:59:59')))->toBe([])
        ->and(absMotifs($this->ws->id, absInstant(absJour(3), '00:00:00')))->toBe(['absence'])
        ->and(absMotifs($this->ws->id, absInstant(absJour(30))))->toBe(['absence']); // jamais levée toute seule
});

test('une absence qui commence aujourd’hui, hier ou sans date coupe l’envoi tout de suite', function (?int $decalage) {
    absRegler($this, true, $decalage === null ? null : absJour($decalage));
    expect(absMotifs($this->ws->id))->toBe(['absence']);
})->with([[0], [-2], [null]]);

test('repousser le début d’une absence déjà commencée ne rouvre pas l’envoi', function () {
    absRegler($this, true);
    absRegler($this, true, absJour(5));
    expect(absMotifs($this->ws->id))->toBe(['absence']);
});

test('absence en cours, début repoussé : le serveur dit qu’elle retient ; prévue plus tard, qu’elle ne retient pas', function () {
    $lire = fn () => $this->actingAs($this->owner)->getJson('/api/v1/envoi/reglages/apercu')->assertOk()->json('absence.retient');
    $regler = fn (?string $du) => $this->actingAs($this->owner)->putJson('/api/v1/envoi/reglages/absence', ['actif' => true, 'du' => $du, 'au' => null])->assertOk()->json('retient');

    expect($regler(absJour(3)))->toBeFalse()->and($lire())->toBeFalse();
    absRegler($this, false);
    expect($lire())->toBeFalse()
        ->and($regler(null))->toBeTrue()
        ->and($regler(absJour(5)))->toBeTrue()
        ->and($lire())->toBeTrue();
});

test('avancer au jour même une absence prévue coupe l’envoi tout de suite ; la désactiver avant ne laisse rien', function () {
    absRegler($this, true, absJour(3));
    absRegler($this, true, absJour(0));
    expect(absMotifs($this->ws->id))->toBe(['absence']);

    absRegler($this, false);
    absRegler($this, true, absJour(3));
    absRegler($this, false);
    expect(absMotifs($this->ws->id, absInstant(absJour(4))))->toBe([])
        ->and(DB::table('envoi_pauses')->where('workspace_id', $this->ws->id)->whereNull('levee_le')->count())->toBe(0);
});

test('doute : une pause d’absence sans date d’effet lisible reste active', function (?string $valeur) {
    DB::table('envoi_pauses')->insert(['workspace_id' => $this->ws->id, 'portee' => 'global', 'motif' => 'absence']);
    if ($valeur !== null) {
        app(DepotReglages::class)->poser($this->ws->id, 'absence.dates', $valeur, 'essai');
    }
    expect(absMotifs($this->ws->id))->toBe(['absence']);
})->with([
    'aucun réglage' => [null],
    'saisie d’avant la correction' => ['{"du":"2027-01-10","au":null}'],
    'valeur illisible' => ['pas du json'],
    'date d’effet illisible' => ['{"du":"2027-01-10","au":null,"effet":"bientot"}'],
]);

test('une absence prévue ne masque aucune autre pause, ni l’absence d’un autre espace', function () {
    $autre = $this->espace(true);
    DB::table('envoi_pauses')->insert(['workspace_id' => $autre->id, 'portee' => 'global', 'motif' => 'absence']);
    DB::table('envoi_pauses')->insert(['workspace_id' => $this->ws->id, 'portee' => 'global', 'motif' => 'plaintes']);
    absRegler($this, true, absJour(3));
    expect(absMotifs($this->ws->id))->toBe(['plaintes'])->and(absMotifs($autre->id))->toBe(['absence']);
});
