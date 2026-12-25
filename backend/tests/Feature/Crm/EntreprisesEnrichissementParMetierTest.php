<?php

/**
 * `--metier=<clé>` sur les trois traitements de sites : filtre par NAF rév. 2
 * (`naf_rev2`, ou `naf` avec ou sans point) et curseur PROPRE au métier — le curseur général n'est ni avancé
 * ni reculé, sinon des fiches seraient sautées.
 *
 * AUCUN appel réseau : `Http::fake`. Fixtures FICTIVES (dépôt public).
 */

use App\Crm\Presse\SiteMedia;
use App\Crm\Sites\CurseurTraitement;
use App\Crm\Sites\SiteFiable;
use App\Crm\Sites\VerificationSite;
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

beforeEach(function () {
    config([
        'crm.ingest.business_workspace' => 'axion-ia',
        'crm.scrape_funnel.validate_mx' => false,
        'crm.sites_candidats.extensions' => ['test'],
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
    Http::fake(static fn () => Http::response('', 404));
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Quatre fiches, dans l'ordre des identifiants : une d'un autre métier, puis
 * trois cabinets (NAF avec point, sans point, et code de 1993 converti).
 *
 * @param  string|null  $statut  marqueur en place (null : site pas encore jugé)
 * @return array{autre: int, point: int, sansPoint: int, ancien: int}
 */
function epmFiches(string $espace, ?string $statut): array
{
    $ids = [];
    foreach ([
        'autre' => ['62.01Z', '62.01Z'],
        'point' => ['69.20Z', null],
        'sansPoint' => ['6920Z', null],
        'ancien' => ['74.1C', '69.20Z'],
    ] as $nom => [$naf, $nafRev2]) {
        $url = 'https://zz-' . strtolower($nom) . '.test/';
        $ids[$nom] = F::fiche($espace, 'ZZ EPM ' . $nom, [
            'naf' => $naf,
            'naf_rev2' => $nafRev2,
            'website' => $url,
            'website_method' => 'guess',
            'metadata' => $statut === null ? '{}' : json_encode([SiteFiable::CLE => [
                'statut' => $statut, 'url' => $url, 'le' => '2026-10-03', 'v' => VerificationSite::VERSION,
            ]], JSON_THROW_ON_ERROR),
        ]);
    }

    return $ids;
}

/** Les fiches dont le site a été demandé au faux réseau. */
function epmSitesLus(): array
{
    $hotes = Http::recorded()->map(static fn (array $p): string => (string) parse_url($p[0]->url(), PHP_URL_HOST))->all();

    return array_values(array_filter(
        ['autre', 'point', 'sansPoint', 'ancien'],
        // Le site de la fiche, ou un domaine candidat tiré de son nom.
        static fn (string $n): bool => array_intersect(['zz-' . strtolower($n) . '.test', 'zz-epm-' . strtolower($n) . '.test'], $hotes) !== [],
    ));
}

dataset('traitements', [
    'vérifier les sites' => ['crm:entreprises:verifier-sites', 'entreprises:verifier-sites', null],
    'e-mail du site vérifié' => ['crm:entreprises:email-site-verifie', 'entreprises:email-site-verifie', SiteMedia::VERIFIE],
    'chercher le site prouvé' => ['crm:entreprises:chercher-site-prouve', 'entreprises:chercher-site-prouve', SiteMedia::NON_CONFORME],
]);

it('ne traite que le métier demandé, avec son propre curseur', function (string $commande, string $traitement, ?string $statut) {
    $ids = epmFiches($this->espace, $statut);
    // Le curseur général est DEVANT les cabinets : il ne doit ni les cacher, ni bouger.
    CurseurTraitement::ecrire($this->espace, $traitement, 999999);

    // --limite : chercher-site-prouve remet son curseur à 0 en fin de parcours.
    expect(Artisan::call($commande, ['--metier' => 'experts-comptables', '--limite' => '3']))->toBe(0)
        ->and(epmSitesLus())->not->toContain('autre')
        ->and(CurseurTraitement::lire($this->espace, $traitement))->toBe(999999)
        ->and(CurseurTraitement::lire($this->espace, $traitement . ':metier:experts-comptables'))->toBe($ids['ancien']);
})->with('traitements');

it('lit les deux formats de NAF et le code de 1993 converti en naf_rev2', function (string $commande, string $traitement, ?string $statut) {
    epmFiches($this->espace, $statut);

    expect(Artisan::call($commande, ['--metier' => 'experts-comptables']))->toBe(0)
        ->and(epmSitesLus())->toBe(['point', 'sansPoint', 'ancien']);
})->with('traitements');

it('--depuis-debut avec --metier ne remet à zéro que le curseur du métier', function (string $commande, string $traitement, ?string $statut) {
    epmFiches($this->espace, $statut);
    CurseurTraitement::ecrire($this->espace, $traitement, 999999);
    CurseurTraitement::ecrire($this->espace, $traitement . ':metier:experts-comptables', 999999);

    expect(Artisan::call($commande, ['--metier' => 'experts-comptables', '--depuis-debut' => true]))->toBe(0)
        ->and(epmSitesLus())->toBe(['point', 'sansPoint', 'ancien'])
        ->and(CurseurTraitement::lire($this->espace, $traitement))->toBe(999999);
})->with('traitements');

it('sans --metier : toutes les fiches, et le curseur du métier ne bouge pas', function (string $commande, string $traitement, ?string $statut) {
    $ids = epmFiches($this->espace, $statut);
    CurseurTraitement::ecrire($this->espace, $traitement . ':metier:experts-comptables', 7);

    expect(Artisan::call($commande, ['--limite' => '4']))->toBe(0)
        ->and(epmSitesLus())->toBe(['autre', 'point', 'sansPoint', 'ancien'])
        ->and(CurseurTraitement::lire($this->espace, $traitement))->toBe($ids['ancien'])
        ->and(CurseurTraitement::lire($this->espace, $traitement . ':metier:experts-comptables'))->toBe(7);
})->with('traitements');

it('refuse un métier inconnu ou vide : rien n\'est lu ni écrit', function (string $commande, string $traitement, ?string $statut) {
    epmFiches($this->espace, $statut);

    foreach (['zz-inconnu', ''] as $cle) {
        expect(Artisan::call($commande, ['--metier' => $cle]))->toBe(1)
            ->and(Artisan::output())->toContain('Métier inconnu');
    }
    Http::assertNothingSent();
    expect(DB::table('curseurs_traitements')->count())->toBe(0);
})->with('traitements');

it('--dry-run avec --metier : ne lit que le métier et n\'écrit ni fiche ni curseur', function (string $commande, string $traitement, ?string $statut) {
    epmFiches($this->espace, $statut);
    $photo = static fn (): array => DB::table('companies')->orderBy('id')->get(['website', 'email_generic', 'metadata'])
        ->map(static fn (object $l): array => (array) $l)->all();
    $avant = $photo();

    expect(Artisan::call($commande, ['--metier' => 'experts-comptables', '--dry-run' => true]))->toBe(0)
        ->and(epmSitesLus())->toBe(['point', 'sansPoint', 'ancien'])
        ->and($photo())->toBe($avant)
        ->and(DB::table('curseurs_traitements')->count())->toBe(0);
})->with('traitements');

// `email-site-verifie` n'a pas d'option --audience.
it('--audience avec --metier : l\'intersection seulement, avec son propre curseur', function (string $commande, string $traitement, ?string $statut) {
    $ids = epmFiches($this->espace, $statut);
    $audience = (int) DB::table('email_audiences')->insertGetId([
        'workspace_id' => $this->espace, 'name' => 'ZZ audience', 'criteria' => '{}', 'refreshed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach (['autre', 'ancien'] as $nom) {
        DB::table('audience_members')->insert(['audience_id' => $audience, 'company_id' => $ids[$nom], 'workspace_id' => $this->espace]);
    }
    $prefixe = $traitement . ':audience:' . $audience;
    CurseurTraitement::ecrire($this->espace, $traitement, 999999);
    CurseurTraitement::ecrire($this->espace, $prefixe, 999999);

    $options = ['--metier' => 'experts-comptables', '--audience' => (string) $audience, '--limite' => '1'];
    expect(Artisan::call($commande, $options))->toBe(0)
        ->and(epmSitesLus())->toBe(['ancien'])
        ->and(CurseurTraitement::lire($this->espace, $prefixe . ':metier:experts-comptables'))->toBe($ids['ancien'])
        ->and(CurseurTraitement::lire($this->espace, $prefixe))->toBe(999999)
        ->and(CurseurTraitement::lire($this->espace, $traitement))->toBe(999999);
})->with([
    'vérifier les sites' => ['crm:entreprises:verifier-sites', 'entreprises:verifier-sites', null],
    'chercher le site prouvé' => ['crm:entreprises:chercher-site-prouve', 'entreprises:chercher-site-prouve', SiteMedia::NON_CONFORME],
]);
