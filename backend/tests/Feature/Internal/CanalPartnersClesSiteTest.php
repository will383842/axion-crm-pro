<?php

/**
 * CLÉS DU SITE SUR LE CANAL PARTNERS — deux places à lui, et seulement les routes ouvertes.
 *
 * Secrets : valeurs de FIXTURE, sans aucune valeur réelle (dépôt public).
 */

use App\Http\Middleware\VerificateurCanalPartners;
use App\Providers\CanalPartnersServiceProvider;
use App\Support\Partners\ConfigurationCanalPartners;
use App\Support\Partners\IdempotencePartners;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const CS_PREFIXE = '/api/internal/partners/v1/';
const CS_SYNCHRO = 'reseau-apporteur-synchro';

/** Secret de fixture, propre à chaque kid. */
function csSecret(string $kid): string
{
    return hash('sha256', 'cles-site-' . $kid);
}

function csListe(string ...$kids): string
{
    return implode(',', array_map(fn (string $kid): string => $kid . ':' . csSecret($kid), $kids));
}

/** @param array<string, mixed> $reglages réglages `crm.partners.*` à changer */
function csConfigurer(array $reglages = []): void
{
    $partners = $reglages + [
        'mode' => 'actif',
        'entrant_secrets' => csListe('partners-1', 'partners-2'),
        'sortant_secrets' => '',
        'api3_tokens' => '',
        'kid_essai' => '',
        'site_secrets' => csListe('site-1', 'site-2'),
        'site_routes' => CS_SYNCHRO,
    ];
    config([...array_combine(array_map(fn (string $nom): string => "crm.partners.{$nom}", array_keys($partners)), $partners),
        'crm.ingest.max_clock_skew_seconds' => 300, 'crm.ingest.replay_store' => 'array']);
}

/** Requête correctement signée avec le secret de ce kid (signature v2, inchangée). */
function csAppel(string $route, string $kid, ?string $secret = null, ?string $chemin = null): TestResponse
{
    static $numero = 0;
    $cle = 'cle-site-essai-' . (++$numero);
    $chemin ??= CS_PREFIXE . $route;
    $ts = (string) time();

    return test()->call('POST', $chemin, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PARTNERS_TIMESTAMP' => $ts,
        'HTTP_X_PARTNERS_KID' => $kid,
        'HTTP_IDEMPOTENCY_KEY' => $cle,
        'HTTP_X_PARTNERS_SIGNATURE' => hash_hmac('sha256', "{$ts}.POST {$chemin}.{$cle}.{}", $secret ?? csSecret($kid)),
    ], '{}');
}

/** Statut, corps et en-têtes, sans ce qui change à chaque réponse (date, compteur du limiteur, identifiants). */
function csReponse(TestResponse $reponse): array
{
    $entetes = array_diff_key($reponse->headers->all(), array_flip(['date', 'x-ratelimit-remaining', 'x-request-id', 'set-cookie']));
    ksort($entetes);

    return [$reponse->getStatusCode(), $reponse->getContent(), $entetes];
}

/** Authentifiée : le contrôleur a répondu (200 du ping, 503 d'un drapeau métier fermé). */
function csAttenduPasse(string $route): int
{
    return $route === 'ping' ? 200 : 503;
}

/** Message du refus de démarrage, ou null si l'application démarre. */
function csRefusDemarrage(): ?string
{
    try {
        (new CanalPartnersServiceProvider(app()))->boot();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    return null;
}

test('la liste fermée des routes est EXACTEMENT celle du routeur', function () {
    $noms = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), ltrim(CS_PREFIXE, '/')))
        ->map(fn ($route) => $route->getName())->sort()->values()->all();

    expect($noms)->toBe(collect(ConfigurationCanalPartners::ROUTES)
        ->map(fn (string $r) => ConfigurationCanalPartners::PREFIXE_ROUTE . $r)->sort()->values()->all());
});

test('chaque clé sur chaque route, dans chaque mode ouvert', function (string $mode, string $ouvertes) {
    csConfigurer(['mode' => $mode, 'site_routes' => $ouvertes]);
    $autorisees = array_map('trim', explode(',', $ouvertes));

    foreach (ConfigurationCanalPartners::ROUTES as $route) {
        $inconnue = csReponse(csAppel($route, 'inconnue-1'));
        expect($inconnue[0])->toBe(401)->and($inconnue[1])->toBe('{"erreur":"non_autorise"}');

        foreach (['partners-1', 'partners-2'] as $kid) {
            expect(csAppel($route, $kid)->getStatusCode())->toBe(csAttenduPasse($route), "{$kid} sur {$route}");
        }
        foreach (['site-1', 'site-2'] as $kid) {
            $reponse = csAppel($route, $kid);
            if (in_array($route, $autorisees, true)) {
                expect($reponse->getStatusCode())->toBe(csAttenduPasse($route), "{$kid} sur {$route}");
            } else {
                expect(csReponse($reponse))->toBe($inconnue, "{$kid} sur {$route}");
            }
        }
    }
})->with(['actif', 'essai'])->with([
    'défaut' => [CS_SYNCHRO],
    'deux routes, espaces' => [' ping , reseau-complement-entreprise '],
    'aucune' => [''],
]);

test('refus d’une clé du site : même journal qu’une clé inconnue, sans kid ni secret, et rien d’écrit', function () {
    csConfigurer();
    $journal = [];
    Log::listen(function (MessageLogged $e) use (&$journal): void {
        $journal[] = $e->message . json_encode($e->context);
    });
    csAppel('ping', 'inconnue-1');
    csAppel('ping', 'site-1');

    expect($journal)->toHaveCount(2)
        ->and($journal[1])->toBe($journal[0])->not->toContain('site-1')->not->toContain(csSecret('site-1'))
        ->and(DB::table(IdempotencePartners::TABLE)->count())->toBe(0);
});

test('une clé du site ne passe pas avec le secret d’une autre, ni l’inverse', function (string $kid, string $signataire) {
    csConfigurer();

    expect(csAppel(CS_SYNCHRO, $kid, csSecret($signataire))->getStatusCode())->toBe(401);
})->with([['site-1', 'partners-1'], ['partners-1', 'site-1'], ['site-1', 'site-2']]);

test('rotation : nouvelle clé ajoutée, puis ancienne retirée, sans toucher à celles de Partners', function () {
    $statuts = fn (): array => array_map(
        fn (string $kid): int => csAppel(CS_SYNCHRO, $kid)->getStatusCode(),
        ['site-1', 'site-2', 'partners-1', 'partners-2'],
    );

    csConfigurer(['site_secrets' => '']);
    expect($statuts())->toBe([401, 401, 503, 503]);
    csConfigurer(['site_secrets' => csListe('site-1')]);
    expect($statuts())->toBe([503, 401, 503, 503]);
    csConfigurer();
    expect($statuts())->toBe([503, 503, 503, 503]);
    csConfigurer(['site_secrets' => csListe('site-2')]);
    expect($statuts())->toBe([401, 503, 503, 503]);
});

test('l’autorisation suit la route RÉSOLUE, pas le texte de l’adresse', function () {
    csConfigurer();

    // Même route écrite autrement (« %73 » = « s ») : le routeur la résout, la clé passe.
    expect(csAppel('', 'site-1', chemin: CS_PREFIXE . 'reseau-apporteur-%73ynchro')->getStatusCode())->toBe(503)
        // Le nom autorisé dans les paramètres n'ouvre pas le ping, même écrit autrement.
        ->and(csAppel('', 'site-1', chemin: CS_PREFIXE . '%70ing')->getStatusCode())->toBe(401);

    // Une route qui imite l'adresse sans être celle du canal reste fermée au site, ouverte à Partners.
    Route::post(CS_PREFIXE . CS_SYNCHRO . '/imitation', fn () => response()->json(['passe' => true]))
        ->middleware(VerificateurCanalPartners::class);
    expect(csAppel(CS_SYNCHRO . '/imitation', 'site-1')->getStatusCode())->toBe(401)
        ->and(csAppel(CS_SYNCHRO . '/imitation', 'partners-1')->getStatusCode())->toBe(200);
});

test('mode off : 404 pour une clé du site, et ses réglages ne sont pas lus', function () {
    csConfigurer(['mode' => 'off', 'site_secrets' => 'faux', 'site_routes' => 'inconnue']);

    expect(csRefusDemarrage())->toBeNull()
        ->and(csAppel(CS_SYNCHRO, 'site-1')->getStatusCode())->toBe(404);
});

test('clé d’essai de Partners : comportement inchangé à côté des clés du site', function (string $mode, int $statut) {
    csConfigurer(['mode' => $mode, 'kid_essai' => 'partners-2']);

    expect(csAppel('ping', 'partners-2')->getStatusCode())->toBe($statut)
        ->and(csAppel(CS_SYNCHRO, 'site-1')->getStatusCode())->toBe(503);
})->with([['essai', 200], ['actif', 401]]);

test('configuration fausse : démarrage refusé, réglage nommé, aucune valeur citée', function (array $reglages, string $attendu, array $ailleurs = []) {
    csConfigurer($reglages);
    config($ailleurs);

    $message = csRefusDemarrage();
    expect($message)->toContain($attendu);
    foreach (['site-1', 'site-2', 'site-3', 'partners-1', 'autre-1', 'route-inventee', csSecret('site-1'), csSecret('site-2'), csSecret('partners-1'), csSecret('autre-1')] as $valeur) {
        expect($message)->not->toContain($valeur);
    }
})->with([
    'trois clés' => [['site_secrets' => csListe('site-1', 'site-2', 'site-3')], 'CRM_PARTNERS_SITE_SECRETS — 3 clés posées'],
    'secret trop court' => [['site_secrets' => 'site-1:' . substr(csSecret('site-1'), 0, 31)], 'CRM_PARTNERS_SITE_SECRETS — entrée n°1 : secret trop court'],
    'préfixe de développement' => [['site_secrets' => 'site-1:dev-' . csSecret('site-1')], 'CRM_PARTNERS_SITE_SECRETS — entrée n°1 : secret au préfixe'],
    'paire à l’envers' => [['site_secrets' => csSecret('site-1') . ':site-1'], 'CRM_PARTNERS_SITE_SECRETS — entrée n°1 : identifiant hors format'],
    'pas une chaîne' => [['site_secrets' => ['site-1']], 'CRM_PARTNERS_SITE_SECRETS — doit être une chaîne'],
    'kid en double' => [['site_secrets' => 'site-1:' . csSecret('site-1') . ',site-1:' . csSecret('site-2')], 'identifiant en double'],
    'même secret sous deux kid' => [['site_secrets' => 'site-1:' . csSecret('site-1') . ',site-2:' . csSecret('site-1')], 'même secret sous deux identifiants'],
    'kid de Partners' => [['site_secrets' => 'partners-1:' . csSecret('site-1')], 'identifiant déjà utilisé'],
    'kid sortant' => [['sortant_secrets' => 'site-1:' . csSecret('autre-1')], 'identifiant déjà utilisé'],
    'kid API 3' => [['api3_tokens' => 'site-1:' . csSecret('autre-1')], 'identifiant déjà utilisé'],
    'kid de l’espace apporteur' => [[], 'identifiant déjà utilisé', ['crm.espace_apporteur.entrant_secrets' => 'autre-1:x, site-1 :' . csSecret('autre-1')]],
    'secret de Partners' => [['site_secrets' => 'site-1:' . csSecret('partners-1')], 'secret déjà utilisé'],
    'secret du canal du site' => [[], 'secret déjà utilisé', ['crm.ingest.hmac_secret' => csSecret('site-2')]],
    'secret ailleurs, en base64, dans un tableau' => [[], 'secret déjà utilisé', ['canal_futur.cles' => ['a' => 'base64:' . base64_encode(csSecret('site-1'))]]],
    'kid d’essai pris au site' => [['kid_essai' => 'site-1'], 'CRM_PARTNERS_KID_ESSAI — ne désigne aucune clé'],
    'route inconnue' => [['site_routes' => CS_SYNCHRO . ',route-inventee'], 'CRM_PARTNERS_SITE_ROUTES — entrée n°2 : route inconnue'],
    'secret collé à la place des routes' => [['site_routes' => csSecret('autre-1')], 'CRM_PARTNERS_SITE_ROUTES — entrée n°1 : route inconnue'],
    'route en capitales' => [['site_routes' => 'PING'], 'CRM_PARTNERS_SITE_ROUTES — entrée n°1'],
    'virgule finale' => [['site_routes' => 'ping,'], 'CRM_PARTNERS_SITE_ROUTES — entrée n°2'],
    'routes en tableau' => [['site_routes' => ['ping']], 'CRM_PARTNERS_SITE_ROUTES — doit être une chaîne'],
]);

test('TÉMOIN : bien configurée, l’application démarre ; livrée, aucune clé du site et une seule route', function () {
    csConfigurer();
    expect(csRefusDemarrage())->toBeNull();

    $exemple = (string) file_get_contents(base_path('../.env.example'));
    expect($exemple)->toContain("\nCRM_PARTNERS_SITE_SECRETS=\n")->toContain("\nCRM_PARTNERS_SITE_ROUTES=" . CS_SYNCHRO . "\n");
});
