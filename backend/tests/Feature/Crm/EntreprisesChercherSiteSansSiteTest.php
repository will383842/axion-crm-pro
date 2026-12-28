<?php

/**
 * SITE POUR FICHE SANS SITE (PR 4) — `crm:entreprises:chercher-site-sans-site`.
 *
 * Fiche sans `website`, dans un lot (1 à 7) : domaines candidats tirés des
 * noms, retenus SEULEMENT si le SIREN est sur l'accueil ou les mentions
 * légales (arrivée sur le même domaine). Gardes tenues ici :
 *  1. preuve par l'accueil : `website` écrit, méthode SANS `guess`, origine
 *     du champ posée, `enriched_at` intact ;
 *  2. SIREN sur un AUTRE domaine (redirection) : rien d'écrit ;
 *  3. robots.txt interdit : la page n'est pas lue ;
 *  4. adresse interne (10.0.0.1, 169.254.169.254) : refusée par la garde SSRF ;
 *  5. `--dry-run` : zéro requête d'écriture ;
 *  6. fiche protégée ou `website` rempli entre la lecture et l'écriture : écartée ;
 *  7. disque à 86 % : arrêt, code 4 ;
 *  8. interrupteur `CRM_RECHERCHE_SITE_ACTIVE` éteint (défaut) : refus d'écrire,
 *     seul `--dry-run` passe ;
 *  9. site PAS LU (délai, 5xx, robots.txt illisible) : la fiche n'est pas
 *     marquée, elle reste à chercher ; des pannes en série arrêtent le lot ;
 * 10. fiche sans SIREN : jamais lue, jamais marquée ;
 * 11. fiche en panne trois jours différents : elle passe après les autres,
 *     sans jamais être marquée « aucun site » ;
 * 12. site vidé à la main ou organisation opposée par son SIREN : pas lue, et
 *     sans prendre une place de `--limite`.
 *
 * AUCUN réseau : `Http::fake`. Fixtures FICTIVES (noms « ZZ », domaines `.test`).
 */

use App\Crm\FichesProtegees;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Sites\GardeDisque;
use App\Crm\Sites\PerimetreEnrichissement;
use App\Crm\Sites\PreuveSiren;
use App\Crm\Sites\SiteFiable;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Jobs\RecalculerJoignabiliteJob;
use App\Services\Domain\DomainFinderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config([
        'crm.ingest.business_workspace' => 'axion-ia', 'crm.sites_candidats.extensions' => ['test'],
        'crm.enrichissement.recherche_site_active' => true,
    ]);
    $this->espace = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Str::uuid());
    if (! DB::table('workspaces')->where('id', $this->espace)->exists()) {
        DB::table('workspaces')->insert([
            'id' => $this->espace, 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}',
            'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    // Mardi 6 octobre 2026, 10:00 à Paris : dans la fenêtre.
    Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00', 'Europe/Paris'));
    Sleep::fake();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** Une fiche SANS site, tranche 11 (lot 1), jamais passée au waterfall. */
function sssFiche(string $espace, string $nom, array $attrs = []): int
{
    return F::fiche($espace, $nom, $attrs + [
        'website' => null, 'effectif_range' => '11', 'city_name' => 'ZZVILLE', 'updated_at' => '2026-01-01 00:00:00',
    ]);
}

function sssPage(string $corps): string
{
    return '<!doctype html><html><head><meta charset="utf-8"><title>Accueil</title></head><body><p>' . $corps . '</p></body></html>';
}

/** Faux réseau : robots.txt absent, une page par URL, le reste en 404. */
function sssReseau(array $pages, array &$demandes = []): void
{
    Http::fake(function (Request $q) use ($pages, &$demandes) {
        $demandes[] = $q->url();
        $r = $pages[$q->url()] ?? null;
        if (is_string($r)) {
            return Http::response($r, 200, ['Content-Type' => str_ends_with($q->url(), '/robots.txt') ? 'text/plain' : 'text/html; charset=utf-8']);
        }
        if (is_array($r)) {
            return Http::response($r[1], $r[0], $r[2] ?? []);
        }

        return Http::response('', 404);
    });
}

/** @return array{code: int, sortie: string} */
function sssLancer(array $options = []): array
{
    $code = Artisan::call('crm:entreprises:chercher-site-sans-site', $options + ['--lot' => '1']);

    return ['code' => $code, 'sortie' => Artisan::output()];
}

function sssLigne(int $id): object
{
    return DB::table('companies')->where('id', $id)->first();
}

function sssRecherche(int $id): ?array
{
    $m = json_decode((string) sssLigne($id)->metadata, true);

    return is_array($m) && is_array($m[PerimetreEnrichissement::MARQUEUR] ?? null) ? $m[PerimetreEnrichissement::MARQUEUR] : null;
}

test('SIREN sur l accueil du candidat : website écrit, méthode sans guess, origine posée, enriched_at intact', function () {
    $id = sssFiche($this->espace, 'ZZ BOULANGERIE FICTIVE');
    $avant = sssLigne($id);
    sssReseau(['https://zzboulangeriefictive.test/' => sssPage('RCS ZZVILLE ' . $avant->siren)]);

    $r = sssLancer();
    $l = sssLigne($id);

    expect($r['code'])->toBe(0)
        ->and($l->website)->toBe('https://zzboulangeriefictive.test/')
        ->and($l->website_method)->toBe('candidat-prouve')
        ->and($l->website_method)->not->toStartWith('guess')
        ->and(json_decode((string) $l->field_origins, true)['website'] ?? null)->toBe('candidat')
        ->and(json_decode((string) $l->field_origins_at, true)['website'] ?? null)->not->toBeNull()
        ->and($l->enriched_at)->toBeNull()
        ->and((string) $l->updated_at)->toBe((string) $avant->updated_at)
        ->and(json_decode((string) $l->metadata, true)[SiteFiable::CLE])->toMatchArray(['statut' => 'trouve-verifie', 'origine' => 'candidat'])
        ->and(SiteFiable::estNonVerifie($l->website_method, $l->metadata))->toBeFalse();
    // Ni SIREN ni domaine au rapport.
    expect($r['sortie'])->not->toContain($avant->siren)->and($r['sortie'])->not->toContain('zzboulangerie');
});

test('SIREN seulement sur un AUTRE domaine (redirection) : rien d écrit, marqueur aucun', function () {
    $id = sssFiche($this->espace, 'ZZ PLOMBERIE FICTIVE');
    sssReseau([
        'https://zzplomberiefictive.test/' => [301, '', ['Location' => 'https://zz-annuaire.test/fiche']],
        'https://zz-annuaire.test/fiche' => sssPage('SIREN ' . sssLigne($id)->siren),
    ]);

    sssLancer();

    expect(sssLigne($id)->website)->toBeNull()
        ->and(sssLigne($id)->website_method)->toBeNull()
        ->and(sssRecherche($id))->toMatchArray(['etape' => 'candidats', 'resultat' => 'aucun', 'lot' => 1]);
});

test('robots.txt interdit : la page du candidat n est pas lue', function () {
    $id = sssFiche($this->espace, 'ZZ GARAGE FICTIF');
    $demandes = [];
    sssReseau([
        'https://zzgaragefictif.test/robots.txt' => "User-agent: *\nDisallow: /",
        'https://zzgaragefictif.test/' => sssPage('SIREN ' . sssLigne($id)->siren),
    ], $demandes);

    sssLancer();

    expect($demandes)->not->toContain('https://zzgaragefictif.test/')
        ->and(sssLigne($id)->website)->toBeNull();
});

test('adresse interne (10.0.0.1, 169.254.169.254) : refusée par la garde SSRF, jamais contactée', function () {
    $id = sssFiche($this->espace, 'ZZ INTERNE FICTIVE');
    $demandes = [];
    sssReseau([
        'https://zzinternefictive.test/' => [302, '', ['Location' => 'http://10.0.0.1/']],
        'https://zz-interne-fictive.test/' => [302, '', ['Location' => 'http://169.254.169.254/latest/']],
        'http://10.0.0.1/' => sssPage('SIREN ' . sssLigne($id)->siren),
        'http://169.254.169.254/latest/' => sssPage('SIREN ' . sssLigne($id)->siren),
    ], $demandes);

    sssLancer();

    expect($demandes)->not->toContain('http://10.0.0.1/')
        ->and($demandes)->not->toContain('http://169.254.169.254/latest/')
        ->and(sssLigne($id)->website)->toBeNull();
});

test('--dry-run : sites lus, zéro requête d écriture', function () {
    $id = sssFiche($this->espace, 'ZZ BLANC FICTIF');
    sssReseau(['https://zzblancfictif.test/' => sssPage('SIREN ' . sssLigne($id)->siren)]);
    $ecritures = 0;
    DB::listen(function ($q) use (&$ecritures) {
        if (preg_match('/^\s*(update|insert|delete)\b/i', $q->sql) === 1) {
            $ecritures++;
        }
    });

    $r = sssLancer(['--dry-run' => true]);

    expect($r['code'])->toBe(0)
        ->and($ecritures)->toBe(0)
        ->and(sssLigne($id)->website)->toBeNull()
        ->and(sssRecherche($id))->toBeNull();
});

test('fiche protégée ou website rempli entre la lecture et l écriture : écartée', function () {
    $rempli = sssFiche($this->espace, 'ZZ REMPLIE FICTIVE');
    $protegee = sssFiche($this->espace, 'ZZ PROTEGEE FICTIVE');
    $sirenRempli = sssLigne($rempli)->siren;
    $sirenProtegee = sssLigne($protegee)->siren;
    $tag = F::tag($this->espace, FichesProtegees::TAG_FEDERATIONS);
    Http::fake(function (Request $q) use ($rempli, $protegee, $sirenRempli, $sirenProtegee, $tag) {
        if ($q->url() === 'https://zzrempliefictive.test/') {
            DB::table('companies')->where('id', $rempli)->update(['website' => 'https://zz-saisi-main.test/']);

            return Http::response(sssPage('SIREN ' . $sirenRempli), 200, ['Content-Type' => 'text/html']);
        }
        if ($q->url() === 'https://zzprotegeefictive.test/') {
            F::lier($this->espace, $protegee, $tag);

            return Http::response(sssPage('SIREN ' . $sirenProtegee), 200, ['Content-Type' => 'text/html']);
        }

        return Http::response('', 404);
    });

    $r = sssLancer();

    expect(sssLigne($rempli)->website)->toBe('https://zz-saisi-main.test/')
        ->and(sssLigne($rempli)->website_method)->toBeNull()
        ->and(sssLigne($protegee)->website)->toBeNull()
        ->and(sssLigne($protegee)->website_method)->toBeNull()
        ->and($r['sortie'])->toMatch('/écartées\D+2\b/u');
});

test('disque à 86 % : arrêt avec le code 4, rien lu ni écrit ; à 84 % : on continue', function () {
    $id = sssFiche($this->espace, 'ZZ DISQUE FICTIF');
    $demandes = [];
    sssReseau(['https://zzdisquefictif.test/' => sssPage('SIREN ' . sssLigne($id)->siren)], $demandes);

    app()->instance(GardeDisque::class, new GardeDisque('/', static fn (): float => 14.0, static fn (): float => 100.0));
    $r = sssLancer();
    expect($r['code'])->toBe(GardeDisque::CODE_SORTIE)->and($demandes)->toBe([])->and(sssLigne($id)->website)->toBeNull();

    app()->instance(GardeDisque::class, new GardeDisque('/', static fn (): float => 16.0, static fn (): float => 100.0));
    expect(sssLancer()['code'])->toBe(0)->and(sssLigne($id)->website)->toBe('https://zzdisquefictif.test/');
});

test('options invalides refusées ; --limite borne les fiches lues', function () {
    sssFiche($this->espace, 'ZZ UN FICTIF');
    sssFiche($this->espace, 'ZZ DEUX FICTIF');
    sssReseau([]);

    expect(Artisan::call('crm:entreprises:chercher-site-sans-site'))->toBe(1)
        ->and(sssLancer(['--lot' => '8'])['code'])->toBe(1)
        ->and(sssLancer(['--jusqua' => '25:00'])['code'])->toBe(1);

    $r = sssLancer(['--limite' => '1']);
    expect($r['sortie'])->toMatch('/fiches lues\D+1\b/u');
});

test('interrupteur éteint : refus d écrire, aucune requête ; --dry-run reste possible', function () {
    config(['crm.enrichissement.recherche_site_active' => false]);
    $id = sssFiche($this->espace, 'ZZ ETEINTE FICTIVE');
    $demandes = [];
    sssReseau(['https://zzeteintefictive.test/' => sssPage('SIREN ' . sssLigne($id)->siren)], $demandes);

    $r = sssLancer(['--forcer' => true]);
    expect($r['code'])->toBe(1)
        ->and($r['sortie'])->toContain('CRM_RECHERCHE_SITE_ACTIVE')
        ->and($demandes)->toBe([])
        ->and(sssLigne($id)->website)->toBeNull()
        ->and(sssRecherche($id))->toBeNull();

    $r = sssLancer(['--dry-run' => true]);
    expect($r['code'])->toBe(0)
        ->and($r['sortie'])->toMatch('/sites prouvés par le SIREN\D+1\b/u')
        ->and(sssLigne($id)->website)->toBeNull();
});

test('SIREN sur les mentions légales du même domaine : prouvé', function () {
    $id = sssFiche($this->espace, 'ZZ MENTIONS FICTIVE');
    sssReseau([
        'https://zzmentionsfictive.test/' => '<html><body><a href="/legal">Mentions légales</a></body></html>',
        'https://zzmentionsfictive.test/legal' => sssPage('SIREN ' . sssLigne($id)->siren),
    ]);

    sssLancer();

    expect(sssLigne($id)->website)->toBe('https://zzmentionsfictive.test/')
        ->and(json_decode((string) sssLigne($id)->metadata, true)[SiteFiable::CLE]['preuve'] ?? null)->toBe('siren-mentions');
});

test('site vidé à la main (origine manual ou declared), ou fiche fermée pendant la lecture : jamais écrit', function () {
    $manuelle = sssFiche($this->espace, 'ZZ MANUELLE FICTIVE', ['field_origins' => json_encode(['website' => 'manual'])]);
    $fermee = sssFiche($this->espace, 'ZZ FERMEE FICTIVE');
    $sirens = [$manuelle => sssLigne($manuelle)->siren, $fermee => sssLigne($fermee)->siren];
    Http::fake(function (Request $q) use ($manuelle, $fermee, $sirens) {
        if ($q->url() === 'https://zzfermeefictive.test/') {
            DB::table('companies')->where('id', $fermee)->update(['insee_ferme_le' => '2026-10-01']);

            return Http::response(sssPage('SIREN ' . $sirens[$fermee]), 200, ['Content-Type' => 'text/html']);
        }

        return $q->url() === 'https://zzmanuellefictive.test/'
            ? Http::response(sssPage('SIREN ' . $sirens[$manuelle]), 200, ['Content-Type' => 'text/html'])
            : Http::response('', 404);
    });

    $r = sssLancer();

    expect(sssLigne($manuelle)->website)->toBeNull()
        ->and(sssLigne($fermee)->website)->toBeNull()
        ->and($r['sortie'])->toMatch('/écartées\D+2\b/u');
});

test('metadata « [] » : le marqueur est bien posé, la fiche n est pas relue sans fin', function () {
    $id = sssFiche($this->espace, 'ZZ TABLEAU FICTIF', ['metadata' => '[]']);
    sssReseau([]);

    sssLancer();

    expect(sssRecherche($id))->toMatchArray(['resultat' => 'aucun']);
});

test('robot honnête, éteint par défaut, jamais inscrite au calendrier', function () {
    $agents = [];
    sssFiche($this->espace, 'ZZ ROBOT FICTIF');
    Http::fake(function (Request $q) use (&$agents) {
        $agents[] = $q->header('User-Agent')[0] ?? '';

        return Http::response('', 404);
    });
    sssLancer();

    expect($agents)->not->toBeEmpty()
        ->and(implode(' ', $agents))->toContain('AxionCRM')->not->toContain('Mozilla')
        ->and((require config_path('crm.php'))['enrichissement']['recherche_site_active'])->toBeFalse()
        ->and((string) file_get_contents(base_path('routes/console.php')))->not->toContain('chercher-site-sans-site');
});

test('site pas lu (délai, 5xx, robots.txt illisible, mentions en panne) : fiche non marquée, reprise au lancement suivant', function (Closure $panne) {
    $id = sssFiche($this->espace, 'ZZ PANNE FICTIVE');
    $enPanne = true;
    $siren = sssLigne($id)->siren;
    Http::fake(function (Request $q) use (&$enPanne, $panne, $siren) {
        if (! str_starts_with($q->url(), 'https://zzpannefictive.test/')) {
            return Http::response('', 404);
        }

        return ($enPanne ? $panne($q->url()) : null) ?? (str_ends_with($q->url(), '/robots.txt') ? Http::response('', 404)
            : Http::response(str_ends_with($q->url(), '/legal') ? sssPage('SIREN ' . $siren) : '<a href="/legal">Mentions légales</a>', 200, ['Content-Type' => 'text/html']));
    });

    $r = sssLancer();
    expect($r['code'])->toBe(0)
        ->and(sssRecherche($id))->toBeNull()
        ->and(sssLigne($id)->website)->toBeNull()
        ->and($r['sortie'])->toMatch('/pas lues[^|]*\|\s*1\b/u')
        ->and($r['sortie'])->toMatch('/toujours sans site[^|]*\|\s*0\b/u');

    $enPanne = false;
    sssLancer();
    expect(sssLigne($id)->website)->toBe('https://zzpannefictive.test/');
})->with([
    'délai dépassé' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out')],
    'erreur 503' => [fn (string $url) => str_ends_with($url, '/robots.txt') ? null : Http::response('', 503)],
    'robots.txt en erreur 500' => [fn (string $url) => str_ends_with($url, '/robots.txt') ? Http::response('', 500) : null],
    'mentions légales en 502' => [fn (string $url) => str_ends_with($url, '/legal') ? Http::response('', 502) : null],
]);

test('réponse qui vaut jugement (404, certificat refusé, robots.txt qui interdit) : la fiche est marquée', function (Closure $reponse) {
    $id = sssFiche($this->espace, 'ZZ JUGEE FICTIVE');
    Http::fake(fn (Request $q) => $reponse($q->url()) ?? Http::response('', 404));

    sssLancer();

    expect(sssRecherche($id))->toMatchArray(['resultat' => 'aucun']);
})->with([
    '404' => [fn () => null],
    'certificat refusé' => [fn () => throw new ConnectionException('cURL error 60: SSL certificate problem')],
    'interdit' => [fn (string $url) => str_ends_with($url, '/robots.txt') ? Http::response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']) : null],
]);

test('DNS : un domaine qui n existe pas vaut jugement, un DNS en panne non', function (Closure $dns, bool $pasLu) {
    $ancien = getenv('SSRF_GUARD_REQUIRE_DNS');
    putenv('SSRF_GUARD_REQUIRE_DNS=1');
    try {
        Http::fake();
        $preuve = new PreuveSiren(new LecturePageAccueil(1, 1, 0), app(DomainFinderService::class), $dns);

        expect($preuve->prouver('940000001', 'https://hote-qui-ne-resout-pas.invalid/'))->toBeNull()
            ->and($preuve->pasLu())->toBe($pasLu);
        Http::assertNothingSent();
    } finally {
        putenv($ancien === false ? 'SSRF_GUARD_REQUIRE_DNS' : "SSRF_GUARD_REQUIRE_DNS={$ancien}");
    }
})->with([
    'aucun enregistrement' => [fn (): array => [], false],
    'DNS en panne' => [fn (): bool => false, true],
]);

test('pannes en série : le lot s arrête en échec, rien n est marqué, la suite n est pas lue', function () {
    $ids = [];
    foreach (range(1, 14) as $i) {
        $ids[] = sssFiche($this->espace, "ZZ SERIE{$i} FICTIVE");
    }
    $hotes = [];
    Http::fake(function (Request $q) use (&$hotes) {
        $hotes[(string) parse_url($q->url(), PHP_URL_HOST)] = true;

        throw new ConnectionException('cURL error 28: Operation timed out');
    });

    $r = sssLancer();

    expect($r['code'])->toBe(1)
        ->and($r['sortie'])->toContain('pannes')
        ->and($r['sortie'])->toMatch('/fiches lues[^|]*\|\s*10\b/u')
        ->and(array_filter(array_map(sssRecherche(...), $ids)))->toBe([])
        ->and($hotes)->not->toHaveKey('zzserie11fictive.test');
});

test('fiche sans SIREN : aucune page lue, jamais marquée, comptée à part', function () {
    $id = sssFiche($this->espace, 'ZZ SANSSIREN FICTIVE', ['siren' => null, 'foreign_id' => 'zz-etranger-1', 'country_code' => 'BE']);
    $demandes = [];
    sssReseau([], $demandes);

    $r = sssLancer();

    expect($r['code'])->toBe(0)
        ->and($demandes)->toBe([])
        ->and(sssRecherche($id))->toBeNull()
        ->and($r['sortie'])->toMatch('/sans SIREN[^|]*\|\s*1\b/u')
        ->and($r['sortie'])->toMatch('/fiches lues\s*\|\s*0\b/u');
});

test('la sélection ne grandit pas à chaque paquet : seules les fiches non marquées sont sautées', function () {
    foreach (['UNE', 'DEUX', 'TROIS'] as $nom) {
        sssFiche($this->espace, "ZZ {$nom} FICTIVE");
    }
    sssReseau([]);
    $limites = [];
    DB::listen(function ($q) use (&$limites) {
        if (str_contains($q->sql, 'effectif_range DESC') && str_contains($q->sql, 'LIMIT')) {
            $limites[] = (int) $q->bindings[count($q->bindings) - 1];
        }
    });

    $r = sssLancer(['--paquet' => '1']);
    expect($r['sortie'])->toMatch('/toujours sans site[^|]*\|\s*3\b/u')->and($limites)->toBe([1, 1, 1, 1]);
});

/** Le réseau : les hôtes de `$pannes` ne répondent pas, le reste est en 404. Les hôtes demandés vont dans `$hotes`. */
function sssReseauEnPanne(array $pannes, array &$hotes): void
{
    Http::fake(function (Request $q) use ($pannes, &$hotes) {
        $hote = (string) parse_url($q->url(), PHP_URL_HOST);
        $hotes[] = $hote;

        return in_array($hote, $pannes, true) ? throw new ConnectionException('cURL error 28: Operation timed out') : Http::response('', 404);
    });
}

function sssPannes(int $id): ?array
{
    return json_decode((string) sssLigne($id)->metadata, true)[PerimetreEnrichissement::PANNES] ?? null;
}

test('fiche en panne trois jours différents : elle passe après les autres, --limite 1 avance, jamais marquée', function () {
    $morte = sssFiche($this->espace, 'ZZ MORTE FICTIVE');
    $suivante = sssFiche($this->espace, 'ZZ SUIVANTE FICTIVE');
    $avant = (string) sssLigne($morte)->updated_at;
    $hotes = [];
    sssReseauEnPanne(['zzmortefictive.test'], $hotes);

    sssLancer(['--limite' => '1']);
    sssLancer(['--limite' => '1']); // le même jour : un seul essai compté
    expect(sssPannes($morte))->toMatchArray(['n' => 1, 'le' => '2026-10-06']);
    foreach (['2026-10-07', '2026-10-08'] as $jour) {
        Carbon::setTestNow(Carbon::parse("{$jour} 10:00:00", 'Europe/Paris'));
        sssLancer(['--limite' => '1']);
    }
    expect(sssPannes($morte))->toMatchArray(['n' => 3, 'le' => '2026-10-08'])
        ->and(sssRecherche($suivante))->toBeNull()
        ->and($hotes)->not->toContain('zzsuivantefictive.test');

    sssLancer(['--limite' => '1']);
    expect(sssRecherche($suivante))->toMatchArray(['resultat' => 'aucun'])
        ->and(sssRecherche($morte))->toBeNull()
        ->and((string) sssLigne($morte)->updated_at)->toBe($avant);

    // Les autres sont faites : la fiche en panne est reprise.
    $hotes = [];
    sssLancer(['--limite' => '1']);
    expect($hotes)->toContain('zzmortefictive.test')->and(sssRecherche($morte))->toBeNull();
});

test('fiches en panne durable : reprises à tour de rôle, la plus anciennement essayée d abord ; prouvée dès que le site répond', function () {
    $recente = sssFiche($this->espace, 'ZZ RECENTE FICTIVE', ['metadata' => json_encode([PerimetreEnrichissement::PANNES => ['n' => 3, 'le' => '2026-10-05']])]);
    $ancienne = sssFiche($this->espace, 'ZZ ANCIENNE FICTIVE', ['metadata' => json_encode(['autre' => 1, PerimetreEnrichissement::PANNES => ['n' => 12, 'le' => '2026-10-01']])]);
    sssReseau(['https://zzanciennefictive.test/' => sssPage('SIREN ' . sssLigne($ancienne)->siren)]);

    sssLancer(['--limite' => '1']);

    expect(sssLigne($ancienne)->website)->toBe('https://zzanciennefictive.test/')
        ->and(json_decode((string) sssLigne($ancienne)->metadata, true)['autre'])->toBe(1)
        ->and(sssRecherche($recente))->toBeNull();
});

test('pannes en série : comptées aussi, dix sites morts en tête ne bloquent que le premier lancement', function () {
    $mortes = [];
    foreach (range(1, 10) as $i) {
        $mortes[] = sssFiche($this->espace, "ZZ MORTE{$i} FICTIVE");
    }
    $suivante = sssFiche($this->espace, 'ZZ SUIVANTE FICTIVE');
    // Tous les candidats d'une fiche morte sont en panne ; la suivante répond.
    Http::fake(fn (Request $q) => str_contains($q->url(), 'morte') ? throw new ConnectionException('cURL error 28: Operation timed out') : Http::response('', 404));

    expect(sssLancer()['code'])->toBe(1)->and(sssRecherche($suivante))->toBeNull();

    // Le lendemain, ces dix fiches sont connues en panne : elles ne comptent plus dans la série.
    Carbon::setTestNow(Carbon::parse('2026-10-07 10:00:00', 'Europe/Paris'));
    expect(sssLancer()['code'])->toBe(0)
        ->and(sssRecherche($suivante))->toMatchArray(['resultat' => 'aucun'])
        ->and(array_map(fn (int $id): ?array => sssPannes($id), $mortes))->each->toMatchArray(['n' => 2, 'le' => '2026-10-07'])
        ->and(array_filter(array_map(sssRecherche(...), $mortes)))->toBe([]);
});

test('une fiche en panne parmi des fiches saines : elle seule est comptée', function () {
    $saine = sssFiche($this->espace, 'ZZ SAINE FICTIVE');
    $morte = sssFiche($this->espace, 'ZZ MORTE FICTIVE');
    $voisine = sssFiche($this->espace, 'ZZ VOISINE FICTIVE'); // identifiant suivant, pas encore lue
    $hotes = [];
    sssReseauEnPanne(['zzmortefictive.test'], $hotes);

    sssLancer(['--limite' => '2']);

    expect($voisine)->toBe($morte + 1)
        ->and($hotes)->not->toContain('zzvoisinefictive.test')
        ->and(array_map(sssPannes(...), [$saine, $morte, $voisine]))->toBe([null, ['n' => 1, 'le' => '2026-10-06'], null]);
});

test('--fiches : seules les fiches demandées sont lues, en panne durable comprise', function () {
    $panne = json_encode([PerimetreEnrichissement::PANNES => ['n' => 3, 'le' => '2026-10-01']]);
    $demandee = sssFiche($this->espace, 'ZZ DEMANDEE FICTIVE', ['metadata' => $panne]);
    $autres = [sssFiche($this->espace, 'ZZ AUTRE1 FICTIVE'), sssFiche($this->espace, 'ZZ AUTRE2 FICTIVE', ['metadata' => $panne])];
    sssReseau([]);

    sssLancer(['--fiches' => (string) $demandee]);

    expect(sssRecherche($demandee))->toMatchArray(['resultat' => 'aucun'])
        ->and(sssPannes($demandee))->toBeNull()
        ->and(array_filter(array_map(sssRecherche(...), $autres)))->toBe([]);
});

test('un compte de panne manqué ne perd pas les sites trouvés du paquet', function () {
    $morte = sssFiche($this->espace, 'ZZ MORTE FICTIVE');
    $saine = sssFiche($this->espace, 'ZZ SAINE FICTIVE');
    $hotes = [];
    sssReseauEnPanne(['zzmortefictive.test'], $hotes);
    DB::statement("CREATE FUNCTION zz_refus() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'zz'; END \$\$");
    DB::statement("CREATE TRIGGER zz_refus BEFORE UPDATE ON companies FOR EACH ROW WHEN (jsonb_exists(NEW.metadata, 'recherche_site_pannes')) EXECUTE FUNCTION zz_refus()");

    expect(sssLancer()['code'])->toBe(0)
        ->and(sssPannes($morte))->toBeNull()
        ->and(sssRecherche($saine))->toMatchArray(['resultat' => 'aucun']);
});

test('--dry-run ne compte aucune panne ; une fiche fermée pendant la lecture non plus', function () {
    $id = sssFiche($this->espace, 'ZZ BLANCHE FICTIVE');
    $hotes = [];
    sssReseauEnPanne(['zzblanchefictive.test'], $hotes);
    sssLancer(['--dry-run' => true]);
    expect($hotes)->toContain('zzblanchefictive.test')->and(sssPannes($id))->toBeNull();

    Http::swap(new HttpFactory);
    Http::fake(function () use ($id) {
        DB::table('companies')->where('id', $id)->update(['insee_ferme_le' => '2026-10-01']);

        throw new ConnectionException('cURL error 28: Operation timed out');
    });
    sssLancer();
    expect(sssPannes($id))->toBeNull();
});

test('site vidé à la main (manual ou declared) : pas lue, et aucune place de --limite n est prise, à chaque lancement', function (string $origine) {
    $manuelle = sssFiche($this->espace, 'ZZ MANUELLE FICTIVE', ['field_origins' => json_encode(['website' => $origine])]);
    $suivantes = [sssFiche($this->espace, 'ZZ UNE FICTIVE'), sssFiche($this->espace, 'ZZ DEUX FICTIVE')];
    $demandes = [];
    sssReseau([], $demandes);

    foreach ($suivantes as $suivante) {
        $r = sssLancer(['--limite' => '1', '--paquet' => '1']);
        expect(sssRecherche($suivante))->toMatchArray(['resultat' => 'aucun'])
            ->and($r['sortie'])->toMatch('/fiches lues\s*\|\s*1\b/u')
            ->and($r['sortie'])->toMatch('/écartées[^|]*\|\s*1\b/u');
    }

    expect(implode(' ', $demandes))->not->toContain('manuelle')
        ->and(sssLigne($manuelle)->website)->toBeNull()
        ->and(sssRecherche($manuelle))->toBeNull();
})->with(['manual', 'declared']);

test('sigle et origine du site lus ensemble : le sigle donne un candidat, l origine écarte la fiche', function () {
    $sigle = json_encode(['sigle' => 'ZZQSF']);
    $id = sssFiche($this->espace, 'ZZ HOLDING FICTIVE', ['siren' => '732829320', 'metadata' => $sigle]);
    $saisie = sssFiche($this->espace, 'ZZ AUTRE FICTIVE', ['siren' => '552100554', 'metadata' => json_encode(['sigle' => 'ZZKRT']), 'field_origins' => json_encode(['website' => 'manual'])]);
    $demandes = [];
    sssReseau(['https://zzqsf.test/' => sssPage('SIREN 732829320'), 'https://zzkrt.test/' => sssPage('SIREN 552100554')], $demandes);

    sssLancer();

    expect(sssLigne($id)->website)->toBe('https://zzqsf.test/')
        ->and(sssLigne($saisie)->website)->toBeNull()->and(sssRecherche($saisie))->toBeNull()
        ->and(implode(' ', $demandes))->not->toContain('zzkrt');
});

test('organisation opposée par son seul SIREN : site ni lu ni écrit, sans place de --limite ; une autre et un autre espace ne sont pas bloqués', function () {
    $opposee = sssFiche($this->espace, 'ZZ OPPOSEE FICTIVE', ['siren' => '732829320']);
    $autre = sssFiche($this->espace, 'ZZ AUTRE FICTIVE', ['siren' => '552100554']);
    app(RegistreOppositionManuel::class)->inscrire($this->espace, 'organisation', '732829320', 'zz', 'zz');
    app(RegistreOppositionManuel::class)->inscrire(F::espace('zz-org-b'), 'organisation', '552100554', 'zz', 'zz');
    $demandes = [];
    sssReseau([
        'https://zzopposeefictive.test/' => sssPage('SIREN 732829320'), 'https://zzautrefictive.test/' => sssPage('SIREN 552100554'),
    ], $demandes);

    $r = sssLancer(['--limite' => '1']);

    expect(sssLigne($opposee)->website)->toBeNull()
        ->and(sssRecherche($opposee))->toBeNull()
        ->and(implode(' ', $demandes))->not->toContain('opposee')
        ->and(sssLigne($autre)->website)->toBe('https://zzautrefictive.test/')
        ->and($r['sortie'])->toMatch('/organisation opposée[^|]*\|\s*1\b/u');
});

test('organisation opposée pendant la lecture : le site trouvé n est pas écrit', function () {
    $id = sssFiche($this->espace, 'ZZ TARDIVE FICTIVE', ['siren' => '732829320']);
    Http::fake(function (Request $q) {
        if ($q->url() !== 'https://zztardivefictive.test/') {
            return Http::response('', 404);
        }
        app(RegistreOppositionManuel::class)->inscrire($this->espace, 'organisation', '732829320', 'zz', 'zz');

        return Http::response(sssPage('SIREN 732829320'), 200, ['Content-Type' => 'text/html']);
    });

    $r = sssLancer();

    expect(sssLigne($id)->website)->toBeNull()
        ->and(sssRecherche($id))->toBeNull()
        ->and($r['sortie'])->toMatch('/organisation opposée[^|]*\|\s*1\b/u');
});

test('joignabilité : un recalcul par paquet, pour les seules fiches dont le site est écrit ; à blanc, aucun', function () {
    Queue::fake([RecalculerJoignabiliteJob::class]);
    $prouvees = [sssFiche($this->espace, 'ZZ BOULANGERIE FICTIVE'), sssFiche($this->espace, 'ZZ FLEURISTE FICTIF')];
    sssFiche($this->espace, 'ZZ INTROUVABLE FICTIVE');
    sssReseau([
        'https://zzboulangeriefictive.test/' => sssPage('RCS ZZVILLE ' . sssLigne($prouvees[0])->siren),
        'https://zzfleuristefictif.test/' => sssPage('RCS ZZVILLE ' . sssLigne($prouvees[1])->siren),
    ]);

    sssLancer(['--dry-run' => true]);
    Queue::assertNotPushed(RecalculerJoignabiliteJob::class);

    sssLancer();
    $taches = Queue::pushed(RecalculerJoignabiliteJob::class);
    expect($taches)->toHaveCount(1)->and($taches->first()->espaceCible)->toBe($this->espace)->and($taches->first()->genre)->toBe('fiches')
        ->and(collect($taches->first()->valeurs)->sort()->values()->all())->toBe(array_map(strval(...), $prouvees));
});
