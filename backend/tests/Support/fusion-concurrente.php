<?php

/**
 * Sous-processus de `DoublonsVerrousConcurrentsTest` : une fusion, une annulation ou une autre écriture de contacts RÉELLE, sur sa connexion.
 * Usage : php fusion-concurrente.php <espace> fusionner <gardée> <absorbée> | <espace> annuler <fusion>
 *         | <espace> corriger|completer|effacer <contact> <adresse> | <espace> verifier-emails
 * Écrit « FAIT », la raison du refus, ou l'erreur.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Crm\Contacts\AjoutContact;
use App\Crm\Contacts\GestesContact;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Doublons\RefusFusion;
use App\Crm\Emails\Dns\ResolveurDns;
use App\Crm\Emails\Dns\ResultatDns;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Rgpd\SiteGdprService;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\ResolveurDnsSimule;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// La chaîne d'audit est simulée, comme dans le test : elle ne se nettoie pas.
$audit = Mockery::mock(AuditHashChain::class);
$audit->shouldReceive('record')->andReturn(1);
$app->instance(AuditHashChain::class, $audit);

[, $ws, $geste] = $argv;
$a = (int) ($argv[3] ?? 0);
$b = $argv[4] ?? '';
$fusions = $app->make(FusionFiches::class);
config(['crm.ingest.business_workspace' => DB::table('workspaces')->where('id', $ws)->value('slug')]);
$app->instance(ResolveurDns::class, new ResolveurDnsSimule([], ResultatDns::INEXISTANT)); // aucune requête DNS
try {
    $rendu = WorkspaceContext::run($ws, static fn (): mixed => match ($geste) {
        'annuler' => $fusions->annuler($ws, $a),
        'fusionner' => $fusions->fusionner($ws, $a, (int) $b, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL),
        'corriger' => (new GestesContact)->modifier($ws, $a, ['email' => $b])['etat'],
        'completer' => (new AjoutContact)->ajouter($ws, ['company_id' => DB::table('contacts')->where('id', $a)->value('company_id'), 'last_name' => 'ZZ',
            'email' => $b, 'provenance' => 'test', 'doublon' => 'fusionner', 'fusionner_avec' => $a], '')['etat'],
        'effacer' => $app->make(SiteGdprService::class)->erase((string) CleDePersonne::pour($b), $b, 'business'),
        'verifier-emails' => Artisan::call('crm:emails:verifier', ['--source' => 'contacts']) === 0 ? 'ok' : Artisan::output(),
    });
    echo is_string($rendu) && ! in_array($rendu, ['ok', 'fusionne'], true) ? $rendu : 'FAIT';
} catch (RefusFusion $r) {
    echo $r->raison, ' : ', $r->getMessage();
} catch (Throwable $e) {
    echo get_class($e), ' ', $e->getCode();
}
