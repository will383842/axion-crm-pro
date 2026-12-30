<?php

/**
 * Sous-processus de `PremierDepartConcurrentTest` : le séquenceur RÉEL traite UNE inscription à l'instant convenu, sous le rôle applicatif (RLS).
 * Faux serveur en mémoire, lent d'une demi-seconde (le message est « en route ») : aucun réseau. STDOUT : le résultat du séquenceur.
 * Usage : php premier-depart-concurrent.php <espace> <inscription> <domaine> <horloge> <instant-unix-décimal>
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\PasserelleLocale;
use App\Envoi\Sequence\ComposeurSequence;
use App\Envoi\Sequence\DemandeComposition;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ParametresExpedition;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\ServeurAvantInjection;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $ws, $inscription, $domaine, $horloge, $instant] = $argv;
DB::setDefaultConnection('pgsql_app');
$maintenant = new DateTimeImmutable($horloge);
$composeur = new class implements ComposeurSequence
{
    public function composer(DemandeComposition $d): string
    {
        return "Message-ID: {$d->messageId}\r\nSubject: {$d->sujet}\r\n\r\n{$d->corps}";
    }
};
try {
    echo WorkspaceContext::run($ws, function () use ($ws, $inscription, $domaine, $maintenant, $instant, $composeur): string {
        DB::statement("SET lock_timeout = '10s'"); // une attente sans fin finit en échec
        $serveur = new ServeurAvantInjection(new FauxServeurEnvoi, static fn () => usleep(500000));
        $sequenceur = new Sequenceur(
            new PasserelleLocale($serveur, new DepotSocleDb, true, 300, static fn () => $maintenant, $ws, 300, static fn () => WorkspaceContext::current()),
            new LecteurFicheDb,
            $composeur,
            new ParametresExpedition($domaine, 'from@' . $domaine, 'ZZ Expediteur SAS'),
        );
        usleep((int) max(0, ((float) $instant - microtime(true)) * 1e6));

        return $sequenceur->traiter($ws, $inscription, $maintenant);
    });
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ' : ' . $e->getMessage());
    exit(4);
}
