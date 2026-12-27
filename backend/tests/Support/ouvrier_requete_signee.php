<?php

/**
 * Sous-processus de `MemoireDurableRequetesTest` : une vraie requête signée, sur sa propre connexion, sous le rôle applicatif, avec un
 * cache vide et propre à ce processus. Usage : php ouvrier_requete_signee.php '<json {reglages, chemin, serveur, corps}>'.
 * Écrit « pret », attend une ligne, puis écrit {role, code, corps}.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Http\Middleware\VerificateurCanalCollecte;
use App\Services\Audit\AuditHashChain;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
// La chaîne d'audit est simulée : elle ne se nettoie pas.
$audit = Mockery::mock(AuditHashChain::class);
$audit->shouldReceive('record')->andReturn(1);
$app->instance(AuditHashChain::class, $audit);

// Un traitement qui échoue et annule sa transaction, derrière un vrai canal signé.
Route::post('/api/internal/essai-echec', fn () => DB::transaction(fn () => throw new RuntimeException('essai')))
    ->middleware(['api', VerificateurCanalCollecte::class]);

$o = json_decode($argv[1], true, 16, JSON_THROW_ON_ERROR);
config($o['reglages']);
$requete = Request::create($o['chemin'], 'POST', server: $o['serveur'], content: $o['corps']);
$role = DB::selectOne('SELECT current_user AS r')->r;

echo "pret\n";
fgets(STDIN);
$reponse = $kernel->handle($requete);
echo json_encode(['role' => $role, 'code' => $reponse->getStatusCode(), 'corps' => (string) $reponse->getContent()]), "\n";
