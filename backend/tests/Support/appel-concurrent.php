<?php

/**
 * Sous-processus de `DoubleClicTest` : un vrai appel HTTP de la console, sur sa propre connexion, sous le rôle applicatif (RLS active).
 * Usage : php appel-concurrent.php '<json {compte, methode, chemin, corps, cle, cache}>'. Écrit « pret », attend une ligne, puis écrit {role, code, rejoue, departs, corps}.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Jobs\LaunchCampaignJob;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
// La chaîne d'audit est simulée : elle ne se nettoie pas.
$audit = Mockery::mock(AuditHashChain::class);
$audit->shouldReceive('record')->andReturn(1);
$app->instance(AuditHashChain::class, $audit);

$o = json_decode($argv[1], true, 16, JSON_THROW_ON_ERROR);
config(['crm.console_v2' => true, 'cache.default' => 'file', 'cache.stores.file.path' => $o['cache'], 'permission.cache.store' => 'array']); // partagé par les deux appels, comme en vrai
Bus::fake([LaunchCampaignJob::class]);
$requete = Request::create('/api/v1/' . $o['chemin'], $o['methode'], server: array_filter([
    'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $o['cle'],
]), content: json_encode($o['corps'], JSON_THROW_ON_ERROR));
$app->instance('request', $requete); // la garde de session en a besoin
$app['auth']->guard('web')->setUser(User::query()->findOrFail($o['compte']));
$role = DB::selectOne('SELECT current_user AS r')->r;

echo "pret\n";
fgets(STDIN);
$reponse = $kernel->handle($requete);
echo json_encode(['role' => $role, 'code' => $reponse->getStatusCode(), 'rejoue' => $reponse->headers->get('Idempotent-Replayed') === 'true',
    'departs' => Bus::dispatched(LaunchCampaignJob::class)->count(), 'corps' => json_decode((string) $reponse->getContent(), true)]), "\n";
