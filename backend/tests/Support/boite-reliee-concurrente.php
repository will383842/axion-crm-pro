<?php

/**
 * Sous-processus de `BoiteRelieeConcurrenteTest` : une relève RÉELLE sur sa connexion, contre le faux serveur IMAP en mémoire. Aucun réseau, aucun envoi.
 * Usage : php boite-reliee-concurrente.php <espace> <utilisateur> <boîte> releve|sans-verrou <nombre de messages>
 * « sans-verrou » saute le verrou de boîte : seule la clé externe du registre empêche alors un doublon.
 * Rôle applicatif (RLS). ZZ_PAUSE=<fragment SQL> : s'arrête après la première requête qui le contient, tant que `zz_pause|<espace>` est tenu.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Crm\SuiviBoites\ConsignerEnvoiExterne;
use App\Crm\SuiviBoites\DepotSuiviBoites;
use App\Crm\SuiviBoites\LecteurEnvoyes;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\BoiteReliee;
use Tests\Support\FauxProtocoleImap;
use Webklex\PHPIMAP\Config;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $ws, $user, $boite, $geste, $n] = $argv;
try {
    BoiteReliee::allumer();
    foreach (range(1, (int) $n) as $i) {
        BoiteReliee::deposer($i, 'alex.course@zz-suivi.test', "m{$i}@zz-suivi.test", "Objet {$i}");
    }
    if (($pause = (string) getenv('ZZ_PAUSE')) !== '') {
        DB::listen(function ($q) use (&$pause, $ws): void {
            if ($pause !== '' && str_contains($q->sql, $pause)) {
                $pause = '';
                DB::statement("SET LOCAL lock_timeout = '30s'");
                DB::select('SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))', ['zz_pause|' . $ws]);
            }
        });
    }
    if ($geste === 'releve') {
        echo BoiteReliee::releve()->relever($ws, $user, $boite);
    } else {
        $acces = $app->make(DepotSuiviBoites::class)->ouvrir($ws, $user, $boite) ?? throw new RuntimeException('accès absent');
        $lecteur = new LecteurEnvoyes($acces, static fn (): FauxProtocoleImap => new FauxProtocoleImap(Config::make(), true, 'ssl'));
        $lecteur->ouvrir();
        foreach ($lecteur->lire(0, $acces->lireDepuis, 50)['messages'] as $m) {
            WorkspaceContext::run($ws, fn (): bool => $app->make(ConsignerEnvoiExterne::class)->consigner($acces, $m, ''));
        }
        echo 'lue';
    }
} catch (Throwable $e) {
    echo get_class($e), ' ', $e->getMessage();
}
