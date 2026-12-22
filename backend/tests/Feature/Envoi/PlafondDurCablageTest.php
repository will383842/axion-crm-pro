<?php

use App\Envoi\Campagnes\DepotCampagnes;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Creation\AssistantCreation;
use App\Envoi\Creation\ErreurCreation;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Desinscription\ArretParEntreprise;
use App\Envoi\Desinscription\RetraitEnvoisEnFile;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;
use Tests\Unit\Envoi\DepotMemoire;

require_once __DIR__ . '/../../Unit/Envoi/DepotMemoire.php';

uses(TestCase::class, RefreshDatabase::class);

/** ENV-PLAFOND — câblage : défaut de la borne globale, branchement dans le conteneur, borne de l'assistant. Aucun envoi réel. */
test('ENVOI_PLAFOND_GLOBAL_BORNE absente : config(envoi.plafond_global_borne) vaut 300', function () {
    $cle = 'ENVOI_PLAFOND_GLOBAL_BORNE';
    $avant = [getenv($cle), $_ENV[$cle] ?? null, $_SERVER[$cle] ?? null];
    putenv($cle);
    unset($_ENV[$cle], $_SERVER[$cle]);
    try {
        $config = require config_path('envoi.php');
    } finally {
        if ($avant[0] !== false) {
            putenv($cle . '=' . $avant[0]);
        }
        if ($avant[1] !== null) {
            $_ENV[$cle] = $avant[1];
        }
        if ($avant[2] !== null) {
            $_SERVER[$cle] = $avant[2];
        }
    }
    expect($config['plafond_global_borne'])->toBe(300);
});

test('le conteneur branche la borne globale : ENVOI_PLAFOND_GLOBAL_JOUR=301 avec la borne par défaut est refusé « Plafond »', function () {
    $ws = F::espace('zz-cablage');
    WorkspaceContext::set($ws);
    try {
        // Porte ouverte pour le seul test (le refus de plafond précède tout envoi : aucune connexion, aucun serveur appelé).
        config(['envoi.reel_actif' => true]);
        $this->app->instance(RetraitEnvoisEnFile::class, new class implements RetraitEnvoisEnFile
        {
            public function retirerPour(string $workspaceId, string $empreinteAdresse): int
            {
                return 0;
            }
        });
        $this->app->instance(ArretParEntreprise::class, new class implements ArretParEntreprise
        {
            public function declencher(string $workspaceId, string $empreinteAdresse): void {}
        });
        config(['envoi.plafond_global_jour' => 301, 'envoi.plafond_jour' => 5, 'envoi.plafond_global_borne' => 300]);
        $this->app->instance(ResolveurFournisseur::class, new ResolveurEnMemoire(['example.test' => 'gmail']));
        $this->app->forgetInstance(GardeChauffe::class);
        $this->app->forgetInstance(ServeurEnvoi::class);
        $serveur = $this->app->make(ServeurEnvoi::class);
        expect(fn () => $serveur->injecter(new MessageAEnvoyer($ws, 'temoin@example.test', 'from@example.test', 'S', 'C', 'cle-cablage')))
            ->toThrow(EnvoiRefuse::class, 'Plafond');
    } finally {
        WorkspaceContext::clear();
    }
});

test('assistant, étape 3 : plafond_jour 301 refusé tant qu\'aucun dur n\'est posé ; accepté jusqu\'au dur une fois posé', function () {
    $ws = F::espace('zz-assistant-dur');
    $depot = new DepotMemoire;
    $assistant = new AssistantCreation(app(DepotCampagnes::class), null, AssistantCreation::LIGNES_MAX, null, $depot);
    $id = $assistant->creer($ws, 'le responsable du projet', 'Campagne dur')['id'];
    $version = 1;
    $etape3 = function (int $plafond) use ($assistant, $ws, $id, &$version): array {
        $r = $assistant->enregistrerEtape($ws, $id, 3, $version, ['plafond_jour' => $plafond]);
        $version = $r[1];

        return $r;
    };

    // Aucun dur posé : borne 300.
    expect(fn () => $etape3(301))->toThrow(ErreurCreation::class);
    expect($etape3(300))->toBeArray();

    // Dur posé à 1000 : 301 et 1000 passent, 1001 reste refusé.
    $depot->plafondDur = 1000;
    expect($etape3(301))->toBeArray()->and($etape3(1000))->toBeArray()
        ->and(fn () => $etape3(1001))->toThrow(ErreurCreation::class);
});

test('assistant, étape 3 sans dépôt socle : le repli reste 300 (301 refusé, jamais 5000)', function () {
    $ws = F::espace('zz-assistant-sans-socle');
    $assistant = new AssistantCreation(app(DepotCampagnes::class));
    $id = $assistant->creer($ws, 'le responsable du projet', 'Campagne sans socle')['id'];
    expect(fn () => $assistant->enregistrerEtape($ws, $id, 3, 1, ['plafond_jour' => 301]))->toThrow(ErreurCreation::class)
        ->and($assistant->enregistrerEtape($ws, $id, 3, 1, ['plafond_jour' => 300]))->toBeArray();
});

test('assistant, étape 3 sur le dépôt réel : 301 refusé sans ligne `plafond.dur_max`, accepté jusqu\'au dur une fois posée', function () {
    $ws = F::espace('zz-assistant-dur-base');
    $assistant = new AssistantCreation(app(DepotCampagnes::class), null, AssistantCreation::LIGNES_MAX, null, new DepotSocleDb);
    $id = $assistant->creer($ws, 'le responsable du projet', 'Campagne dur base')['id'];
    expect(fn () => $assistant->enregistrerEtape($ws, $id, 3, 1, ['plafond_jour' => 301]))->toThrow(ErreurCreation::class);

    DB::table('envoi_reglages')->insert(['workspace_id' => $ws, 'cle' => 'plafond.dur_max', 'valeur' => '1000', 'auteur' => 'test']);
    expect($assistant->enregistrerEtape($ws, $id, 3, 1, ['plafond_jour' => 1000]))->toBeArray()
        ->and(fn () => $assistant->enregistrerEtape($ws, $id, 3, 2, ['plafond_jour' => 1001]))->toThrow(ErreurCreation::class);
});
