<?php

/** Le disque du serveur : alerte à 80 %, puis à 90 %, par la cloche ET le courriel, sans bruit. Mesures simulées, rien ne part. */

use App\Crm\Sites\GardeDisque;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\Support\AlertesE5;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DISQUE_80 = 'Serveur : le disque est utilisé à plus de 80 %';
const DISQUE_90 = 'Serveur : le disque est utilisé à plus de 90 %';

beforeEach(function (): void {
    Carbon::setTestNow('2026-03-10 10:00:00');
    AlertesE5::allumer(F::espace('disque'));
});
afterEach(fn () => Carbon::setTestNow());

/** Un passage de la commande avec $utilise % du disque pris ; rend le code de sortie. */
function disquePasser(float $utilise, int $minutes = 15): int
{
    Carbon::setTestNow(now()->addMinutes($minutes));
    app()->instance(GardeDisque::class, new GardeDisque('/', static fn (): float => 100.0 - $utilise, static fn (): float => 100.0));

    return Artisan::call('socle:disque-surveiller');
}

it('se tait sous 80 %, prévient à 80 % puis à 90 %, une fois par palier', function () {
    expect(disquePasser(79.9))->toBe(0)->and(AlertesE5::cloche())->toBe([])->and(AlertesE5::courriels())->toBe(0);

    disquePasser(80.0);
    disquePasser(84.0);
    expect(AlertesE5::cloche())->toBe([DISQUE_80])->and(AlertesE5::courriels())->toBe(1);

    disquePasser(90.0);
    disquePasser(93.0);
    disquePasser(88.0); // redescend entre deux paliers : rien de neuf à dire
    expect(AlertesE5::cloche())->toBe([DISQUE_80, DISQUE_90])->and(AlertesE5::courriels())->toBe(2);
});

it('passe directement à l’alerte de 90 % quand le disque y est déjà', function () {
    disquePasser(97.0);

    expect(AlertesE5::cloche())->toBe([DISQUE_90])->and(AlertesE5::courriels())->toBe(1);
});

it('redit l’alerte chaque jour tant que le disque reste plein, et repart de zéro sous 75 %', function () {
    disquePasser(82.0);
    disquePasser(82.0, 23 * 60);
    expect(AlertesE5::courriels())->toBe(1);
    disquePasser(82.0, 2 * 60);
    expect(AlertesE5::courriels())->toBe(2);

    disquePasser(78.0); // hésite autour du seuil : pas de nouvelle alerte
    disquePasser(81.0);
    expect(AlertesE5::courriels())->toBe(2);

    disquePasser(70.0);
    disquePasser(81.0);
    expect(AlertesE5::courriels())->toBe(3)->and(AlertesE5::cloche())->toHaveCount(3);
});

it('courriel en panne : retenté au passage suivant, la cloche ne sonne qu’une fois', function () {
    config(['mail.default' => 'log']);
    disquePasser(85.0);
    disquePasser(85.0);
    expect(AlertesE5::cloche())->toBe([DISQUE_80]);

    config(['mail.default' => 'array']);
    Mail::fake();
    disquePasser(85.0);
    disquePasser(85.0);
    expect(AlertesE5::courriels())->toBe(1)->and(AlertesE5::cloche())->toBe([DISQUE_80]);
});

it('alertes éteintes : le journal seul ; disque illisible : code 1 ; l’espace de l’appelant est rendu', function () {
    WorkspaceContext::clear();
    disquePasser(95.0);
    expect(WorkspaceContext::current())->toBeNull();

    config(['alertes.actif' => false]);
    Log::spy();
    disquePasser(95.0, 25 * 60);
    expect(AlertesE5::courriels())->toBe(1);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m): bool => str_contains($m, DISQUE_90));

    app()->instance(GardeDisque::class, new GardeDisque('/chemin/absent'));
    expect(Artisan::call('socle:disque-surveiller'))->toBe(1);
});

it('est planifiée tous les quarts d’heure', function () {
    $taches = array_values(array_filter(app(Schedule::class)->events(), static fn ($e): bool => str_contains((string) $e->command, 'socle:disque-surveiller')));

    expect($taches)->toHaveCount(1)->and($taches[0]->expression)->toBe('*/15 * * * *')->and($taches[0]->withoutOverlapping)->toBeTrue();
});
