<?php

/**
 * E8-B — relèves en arrière-plan, rebonds tirés AVANT les freins et le cycle. AUCUN réseau, AUCUN envoi : seul le
 * planificateur est inspecté, et les commandes qu'il lance sont remplacées par des commandes système inoffensives.
 */

use App\Envoi\Imap\ReleveFourreToutCommande;
use App\Envoi\Imap\ReleveImapCommande;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

uses(TestCase::class);

/** @return array{int, Event} rang de déclaration (= ordre d'exécution dans la minute) et événement */
function e8bTache(string $commande): array
{
    Artisan::call('list', ['--format' => 'txt']); // charge routes/console.php
    foreach (array_values(app(Schedule::class)->events()) as $rang => $e) {
        if (preg_match('/ ' . preg_quote($commande, '/') . '( |$)/', (string) $e->command) === 1) {
            return [$rang, $e];
        }
    }
    throw new RuntimeException("tâche absente : {$commande}");
}

test('releves_en_arriere_plan : les deux relèves de courrier ne retiennent plus la minute, verrous d’au moins 5 minutes', function (string $commande) {
    [, $e] = e8bTache($commande);

    expect($e->runInBackground)->toBeTrue()
        ->and($e->withoutOverlapping)->toBeTrue()
        ->and($e->expiresAt)->toBeGreaterThanOrEqual(5)
        ->and($e->onOneServer)->toBeTrue();
})->with([ReleveImapCommande::SIGNATURE_PLANIFIEE, ReleveFourreToutCommande::SIGNATURE]);

test('ordre_tirage_freins_cycle : tirage des événements, puis freins, puis cycle, tous au premier plan', function () {
    [$tirage, $t] = e8bTache('envoi:tirer-evenements');
    [$freins, $f] = e8bTache('envoi:evaluer-freins');
    [$cycle, $c] = e8bTache('envoi:cycle');

    expect($tirage)->toBeLessThan($freins)
        ->and($freins)->toBeLessThan($cycle)
        ->and([$t->runInBackground, $f->runInBackground, $c->runInBackground])->toBe([false, false, false])
        ->and($f->expression)->toBe('*/5 * * * *');
});

test('tirage_en_panne_freins_evalues : un tirage trop long est coupé, un tirage en échec ne retient rien, les freins passent', function (string $panne) {
    Carbon::setTestNow(Carbon::parse('2026-11-16 12:00:00', 'UTC'));
    $temoin = tempnam(sys_get_temp_dir(), 'e8b');
    unlink($temoin);
    try {
        [, $tirage] = e8bTache('envoi:tirer-evenements');
        [, $freins] = e8bTache('envoi:evaluer-freins');
        // La borne du planificateur est gardée telle quelle, seulement raccourcie pour l'essai (45 s -> 1 s).
        expect((string) $tirage->command)->toStartWith('timeout -k 5 45 ');
        $tirageEnPanne = clone $tirage;
        $tirageEnPanne->command = 'timeout -k 5 1 ' . $panne;
        $freinsTemoin = clone $freins;
        $freinsTemoin->command = 'touch ' . escapeshellarg($temoin);

        $planificateur = new Schedule;
        (new ReflectionProperty(Schedule::class, 'events'))->setValue($planificateur, [$tirageEnPanne, $freinsTemoin]);
        $this->app->instance(Schedule::class, $planificateur);

        $depart = microtime(true);
        Artisan::call('schedule:run');

        expect(is_file($temoin))->toBeTrue('les freins n’ont pas été évalués')
            ->and(microtime(true) - $depart)->toBeLessThan(10.0)
            ->and($tirageEnPanne->exitCode)->not->toBe(0);
    } finally {
        Carbon::setTestNow();
        @unlink($temoin);
    }
})->with(['lent' => 'sleep 30', 'en échec' => 'false']);

test('conditions_inchangees : horaires, verrous et interrupteurs des deux relèves', function (string $commande, bool $fourreTout) {
    [, $e] = e8bTache($commande);
    expect($e->expression)->toBe('* * * * *')->and($e->expiresAt)->toBe(5);

    foreach ([[false, false], [true, false], [false, true], [true, true]] as [$reel, $releve]) {
        foreach (['', 'zz-espace'] as $espace) {
            config(['envoi.reel_actif' => $reel, 'envoi.releve_actif' => $releve, 'envoi.fourre_tout.espace' => $espace]);
            expect($e->filtersPass($this->app))->toBe($reel && $releve && (! $fourreTout || $espace !== ''));
        }
    }
})->with([
    'boîtes d’envoi' => [ReleveImapCommande::SIGNATURE_PLANIFIEE, false],
    'boîtes fourre-tout' => [ReleveFourreToutCommande::SIGNATURE, true],
]);
