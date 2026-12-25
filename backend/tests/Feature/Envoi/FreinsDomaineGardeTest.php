<?php

use App\Envoi\Chauffe\DecisionFrein;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Depot\DepotSocleDb;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** ENV-FREINS — la pause d'un domaine bloque CE domaine seul, en base réelle. Simulateur seulement ; aucun envoi. */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-10 11:00:00', 'UTC'));
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'FreinsDom', 'slug' => 'fd-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    AccordFeuVert::poser($this->ws); // la sortie des témoins exige un feu vert accordé
    Artisan::call('envoi:temoins-off', ['workspace' => $this->ws, '--auteur' => 'test']);
    $this->depot = new DepotChauffe;
    $this->garde = new GardeChauffe($this->depot, new DepotSocleDb, new ResolveurEnMemoire(['example.test' => 'gmail']));
    $this->jour = new DateTimeImmutable('2026-11-10 12:00:00', new DateTimeZone('Europe/Paris'));
    $this->garde->battre($this->jour); // supervision vivante : sans cela, l'homme mort (INF-025) répondrait avant le frein de domaine
    $this->refus = fn (string $expediteur): ?string => $this->garde->refus(new MessageAEnvoyer($this->ws, 'dest@example.test', $expediteur, 'S', 'C', 'k-' . $expediteur), $this->jour, $this->jour);
});

afterEach(function () {
    Carbon::setTestNow();
});

test('domaine en pause : refus « pause: » pour lui seul ; l\'autre domaine n\'est pas arrêté par ce frein', function () {
    expect($this->depot->domaineEnPause($this->ws, 'a.example.test'))->toBeNull();
    expect($this->depot->pauseDomaine($this->ws, 'a.example.test', DecisionFrein::DOMAINE_PLAINTES, 'test', $this->jour))->toBeTrue();
    expect($this->depot->pauseDomaine($this->ws, 'a.example.test', DecisionFrein::DOMAINE_PLAINTES, 'test', $this->jour))->toBeFalse();
    $refusA = ($this->refus)('x@a.example.test');
    $refusB = ($this->refus)('x@b.example.test');
    expect($refusA)->toBe('pause:' . DecisionFrein::DOMAINE_PLAINTES)
        ->and($refusB)->not->toStartWith('pause:' . DecisionFrein::DOMAINE_PLAINTES);
});

test('levée humaine : le domaine repart ; la levée est tracée', function () {
    $this->depot->pauseDomaine($this->ws, 'a.example.test', DecisionFrein::DOMAINE_STOP, 'test', $this->jour);
    expect($this->depot->leverPauseDomaine($this->ws, 'a.example.test', 'responsable', $this->jour))->toBeTrue()
        ->and($this->depot->domaineEnPause($this->ws, 'a.example.test'))->toBeNull()
        ->and(($this->refus)('x@a.example.test'))->not->toStartWith('pause:domaine');
});

test('témoin en indésirables sur un domaine : ce domaine en pause, alerte, les autres libres', function () {
    expect($this->garde->indesirableTemoinDomaine($this->ws, 'a.example.test'))->toBeTrue()
        ->and($this->depot->domaineEnPause($this->ws, 'a.example.test'))->toBe(DecisionFrein::DOMAINE_TEMOIN)
        ->and($this->depot->domaineEnPause($this->ws, 'b.example.test'))->toBeNull();
});

test('la pause d\'un domaine ne crée aucune pause globale ni de fournisseur', function () {
    $this->garde->indesirableTemoinDomaine($this->ws, 'a.example.test');
    expect($this->depot->pausesActives($this->ws, $this->jour))->toBe([]);
});
