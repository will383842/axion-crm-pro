<?php

/**
 * Sous-processus de `SaisiesSimultaneesTest` : un enregistrement RÉEL par l'API, sur sa propre connexion.
 * Usage : php ouvrier_saisie.php <compte> <chemin> <corps JSON> <version lue>
 * Écrit le code HTTP de la réponse.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Models\User;
use App\Services\Audit\AuditHashChain;
use Illuminate\Contracts\Console\Kernel as Console;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Console::class)->bootstrap();
// La chaîne d'audit est simulée, comme dans le test : elle ne se nettoie pas.
$audit = Mockery::mock(AuditHashChain::class);
$audit->shouldReceive('record')->andReturn(1);
$app->instance(AuditHashChain::class, $audit);
// Les droits ont leurs propres essais : ici on ne regarde que la course.
Gate::before(static fn (): bool => true);

[, $compte, $chemin, $corps, $version] = $argv;
$app['auth']->guard('web')->setUser(User::findOrFail($compte));
$reponse = $app->make(Kernel::class)->handle(Request::create($chemin, 'PUT', [], [], [], [
    'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_IF_MATCH' => $version,
], $corps));

echo $reponse->getStatusCode();
