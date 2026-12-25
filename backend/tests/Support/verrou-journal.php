<?php

/**
 * Sous-processus des courses du journal hors base (vrais verrous de fichier, aucune base).
 * Usage : php verrou-journal.php tenir <dossier> [secondes]   prend le verrou, écrit `<dossier>/tenu`, le garde (sans fin par défaut)
 *         php verrou-journal.php noter <dossier> <délai> <n> <marque>   note n lignes comme en service. Sortie : UNE ligne JSON {notees, erreur, message, secondes}.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Envoi\Restauration\JournalHorsBase;
use Illuminate\Contracts\Console\Kernel;

[, $mode, $dossier] = $argv;
if ($mode === 'tenir') {
    $f = fopen($dossier . '/journal.chiffre', 'a+b');
    flock($f, LOCK_EX);
    touch($dossier . '/tenu');
    usleep((int) ((float) ($argv[3] ?? 600) * 1_000_000));
    exit(0);
}

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['envoi.hors_base_dossier' => $dossier, 'envoi.journal_verrou_secondes' => (int) $argv[3]]);
$r = ['notees' => 0, 'erreur' => null, 'message' => null];
$debut = hrtime(true);
try {
    for ($i = 0; $i < (int) $argv[4]; $i++) {
        app(JournalHorsBase::class)->noter('refus', ['tentative' => $argv[5] . '-' . $i]);
        $r['notees']++;
    }
} catch (Throwable $e) {
    $r = ['erreur' => $e::class, 'message' => $e->getMessage()] + $r;
}
echo json_encode($r + ['secondes' => (hrtime(true) - $debut) / 1e9], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
