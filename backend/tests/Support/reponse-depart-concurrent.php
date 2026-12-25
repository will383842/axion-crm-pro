<?php

/**
 * Sous-processus de `ReponsesDepartConcurrentTest` : un geste RÉEL, sur sa connexion. Aucun envoi.
 * Usage : php reponse-depart-concurrent.php <espace> <départ à (secondes)> reserver <utilisateur> <réponse> <clé>
 *         php reponse-depart-concurrent.php <espace> <départ à (secondes)> stop <adresse> [<adresse>] (deux : dans une même transaction, comme la relève)
 *         php reponse-depart-concurrent.php <espace> <départ à (secondes)> lien <référence>
 *         … confirmer <réponse> <clé du départ> | profil <profil LinkedIn> | siren <SIREN> | releve <boîte> <écrit à> <répond de> <injection>
 * Tourne sous le rôle applicatif (RLS). ZZ_PAUSE=<fragment SQL> : s'arrête après la première requête qui le contient, tant qu'une autre
 * session tient le verrou `zz_pause|<espace>`.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\OpposerAdresse;
use App\Envoi\Imap\InscriptionsDuRetour;
use App\Envoi\Imap\LecteurBoiteMemoire;
use App\Envoi\Imap\MessageBrut;
use App\Envoi\Imap\MessageOrigine;
use App\Envoi\Imap\RecepteurRetours;
use App\Envoi\Imap\RecepteurRetoursSequence;
use App\Envoi\Imap\RegistreMessagesEnvoyesMemoire;
use App\Envoi\Imap\ReleveImap;
use App\Envoi\Imap\RetourDetecte;
use App\Envoi\Reponses\ServiceReponses;
use App\Envoi\Sequence\Inscriptions;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $ws, $depart, $geste] = $argv;
$reste = array_slice($argv, 4);
try {
    DB::statement("SET lock_timeout = '10s'"); // une attente sans fin finit en échec
    if (($pause = (string) getenv('ZZ_PAUSE')) !== '') {
        DB::listen(function ($q) use (&$pause, $ws): void {
            if ($pause === '' || ! str_contains($q->sql, $pause)) {
                return;
            }
            $pause = '';
            $avant = DB::scalar("SELECT current_setting('lock_timeout')");
            DB::select("SELECT set_config('lock_timeout', '10s', true)");
            DB::select('SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))', ['zz_pause|' . $ws]);
            DB::select("SELECT set_config('lock_timeout', ?, true)", [$avant]);
        });
    }
    usleep((int) max(0, ((float) $depart - microtime(true)) * 1e6));
    echo match ($geste) {
        'reserver' => $app->make(ServiceReponses::class)->reserverDepart($ws, $reste[0], (int) $reste[1], $reste[2], 'Texte')[0],
        'stop' => WorkspaceContext::run($ws, fn (): string => DB::transaction(function () use ($app, $ws, $reste): string {
            foreach ($reste as $adresse) {
                $app->make(OpposerAdresse::class)->executer($ws, ListeSuppression::empreinte($adresse), EnregistrerOpposition::CANAL_RELEVE);
            }

            return 'stop écrit';
        })),
        'confirmer' => $app->make(ServiceReponses::class)->confirmerDepart($ws, (int) $reste[0], $reste[1]) ?? 'peut partir',
        'profil' => (new RegistreOppositionLinkedin)->inscrire($ws, $reste[0], 'fictive', 'test', 'manuel') ? 'refus écrit' : 'déjà là',
        'siren' => NePasDemarcher::recevoir($ws, [['siren' => $reste[0], 'siret' => null, 'fin_le' => null]])['ajoutees'] === 1 ? 'refus écrit' : 'déjà là',
        'releve' => (function () use ($app, $ws, $reste): string {
            [$boite, $ecritA, $repondDe, $injection] = $reste;
            $compteur = new class(new RecepteurRetoursSequence(new Inscriptions(new LecteurFicheDb), new InscriptionsDuRetour, $app->make(OpposerAdresse::class))) implements RecepteurRetours
            {
                public int $essais = 0;

                public function __construct(private readonly RecepteurRetours $vrai) {}

                public function recevoir(string $workspaceId, RetourDetecte $retour): void
                {
                    $this->essais++;
                    $this->vrai->recevoir($workspaceId, $retour);
                }
            };
            ($lecteur = new LecteurBoiteMemoire)->deposer($boite, new MessageBrut(1, "stop-{$boite}", "envoi-{$boite}", [], $repondDe, new DateTimeImmutable('-1 hour'), 'Re: bonjour', 'STOP'));
            ($registre = new RegistreMessagesEnvoyesMemoire)->noter("envoi-{$boite}", new MessageOrigine($injection, $ecritA));
            $bilan = (new ReleveImap($lecteur, $registre, $compteur))->relever($ws, $boite);

            return "{$bilan->rattaches} rattaché, {$bilan->echecs} échec, " . ($compteur->essais === 1 ? 'du premier coup' : 'rejoué');
        })(),
        'lien' => $app->make(EnregistrerOpposition::class)->executer($ws, $reste[0], EnregistrerOpposition::CANAL_PAGE) ? 'stop écrit' : 'lien inconnu',
    };
} catch (Throwable $e) {
    echo get_class($e), ' ', $e->getMessage();
}
