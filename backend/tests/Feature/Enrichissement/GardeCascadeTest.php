<?php

/**
 * La cascade ne cherche et n'écrit plus de coordonnées pour une organisation, une adresse ou un numéro opposés.
 * Chaque chemin a son témoin non opposé et un autre espace. Données FICTIVES : « ZZ », 94xxxxxxx, `.example`, 01 99 00…
 */

use App\Contracts\AnnuaireEntreprisesClient;
use App\Contracts\InseeClient;
use App\Contracts\LLMClient;
use App\Crm\Doublons\FusionFiches;
use App\Crm\Doublons\Rapprochement;
use App\Crm\Opposition\StatutOpposition;
use App\Data\Email\SmtpProbeResult;
use App\Data\LLM\LLMRequestData;
use App\Data\LLM\LLMResponseData;
use App\Data\Sources\AnnuaireEntrepriseData;
use App\Data\Sources\InseeCompanyData;
use App\Exceptions\OppositionsIllisibles;
use App\Jobs\DispatchScrapeJob;
use App\Jobs\EnrichCompanyJob;
use App\Jobs\EnrichirSiteOfficineJob;
use App\Models\Company;
use App\Models\User;
use App\Services\Domain\DomainFinderService;
use App\Services\Email\EmailFinderService;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Services\Scraping\GooglePlacesClient;
use App\Services\Waterfall\WaterfallOrchestrator;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Database\Seeders\ScrapingSourcesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

final class GcSources
{
    /** @var array<string, int> appels par source */
    public static array $n = [];

    /** @var array<string, Closure> joué PENDANT l'appel de cette source : une opposition qui arrive entre la lecture et l'écriture */
    public static array $pendant = [];

    public static bool $radiee = false;

    public static function appel(string $source): void
    {
        self::$n[$source] = (self::$n[$source] ?? 0) + 1;
        (self::$pendant[$source] ?? static fn () => null)();
    }
}

beforeEach(function () {
    [GcSources::$n, GcSources::$pendant, GcSources::$radiee] = [[], [], false];
    config([
        'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4),
        'crm.enrichissement.payant_actif' => true, 'services.google.places.smart_skip' => false,
        'crm.scrape_funnel.enabled' => true, 'crm.scrape_funnel.validate_mx' => false,
        'services.worker_internal.hmac_secret' => 'secret-fictif-de-test',
    ]);
    $page = str_repeat('Texte de page ZZ. ', 60) . ' contact@zz-site.example devis@zz-site.example 01 99 00 00 01 puis 01 99 00 00 02 fin';
    Http::fake(function ($r) use ($page) {
        if (! str_ends_with($r->url(), '/contact')) {
            return Http::response('', 404);
        }
        GcSources::appel('site');

        return Http::response($page);
    });
    $this->app->instance(MentionsLegalesScraperService::class, new MentionsLegalesScraperService);
    $this->app->instance(InseeClient::class, new class implements InseeClient
    {
        public function fetchBySiren(string $siren): ?InseeCompanyData
        {
            return new InseeCompanyData(siren: $siren, denomination: 'ZZ', etatAdministratif: GcSources::$radiee ? 'C' : 'A');
        }

        public function searchByCriteria(array $criteria): array
        {
            return [];
        }

        public function iterateByCriteria(array $criteria): Generator
        {
            yield from [];
        }
    });
    $this->app->instance(AnnuaireEntreprisesClient::class, new class implements AnnuaireEntreprisesClient
    {
        public function fetchBySiren(string $siren): ?AnnuaireEntrepriseData
        {
            GcSources::appel('annuaire');

            return new AnnuaireEntrepriseData(siren: $siren, representatives: [['role' => 'gerant', 'first_name' => 'Zed', 'last_name' => 'Zz-Dirigeant', 'birth_date' => null]], address: '1 rue ZZ', postcode: '38000', city: 'ZZ-Ville');
        }
    });
    $this->app->instance(LLMClient::class, new class implements LLMClient
    {
        public function complete(LLMRequestData $request): LLMResponseData
        {
            GcSources::appel('llm');

            return new LLMResponseData(text: '{}', providerUsed: 'faux', modelUsed: 'faux');
        }
    });
    $this->app->instance(DomainFinderService::class, new class extends DomainFinderService
    {
        public function __construct() {}

        public function findAvecMethode(Company $company, bool $sansBrave = false, bool $garderAnnuaires = false): ?array
        {
            GcSources::appel('domaine');

            return ['url' => 'https://zz-site.example', 'methode' => 'brave'];
        }
    });
    $this->app->instance(GooglePlacesClient::class, new class extends GooglePlacesClient
    {
        public function searchText(string $query, ?string $regionCode = 'FR', ?string &$reason = null): ?array
        {
            GcSources::appel('places');

            return ['id' => 'zz', 'internationalPhoneNumber' => '+33 1 99 00 00 03', 'websiteUri' => 'https://zz-places.example'];
        }
    });
    $this->app->instance(EmailFinderService::class, new class extends EmailFinderService
    {
        public function __construct() {}

        public function find(string $firstName, string $lastName, string $domain, ?string $knownPattern = null): array
        {
            GcSources::appel('hunter');

            return [new SmtpProbeResult('zed@zz-site.example', 'valid', 90)];
        }
    });
});

/** @return array<string, mixed> tout ce que la fiche porte de coordonnées */
function gcCoordonnees(int $id): array
{
    $f = DB::table('companies')->where('id', $id)->first();

    return [
        'site' => $f->website, 'mail' => $f->email_generic, 'tel' => $f->phone,
        'canaux' => array_intersect_key(json_decode((string) $f->signals, true)['contact_channels'] ?? [], ['emails' => 1, 'phones' => 1]),
        'contacts' => DB::table('contacts')->where('company_id', $id)->orderBy('id')->get(['last_name', 'email', 'phone'])->map(fn ($c) => (array) $c)->all(),
    ];
}

const GC_VIDE = ['site' => null, 'mail' => null, 'tel' => null, 'canaux' => [], 'contacts' => []];

function gcJob(string $ws, int $id): void
{
    (new EnrichCompanyJob($id))->pourEspace($ws)->handle(app(WaterfallOrchestrator::class));
}

function gcCompte(string $ws): void
{
    test()->seed(PermissionsAndRolesSeeder::class);
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'zz@example.com', 'name' => 'ZZ', 'password_hash' => 'x', 'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($ws);
    $u->assignRole('admin');
    test()->actingAs($u);
}

dataset('chemins', [
    'fiche' => [function (string $ws, int $id): void {
        gcCompte($ws);
        test()->postJson("/api/v1/companies/{$id}/enrich")->assertOk();
    }],
    'enrichissement en masse' => [function (string $ws, int $id): void {
        gcCompte($ws);
        test()->postJson('/api/v1/companies/bulk-enrich', ['ids' => [$id]])->assertOk();
    }],
    'EnrichCompanyJob' => [fn (string $ws, int $id) => gcJob($ws, $id)],
    'EnrichCompanyJob sans payant' => [fn (string $ws, int $id) => (new EnrichCompanyJob($id))->sansPayant()->pourEspace($ws)->handle(app(WaterfallOrchestrator::class))],
    'ProspectionEnrich' => [fn (string $ws, int $id) => test()->artisan('prospection:enrich', ['--workspace' => $ws, '--count' => 5])->assertSuccessful()],
]);

test('organisation opposée : ni recherche ni écriture, aucun appel payé, le reste est fait', function (Closure $lancer) {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ OPPOSEE', ['siren' => $siren = F::siren()]);
    F::opposerOrganisation($ws, $siren);

    $lancer($ws, $id);

    $f = DB::table('companies')->where('id', $id)->first();
    expect(gcCoordonnees($id))->toBe(GC_VIDE)
        ->and(array_keys(GcSources::$n))->toBe(['annuaire'])
        ->and($f->address)->toBe('1 rue ZZ')
        ->and($f->enriched_at)->not->toBeNull()
        ->and(DB::table('audience_members')->where('company_id', $id)->exists())->toBeFalse();
})->with('chemins');

test('TÉMOIN, opposition dans un AUTRE espace seulement : enrichie comme avant', function (Closure $lancer) {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE', ['siren' => $siren = F::siren()]);
    F::opposerOrganisation(F::espace('zz-autre'), $siren);

    $lancer($ws, $id);

    $c = gcCoordonnees($id);
    expect($c['site'])->toBe('https://zz-site.example')->and($c['mail'])->toBe('contact@zz-site.example')->and($c['tel'])->toBe('0199000001')
        ->and($c['canaux'])->toBe(['emails' => ['contact@zz-site.example', 'devis@zz-site.example'], 'phones' => ['0199000001', '0199000002']])
        ->and($c['contacts'])->toHaveCount(3);
})->with('chemins');

test('adresse connue opposée : rien de nouveau, rien d’effacé ; les robots Node ne sont pas lancés', function () {
    config(['crm.enrichissement.annuaires_actifs' => true]);
    foreach (['MOCK_MODE', 'MOCK_SCRAPERS'] as $cle) {
        $avant[$cle] = $_SERVER[$cle] ?? null;
        $_SERVER[$cle] = $_ENV[$cle] = 'false';
    }
    Bus::fake([DispatchScrapeJob::class]);
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ', ['email_generic' => 'connue@zz-a.example', 'phone' => '0199000009']);
    $libre = F::fiche($ws, 'ZZ LIBRE');
    ListeSuppression::inscrire('connue@zz-a.example', ListeSuppression::MANUEL, 'test');

    try {
        gcJob($ws, $id);
        Bus::assertNotDispatched(DispatchScrapeJob::class);
        gcJob($ws, $libre);
        Bus::assertDispatchedTimes(DispatchScrapeJob::class, 3);
    } finally {
        foreach ($avant as $cle => $valeur) {
            $_SERVER[$cle] = $_ENV[$cle] = $valeur;
        }
    }

    expect(gcCoordonnees($id))->toEqual(['mail' => 'connue@zz-a.example', 'tel' => '0199000009'] + GC_VIDE);
});

test('radiée ET opposée : la radiation INSEE reste traitée', function () {
    GcSources::$radiee = true;
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ', ['siren' => $siren = F::siren()]);
    F::opposerOrganisation($ws, $siren);

    gcJob($ws, $id);

    expect(DB::table('companies')->where('id', $id)->value('archive_reason'))->toBe('entreprise_radiee');
});

test('organisation libre : seuls l’adresse et les numéros opposés sont écartés', function () {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE');
    ListeSuppression::inscrire('contact@zz-site.example', ListeSuppression::MANUEL, 'test');
    DB::table('opt_out')->insert(['phone' => '+33 1 99 00 00 01', 'scope' => 'reseau', 'source' => 'test', 'created_at' => now()]);

    gcJob($ws, $id);

    $c = gcCoordonnees($id);
    expect($c['mail'])->toBe('devis@zz-site.example')->and($c['tel'])->toBe('0199000002')
        ->and($c['canaux'])->toBe(['emails' => ['devis@zz-site.example'], 'phones' => ['0199000002']])
        ->and(array_column($c['contacts'], 'email'))->toHaveCount(2)->not->toContain('contact@zz-site.example');
});

test('Google Places et recherche d’e-mails : la valeur opposée n’est pas écrite', function (bool $oppose) {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE', ['website' => 'https://zz-muet.example']);
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('', 404)]);
    if ($oppose) {
        ListeSuppression::inscrire('zed@zz-site.example', ListeSuppression::MANUEL, 'test');
        DB::table('opt_out')->insert(['phone' => '0199000003', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    }

    gcJob($ws, $id);

    $c = gcCoordonnees($id);
    expect($c['tel'])->toBe($oppose ? null : '+33 1 99 00 00 03')
        ->and(array_column($c['contacts'], 'email'))->toBe([$oppose ? null : 'zed@zz-site.example']);
})->with(['opposées' => [true], 'témoin' => [false]]);

test('opposition arrivée PENDANT un appel : relue juste avant l’écriture, plus aucun appel payé', function (string $source, array $attendu) {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ', ['siren' => $siren = F::siren()]);
    GcSources::$pendant[$source] = function () use ($ws, $siren): void {
        F::opposerOrganisation($ws, $siren);
        GcSources::$pendant = [];
    };

    gcJob($ws, $id);

    $c = gcCoordonnees($id);
    expect(['site' => $c['site'], 'mail' => $c['mail'], 'tel' => $c['tel'], 'contacts' => count($c['contacts'])])->toBe($attendu)
        ->and(array_column($c['contacts'], 'email'))->not->toContain('zed@zz-site.example')
        ->and(array_diff(['places', 'hunter', 'llm'], array_keys(GcSources::$n)))->toContain('llm');
})->with([
    ['annuaire', ['site' => null, 'mail' => null, 'tel' => null, 'contacts' => 0]],
    ['domaine', ['site' => null, 'mail' => null, 'tel' => null, 'contacts' => 1]],
    ['site', ['site' => 'https://zz-site.example', 'mail' => null, 'tel' => null, 'contacts' => 1]],
    ['places', ['site' => 'https://zz-site.example', 'mail' => 'contact@zz-site.example', 'tel' => '0199000001', 'contacts' => 3]],
    ['hunter', ['site' => 'https://zz-site.example', 'mail' => 'contact@zz-site.example', 'tel' => '0199000001', 'contacts' => 3]],
]);

test('registre illisible : l’erreur remonte, sans valeur citée, rien d’écrit, enriched_at non posé', function (Closure $casser) {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ', ['website' => 'https://zz-site.example']);
    $casser();

    expect(fn () => gcJob($ws, $id))->toThrow(RuntimeException::class);

    $f = DB::table('companies')->where('id', $id)->first();
    expect($f->enriched_at)->toBeNull()->and($f->email_generic)->toBeNull()->and($f->phone)->toBeNull()
        ->and(DB::table('contacts')->where('company_id', $id)->whereNotNull('email')->exists())->toBeFalse()
        ->and(GcSources::$n)->not->toHaveKeys(['places'])->not->toHaveKeys(['hunter']);
})->with([
    'clé des numéros absente' => [fn () => config(['crm.provenance_tiers.cle_empreinte_telephone' => null])],
    'registre en panne' => [fn () => DB::listen(fn ($q) => str_contains($q->sql, 'envoi_oppositions_registre') ? throw new RuntimeException('panne') : null)],
]);

test('retour TARDIF d’un robot Node : l’opposition est relue avant d’écrire', function (string $cas) {
    $this->seed(ScrapingSourcesSeeder::class);
    $ws = F::espace();
    config(['crm.ingest.business_workspace' => F::slug($ws)]);
    $id = F::fiche($ws, 'ZZ', ['siren' => $siren = F::siren()]);
    match ($cas) {
        'organisation' => F::opposerOrganisation($ws, $siren),
        'valeurs' => [
            ListeSuppression::inscrire('robot@zz-site.example', ListeSuppression::MANUEL, 'test'),
            DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $ws, 'portee' => 'domaine', 'empreinte' => ListeSuppression::empreinte('zz-perso.example'), 'valeur' => 'zz-perso.example', 'motif' => 'test', 'auteur' => 'test']),
            DB::table('opt_out')->insert(['phone' => '0199000005', 'scope' => 'reseau', 'source' => 'test', 'created_at' => now()]),
        ],
        'témoin' => F::opposerOrganisation(F::espace('zz-autre'), $siren),
    };
    $corps = (string) json_encode([
        'schema_version' => 1, 'source' => 'mentions-legales', 'run_id' => (string) Str::uuid(), 'status' => 'success',
        'company' => ['siren' => $siren, 'fields' => ['website' => 'https://zz-site.example', 'phone' => '0199000005', 'email_generic' => 'robot@zz-site.example', 'city' => 'ZZ-Ville']],
        'persons' => [['last_name' => 'Zz-Robot', 'email' => 'p@zz-perso.example', 'kind' => 'person']],
        'channels' => ['emails' => ['robot@zz-site.example'], 'phones' => ['0199000005']],
    ]);

    $r = $this->call('POST', '/api/internal/scraper-result', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WORKER_SIGNATURE' => hash_hmac('sha256', $corps, 'secret-fictif-de-test')], $corps)->assertOk();

    $c = gcCoordonnees($id);
    expect(DB::table('companies')->where('id', $id)->value('city'))->toBe('ZZ-Ville')
        ->and($c['site'])->toBe($cas === 'organisation' ? null : 'https://zz-site.example')
        ->and([$c['mail'], $c['tel'], count($c['contacts'])])->toBe($cas === 'témoin' ? ['robot@zz-site.example', '0199000005', 1] : [null, null, 0])
        ->and(array_filter($c['canaux']))->toBe($cas === 'témoin' ? ['emails' => ['robot@zz-site.example'], 'phones' => ['0199000005']] : [])
        ->and($r->json('result.persons_skipped_opt_out'))->toBe($cas === 'témoin' ? 0 : 1);
})->with(['organisation', 'valeurs', 'témoin']);

test('rebond dur : l’adresse est fermée, la fiche continue d’être enrichie ; tout autre refus ferme la fiche comme avant', function (string $motif, bool $fermee) {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ', ['email_generic' => 'connue@zz-a.example']);
    ListeSuppression::inscrire('connue@zz-a.example', $motif, 'test');
    ListeSuppression::inscrire('contact@zz-site.example', ListeSuppression::REBOND_DUR, 'test');

    gcJob($ws, $id);

    $c = gcCoordonnees($id);
    expect($c['mail'])->toBe('connue@zz-a.example')
        ->and($c['site'])->toBe($fermee ? null : 'https://zz-site.example')
        ->and($c['tel'])->toBe($fermee ? null : '0199000001')
        ->and($c['canaux']['emails'] ?? [])->toBe($fermee ? [] : ['devis@zz-site.example'])
        ->and(array_column($c['contacts'], 'email'))->not->toContain('contact@zz-site.example')
        // Les ENVOIS lisent toujours la même règle : un rebond y bloque l'adresse.
        ->and((new StatutOpposition)->pourLignes($ws, [['email' => 'connue@zz-a.example', 'siren' => null]])[0])->toBe(['opposee' => true, 'motifs' => ['liste_refus']]);
})->with([
    'rebond dur' => [ListeSuppression::REBOND_DUR, false],
    'rebonds temporaires répétés' => [ListeSuppression::REBOND_TEMPORAIRE, false],
    'syntaxe invalide' => [ListeSuppression::SYNTAXE_INVALIDE, false],
    'plainte' => [ListeSuppression::PLAINTE, true],
    'décision humaine' => [ListeSuppression::MANUEL, true],
]);

test('rebond dur ET opposition sur la même adresse : la fiche reste fermée', function () {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ', ['email_generic' => 'connue@zz-a.example']);
    ListeSuppression::inscrire('connue@zz-a.example', ListeSuppression::REBOND_DUR, 'test');
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('connue@zz-a.example'), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

    gcJob($ws, $id);

    expect(gcCoordonnees($id))->toEqual(['mail' => 'connue@zz-a.example'] + GC_VIDE);
});

test('numéro d’un contact de la fiche qui refuse les appels ou la presse : jamais réécrit (même règle que `ValeurOpposee`)', function (string $marque) {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ');
    $temoin = F::fiche($ws, 'ZZ LIBRE');
    F::contact($ws, $id, 'Zed', 'Zz-Refus', ['phone' => '+33 1 99 00 00 01', 'metadata' => json_encode([$marque => '2026-10-01'])]);

    gcJob($ws, $id);
    gcJob($ws, $temoin);

    expect(gcCoordonnees($id)['tel'])->toBe('0199000002')->and(gcCoordonnees($id)['canaux']['phones'])->toBe(['0199000002'])
        ->and(gcCoordonnees($temoin)['tel'])->toBe('0199000001');
})->with(['telephone_ecarte_le', 'opposition_presse_le']);

test('recherche d’e-mails : une adresse saisie pendant l’appel n’est pas écrasée', function (?string $saisie) {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ', ['website' => 'https://zz-muet.example']);
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('', 404)]);
    GcSources::$pendant['hunter'] = fn () => $saisie === null ? null
        : DB::table('contacts')->where('company_id', $id)->update(['email' => $saisie, 'field_origins' => json_encode(['email' => 'manual'])]);

    gcJob($ws, $id);

    expect(array_column(gcCoordonnees($id)['contacts'], 'email'))->toBe([$saisie ?? 'zed@zz-site.example']);
})->with(['saisie' => ['saisie@zz-a.example'], 'témoin' => [null]]);

test('adresse trouvée puis écartée : pas d’appel Google Places de plus', function (?string $motif, int $appels) {
    config(['services.google.places.smart_skip' => true]);
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ');
    if ($motif === 'aucune adresse') {
        $this->mock(MentionsLegalesScraperService::class, fn ($m) => $m->shouldReceive('scrape')->andReturn(false));
    } elseif ($motif !== null) {
        foreach (['contact@zz-site.example', 'devis@zz-site.example'] as $adresse) {
            ListeSuppression::inscrire($adresse, $motif, 'test');
        }
    }

    gcJob($ws, $id);

    expect(GcSources::$n['places'] ?? 0)->toBe($appels);
})->with([
    'opposées' => [ListeSuppression::MANUEL, 0],
    'rebonds durs' => [ListeSuppression::REBOND_DUR, 0],
    'témoin : adresse libre' => [null, 0],
    'témoin : aucune adresse sur le site' => ['aucune adresse', 1],
]);

test('fiche opposée : les noms des dirigeants ne sont plus écrits dans `signals`, ceux déjà là ne sont pas retirés', function () {
    $ws = F::espace();
    $deja = [['last_name' => 'Zz-Ancien']];
    $opposee = F::fiche($ws, 'ZZ', ['siren' => $siren = F::siren()]);
    $connue = F::fiche($ws, 'ZZ', ['siren' => $autre = F::siren(), 'signals' => json_encode(['legal' => ['dirigeants' => $deja]])]);
    $libre = F::fiche($ws, 'ZZ LIBRE', ['siren' => $tiers = F::siren()]);
    F::opposerOrganisation($ws, $siren);
    F::opposerOrganisation($ws, $autre);
    F::opposerOrganisation(F::espace('zz-autre'), $tiers);

    foreach ([$opposee, $connue, $libre] as $id) {
        gcJob($ws, $id);
    }

    $legal = static fn (int $id): array => json_decode((string) DB::table('companies')->where('id', $id)->value('signals'), true)['legal'];
    expect($legal($opposee))->toHaveKey('ca')->not->toHaveKey('dirigeants')
        ->and($legal($connue)['dirigeants'])->toBe($deja)
        ->and($legal($libre)['dirigeants'][0]['last_name'])->toBe('Zz-Dirigeant');
});

/** @return array{0: ?string, 1: ?string} site et téléphone après le job des pharmacies */
function gcOfficine(string $ws, int $id): array
{
    (new EnrichirSiteOfficineJob($id))->pourEspace($ws)->handle(app(DomainFinderService::class), app(MentionsLegalesScraperService::class));
    $f = DB::table('companies')->where('id', $id)->first();

    return [$f->website, $f->phone];
}

test('pharmacie opposée : ni cherchée ni complétée ; libre, rebond dur ou opposée ailleurs : complétée', function () {
    $ws = F::espace();
    $attrs = ['legal_form' => '1000', 'enseigne' => 'ZZ OFFICINE'];
    $opposee = F::fiche($ws, 'ZZ', $attrs + ['siren' => $siren = F::siren()]);
    $libre = F::fiche($ws, 'ZZ', $attrs + ['siren' => $autre = F::siren(), 'email_generic' => 'connue@zz-a.example']);
    F::opposerOrganisation($ws, $siren);
    F::opposerOrganisation(F::espace('zz-autre'), $autre);
    ListeSuppression::inscrire('connue@zz-a.example', ListeSuppression::REBOND_DUR, 'test');

    expect(gcOfficine($ws, $opposee))->toBe([null, null])->and(GcSources::$n)->toBe([])
        ->and(gcOfficine($ws, $libre))->toBe(['https://zz-site.example', '0199000001']);
});

test('pharmacie : opposition arrivée pendant l’appel, ou numéro refusé par une autre liste', function () {
    $ws = F::espace();
    $attrs = ['legal_form' => '1000', 'enseigne' => 'ZZ OFFICINE'];
    foreach (['domaine' => [null, null], 'site' => ['https://zz-site.example', null]] as $source => $attendu) {
        $id = F::fiche($ws, 'ZZ', $attrs + ['siren' => $siren = F::siren()]);
        GcSources::$pendant = [$source => fn () => F::opposerOrganisation($ws, $siren)];
        expect(gcOfficine($ws, $id))->toBe($attendu);
        GcSources::$pendant = [];
    }
    DB::table('opt_out')->insert(['phone' => '0199000001', 'scope' => 'reseau', 'source' => 'test', 'created_at' => now()]);
    expect(gcOfficine($ws, F::fiche($ws, 'ZZ', $attrs))[1])->toBe('0199000002');
});

test('pharmacie, registre illisible : l’erreur remonte, rien d’écrit', function () {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ', ['legal_form' => '1000', 'website' => 'https://zz-site.example']);
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);

    expect(fn () => gcOfficine($ws, $id))->toThrow(OppositionsIllisibles::class)
        ->and(DB::table('companies')->where('id', $id)->value('phone'))->toBeNull();
});

test('fiche LIBRE : le numéro trouvé est écrit, sur chaque chemin', function (string $chemin, string $attendu) {
    $ws = F::espace();
    $attrs = $chemin === 'pharmacie' ? ['legal_form' => '1000', 'enseigne' => 'ZZ OFFICINE'] : [];
    $id = F::fiche($ws, 'ZZ LIBRE', $attrs + ['siren' => $siren = F::siren()]);
    if ($chemin === 'Google Places') {
        $this->mock(MentionsLegalesScraperService::class, fn ($m) => $m->shouldReceive('scrape')->andReturn(false));
    }
    if ($chemin === 'pharmacie') {
        gcOfficine($ws, $id);
    } elseif ($chemin === 'retour de robot') {
        $this->seed(ScrapingSourcesSeeder::class);
        config(['crm.ingest.business_workspace' => F::slug($ws)]);
        $corps = (string) json_encode([
            'schema_version' => 1, 'source' => 'mentions-legales', 'run_id' => (string) Str::uuid(), 'status' => 'success',
            'company' => ['siren' => $siren, 'fields' => ['phone' => $attendu]], 'persons' => [], 'channels' => ['emails' => [], 'phones' => [$attendu]],
        ]);
        $this->call('POST', '/api/internal/scraper-result', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WORKER_SIGNATURE' => hash_hmac('sha256', $corps, 'secret-fictif-de-test')], $corps)->assertOk();
    } else {
        gcJob($ws, $id);
    }

    expect(DB::table('companies')->where('id', $id)->value('phone'))->toBe($attendu);
})->with([
    'mentions légales' => ['mentions légales', '0199000001'],
    'Google Places' => ['Google Places', '+33 1 99 00 00 03'],
    'retour de robot' => ['retour de robot', '0199000005'],
    'pharmacie' => ['pharmacie', '0199000001'],
]);

/** Une faute de programmation DANS la garde, une fois la page du site lue : au moment de comparer les numéros. */
function gcFauteDansLaGarde(): void
{
    DB::listen(fn ($q) => isset(GcSources::$n['site']) && str_contains($q->sql, 'envoi_oppositions_registre') ? throw new TypeError('faute fictive') : null);
}

test('faute de programmation dans la garde : elle remonte telle quelle, la fiche n’est ni écrite ni dite enrichie', function () {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE', ['website' => 'https://zz-site.example']);
    gcFauteDansLaGarde();

    expect(fn () => gcJob($ws, $id))->toThrow(TypeError::class, 'faute fictive');

    $f = DB::table('companies')->where('id', $id)->first();
    expect([$f->enriched_at, $f->phone, $f->email_generic])->toBe([null, null, null])
        ->and(GcSources::$n)->not->toHaveKeys(['places'])->not->toHaveKeys(['hunter']);
});

test('TÉMOIN, faute HORS de la garde : absorbée par son étape, le reste de la cascade est fait', function () {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE');
    $this->mock(MentionsLegalesScraperService::class, fn ($m) => $m->shouldReceive('scrape')->andThrow(new TypeError('page fictive illisible')));

    gcJob($ws, $id);

    $f = DB::table('companies')->where('id', $id)->first();
    expect($f->enriched_at)->not->toBeNull()->and($f->phone)->toBe('+33 1 99 00 00 03');
});

test('prospection:enrich, la garde ne répond pas : lot arrêté, sortie en échec, aucune fiche repoussée', function (Closure $casser) {
    $ws = F::espace();
    $ids = [F::fiche($ws, 'ZZ A', ['website' => 'https://zz-site.example']), F::fiche($ws, 'ZZ B', ['website' => 'https://zz-site.example'])];
    $casser();

    $this->artisan('prospection:enrich', ['--workspace' => $ws, '--count' => 5])
        ->expectsOutputToContain('lot arrêté')->assertFailed();

    expect(GcSources::$n['site'])->toBe(1); // la seconde fiche n'est pas tentée
    foreach (DB::table('companies')->whereIn('id', $ids)->get() as $f) {
        expect($f->enriched_at)->toBeNull()->and(json_decode((string) $f->metadata, true) ?? [])->not->toHaveKey('enrichissement_echec');
    }
})->with([
    'registre illisible' => [fn () => config(['crm.provenance_tiers.cle_empreinte_telephone' => null])],
    'faute de programmation' => [fn () => gcFauteDansLaGarde()],
]);

test('pharmacie, la garde ne répond pas : le marqueur de passage est retiré, la fiche sera reprise', function (Closure $casser, string $erreur) {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ', ['legal_form' => '1000', 'website' => 'https://zz-site.example',
        'metadata' => json_encode(['enrichissement_pharmacie' => ['le' => now()->toDateTimeString()], 'autre' => 'garde'])]);
    $casser();

    expect(fn () => gcOfficine($ws, $id))->toThrow($erreur);

    $f = DB::table('companies')->where('id', $id)->first();
    expect(json_decode((string) $f->metadata, true))->toBe(['autre' => 'garde'])->and($f->phone)->toBeNull();
})->with([
    'clé des numéros absente' => [fn () => config(['crm.provenance_tiers.cle_empreinte_telephone' => null]), OppositionsIllisibles::class],
    'registre en panne dès la première lecture' => [fn () => DB::listen(fn ($q) => str_contains($q->sql, 'envoi_oppositions_registre') ? throw new RuntimeException('panne') : null), OppositionsIllisibles::class],
    'faute de programmation' => [fn () => gcFauteDansLaGarde(), TypeError::class],
]);

/** Google Places allumé (clé fictive, plus de simulacre), et un site muet : seul l'appel payé peut donner un numéro. */
function gcPlacesPayant(): void
{
    // Le quota se pose ici : son défaut est 0, et l'essai ne doit pas dépendre d'un fichier `.env`.
    config(['services.scrapers.mock' => false, 'services.google.places.api_key' => 'cle-fictive', 'services.google.places.monthly_quota_limit' => 100]);
    test()->mock(MentionsLegalesScraperService::class, fn ($m) => $m->shouldReceive('scrape')->andReturn(false));
}

test('clé d’empreinte absente : Google Places n’est pas appelé, donc pas payé ; la fiche sera reprise', function (?string $cle, int $appels) {
    gcPlacesPayant();
    config(['crm.provenance_tiers.cle_empreinte_telephone' => $cle]);
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE');
    $lancer = fn () => gcJob($ws, $id);

    $appels === 0 ? expect($lancer)->toThrow(OppositionsIllisibles::class) : $lancer();

    expect(GcSources::$n['places'] ?? 0)->toBe($appels)
        ->and(DB::table('companies')->where('id', $id)->value('enriched_at') === null)->toBe($appels === 0);
})->with(['absente' => [null, 0], 'trop courte' => ['courte', 0], 'témoin : valable' => [str_repeat('cle-fictive-', 4), 1]]);

test('clé d’empreinte absente mais aucun appel à payer (simulacre, clé Google absente, quota épuisé) : la fiche libre n’est pas bloquée', function (array $reglages) {
    gcPlacesPayant();
    config($reglages + ['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    Http::swap(new Factory);
    Http::fake();
    $this->app->instance(GooglePlacesClient::class, new GooglePlacesClient);
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE');

    gcJob($ws, $id);

    Http::assertNothingSent();
    expect(DB::table('companies')->where('id', $id)->value('enriched_at'))->not->toBeNull();
})->with([
    'simulacre' => [['services.scrapers.mock' => true]],
    'clé Google absente' => [['services.google.places.api_key' => null]],
    'quota épuisé' => [['services.google.places.monthly_quota_limit' => 0]],
]);

/** Clé d'empreinte absente et fiche que l'étape Google Places saute d'elle-même. */
function gcSansCle(array $attrs, bool $saut = true): array
{
    gcPlacesPayant();
    config(['services.google.places.smart_skip' => $saut, 'crm.provenance_tiers.cle_empreinte_telephone' => null]);
    $ws = F::espace();

    return [$ws, F::fiche($ws, 'ZZ', $attrs)];
}

test('clé d’empreinte absente, fiche qui n’appellerait PAS Google : enrichie, rien payé', function (array $attrs, bool $contact) {
    [$ws, $id] = gcSansCle($attrs);
    if ($contact) {
        F::contact($ws, $id, 'Zed', 'Zz-Joignable', ['email' => 'zed@zz-a.example', 'email_status' => 'valid']);
    }

    gcJob($ws, $id);

    expect(GcSources::$n)->not->toHaveKey('places')
        ->and(DB::table('companies')->where('id', $id)->value('enriched_at'))->not->toBeNull();
})->with([
    'déjà complétée par Google' => [['signals' => '{"google_places": {"enriched_at": "2026-12-01"}}'], false],
    'adresse déjà connue' => [['email_generic' => 'connue@zz-a.example'], false],
    'contact déjà joignable' => [[], true],
]);

test('TÉMOIN, clé d’empreinte absente : arrêt en tête dès que Google, ou Brave, serait appelé', function (array $attrs, bool $saut, array $brave) {
    [$ws, $id] = gcSansCle($attrs, $saut);
    config($brave);

    expect(fn () => gcJob($ws, $id))->toThrow(OppositionsIllisibles::class)
        ->and(GcSources::$n)->toBe([])
        ->and(DB::table('companies')->where('id', $id)->value('enriched_at'))->toBeNull();
})->with([
    'aucune adresse' => [[], true, []],
    'adresse connue, saut désactivé' => [['email_generic' => 'connue@zz-a.example'], false, []],
    'adresse connue, mais site cherché par Brave' => [['email_generic' => 'connue@zz-a.example'], true, ['services.brave.api_key' => 'cle-fictive', 'crm.brave.quotas.enrichissement' => 5]],
]);

test('fiche opposée qui n’appellerait pas Google : ni recherche ni écriture, même sans la clé ; registre en panne : arrêt', function (bool $panne) {
    [$ws, $id] = gcSansCle(['email_generic' => 'connue@zz-a.example']);
    ListeSuppression::inscrire('connue@zz-a.example', ListeSuppression::MANUEL, 'test');
    if ($panne) {
        DB::listen(fn ($q) => str_contains($q->sql, 'envoi_oppositions_registre') ? throw new RuntimeException('panne') : null);
        expect(fn () => gcJob($ws, $id))->toThrow(OppositionsIllisibles::class);
    } else {
        gcJob($ws, $id);
    }

    expect(gcCoordonnees($id))->toEqual(['mail' => 'connue@zz-a.example'] + GC_VIDE)
        ->and(array_keys(GcSources::$n))->toBe($panne ? [] : ['annuaire'])
        ->and(DB::table('companies')->where('id', $id)->value('enriched_at') === null)->toBe($panne);
})->with(['registre lisible' => [false], 'registre en panne' => [true]]);

test('saisie à la main PENDANT le passage : gardée, et tout le reste est enrichi', function (string $source, array $saisie) {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE');
    $temoin = F::fiche($ws, 'ZZ TEMOIN');
    if ($source === 'places') {
        $this->mock(MentionsLegalesScraperService::class, fn ($m) => $m->shouldReceive('scrape')->andReturn(false));
        $this->mock(DomainFinderService::class, fn ($m) => $m->shouldReceive('findAvecMethode')->andReturn(null));
    }
    GcSources::$pendant[$source] = function () use ($id, $saisie): void {
        DB::table('companies')->where('id', $id)->update($saisie);
        GcSources::$pendant = [];
    };

    gcJob($ws, $id);
    gcJob($ws, $temoin);

    $lire = static fn (int $f): array => (array) DB::table('companies')->where('id', $f)->first(['website', 'website_method', 'email_generic', 'phone']);
    $libre = $source === 'places' ? ['website' => 'https://zz-places.example', 'website_method' => null, 'email_generic' => null, 'phone' => '+33 1 99 00 00 03']
        : ['website' => 'https://zz-site.example', 'website_method' => 'brave', 'email_generic' => 'contact@zz-site.example', 'phone' => '0199000001'];
    expect($lire($id))->toBe([...$libre, ...$saisie])->and($lire($temoin))->toBe($libre)
        ->and(DB::table('companies')->where('id', $id)->value('enriched_at'))->not->toBeNull();
    if ($source === 'site') { // rien de ce qui a été lu n'est perdu : les canaux gardent tout
        expect(gcCoordonnees($id)['canaux'])->toBe(['emails' => ['contact@zz-site.example', 'devis@zz-site.example'], 'phones' => ['0199000001', '0199000002']]);
    }
})->with([
    'site, pendant la recherche de domaine' => ['domaine', ['website' => 'https://zz-saisi.example', 'website_method' => 'manual']],
    'téléphone, pendant la lecture du site' => ['site', ['phone' => '0199000077']],
    'e-mail, pendant la lecture du site' => ['site', ['email_generic' => 'saisie@zz-a.example']],
    'site, pendant Google Places' => ['places', ['website' => 'https://zz-saisi.example']],
    'téléphone, pendant Google Places' => ['places', ['phone' => '0199000077']],
]);

test('site saisi pendant la recherche : c’est lui qui est lu ensuite, pas celui qui a été trouvé', function () {
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE');
    GcSources::$pendant['domaine'] = fn () => DB::table('companies')->where('id', $id)->update(['website' => 'https://zz-saisi.example']);

    gcJob($ws, $id);

    Http::assertSent(fn ($r): bool => str_starts_with($r->url(), 'https://zz-saisi.example/'));
    Http::assertNotSent(fn ($r): bool => str_starts_with($r->url(), 'https://zz-site.example/'));
});

test('fiche chargée AVANT la saisie (lot de `prospection:enrich`) : gardée ; un champ vide ou resté vide est rempli', function () {
    $ws = F::espace();
    [$saisie, $vide] = [F::fiche($ws, 'ZZ LIBRE'), F::fiche($ws, 'ZZ LIBRE', ['website' => '', 'phone' => '', 'email_generic' => ''])];
    [$a, $b] = [Company::findOrFail($saisie), Company::findOrFail($vide)];
    DB::table('companies')->where('id', $saisie)->update(['website' => 'https://zz-saisi.example', 'phone' => '0199000077', 'email_generic' => 'saisie@zz-a.example']);

    app(WaterfallOrchestrator::class)->enrich($a);
    app(WaterfallOrchestrator::class)->enrich($b);

    $lire = static fn (int $id): array => array_values(array_intersect_key(gcCoordonnees($id), ['site' => 1, 'mail' => 1, 'tel' => 1]));
    expect($lire($saisie))->toBe(['https://zz-saisi.example', 'saisie@zz-a.example', '0199000077'])
        ->and($lire($vide))->toBe(['https://zz-site.example', 'contact@zz-site.example', '0199000001']);
});

/** @return array<string, mixed> tout ce que la base porte de la fiche, et le nombre de passages notés */
function gcPhoto(int $id): array
{
    return (array) DB::table('companies')->where('id', $id)->first() + ['passages' => DB::table('scraper_runs')->where('company_id', $id)->count()];
}

test('clé d’empreinte absente : contrôlée en TÊTE, avant toute recherche ; rien n’est écrit à moitié, et l’arrêt est dit', function (Closure $payant) {
    $payant();
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE');
    $avant = gcPhoto($id);
    $journal = Log::spy();

    expect(fn () => gcJob($ws, $id))->toThrow(OppositionsIllisibles::class);

    expect(GcSources::$n)->toBe([])->and(gcPhoto($id))->toBe($avant)->and(DB::table('contacts')->where('company_id', $id)->count())->toBe(0);
    $journal->shouldHaveReceived('error')->withArgs(fn (string $m): bool => str_contains($m, 'arrêté avant toute recherche'))->once();
})->with([
    'Google Places' => [fn () => gcPlacesPayant()],
    'Brave seul' => [fn () => config(['services.brave.api_key' => 'cle-fictive', 'crm.brave.quotas.enrichissement' => 10])],
]);

test('TÉMOIN, clé d’empreinte absente mais passage SANS payant, ou interrupteur fermé : la fiche libre n’est pas bloquée', function (bool $sansPayant) {
    gcPlacesPayant();
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null, 'crm.enrichissement.payant_actif' => $sansPayant]);
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ LIBRE');

    (new EnrichCompanyJob($id))->sansPayant($sansPayant)->pourEspace($ws)->handle(app(WaterfallOrchestrator::class));

    expect(GcSources::$n)->not->toHaveKeys(['places'])->not->toHaveKeys(['hunter'])
        ->and(DB::table('companies')->where('id', $id)->value('enriched_at'))->not->toBeNull();
})->with(['sans payant' => [true], 'interrupteur fermé' => [false]]);

test('réponse Google déjà en cache : aucun appel, donc la clé d’empreinte n’est pas demandée ; un numéro en cache n’est pourtant jamais écrit sans elle', function (mixed $cache, bool $bloquee) {
    gcPlacesPayant();
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    Http::swap(new Factory);
    Http::fake();
    $this->app->instance(GooglePlacesClient::class, new GooglePlacesClient);
    Cache::put('gplaces:searchText:' . md5('ZZ ZZ-Ville|FR'), $cache, 60);
    $ws = F::espace();
    $id = F::fiche($ws, 'ZZ', ['city' => 'ZZ-Ville', 'city_name' => 'ZZ-Ville']);
    $lancer = fn () => gcJob($ws, $id);

    $bloquee ? expect($lancer)->toThrow(OppositionsIllisibles::class) : $lancer();

    Http::assertNothingSent();
    $f = DB::table('companies')->where('id', $id)->first();
    expect($f->enriched_at === null)->toBe($bloquee)->and($f->phone)->toBeNull();
})->with([
    'aucun résultat' => ['__null__', false],
    'résultat sans numéro' => [['id' => 'zz'], false],
    'résultat avec un numéro' => [['id' => 'zz', 'internationalPhoneNumber' => '+33 1 99 00 00 03'], true],
]);

test('cascade après une fusion : le standard refusé par un homonyme resté sur la fiche absorbée n’est pas réécrit', function (bool $refus) {
    $ws = F::espace();
    $a = F::sansSiren($ws, 'ZZ LIBRE', ['postcode' => '69010']);
    $b = F::fiche($ws, 'ZZ LIBRE', ['postcode' => '69010']);
    F::contact($ws, $a, 'Zed', 'ZZJUMEAU', ['phone' => '01 99 00 00 01', 'metadata' => json_encode($refus ? ['telephone_ecarte_le' => '2026-12-01'] : (object) [])]);
    $jumeau = F::contact($ws, $b, 'Zed', 'ZZJUMEAU', ['phone' => null]);
    WorkspaceContext::run($ws, fn () => app(FusionFiches::class)->fusionner($ws, $b, $a, Rapprochement::NOM_CP, FusionFiches::MODE_MANUEL, null, null, 'test'));
    DB::table('contacts')->where('id', $jumeau)->update(['phone' => null]);

    gcJob($ws, $b);

    $c = gcCoordonnees($b);
    expect($c['tel'])->toBe($refus ? '0199000002' : '0199000001')
        ->and($c['canaux']['phones'])->toBe($refus ? ['0199000002'] : ['0199000001', '0199000002']);
})->with(['refusé' => [true], 'témoin' => [false]]);
