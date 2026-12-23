<?php

/**
 * Alerte de santé dont le COURRIEL ne part pas (expéditeur refusé, illisible, ou serveur en panne) : la cloche sonne quand même,
 * une seule fois par constat ouvert, et l'alerte n'est acquittée que lorsque le courriel est parti. Aucun envoi réel.
 */

use App\Envoi\Sante\Constat;
use App\Envoi\Sante\DepotSante;
use App\Envoi\Sante\EmetteurAlerteSante;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'T', 'slug' => 'csc-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('users')->insert(['id' => (string) Str::uuid(), 'email' => 'resp@example.test', 'name' => 'T', 'password_hash' => 'x', 'current_workspace_id' => $this->ws, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => 'prospect.example', 'achete_le' => '2026-01-01']);
    config(['alertes.actif' => true, 'alertes.email.destinataire' => 'resp@example.test', 'mail.default' => 'array', 'mail.from.address' => 'alertes@app.example.test',
        'mail.mailers.panne' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 2]]);
    Mail::mailer('array'); // Laravel fige l'expéditeur à la création du transport : le créer avant de le dérégler
    $this->constat = new Constat('disque', Constat::CRITIQUE, 'disque libre : 5 %');
    $this->ouvrir = fn () => app(DepotSante::class)->ouvrir($this->ws, 'src', 'disque', Constat::CRITIQUE, 'x', now()->toDateTimeImmutable(), 3);
    $this->alerter = fn (): bool => app(EmetteurAlerteSante::class)->alerter($this->ws, 'src', $this->constat);
    $this->courriels = fn (): int => Mail::mailer('array')->getSymfonyTransport()->messages()->count();
    $this->cloches = fn (): int => DB::table('notifications')->where('title', 'like', 'Santé des envois : disque%')->count();
});

test('courriel non parti : la cloche sonne une fois, rien n’est acquitté, puis le courriel part dès que la cause est levée', function (array $cause) {
    $traces = 0;
    Log::shouldReceive('critical')->andReturnUsing(function () use (&$traces): void {
        $traces++;
    });
    Log::shouldReceive('warning', 'info', 'error', 'debug');
    ($this->ouvrir)();
    config($cause);
    foreach ([1, 2, 3] as $passage) {
        expect(($this->alerter)())->toBeFalse()->and($traces)->toBe($passage)->and(($this->cloches)())->toBe(1);
    }
    expect(($this->courriels)())->toBe(0);

    config(['mail.default' => 'array', 'mail.from.address' => 'alertes@app.example.test']);
    expect(($this->alerter)())->toBeTrue()->and(($this->courriels)())->toBe(1)->and(($this->cloches)())->toBe(1);
})->with([
    'expéditeur de prospection' => [['mail.from.address' => 'alertes@prospect.example']],
    'expéditeur illisible' => [['mail.from.address' => '']],
    'serveur de courriel en panne' => [['mail.default' => 'panne']],
]);

test('le même défaut rétabli puis revenu refait sonner la cloche ; alertes éteintes : aucune cloche', function () {
    config(['mail.from.address' => '']);
    ($this->ouvrir)();
    ($this->alerter)();
    $this->travel(2)->hours();
    app(DepotSante::class)->retablir($this->ws, 'src', 'disque', now()->toDateTimeImmutable());
    ($this->ouvrir)();
    ($this->alerter)();
    ($this->alerter)();
    expect(($this->cloches)())->toBe(2);

    config(['alertes.actif' => false]);
    $this->travel(2)->hours();
    ($this->ouvrir)();
    expect(($this->alerter)())->toBeFalse()->and(($this->cloches)())->toBe(2);
});
