<?php

/**
 * Sous-processus des courses de l'essai aux témoins : UNE commande artisan comme en service (auto-commit, rôle applicatif, aucun contexte d'espace),
 * avec la vraie chaîne d'envoi ; la passerelle distante est simulée et écrit chaque destinataire dans `<dossier>/recus`. Points de rendez-vous
 * (une fois) : à l'étape `point`, écrit `<dossier>/atteint`, puis attend `<dossier>/continuer`.
 * Usage : php essai-temoins-concurrent.php '<json>' ; clés : dossier, commande, arguments, point (avant_controle|pendant_appel). Sortie : UNE ligne JSON {code, sortie}.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\EspaceTemoins;
use Tests\Support\TemoinDeTest;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
TemoinDeTest::poser($app); // base de test tenue pour constatée saine, comme dans `Tests\TestCase`

$o = json_decode($argv[1], true, 8, JSON_THROW_ON_ERROR) + ['arguments' => [], 'point' => ''];
$dossier = $o['dossier'];
$rendezVous = function (string $ici) use ($o, $dossier): void {
    static $passe = false;
    if ($passe || $o['point'] !== $ici) {
        return;
    }
    $passe = true;
    touch($dossier . '/atteint');
    for ($i = 0; $i < 3000 && ! file_exists($dossier . '/continuer'); $i++) {
        usleep(10_000);
        clearstatcache();
    }
};
EspaceTemoins::reglages($dossier . '/pki' . getmypid());
EspaceTemoins::serveur(function (Request $r, string $a) use ($dossier, $rendezVous): ?array {
    $rendezVous('pendant_appel');
    file_put_contents($dossier . '/recus', $a . "\n", FILE_APPEND | LOCK_EX);

    return null;
});
DB::setDefaultConnection('pgsql_app');
// La place est réservée et validée ; le dernier contrôle, qui commence par prendre le verrou, n'a pas commencé.
DB::connection()->beforeExecuting(fn (string $sql) => str_contains($sql, 'pg_try_advisory_lock') && $rendezVous('avant_controle'));
$code = Artisan::call($o['commande'], $o['arguments']);
echo json_encode(['code' => $code, 'sortie' => Artisan::output()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
exit(0);
