<?php

use App\Envoi\Chauffe\BilanReprise;
use App\Envoi\Chauffe\ToutArreter;
use App\Envoi\Contrat\EtatReprise;
use App\Envoi\Contrat\EtatServeur;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Socle\Alertes\Alerte;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Unit\Envoi\DepotMemoire;

uses(RefreshDatabase::class); // le repère de la reprise se lit au journal : base migrée, quel que soit l'ordre des tests

/** Serveur espion : enregistre le contexte d'espace vu pendant pause()/reprise(). */
function serveurEspionContexte(array &$vus): ServeurEnvoi
{
    $m = Mockery::mock(ServeurEnvoi::class);
    $m->shouldReceive('pause')->andReturnUsing(function () use (&$vus): void {
        $vus[] = ['pause', WorkspaceContext::current()];
    });
    $m->shouldReceive('reprise')->andReturnUsing(function () use (&$vus): void {
        $vus[] = ['reprise', WorkspaceContext::current()];
    });
    $m->shouldReceive('etat')->andReturnUsing(function () use (&$vus): EtatServeur {
        return new EtatServeur(end($vus)[0] === 'pause', 0);
    });

    return $m;
}

test('E2 : armer() et reprendre() appellent le serveur DANS le contexte de l\'espace', function () {
    $ws = (string) Str::uuid();
    WorkspaceContext::clear();
    $vus = [];
    $arret = new ToutArreter(new DepotMemoire, serveurEspionContexte($vus));

    $arret->armer($ws, 'auteur-test');
    expect($arret->reprendre($ws, 'auteur-test')->complete())->toBeTrue();

    expect($vus)->toBe([['pause', $ws], ['reprise', $ws]]);
    expect(WorkspaceContext::current())->toBeNull(); // le contexte est restauré
});

test('reprendre() : serveur injoignable => état INCONNU (jamais « repris »), l\'alerte « levé » part quand même et le dit, le drapeau reste levé, la reprise se rejoue', function () {
    $ws = (string) Str::uuid();
    $panne = true;
    $m = Mockery::mock(ServeurEnvoi::class);
    $m->shouldReceive('reprise')->twice()->andReturnUsing(function () use (&$panne): void {
        if ($panne) {
            throw new ServeurEnvoiRefuse('serveur injoignable');
        }
    });
    $m->shouldReceive('etat')->andReturn(new EtatServeur(false, 0)); // le serveur se dirait repris : l'échec de la commande l'emporte
    $depot = new DepotMemoire;
    $alerte = app(Alerte::class);
    Log::spy();
    $arret = new ToutArreter($depot, $m, $alerte);
    $depot->armerToutArreter($ws, 'auteur-test');

    $bilan = $arret->reprendre($ws, 'auteur-test');
    expect($bilan->complete())->toBeFalse()->and($bilan->arretLeve)->toBeTrue()->and($bilan->nonRepris()[0]->etat)->toBe(EtatReprise::INCONNU);
    Log::shouldHaveReceived('critical')->withArgs(fn ($t, $c) => $t === '[ALERTE] Tout arrêter levé' && str_contains($c['corps'], 'REPRISE INCOMPLÈTE'))->once();

    $panne = false;
    $bilan = $arret->reprendre($ws, 'auteur-test'); // drapeau bien levé, serveur redemandé
    expect($bilan->arretLeve)->toBeFalse()->and($bilan->complete())->toBeTrue()->and($bilan->etats[0]->etat)->toBe(EtatReprise::REPRIS);
});

test('reprendre() : un serveur qui se dit toujours en pause après la commande n\'est pas annoncé repris', function () {
    $ws = (string) Str::uuid();
    $m = Mockery::mock(ServeurEnvoi::class);
    $m->shouldReceive('reprise')->once();
    $m->shouldReceive('etat')->andReturn(new EtatServeur(true, 0));
    $depot = new DepotMemoire;
    $depot->armerToutArreter($ws, 'auteur-test');
    expect((new ToutArreter($depot, $m))->reprendre($ws, 'auteur-test')->nonRepris()[0]->etat)->toBe(EtatReprise::EN_PAUSE);
});

test('bilan : complet seulement sans élément en pause ni inconnu, et sans arrêt armé de nouveau ; un serveur hors service ne bloque pas', function () {
    $e = fn (string $etat): EtatReprise => new EtatReprise('x', $etat);
    expect((new BilanReprise(true, false, [$e(EtatReprise::REPRIS), $e(EtatReprise::HORS_SERVICE)]))->complete())->toBeTrue()
        ->and((new BilanReprise(true, true, [$e(EtatReprise::REPRIS)]))->complete())->toBeFalse()
        ->and((new BilanReprise(true, false, [$e(EtatReprise::REPRIS), $e(EtatReprise::EN_PAUSE)]))->complete())->toBeFalse()
        ->and((new BilanReprise(true, false, [$e(EtatReprise::INCONNU)]))->complete())->toBeFalse()
        ->and((new BilanReprise(false, true, []))->rienAReprendre())->toBeFalse();
});
