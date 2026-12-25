<?php

/**
 * Sous-processus du test « deux lancements concurrents » : démarre l'application sous le RÔLE APPLICATIF (pgsql_app), fige l'horloge,
 * remplace le site par un faux (aucun réseau), attend l'instant convenu, puis joue UN passage planifié. STDOUT : nombre de requêtes faites.
 * Usage : php passage-planifie-concurrent.php <espace> <site> <horloge> <instant-unix-décimal> [repassage]
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Jobs\PassageRecetteJob;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $espace, $site, $horloge, $instant] = $argv;
DB::setDefaultConnection('pgsql_app');
config(['collecte.sites_reel_enabled' => true, 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]);
Http::fake(['*' => Http::response('', 404, ['Content-Type' => 'text/html'])]);
Carbon::setTestNow($horloge);
while (microtime(true) < (float) $instant) {
    usleep(200);
}
try {
    $job = (new PassageRecetteJob($site))->pourEspace($espace);
    ($argv[5] ?? '') === 'repassage' && $job->commeRepassage();
    $job->handle();
    echo Http::recorded()->count();
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ' : ' . $e->getMessage());
    exit(1);
}
