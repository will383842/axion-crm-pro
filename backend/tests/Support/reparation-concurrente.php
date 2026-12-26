<?php

/**
 * Sous-processus du test « double clic sur Réparer avec Claude » : démarre l'application sous le RÔLE APPLICATIF (pgsql_app), remplace le site
 * et Claude par des faux (aucun réseau ; la réponse de Claude prend une seconde), attend l'instant convenu, puis demande UNE réparation.
 * STDOUT : {"payants": nombre d'appels à Claude, "deja": réparation déjà demandée}.
 * Usage : php reparation-concurrente.php <espace> <recette> <instant-unix-décimal> <bonne|mauvaise> <compte>
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Crm\Claude\ErreurClaude;
use App\Crm\Collecte\Recette\ReparationAssistee;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $espace, $recette, $instant, $reponse, $auteur] = $argv;
DB::setDefaultConnection('pgsql_app');
config(['collecte.recettes_claude_enabled' => true, 'crm.enrichissement.payant_actif' => true, 'services.anthropic.modele' => 'claude-haiku-5-5',
    'services.anthropic.version_api' => '2023-06-01', 'services.anthropic.cles' => ['compte_a' => 'cle-inventee'],
    'services.anthropic.cles_enrichissement' => ['compte_a'], 'services.anthropic.plafond_recettes_mois_usd' => null]);
Queue::fake();
Sleep::fake();
Http::fake(function (Request $r) use ($recette, $reponse) {
    if (str_contains($r->url(), 'api.anthropic.com')) {
        usleep(1_000_000);
        $texte = $reponse === 'bonne' ? (string) json_encode(['recette' => (string) DB::table('collecte_recettes')->where('id', $recette)->value('definition')]) : 'bonjour';

        return Http::response(['content' => [['type' => 'text', 'text' => $texte]], 'usage' => ['input_tokens' => 9000, 'output_tokens' => 400]], 200);
    }

    return str_ends_with($r->url(), '/robots.txt') ? Http::response('', 404) : Http::response('<html><body><h1>Cabinet</h1></body></html>', 200, ['Content-Type' => 'text/html']);
});
Carbon::setTestNow('2026-12-16 10:00:00'); // un jour ouvré, dans les heures du site
while (microtime(true) < (float) $instant) {
    usleep(200);
}
try {
    $deja = WorkspaceContext::run($espace, function () use ($espace, $recette, $auteur): bool {
        $ligne = DB::table('collecte_recettes')->where('id', $recette)->first();
        $site = DB::table('collecte_sites')->where('id', $ligne->site_id)->first();
        try {
            $r = (new ReparationAssistee)->reparer($espace, $site, $ligne, ['https://exemple.test/fiche/1', 'https://exemple.test/fiche/2', 'https://exemple.test/fiche/3'], $auteur);
        } catch (ErreurClaude) {
            return false; // réponse inutilisable : la demande a échoué, mais elle a été payée
        }

        return $r['deja'];
    });
    echo json_encode(['payants' => Http::recorded(fn (Request $q): bool => str_contains($q->url(), 'api.anthropic.com'))->count(), 'deja' => $deja]);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ' : ' . $e->getMessage());
    exit(1);
}
