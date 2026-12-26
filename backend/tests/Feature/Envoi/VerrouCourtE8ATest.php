<?php

use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\JourEnvoi;
use App\Envoi\PasserelleLocale;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\ServeurEspion;
use Tests\Support\ServeurEspionDedoublonneur;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * E8-A — verrou d'envoi plus court : sous le verrou du jour, la passerelle ne périme que les réservations récentes (colonne
 * `jour`) et celle de la clé en cours. Le balayage complet reste celui du cycle.
 */
beforeEach(function () {
    $this->ws = F::espace('zz-e8a');
    $this->depot = new DepotSocleDb;
    $this->maintenant = new DateTimeImmutable('2026-11-17 12:00:00', new DateTimeZone('Europe/Paris'));
    WorkspaceContext::set($this->ws);
    $this->depot->eteindreTemoins($this->ws, 'test-e8a');
    $this->msg = fn (string $cle): MessageAEnvoyer => new MessageAEnvoyer($this->ws, 'dest@example.test', 'from@example.test', 'S', 'C', $cle);
    $this->passerelle = fn ($serveur): PasserelleLocale => new PasserelleLocale(
        $serveur,
        $this->depot,
        true,
        50,
        fn () => $this->maintenant,
        $this->ws,
        300,
        fn () => WorkspaceContext::current(),
    );
    // Réservation dont l'appel a commencé et n'a jamais rendu d'issue : le message a pu partir.
    $this->reserver = function (string $cle, DateTimeImmutable $instant): string {
        expect($this->depot->reserverInjection($this->ws, JourEnvoi::de($instant), $cle, $instant, ['repere_appel' => '1']))->toBeTrue();
        $reservation = $this->depot->cleReservation($this->ws, $cle);
        expect($this->depot->debuterAppel($this->ws, $reservation))->toBeTrue();

        return $reservation;
    };
    $this->accepte = fn (): ServeurEspion => new ServeurEspion(fn () => ResultatInjection::accepte('id-1'));
});

afterEach(function () {
    try {
        WorkspaceContext::clear();
    } catch (Throwable) {
    }
});

test('vieille_reservation_perimee_par_le_cycle : la passerelle la laisse, le cycle la périme, la place reste prise', function () {
    $ancien = $this->maintenant->modify('-10 days');
    ($this->reserver)('vieille', $ancien);

    expect(($this->passerelle)(($this->accepte)())->injecter(($this->msg)('neuve'))->accepte)->toBeTrue()
        ->and($this->depot->etatInjection($this->ws, 'vieille'))->toBe('reservee');

    expect($this->depot->perimerToutesLesReservations($this->maintenant->modify('-60 minutes')))->toBe([[$this->ws, 'vieille']])
        ->and($this->depot->etatInjection($this->ws, 'vieille'))->toBe('a_verifier')
        ->and($this->depot->injectesLe($this->ws, JourEnvoi::de($ancien)))->toBe(1);
});

test('cle_de_10_jours_refus_au_rejeu_garde_la_place', function (bool $secondeTentative) {
    Log::spy();
    $ancien = $this->maintenant->modify('-10 days');
    if ($secondeTentative) { // la tentative en cours est alors « k1~2 »
        ($this->reserver)('k1', $ancien);
        expect($this->depot->concluireInjection($this->ws, JourEnvoi::de($ancien), 'k1', 'liberee'))->toBeTrue();
    }
    expect(($this->reserver)('k1', $ancien))->toBe($secondeTentative ? 'k1~2' : 'k1');

    $serveur = new ServeurEspionDedoublonneur(fn () => throw EnvoiRefuse::toutArreter());
    expect(fn () => ($this->passerelle)($serveur)->injecter(($this->msg)('k1')))->toThrow(EnvoiRefuse::class);

    // Le premier message est peut-être parti : la place ne se rend pas.
    expect($serveur->appels)->toBe(1)
        ->and($this->depot->etatInjection($this->ws, 'k1'))->toBe('a_verifier')
        ->and($this->depot->injectesLe($this->ws, JourEnvoi::de($ancien)))->toBe(1)
        ->and((int) DB::table('envoi_compteur_global')->where('jour', JourEnvoi::de($ancien)->format('Y-m-d'))->value('n'))->toBe(1);
})->with(['première tentative' => [false], 'seconde tentative' => [true]]);

test('reservation_de_23h50_vue_a_00h55 ; la borne porte sur le jour : J-2 est vu, J-3 attend le cycle', function () {
    Log::spy();
    $paris = new DateTimeZone('Europe/Paris');
    ($this->reserver)('hier', new DateTimeImmutable('2026-11-17 23:50:00', $paris));
    ($this->reserver)('j-2', new DateTimeImmutable('2026-11-16 00:05:00', $paris));
    ($this->reserver)('j-3', new DateTimeImmutable('2026-11-15 23:55:00', $paris));
    $this->maintenant = new DateTimeImmutable('2026-11-18 00:55:00', $paris);

    ($this->passerelle)(($this->accepte)())->injecter(($this->msg)('neuve'));

    expect($this->depot->etatInjection($this->ws, 'hier'))->toBe('a_verifier')
        ->and($this->depot->etatInjection($this->ws, 'j-2'))->toBe('a_verifier')
        ->and($this->depot->etatInjection($this->ws, 'j-3'))->toBe('reservee');
});

test('balayage_du_cycle_sans_borne : par défaut, perimerReservations reprend tout, quel que soit l\'âge', function () {
    ($this->reserver)('tres-vieille', $this->maintenant->modify('-400 days'));

    expect($this->depot->perimerReservations($this->ws, $this->maintenant->modify('-60 minutes')))->toBe(['tres-vieille'])
        ->and($this->depot->etatInjection($this->ws, 'tres-vieille'))->toBe('a_verifier');
});

test('alerte_unique : la clé en cours périmée par la passerelle n\'alerte qu\'une fois, cycle compris', function () {
    Log::spy();
    ($this->reserver)('k1', $this->maintenant->modify('-10 days'));
    $serveur = ($this->accepte)();
    $alerteDejaEmise = [];
    foreach ([1, 2] as $essai) {
        try {
            ($this->passerelle)($serveur)->injecter(($this->msg)('k1'));
        } catch (EnvoiRefuse $e) {
            $alerteDejaEmise[] = $e->alerteDejaEmise;
        }
    }

    // Premier refus : la passerelle vient d'alerter, le séquenceur ne doit pas en émettre une seconde.
    expect($serveur->appels)->toBe(0)->and($alerteDejaEmise)->toBe([true, false])
        ->and($this->depot->perimerToutesLesReservations($this->maintenant))->toBe([]);
    Log::shouldHaveReceived('critical')->once();
});

test('requete_bornee_par_jour : sous le verrou, toute lecture des réservations à périmer est bornée par le jour ou par la clé', function () {
    $lectures = [];
    DB::listen(function ($q) use (&$lectures): void {
        if (str_starts_with($q->sql, 'select') && str_contains($q->sql, '"cree_le" <')) {
            $lectures[] = [$q->sql, $q->bindings];
        }
    });

    ($this->passerelle)(($this->accepte)())->injecter(($this->msg)('k1'));

    expect($lectures)->toHaveCount(2);
    [$parJour, $parCle] = $lectures;
    expect($parJour[0])->toContain('"jour" >= ?')->and($parJour[1])->toContain('2026-11-15')
        ->and($parCle[0])->toContain('"cle_idempotence" = ?')->not->toContain('like')->and($parCle[1])->toContain('k1');
});
