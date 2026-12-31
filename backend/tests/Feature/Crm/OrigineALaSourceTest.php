<?php

declare(strict_types=1);

use App\Crm\Annuaire\SourceAnnuaire;
use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Crm\Scraping\ScrapedRecord;
use App\Crm\Scraping\ScrapedRecordIngestService;
use App\Crm\Sites\SiteFiable;
use App\Crm\Sites\TraceLectureAdresse;
use App\Envoi\Campagnes\AdresseGeneraleFiche;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Models\Company;
use App\Services\Legal\MentionsLegalesScraperService;
use Database\Seeders\ScrapingSourcesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * L'origine d'une adresse générale est gardée À LA SOURCE : page et date de la lecture ; l'origine « site vérifié » seulement quand le site
 * est prouvé par son SIREN. Aucun appel réseau, fixtures fictives (domaines en `.example`).
 */

beforeEach(function () {
    config([
        'crm.ingest.business_workspace' => 'axion-ia',
        'crm.scrape_funnel.enabled' => true,
        'crm.scrape_funnel.validate_mx' => false,
        'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4),
    ]);
    $this->espace = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Str::uuid());
    if (! DB::table('workspaces')->where('id', $this->espace)->exists()) {
        DB::table('workspaces')->insert([
            'id' => $this->espace, 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}',
            'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    Carbon::setTestNow(Carbon::parse('2026-10-06 08:00:00', 'UTC'));
    Sleep::fake();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @return array<string, mixed> */
function oalsMarqueur(string $hote, array $attrs = []): array
{
    return [SiteFiable::CLE => $attrs + ['statut' => 'verifie', 'url' => "https://{$hote}/", 'preuve' => 'siren-mentions', 'le' => '2026-10-05']];
}

function oalsFiche(string $espace, array $attrs = [], ?array $metadata = null, string $hote = 'zz-source.example'): int
{
    return F::fiche($espace, 'ZZ SOURCE', $attrs + [
        'website' => "https://{$hote}/",
        'website_method' => 'guess',
        'metadata' => json_encode($metadata ?? oalsMarqueur($hote)),
        'email_generic' => "contact@{$hote}",
        'field_origins' => json_encode(['email_generic' => 'collected']),
    ]);
}

/** @return array<string, mixed> */
function oalsJson(int $id, string $colonne): array
{
    return (array) json_decode((string) DB::table('companies')->where('id', $id)->value($colonne), true);
}

function oalsOrigine(int $id): ?string
{
    return oalsJson($id, 'field_origins')['email_generic'] ?? null;
}

function oalsNoter(string $espace, int $id, string $email = 'contact@zz-source.example', string $page = 'https://zz-source.example/contact'): void
{
    TraceLectureAdresse::noter($espace, $id, [$email => $page], 'mentions-legales', Carbon::parse('2026-10-06 07:00:00', 'UTC'));
}

// ── La trace et l'origine ──────────────────────────────────────────────────

it('garde la page, la date et la preuve du site, sans l\'adresse en clair, et pose l\'origine', function () {
    $id = oalsFiche($this->espace);

    oalsNoter($this->espace, $id);

    $signals = oalsJson($id, 'signals');
    expect($signals['adresse_lue'] ?? null)->toMatchArray([
        'site' => 'https://zz-source.example/', 'page' => 'https://zz-source.example/contact', 'le' => '2026-10-06',
        'source' => 'mentions-legales', 'preuve_site' => 'siren-mentions', 'preuve_site_le' => '2026-10-05',
    ])
        ->and(json_encode($signals))->not->toContain('contact@zz-source.example')
        ->and(oalsOrigine($id))->toBe('site-verifie')
        ->and(AdresseGeneraleFiche::source(oalsOrigine($id)))->toBe('le site Internet de votre entreprise');
});

it('la trace ne se lit que pour l\'adresse qu\'elle prouve', function () {
    $id = oalsFiche($this->espace);
    oalsNoter($this->espace, $id);
    $signals = DB::table('companies')->where('id', $id)->value('signals');

    expect(TraceLectureAdresse::lire($signals, ' Contact@ZZ-Source.example ')['page'] ?? null)->toBe('https://zz-source.example/contact')
        ->and(TraceLectureAdresse::lire($signals, 'info@zz-source.example'))->toBeNull()
        ->and(TraceLectureAdresse::lire('{}', 'contact@zz-source.example'))->toBeNull();
});

it('ne note rien pour une adresse hors de la liste admise (personne possible)', function () {
    $id = oalsFiche($this->espace, ['email_generic' => 'jean.durand@zz-source.example']);

    oalsNoter($this->espace, $id, 'jean.durand@zz-source.example');

    expect(oalsJson($id, 'signals'))->not->toHaveKey('adresse_lue')
        ->and(oalsOrigine($id))->toBe('collected');
});

it('ne note rien quand l\'adresse lue n\'est pas celle de la fiche', function () {
    $id = oalsFiche($this->espace);

    oalsNoter($this->espace, $id, 'info@zz-source.example');

    expect(oalsJson($id, 'signals'))->not->toHaveKey('adresse_lue')
        ->and(oalsOrigine($id))->toBe('collected');
});

it('garde la trace mais ne pose PAS l\'origine quand une condition manque', function (Closure $preparer) {
    [$id, $email, $page, $attendue] = $preparer($this->espace);

    oalsNoter($this->espace, $id, $email, $page);

    expect(oalsOrigine($id))->toBe($attendue)
        ->and(oalsJson($id, 'signals'))->toHaveKey('adresse_lue');
})->with(function () {
    $email = 'contact@zz-source.example';
    $page = 'https://zz-source.example/contact';
    $cas = static fn (array $attrs = [], ?array $metadata = null, ?string $p = null, ?string $attendue = 'collected'): Closure
        => static fn (string $ws): array => [oalsFiche($ws, $attrs, $metadata), $email, $p ?? $page, $attendue];

    return [
        'saisie à la main' => [$cas(['field_origins' => json_encode(['email_generic' => 'manual'])], attendue: 'manual')],
        'déclarée' => [$cas(['field_origins' => json_encode(['email_generic' => 'declared'])], attendue: 'declared')],
        'autre origine connue' => [$cas(['field_origins' => json_encode(['email_generic' => 'annuaire-service-public'])], attendue: 'annuaire-service-public')],
        'site non vérifié' => [$cas([], [])],
        'preuve sans SIREN' => [$cas([], oalsMarqueur('zz-source.example', ['preuve' => 'annuaire-service-public']))],
        'ancien site remplacé' => [$cas([], oalsMarqueur('zz-source.example', ['ancien' => ['url' => 'https://zz-ancien.example/']]))],
        'preuve d\'un autre site' => [$cas([], oalsMarqueur('zz-autre.example'))],
        'page lue sur un autre domaine' => [$cas(p: 'https://zz-annuaire.example/fiche')],
        'adresse d\'un autre domaine' => [static function (string $ws) use ($page): array {
            return [oalsFiche($ws, ['email_generic' => 'contact@zz-agence.example']), 'contact@zz-agence.example', $page, 'collected'];
        }],
        'organisation opposée' => [static function (string $ws) use ($email, $page): array {
            $id = oalsFiche($ws, ['siren' => '130005481']);
            app(RegistreOppositionManuel::class)->inscrire($ws, 'organisation', '130005481', 'zz', 'zz');

            return [$id, $email, $page, 'collected'];
        }],
        'adresse OpenStreetMap' => [$cas([], oalsMarqueur('zz-source.example') + ['email_source' => 'osm'])],
        'à ne pas démarcher' => [static function (string $ws) use ($email, $page): array {
            $id = oalsFiche($ws, ['siren' => '900000704']);
            DB::insert('INSERT INTO entreprises_ne_pas_demarcher (workspace_id, siren, fin_le, empreinte) VALUES (?, ?, ?, ?)',
                [$ws, '900000704', '2027-12-31', NePasDemarcher::empreinte('900000704', null, '2027-12-31')]);

            return [$id, $email, $page, 'collected'];
        }],
        'fiche protégée' => [static function (string $ws) use ($email, $page): array {
            $id = oalsFiche($ws);
            $tag = (int) DB::table('tags')->insertGetId(['workspace_id' => $ws, 'slug' => App\Crm\FichesProtegees::TAGS[0], 'name' => 'zz', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('company_tag')->insert(['company_id' => $id, 'tag_id' => $tag]);

            return [$id, $email, $page, 'collected'];
        }],
    ];
});

it('une lecture hors du site ne remplace pas la trace prise sur le site', function () {
    $id = oalsFiche($this->espace, metadata: []);
    oalsNoter($this->espace, $id);
    oalsNoter($this->espace, $id, page: 'https://zz-annuaire.example/fiche');

    expect(oalsJson($id, 'signals')['adresse_lue']['page'])->toBe('https://zz-source.example/contact');
});

// ── Le collecteur des mentions légales ─────────────────────────────────────

function oalsReseau(string $hote, string $contact): void
{
    $page = '<html><body>' . str_repeat('Texte de présentation fictif. ', 40) . $contact . '</body></html>';
    Http::fake([
        "{$hote}/contact" => Http::response($page, 200),
        '*' => Http::response('', 404),
    ]);
}

it('le collecteur des mentions légales garde la page et la date, et pose l\'origine sur un site prouvé', function () {
    $id = oalsFiche($this->espace, ['email_generic' => null, 'field_origins' => '{}']);
    oalsReseau('zz-source.example', 'contact@zz-source.example');

    $fiche = Company::withoutGlobalScopes()->findOrFail($id);
    expect((new MentionsLegalesScraperService)->scrape($fiche))->toBeTrue();

    $trace = TraceLectureAdresse::lire(DB::table('companies')->where('id', $id)->value('signals'), 'contact@zz-source.example');
    expect($trace)->toMatchArray(['page' => 'https://zz-source.example/contact', 'le' => '2026-10-06', 'source' => 'mentions-legales'])
        ->and(oalsOrigine($id))->toBe('site-verifie')
        // La fiche en mémoire porte la trace : un `save()` suivant de la cascade ne l'efface pas.
        ->and($fiche->signals)->toHaveKey('adresse_lue');
});

it('le collecteur garde la trace d\'un site pas encore prouvé, sans poser d\'origine', function () {
    $id = oalsFiche($this->espace, ['email_generic' => null, 'field_origins' => '{}'], []);
    oalsReseau('zz-source.example', 'contact@zz-source.example');

    (new MentionsLegalesScraperService)->scrape(Company::withoutGlobalScopes()->findOrFail($id));

    expect(oalsJson($id, 'signals')['adresse_lue']['page'] ?? null)->toBe('https://zz-source.example/contact')
        ->and(oalsOrigine($id))->toBeNull();
});

it('le collecteur note l\'origine d\'une adresse identique déjà en place', function () {
    $id = oalsFiche($this->espace);
    oalsReseau('zz-source.example', 'contact@zz-source.example');

    (new MentionsLegalesScraperService)->scrape(Company::withoutGlobalScopes()->findOrFail($id));

    expect(oalsOrigine($id))->toBe('site-verifie');
});

// ── L'ingestion de collecte ────────────────────────────────────────────────

/** @param array<string, mixed> $attrs */
function oalsIngerer(string $siren, array $attrs = [], bool $dryRun = false): void
{
    app(ScrapedRecordIngestService::class)->ingest(ScrapedRecord::fromArray($attrs + [
        'schema_version' => 1,
        'source' => 'mentions-legales',
        'run_id' => (string) Str::uuid(),
        'fetched_at' => '2026-10-04T11:00:00+02:00',
        'status' => 'success',
        'company' => ['siren' => $siren, 'fields' => ['email_generic' => 'contact@zz-source.example']],
        'evidence' => ['url' => 'https://zz-source.example/mentions-legales'],
    ]), $dryRun);
}

it('l\'ingestion note la page et la date du message, et l\'origine si le site est prouvé', function () {
    $this->seed(ScrapingSourcesSeeder::class);
    $id = oalsFiche($this->espace, ['siren' => '900000701']);

    oalsIngerer('900000701');

    expect(oalsJson($id, 'signals')['adresse_lue'] ?? null)
        ->toMatchArray(['page' => 'https://zz-source.example/mentions-legales', 'le' => '2026-10-04'])
        ->and(oalsOrigine($id))->toBe('site-verifie');
});

it('l\'ingestion d\'une fiche neuve garde la trace, sans origine « site »', function () {
    $this->seed(ScrapingSourcesSeeder::class);

    oalsIngerer('900000702', ['company' => ['siren' => '900000702', 'fields' => ['website' => 'https://zz-source.example/', 'email_generic' => 'contact@zz-source.example']]]);

    $id = (int) DB::table('companies')->where('siren', '900000702')->value('id');
    expect(oalsJson($id, 'signals'))->toHaveKey('adresse_lue')
        ->and(oalsOrigine($id))->toBe('collected');
});

it('l\'ingestion ne note rien sans page ou sans date de lecture', function (string $absent) {
    $this->seed(ScrapingSourcesSeeder::class);
    $id = oalsFiche($this->espace, ['siren' => '900000703']);

    oalsIngerer('900000703', [$absent => $absent === 'evidence' ? [] : null]);

    expect(oalsJson($id, 'signals'))->not->toHaveKey('adresse_lue')
        ->and(oalsOrigine($id))->toBe('collected');
})->with(['evidence', 'fetched_at']);

// ── Le relevé sur les sites ────────────────────────────────────────────────

it('le relevé note l\'origine d\'une adresse identique retrouvée sur le site, pas à blanc', function (bool $aBlanc) {
    Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00', 'Europe/Paris'));
    // Le relevé ne visite que les fiches sans adresse fiable : ici, une adresse jugée invalide par le passé.
    $id = oalsFiche($this->espace, ['signals' => json_encode(['email_generic_verification' => ['statut' => 'invalide']])]);
    $page = '<!doctype html><html><body><p>contact@zz-source.example</p></body></html>';
    Http::fake([
        'https://zz-source.example/mentions-legales' => Http::response($page, 200, ['Content-Type' => 'text/html']),
        'https://zz-source.example/' => Http::response('<html><body><a href="/mentions-legales">Mentions légales</a></body></html>', 200, ['Content-Type' => 'text/html']),
        '*' => Http::response('', 404),
    ]);

    expect(Artisan::call('crm:entreprises:email-site-verifie', $aBlanc ? ['--dry-run' => true] : []))->toBe(0)
        ->and(Artisan::output())->toMatch('/origines notées[^|]*\|\s*1\b/u')
        ->and(oalsOrigine($id))->toBe($aBlanc ? 'collected' : 'site-verifie')
        ->and(array_key_exists('adresse_lue', oalsJson($id, 'signals')))->toBe(! $aBlanc);
})->with([false, true]);

// ── L'annuaire public ──────────────────────────────────────────────────────

function oalsAnnuaire(string $siret, string $email): void
{
    $source = new class extends SourceAnnuaire
    {
        public string $contenu = '';

        public function telecharger(string $url, string $chemin): void
        {
            file_put_contents($chemin, $this->contenu);
        }
    };
    $source->contenu = json_encode([
        'id' => 'zz-1', 'nom' => 'ZZ organisme', 'siret' => $siret, 'siren' => null, 'pivot' => '[]',
        'code_insee_commune' => null, 'type_organisme' => null, 'adresse_courriel' => $email, 'telephone' => null, 'site_internet' => null,
    ], JSON_THROW_ON_ERROR) . "\n";
    app()->instance(SourceAnnuaire::class, $source);
}

it('l\'annuaire public note l\'origine d\'une adresse identique, sans se donner le droit de l\'écraser ensuite', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-07 10:00:00', 'Europe/Paris'));
    $ws = F::espace('zz-source-annuaire');
    $siren = F::siren();
    $id = F::fiche($ws, 'ZZ COMMUNE', ['siren' => $siren, 'siret' => $siren . '00017', 'legal_form' => '7210',
        'email_generic' => 'contact@zz-public.example', 'field_origins' => json_encode(['email_generic' => 'collected'])]);
    $lancer = static fn (array $options = []): int => Artisan::call('crm:public:annuaire-officiel', ['--workspace' => $ws] + $options);

    oalsAnnuaire($siren . '00017', 'Contact@zz-public.example');
    expect($lancer(['--dry-run' => true]))->toBe(0)
        ->and(oalsOrigine($id))->toBe('collected');

    expect($lancer())->toBe(0)
        ->and(oalsOrigine($id))->toBe('annuaire-service-public');

    // Le mois suivant l'annuaire change d'adresse : la fiche ne bouge pas, une proposition est ouverte.
    Carbon::setTestNow(Carbon::parse('2026-11-07 10:00:00', 'Europe/Paris'));
    oalsAnnuaire($siren . '00017', 'accueil@zz-public.example');
    expect($lancer())->toBe(0)
        ->and(DB::table('companies')->where('id', $id)->value('email_generic'))->toBe('contact@zz-public.example')
        ->and(DB::table('propositions_champs')->where('entite_id', $id)->where('champ', 'email_generic')->count())->toBe(1);
});
