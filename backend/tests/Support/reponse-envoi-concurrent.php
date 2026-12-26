<?php

/**
 * Sous-processus de `ReponsesEnvoiConcurrentTest` : UN envoi de réponse, comme le contrôleur (auto-commit, rôle applicatif, RLS). La passerelle
 * distante est simulée et écrit chaque message reçu dans `<dossier>/recus`. Points de rendez-vous (une fois) : à l'étape `point`, écrit
 * `<dossier>/atteint-<nom>`, puis attend `<dossier>/continuer`. `mourir` : le processus est tué net à ce point.
 * `stop` (identifiant de notre message) : au lieu d'envoyer, relève par la vraie chaîne le STOP de `de`, reçu dans la boîte `boite` ; écrit
 * « <rattachés> rattaché, <échecs> échec ».
 * Usage : php reponse-envoi-concurrent.php '<json>' ; clés : dossier, ws, user, reponse, cle, corps, nom, point (dans_reservation|avant_confirmation|dans_confirmation|pendant_appel|apres_appel), mourir, depart.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RegistreMessagesEnvoyes;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\Reponses\EnvoiReponse;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\EspaceTemoins;
use Tests\Support\TemoinDeTest;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
TemoinDeTest::poser($app);

$o = json_decode($argv[1], true, 8, JSON_THROW_ON_ERROR) + ['point' => '', 'nom' => 'a', 'mourir' => false, 'depart' => 0];
$ici = function (string $point) use ($o): void {
    static $passe = false;
    if ($passe || $o['point'] !== $point) {
        return;
    }
    $passe = true;
    touch("{$o['dossier']}/atteint-{$o['nom']}");
    if ($o['mourir']) {
        posix_kill(posix_getpid(), SIGKILL);
    }
    for ($i = 0; $i < 2000 && ! file_exists("{$o['dossier']}/continuer"); $i++) {
        usleep(10_000);
        clearstatcache();
    }
};
EspaceTemoins::reglages($o['dossier'] . '/pki' . getmypid());
config(['envoi.plafond_jour' => 50, 'envoi.plafond_global_jour' => 50]);
EspaceTemoins::serveur(function (Request $r, string $a) use ($o, $ici): ?array {
    $ici('pendant_appel');
    file_put_contents($o['dossier'] . '/recus', $a . "\n", FILE_APPEND | LOCK_EX);
    $ici('apres_appel');

    return null;
});
DB::setDefaultConnection('pgsql_app');
DB::connection()->beforeExecuting(fn (string $sql, array $v) => str_contains($sql, 'pg_advisory_xact_lock') && DB::connection()->table('envoi_departs')->where('issue', 'en_cours')->exists() && $ici('avant_confirmation'));
// Au milieu de la transaction : ce qui est déjà parti a été relu, les verrous des refus pas encore pris.
DB::connection()->beforeExecuting(fn (string $sql) => str_contains($sql, 'pg_try_advisory_xact_lock')
    && $ici(DB::connection()->table('envoi_departs')->where('cle_depart', 'like', "reponse-{$o['reponse']}-%")->where('issue', 'en_cours')->exists() ? 'dans_confirmation' : 'dans_reservation'));
usleep((int) max(0, ((float) $o['depart'] - microtime(true)) * 1e6));
if (isset($o['stop'])) {
    $id = trim((string) $o['stop'], '<>');
    ($lecteur = new LecteurBoiteMemoire)->deposer($o['boite'], new MessageBrut(1_000_000, 'stop-' . md5($o['boite'] . $id) . '@personne.example.test', $id, [$id], $o['de'], now()->subMinutes(5)->toDateTimeImmutable(), 'Re: Objet ZZ', 'STOP'));
    $bilan = (new ReleveImap($lecteur, $app->make(RegistreMessagesEnvoyes::class), $app->make(RecepteurRetours::class)))->relever($o['ws'], $o['boite']);
    exit("{$bilan->rattaches} rattaché, {$bilan->echecs} échec\n");
}
echo $app->make(EnvoiReponse::class)->envoyer($o['ws'], $o['user'], (int) $o['reponse'], $o['cle'], $o['corps'])[0], "\n";
