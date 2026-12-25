<?php

/**
 * Sous-processus de `DernierProprietaireTest` : un propriétaire agit sur le compte d'un autre, par la vraie route, sur sa connexion.
 * Usage : php proprietaire-concurrent.php <acteur> <PUT|DELETE> <cible>. Écrit le code HTTP rendu.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Models\User;
use App\Services\Audit\AuditHashChain;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
// La chaîne d'audit est simulée : elle ne se nettoie pas.
$audit = Mockery::mock(AuditHashChain::class);
$audit->shouldReceive('record')->andReturn(1);
$app->instance(AuditHashChain::class, $audit);

[, $acteur, $methode, $cible] = $argv;
$requete = Request::create('/api/v1/users/' . $cible, $methode, $methode === 'PUT' ? ['role' => 'admin'] : [], server: ['HTTP_ACCEPT' => 'application/json']);
$app->instance('request', $requete); // la garde de session en a besoin
$app['auth']->guard('web')->setUser(User::query()->findOrFail($acteur));
echo $kernel->handle($requete)->getStatusCode();
