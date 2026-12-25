<?php

use App\Crm\Claude\ErreurClaude;
use App\Crm\Collecte\Recette\CreationAssistee;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Création assistée — TOUTE dépense Claude réellement payée est comptée, quelle que soit l'exception.
 * Claude simulé (Http::fake), données inventées.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Sleep::fake(); // attente entre deux requêtes notée au lieu d'être dormie ; vraie attente : TransportRythmeTest
    Queue::fake();
    config(['crm.enrichissement.payant_actif' => true, 'services.anthropic.modele' => 'claude-haiku-5-5', 'services.anthropic.version_api' => '2023-06-01',
        'services.anthropic.cles' => ['compte_a' => 'sk-test-AAAA-secret'], 'services.anthropic.cles_enrichissement' => ['compte_a'], 'services.anthropic.plafond_recettes_mois_usd' => null]);
});
afterEach(fn () => Carbon::setTestNow());

/** @return array{0: string, 1: stdClass, 2: string} */
function cdSite(): array
{
    $e = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'cd-' . Str::random(8), 'name' => 'Cd'])->id;
    $s = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $s, 'workspace_id' => $e, 'domaine' => 'exemple.test', 'statut' => 'brouillon', 'delai_ms' => 1000]);

    return [$e, DB::table('collecte_sites')->where('id', $s)->first(), 'collecte:recettes-claude:' . $e . ':2026-12'];
}

function cdFaux(mixed $claude): void
{
    Http::fake([
        'https://exemple.test/robots.txt' => Http::response('', 404),
        'https://exemple.test/agence/1' => Http::response('<html><body><h1 class="nom">Cabinet</h1></body></html>', 200, ['Content-Type' => 'text/html']),
        'https://api.anthropic.com/v1/messages' => $claude,
    ]);
}

function cdTexte(string $texte): mixed
{
    return Http::response(['content' => [['type' => 'text', 'text' => $texte]], 'usage' => ['input_tokens' => 3000, 'output_tokens' => 400]], 200);
}

test('B1 dépense payée comptée même si la sortie est hors schéma, la recette non JSON ou invalide', function (string $texte) {
    [$e, $site, $cle] = cdSite();
    cdFaux(cdTexte($texte));

    $leve = null;
    try {
        (new CreationAssistee)->creer($e, $site, 'https://exemple.test/agence/1', (string) Str::uuid());
    } catch (Throwable $x) {
        $leve = $x;
    }

    expect($leve)->not->toBeNull()
        ->and((int) Cache::get($cle, 0))->toBeGreaterThan(0)
        ->and(DB::table('collecte_recettes')->count())->toBe(0);
    Sleep::assertSequence(array_fill(0, 1, Sleep::for(1000)->milliseconds())); // politesse : robots.txt, puis la page
})->with([
    'hors schéma' => ['bonjour'],
    'recette non JSON' => ['{"recette":"pas du json"}'],
    'recette liste' => ['{"recette":"[1,2]"}'],
    'recette invalide' => ['{"recette":"{\"moteur\":\"inconnu\"}"}'],
]);

test('B1 erreur réseau après envoi : la réservation est gardée', function () {
    [$e, $site, $cle] = cdSite();
    cdFaux(fn () => throw new ConnectionException('coupure'));

    expect(fn () => (new CreationAssistee)->creer($e, $site, 'https://exemple.test/agence/1', (string) Str::uuid()))
        ->toThrow(fn (ErreurClaude $x) => expect($x->type)->toBe(ErreurClaude::RESEAU));

    expect((int) Cache::get($cle, 0))->toBeGreaterThan(0);
});

test('B1 réponse non 200 ou plafond atteint : rien n\'est compté', function () {
    [$e, $site, $cle] = cdSite();
    cdFaux(Http::response('', 500));

    expect(fn () => (new CreationAssistee)->creer($e, $site, 'https://exemple.test/agence/1', (string) Str::uuid()))->toThrow(ErreurClaude::class);

    expect((int) Cache::get($cle, 0))->toBe(0);
});

test('réservation écrite dans le cache AVANT l\'appel Claude : un processus tué ne perd pas la dépense', function () {
    [$e, $site, $cle] = cdSite();
    $vuPendantAppel = null;
    cdFaux(function () use ($cle, &$vuPendantAppel) {
        $vuPendantAppel = (int) Cache::get($cle, 0);

        return Http::response('', 500);
    });

    expect(fn () => (new CreationAssistee)->creer($e, $site, 'https://exemple.test/agence/1', (string) Str::uuid()))->toThrow(ErreurClaude::class);

    expect($vuPendantAppel)->toBeGreaterThan(0)
        ->and((int) Cache::get($cle, 0))->toBe(0); // réglé à l'écart : réponse 500 = rien de payé
});

test('arrêt brutal entre réservation et règlement : la réservation reste comptée', function () {
    [$e, $site, $cle] = cdSite();
    cdFaux(function () {
        throw new Error('processus tué');
    });

    expect(fn () => (new CreationAssistee)->creer($e, $site, 'https://exemple.test/agence/1', (string) Str::uuid()))->toThrow(Error::class);

    expect((int) Cache::get($cle, 0))->toBeGreaterThan(0);
});

test('pas de double compte : après réglage, le cache vaut la dépense réelle, une seule fois', function () {
    [$e, $site, $cle] = cdSite();
    $recette = json_encode(['format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'sitemap', 'depart' => 'https://exemple.test/sitemap.xml'],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1']], 'telephone' => [['attr' => 'a[href^="tel:"]@href']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50]]);
    cdFaux(cdTexte(json_encode(['recette' => $recette])));

    // Auteur réel : l'audit COLLECTE_RECETTE_CLAUDE écrit audit_logs.user_id, clé étrangère vers users.
    $auteur = User::create([
        'id' => (string) Str::uuid(), 'email' => 'cd-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $e, 'first_login_completed_at' => now(),
    ]);
    $r = (new CreationAssistee)->creer($e, $site, 'https://exemple.test/agence/1', (string) $auteur->id);

    expect($r['cout_micro'])->toBeGreaterThan(0)
        ->and((int) Cache::get($cle, 0))->toBe($r['cout_micro']);
});
