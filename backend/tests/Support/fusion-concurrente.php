<?php

/**
 * Sous-processus de `DoublonsVerrousConcurrentsTest` : une fusion, une annulation ou une autre écriture de contacts RÉELLE, sur sa connexion.
 * Usage : php fusion-concurrente.php <espace> fusionner <gardée> <absorbée> | <espace> annuler <fusion>
 *         | <espace> corriger|completer|ajouter|effacer <contact> <adresse> | <espace> verifier-emails
 *         | <espace> importer <contact> <adresse,adresse> (dans l'entreprise du contact)
 *         | <espace> console-effacement|console-opposition|site-opposition 0 <adresse>
 * Écrit « FAIT », la raison du refus, ou l'erreur.
 */

require __DIR__ . '/garde_environnement_ouvrier.php'; // première instruction : hors APP_ENV=testing, arrêt code 3

use App\Crm\Contacts\AjoutContact;
use App\Crm\Contacts\GestesContact;
use App\Crm\Contacts\ImportContacts;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Doublons\RefusFusion;
use App\Crm\Emails\Dns\ResolveurDns;
use App\Crm\Emails\Dns\ResultatDns;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\SiteSyncEvent;
use App\Crm\Ingest\SiteSyncIngestService;
use App\Crm\Rgpd\SiteGdprService;
use App\Http\Controllers\Api\RgpdRequestsController;
use App\Models\RgpdRequest;
use App\Services\Audit\AuditHashChain;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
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
        'corriger' => ($r = (new GestesContact)->modifier($ws, $a, ['email' => $b]))['etat'] . (($r['opposition']['opposee'] ?? false) ? ', opposée' : ''),
        'completer' => (new AjoutContact)->ajouter($ws, ['company_id' => DB::table('contacts')->where('id', $a)->value('company_id'), 'last_name' => 'ZZ',
            'email' => $b, 'provenance' => 'test', 'doublon' => 'fusionner', 'fusionner_avec' => $a], '')['etat'],
        'ajouter' => (new AjoutContact)->ajouter($ws, ['company_id' => DB::table('contacts')->where('id', $a)->value('company_id'), 'last_name' => 'ZZNEUVE',
            'first_name' => 'Zoe', 'email' => $b, 'provenance' => 'autre', 'doublon' => 'garder'], '')['etat'],
        'importer' => (new ImportContacts)->importer($ws, array_map(static fn (string $adresse, int $i): array => ['ligne' => $i + 1, 'prenom' => 'Zoe', 'nom' => 'ZZ' . strtok($adresse, '@'),
            'email' => $adresse, 'fonction' => null, 'provenance' => 'autre', 'organisation' => (string) DB::scalar('SELECT denomination FROM companies WHERE id = (SELECT company_id FROM contacts WHERE id = ?)', [$a])], explode(',', $b), [0, 1]), '')['crees'] . ' créés',
        // Par le contrôleur, comme le bouton « traiter » de la console.
        'console-effacement', 'console-opposition' => $app->make(RgpdRequestsController::class)->process(Request::create('/', 'POST'), RgpdRequest::create([
            'workspace_id' => $ws, 'type' => $geste === 'console-effacement' ? 'erasure' : 'opposition', 'status' => 'pending', 'subject_email' => $b, 'requested_at' => now(),
        ]))->isSuccessful() ? 'ok' : 'refus',
        'effacer' => $app->make(SiteGdprService::class)->erase((string) CleDePersonne::pour($b), $b, 'business'),
        // Le message du site lui-même : désinscription de toute sollicitation.
        'site-opposition' => $app->make(SiteSyncIngestService::class)->ingest(SiteSyncEvent::fromArray(['schema_version' => 1, 'event_id' => 'zz-verrou-' . getmypid(), 'event_type' => 'newsletter_optout',
            'occurred_at' => date(DATE_ATOM), 'subject_ref' => 'site:email_opposition:zz', 'person' => ['person_key' => (string) CleDePersonne::pour($b), 'email' => $b]])),
        'verifier-emails' => Artisan::call('crm:emails:verifier', ['--source' => 'contacts']) === 0 ? 'ok' : Artisan::output(),
    });
    echo is_string($rendu) && ! in_array($rendu, ['ok', 'fusionne', 'cree'], true) ? $rendu : 'FAIT';
} catch (RefusFusion $r) {
    echo $r->raison, ' : ', $r->getMessage();
} catch (Throwable $e) {
    echo get_class($e), ' ', $e->getCode();
}
