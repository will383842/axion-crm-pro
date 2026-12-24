<?php

/**
 * Sous-processus de `DoublonsVerrousConcurrentsTest` : une fusion ou une annulation RÉELLE, sur sa propre connexion.
 * Usage : php fusion-concurrente.php <espace> fusionner <gardée> <absorbée> | <espace> annuler <fusion>
 * Écrit « FAIT », ou la raison du refus.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Doublons\RefusFusion;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// La chaîne d'audit est simulée, comme dans le test : elle ne se nettoie pas.
$audit = Mockery::mock(AuditHashChain::class);
$audit->shouldReceive('record')->andReturn(1);
$app->instance(AuditHashChain::class, $audit);

[, $ws, $geste, $a] = $argv;
$fusions = $app->make(FusionFiches::class);
try {
    WorkspaceContext::run($ws, static fn (): mixed => $geste === 'annuler'
        ? $fusions->annuler($ws, (int) $a)
        : $fusions->fusionner($ws, (int) $a, (int) $argv[4], Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL));
    echo 'FAIT';
} catch (RefusFusion $r) {
    echo $r->raison, ' : ', $r->getMessage();
}
