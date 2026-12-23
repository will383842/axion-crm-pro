<?php

/*
 * Ouvrier de test de concurrence des prospects apporteurs : processus séparé, connexion séparée, sous le rôle applicatif (RLS active).
 * Usage : php ouvrier_prospects.php '<json>' avec {geste, espace, cle, …}. Écrit une ligne JSON {"role": …, "resultat": …}.
 *   rattacher : {doublon, principale, signal, tenir_us} : fusionne, prend le verrou consultatif `signal`, attend, puis valide ;
 *   croiser   : {premiere, seconde, signal} : verrouille une fiche, prend `signal`, attend qu'une autre session soit bloquée derrière lui, puis
 *               verrouille l'autre fiche (la session bloquée la première est celle que la base annule) ;
 *   decider   : {proposition, choix, empreinte, depart} : attend l'heure de départ, puis tranche.
 */

use App\Crm\Collecte\DecisionRefusee;
use App\Crm\Collecte\EcritureProspect;
use App\Crm\Collecte\PropositionsCommerciaux;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/garde_environnement_ouvrier.php'; // avant tout : hors APP_ENV=testing, arrêt code 3
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$o = json_decode($argv[1], true, 8, JSON_THROW_ON_ERROR);
config()->set('crm.provenance_tiers.cle_empreinte_telephone', $o['cle']);
DB::setDefaultConnection('pgsql_app');

$resultat = WorkspaceContext::run($o['espace'], function () use ($o): string {
    if ($o['geste'] === 'rattacher') {
        return DB::transaction(function () use ($o): string {
            $refus = EcritureProspect::rattacher($o['espace'], $o['doublon'], $o['principale'], null);
            DB::select('SELECT pg_advisory_xact_lock(?)', [$o['signal']]);
            usleep($o['tenir_us']);

            return $refus ?? 'fait';
        });
    }
    if ($o['geste'] === 'croiser') {
        return DB::transaction(function () use ($o): string {
            $verrouiller = fn (string $id) => DB::table('commerciaux_collectes')->where('id', $id)->lockForUpdate()->first(['id']);
            $verrouiller($o['premiere']);
            DB::select('SELECT pg_advisory_xact_lock(?)', [$o['signal']]);
            $bloquee = 'SELECT count(*) AS n FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))';
            for ($i = 0; $i < 4000 && DB::selectOne($bloquee)->n === 0; $i++) {
                usleep(5_000);
            }
            usleep(200_000); // bien moins que `deadlock_timeout` (1 s) : l'autre session s'en aperçoit la première
            $verrouiller($o['seconde']);

            return 'fait';
        });
    }
    DB::select('SELECT 1'); // connexion ouverte avant le départ
    while (microtime(true) < $o['depart']) {
        usleep(200);
    }
    try {
        return DB::transaction(fn (): string => PropositionsCommerciaux::decider($o['espace'], $o['proposition'], $o['choix'], $o['empreinte'], null, null, true)['statut']);
    } catch (DecisionRefusee $e) {
        return 'refus ' . $e->getCode();
    }
});
echo json_encode(['role' => DB::selectOne('SELECT current_user AS r')->r, 'resultat' => $resultat]), "\n";
