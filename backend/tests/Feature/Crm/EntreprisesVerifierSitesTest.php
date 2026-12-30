<?php

/**
 * VÉRIFIER LES SITES DEVINÉS PAR LOTS (lot N6, 03/10/2026) —
 * `crm:entreprises:verifier-sites`.
 *
 * Ce que ces gardes tiennent :
 *  1. preuve FORTE seulement : le SIREN de l'entreprise sur la page d'accueil
 *     ou la page de mentions légales → `verifie` (le marqueur que
 *     `SiteFiable` lit déjà) ; deux mots du nom sans SIREN → `non-conforme`,
 *     le site reste NON VÉRIFIÉ ; injoignable et robots.txt marqués tels ;
 *  2. seule la clé `metadata.site_entreprise` est écrite : aucune autre
 *     colonne, ni `updated_at`, ni aucune ligne SUPPRIMÉE (comptage
 *     avant = après, affiché au rapport) ;
 *  3. arrêt propre à l'heure (`--jusqua`, heure de Paris), puis REPRISE
 *     EXACTE au curseur persistant ;
 *  4. refus de démarrer hors fenêtre (tous les jours, 08:00-19:00, heure
 *     de Paris) sauf `--forcer` ;
 *  5. essai à blanc : rien d'écrit, curseur compris ; `--audience` ;
 *  6. sélection servie par l'index partiel SOUS `axion_app` ;
 *  7. jamais inscrite au calendrier ;
 *  8. réserves de relecture de #314 : redirection vers un autre domaine
 *     jamais une preuve (R1), purge de la mémoire sans perte (R2), à blanc
 *     sans aucun UPDATE ni transaction (R3), marqueur identique non réécrit,
 *     comptage borné à la plage parcourue (R5), `--jusqua` après minuit
 *     (R8), plancher du délai par domaine, droits du rôle applicatif.
 *
 * AUCUN appel réseau : `Http::fake`. Fixtures FICTIVES (dépôt public) :
 * noms « ZZ », SIREN 94xxxxxxx, domaines en `.test`.
 */

use App\Crm\Joignabilite\Joignabilite;
use App\Crm\Presse\SiteMedia;
use App\Crm\Sites\CurseurTraitement;
use App\Crm\Sites\DemandeContinue;
use App\Crm\Sites\QuarantaineSite;
use App\Crm\Sites\SiteFiable;
use App\Crm\Sites\VerificationSite;
use App\Services\Domain\DomainFinderService;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\FicheJoignable;
use Tests\Support\StatistiquesPlanStables;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Mardi 6 octobre 2026, 10:00 à Paris : dans la fenêtre. */
const EVS_MARDI = '2026-10-06 10:00:00';

beforeEach(function () {
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    $this->espace = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Str::uuid());
    if (! DB::table('workspaces')->where('id', $this->espace)->exists()) {
        DB::table('workspaces')->insert([
            'id' => $this->espace, 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}',
            'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    Carbon::setTestNow(Carbon::parse(EVS_MARDI, 'Europe/Paris'));
    // Le délai par domaine a un plancher (1 000 ms) : on n'attend pas pour de vrai.
    Sleep::fake();
});

// UN seul `afterEach` par fichier : l'horloge est toujours rendue, et la
// connexion `axion_app` refermée si un test l'a ouverte.
afterEach(function () {
    Carbon::setTestNow();
    if (! array_key_exists('pgsql_app', DB::getConnections())) {
        return;
    }
    try {
        evsApp()->statement('RESET enable_seqscan');
        evsApp()->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', '']);
    } catch (Throwable) {
        // Connexion déjà perdue.
    }
    evsApp()->disconnect();
});

/** Une fiche au site DEVINÉ (`guess`), comme les 824 000 de la production. */
function evsFiche(string $espace, string $hote, string $nom, array $attrs = []): int
{
    return F::fiche($espace, $nom, $attrs + [
        'website' => 'https://' . $hote . '/',
        'website_method' => 'guess',
        'city_name' => 'ZZVILLE',
        'updated_at' => '2026-01-01 00:00:00',
    ]);
}

function evsSiren(int $id): string
{
    return (string) DB::table('companies')->where('id', $id)->value('siren');
}

function evsPage(string $titre, string $corps = '', string $pied = ''): string
{
    return '<!doctype html><html><head><meta charset="utf-8"><title>' . $titre . '</title></head><body><h1>'
        . $titre . '</h1><p>' . $corps . '</p><footer>' . $pied . '</footer></body></html>';
}

/**
 * Faux réseau : robots.txt absent (404) sauf indiqué, une page par URL ;
 * tout le reste en 404.
 *
 * @param  array<string, string>  $pages  URL complète → HTML
 * @param  array<string, string>  $robots  hôte → contenu de robots.txt
 */
function evsReseau(array $pages, array $robots = [], ?Closure $espion = null): void
{
    Http::fake(function (Request $q) use ($pages, $robots, $espion) {
        if ($espion !== null) {
            $espion($q);
        }
        $url = $q->url();
        $hote = (string) parse_url($url, PHP_URL_HOST);
        if (str_ends_with($url, '/robots.txt')) {
            return isset($robots[$hote]) ? Http::response($robots[$hote], 200, ['Content-Type' => 'text/plain']) : Http::response('', 404);
        }
        if (isset($pages[$url])) {
            return Http::response($pages[$url], 200, ['Content-Type' => 'text/html; charset=utf-8']);
        }

        return Http::response('', 404);
    });
}

/** @return array{code: int, sortie: string} */
function evsLancer(array $options = []): array
{
    $code = Artisan::call('crm:entreprises:verifier-sites', $options);

    return ['code' => $code, 'sortie' => Artisan::output()];
}

/** @return array<string, mixed>|null */
function evsMarqueur(int $id): ?array
{
    $meta = json_decode((string) DB::table('companies')->where('id', $id)->value('metadata'), true);

    return is_array($meta) && is_array($meta[SiteFiable::CLE] ?? null) ? $meta[SiteFiable::CLE] : null;
}

/** Empreinte de la ligne entière SAUF `metadata` (seule colonne permise). */
function evsEmpreinte(int $id): string
{
    return (string) DB::selectOne(
        "SELECT md5((to_jsonb(c) - 'metadata')::text) AS e FROM companies c WHERE id = ?",
        [$id],
    )->e;
}

function evsEstNonVerifie(int $id): bool
{
    $l = DB::table('companies')->where('id', $id)->first(['website_method', 'metadata']);

    return SiteFiable::estNonVerifie($l->website_method, $l->metadata);
}

test('page d accueil portant le SIREN → vérifié ; seule metadata.site_entreprise est écrite', function () {
    // État déjà calculé : le recalcul qui suit le verdict le confirme, sans rien écrire d'autre.
    $id = evsFiche($this->espace, 'zz-siren.test', 'ZZ BOULANGERIE FICTIVE', ['joignabilite' => Joignabilite::SANS_CONTACT]);
    $avant = evsEmpreinte($id);
    $siren = evsSiren($id);
    evsReseau(['https://zz-siren.test/' => evsPage('Accueil', 'Pain et viennoiseries.', 'SARL au capital de 1 000 € — RCS ZZVILLE ' . chunk_split($siren, 3, ' '))]);

    $r = evsLancer();

    expect($r['code'])->toBe(0)
        ->and(evsMarqueur($id))->toMatchArray([
            'statut' => SiteMedia::VERIFIE,
            'url' => 'https://zz-siren.test/',
            'preuve' => VerificationSite::PREUVE_ACCUEIL,
            'v' => VerificationSite::VERSION,
        ])
        ->and(array_keys((array) evsMarqueur($id)))->toEqualCanonicalizing(['statut', 'url', 'preuve', 'le', 'v'])
        ->and(evsEstNonVerifie($id))->toBeFalse()
        ->and(SiteFiable::fichesNonVerifiees($this->espace)->count())->toBe(0)
        // aucune autre colonne, ni `updated_at`
        ->and(evsEmpreinte($id))->toBe($avant);
    // Le SIREN n'est ni stocké dans le marqueur ni affiché.
    expect(json_encode(evsMarqueur($id)))->not->toContain($siren)
        ->and($r['sortie'])->not->toContain($siren)
        ->and($r['sortie'])->not->toContain('zz-siren');
});

test('SIREN absent de l accueil mais présent dans les mentions légales liées → vérifié (preuve mentions)', function () {
    $id = evsFiche($this->espace, 'zz-mentions.test', 'ZZ ATELIER FICTIF');
    evsReseau([
        'https://zz-mentions.test/' => evsPage('ZZ Atelier Fictif', 'Bienvenue.', '<a href="/infos/mentions-legales.html">Mentions légales</a>'),
        'https://zz-mentions.test/infos/mentions-legales.html' => evsPage('Mentions légales', 'Éditeur : ZZ Atelier Fictif, SIREN ' . evsSiren($id)),
    ]);

    evsLancer();

    expect(evsMarqueur($id))->toMatchArray(['statut' => SiteMedia::VERIFIE, 'preuve' => VerificationSite::PREUVE_MENTIONS])
        ->and(evsEstNonVerifie($id))->toBeFalse();
});

test('page avec deux mots du nom, sans SIREN ni code postal → NON vérifié (non conforme), rien d effacé', function () {
    $id = evsFiche($this->espace, 'zz-deuxmots.test', 'ZZ PLOMBERIE MARTINEZ');
    $avant = evsEmpreinte($id);
    evsReseau(['https://zz-deuxmots.test/' => evsPage('Plomberie Martinez', str_repeat('Plomberie Martinez, dépannage rapide et devis gratuit. ', 10))]);

    $r = evsLancer();

    expect($r['code'])->toBe(0)
        ->and(evsMarqueur($id))->toMatchArray(['statut' => SiteMedia::NON_CONFORME, 'url' => 'https://zz-deuxmots.test/'])
        ->and(evsEstNonVerifie($id))->toBeTrue()
        ->and(DB::table('companies')->where('id', $id)->value('website'))->toBe('https://zz-deuxmots.test/')
        ->and(evsEmpreinte($id))->toBe($avant);
    // Les mentions légales ont été tentées (adresse par défaut), une seule fois.
    Http::assertSentCount(3); // robots.txt (une fois par origine), accueil, /mentions-legales
});

test('un SIREN collé à d autres chiffres (téléphone, autre numéro) ne prouve rien', function () {
    $id = evsFiche($this->espace, 'zz-colle.test', 'ZZ GARAGE FICTIF');
    evsReseau(['https://zz-colle.test/' => evsPage('Garage', 'Réf. 12' . evsSiren($id))]);

    evsLancer();

    expect(evsMarqueur($id)['statut'] ?? null)->toBe(SiteMedia::NON_CONFORME);
});

test('robots.txt qui interdit → ignoré : aucune page demandée, marqué robots-interdit, non vérifié', function () {
    $id = evsFiche($this->espace, 'zz-robots.test', 'ZZ ROBOTS FICTIFS');
    $pages = [];
    evsReseau(
        ['https://zz-robots.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($id))],
        ['zz-robots.test' => "User-agent: *\nDisallow: /\n"],
        function (Request $q) use (&$pages): void {
            $pages[] = $q->url();
        },
    );

    $r = evsLancer();

    expect($pages)->toBe(['https://zz-robots.test/robots.txt'])
        ->and(evsMarqueur($id)['statut'] ?? null)->toBe(SiteMedia::ROBOTS_INTERDIT)
        ->and(evsEstNonVerifie($id))->toBeTrue()
        ->and($r['sortie'])->toMatch('/ignorés \(robots\.txt\)\D+1\b/u');
});

test('site injoignable (accueil en 503, ou connexion impossible) → marqué injoignable, non vérifié', function () {
    $panne = evsFiche($this->espace, 'zz-panne.test', 'ZZ PANNE FICTIVE');
    $coupe = evsFiche($this->espace, 'zz-coupe.test', 'ZZ COUPE FICTIVE');
    Http::fake([
        'https://zz-panne.test/robots.txt' => Http::response('', 404),
        'https://zz-panne.test/' => Http::response('SIREN ' . evsSiren($panne), 503),
        'https://zz-coupe.test/*' => Http::failedConnection(),
    ]);

    $r = evsLancer();

    expect(evsMarqueur($panne)['statut'] ?? null)->toBe(SiteMedia::INJOIGNABLE)
        ->and(evsMarqueur($coupe)['statut'] ?? null)->toBe(SiteMedia::INJOIGNABLE)
        ->and(evsEstNonVerifie($panne))->toBeTrue()
        ->and(evsEstNonVerifie($coupe))->toBeTrue()
        ->and($r['sortie'])->toMatch('/injoignables\D+2\b/u');
});

test('arrêt propre à l heure fixée (--jusqua), puis reprise EXACTE au curseur persistant', function () {
    $ids = [];
    $pages = [];
    foreach (['a', 'b', 'c', 'd'] as $l) {
        $ids[$l] = evsFiche($this->espace, "zz-{$l}.test", "ZZ FICHE {$l}");
        $pages["https://zz-{$l}.test/"] = evsPage('Accueil', 'SIREN ' . evsSiren($ids[$l]));
    }
    Carbon::setTestNow(Carbon::parse('2026-10-06 18:58:00', 'Europe/Paris'));
    $demandes = [];
    // Pendant la lecture du 1er paquet, l'horloge passe 19:00.
    evsReseau($pages, [], function (Request $q) use (&$demandes): void {
        $demandes[] = (string) parse_url($q->url(), PHP_URL_HOST);
        if ($q->url() === 'https://zz-b.test/') {
            Carbon::setTestNow(Carbon::parse('2026-10-06 19:00:30', 'Europe/Paris'));
        }
    });

    $r1 = evsLancer(['--paquet' => '2', '--jusqua' => '19:00']);

    expect($r1['code'])->toBe(0)
        ->and($r1['sortie'])->toContain('Arrêt à 19:00')
        ->and(evsMarqueur($ids['a'])['statut'] ?? null)->toBe(SiteMedia::VERIFIE)
        ->and(evsMarqueur($ids['b'])['statut'] ?? null)->toBe(SiteMedia::VERIFIE)
        ->and(evsMarqueur($ids['c']))->toBeNull()
        ->and(evsMarqueur($ids['d']))->toBeNull()
        ->and(CurseurTraitement::lire($this->espace, VerificationSite::cleCurseur(null)))->toBe($ids['b']);

    // Le lendemain matin : reprise au curseur, A et B ne sont pas relus.
    Carbon::setTestNow(Carbon::parse('2026-10-07 09:00:00', 'Europe/Paris'));
    $demandes = [];
    $r2 = evsLancer(['--paquet' => '2']);

    expect($r2['code'])->toBe(0)
        ->and(array_values(array_unique($demandes)))->toEqualCanonicalizing(['zz-c.test', 'zz-d.test'])
        ->and(evsMarqueur($ids['c'])['statut'] ?? null)->toBe(SiteMedia::VERIFIE)
        ->and(evsMarqueur($ids['d'])['statut'] ?? null)->toBe(SiteMedia::VERIFIE)
        ->and(CurseurTraitement::lire($this->espace, VerificationSite::cleCurseur(null)))->toBe($ids['d']);
});

test('refus de démarrer hors fenêtre — avant 8 h, à partir de 19 h, quel que soit le jour — sauf --forcer', function (string $quand) {
    $id = evsFiche($this->espace, 'zz-fenetre.test', 'ZZ FENETRE');
    evsReseau(['https://zz-fenetre.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($id))]);
    Carbon::setTestNow(Carbon::parse($quand, 'Europe/Paris'));

    $refus = evsLancer();

    expect($refus['code'])->toBe(1)
        ->and($refus['sortie'])->toContain('hors fenêtre')
        ->and(evsMarqueur($id))->toBeNull();
    Http::assertNothingSent();

    $force = evsLancer(['--forcer' => true]);
    expect($force['code'])->toBe(0)
        ->and(evsMarqueur($id)['statut'] ?? null)->toBe(SiteMedia::VERIFIE);
})->with([
    'dimanche 7 h 59' => ['2026-10-11 07:59:00'],
    'lundi 19 h' => ['2026-10-12 19:00:00'],
    'mardi 7 h 59' => ['2026-10-13 07:59:00'],
    'mardi 19 h' => ['2026-10-13 19:00:00'],
    'jeudi 1er du mois 6 h' => ['2026-10-01 06:00:00'],
]);

test('fenêtre : les règles pures', function () {
    $p = static fn (string $t) => Carbon::parse($t, 'Europe/Paris');

    expect(VerificationSite::horsFenetre($p('2026-10-06 08:00:00')))->toBeNull()   // mardi
        ->and(VerificationSite::horsFenetre($p('2026-10-10 18:59:00')))->toBeNull() // samedi
        // Tous les jours (décision du 04/10/2026) : dimanche, lundi, 1er/2/3 du mois.
        ->and(VerificationSite::horsFenetre($p('2026-10-04 12:00:00')))->toBeNull() // dimanche
        ->and(VerificationSite::horsFenetre($p('2026-10-05 08:00:00')))->toBeNull() // lundi
        ->and(VerificationSite::horsFenetre($p('2026-11-03 12:00:00')))->toBeNull() // mardi 3
        ->and(VerificationSite::horsFenetre($p('2026-10-01 18:59:00')))->toBeNull() // jeudi 1er
        ->and(VerificationSite::horsFenetre($p('2026-10-04 07:59:00')))->not->toBeNull()
        ->and(VerificationSite::horsFenetre($p('2026-10-05 19:00:00')))->not->toBeNull()
        // 10:00 UTC un mardi = 12:00 à Paris : l'heure est celle de PARIS.
        ->and(VerificationSite::horsFenetre(Carbon::parse('2026-10-06 17:30:00', 'UTC')))->not->toBeNull();
});

test('--dry-run : les sites sont lus, RIEN n est écrit — ni marqueur, ni curseur — et le compte de lignes est égal', function () {
    $id = evsFiche($this->espace, 'zz-blanc.test', 'ZZ A BLANC');
    $avant = DB::selectOne("SELECT md5(string_agg(c::text, '|' ORDER BY id)) AS e, count(*) AS n FROM companies c")->e;
    evsReseau(['https://zz-blanc.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($id))]);

    $r = evsLancer(['--dry-run' => true, '--limite' => '200']);

    expect($r['code'])->toBe(0)
        ->and($r['sortie'])->toContain('À BLANC')
        ->and($r['sortie'])->toMatch('/vérifiés\D+1\b/u')
        ->and(DB::selectOne("SELECT md5(string_agg(c::text, '|' ORDER BY id)) AS e FROM companies c")->e)->toBe($avant)
        ->and(DB::table('curseurs_traitements')->count())->toBe(0);
    Http::assertSent(fn (Request $q): bool => $q->url() === 'https://zz-blanc.test/');
});

test('aucune ligne supprimée : comptage avant = après affiché, fiches vérifiées, non conformes et corbeille intactes', function () {
    $ok = evsFiche($this->espace, 'zz-ok.test', 'ZZ OK');
    $ko = evsFiche($this->espace, 'zz-ko.test', 'ZZ KO');
    $corbeille = evsFiche($this->espace, 'zz-corbeille.test', 'ZZ CORBEILLE', ['deleted_at' => now()]);
    $brave = evsFiche($this->espace, 'zz-brave.test', 'ZZ BRAVE', ['website_method' => 'brave']);
    $contact = F::contact($this->espace, $ko, 'Zoé', 'ZZ-Un');
    $avant = [DB::table('companies')->count(), DB::table('contacts')->count()];
    evsReseau([
        'https://zz-ok.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($ok)),
        'https://zz-ko.test/' => evsPage('ZZ KO', 'Rien.'),
    ]);

    $r = evsLancer();

    expect([DB::table('companies')->count(), DB::table('contacts')->count()])->toBe($avant)
        ->and(DB::table('contacts')->where('id', $contact)->exists())->toBeTrue()
        ->and(evsMarqueur($corbeille))->toBeNull()
        ->and(evsMarqueur($brave))->toBeNull()
        ->and($r['sortie'])->toMatch('/lignes avant\D+(\d+)\b/u')
        ->and($r['sortie'])->toContain('identique')
        ->and($r['sortie'])->toMatch('/fiches vivantes avant\D+(\d+)/u');
    preg_match('/lignes avant\D+(\d+)/u', $r['sortie'], $a);
    preg_match('/lignes après\D+(\d+)/u', $r['sortie'], $b);
    expect($a[1])->toBe($b[1]);
    Http::assertNotSent(fn (Request $q): bool => str_contains($q->url(), 'zz-corbeille') || str_contains($q->url(), 'zz-brave'));
});

test('--audience : seules les fiches de l audience sont lues, avec leur propre curseur', function () {
    $dedans = evsFiche($this->espace, 'zz-dedans.test', 'ZZ DEDANS');
    $dehors = evsFiche($this->espace, 'zz-dehors.test', 'ZZ DEHORS');
    $audience = (int) DB::table('email_audiences')->insertGetId([
        'workspace_id' => $this->espace, 'name' => 'ZZ audience', 'criteria' => '{}', 'refreshed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('audience_members')->insert(['audience_id' => $audience, 'company_id' => $dedans, 'workspace_id' => $this->espace]);
    evsReseau([
        'https://zz-dedans.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($dedans)),
        'https://zz-dehors.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($dehors)),
    ]);

    evsLancer(['--audience' => (string) $audience]);

    expect(evsMarqueur($dedans)['statut'] ?? null)->toBe(SiteMedia::VERIFIE)
        ->and(evsMarqueur($dehors))->toBeNull()
        ->and(CurseurTraitement::lire($this->espace, VerificationSite::cleCurseur($audience)))->toBe($dedans)
        ->and(CurseurTraitement::lire($this->espace, VerificationSite::cleCurseur(null)))->toBeNull();
    Http::assertNotSent(fn (Request $q): bool => str_contains($q->url(), 'zz-dehors'));

    expect(evsLancer(['--audience' => '999999'])['code'])->toBe(1);
});

test('adresse interne (garde SSRF) : jamais contactée, marquée injoignable', function () {
    $id = evsFiche($this->espace, '169.254.169.254', 'ZZ METADONNEES', ['website' => 'http://169.254.169.254/']);
    Http::fake(['*' => Http::response('SIREN ' . evsSiren($id), 200)]);

    evsLancer();

    Http::assertNothingSent();
    expect(evsMarqueur($id)['statut'] ?? null)->toBe(SiteMedia::INJOIGNABLE);
});

test('une fiche déjà vérifiée n est pas relue ; une option invalide est refusée', function () {
    $id = evsFiche($this->espace, 'zz-deja.test', 'ZZ DEJA', ['metadata' => json_encode([SiteFiable::CLE => ['statut' => 'verifie']])]);
    Http::fake();

    evsLancer();
    Http::assertNothingSent();
    expect(evsMarqueur($id))->toBe(['statut' => 'verifie']);

    expect(evsLancer(['--jusqua' => '25:00'])['code'])->toBe(1)
        ->and(evsLancer(['--limite' => '0'])['code'])->toBe(1)
        ->and(evsLancer(['--concurrence' => '25'])['code'])->toBe(1)
        // Plancher du délai par domaine : jamais deux requêtes d'un même domaine sans pause.
        ->and(evsLancer(['--delai-domaine-ms' => '0'])['code'])->toBe(1)
        ->and(evsLancer(['--delai-domaine-ms' => '999'])['code'])->toBe(1);
});

test('lien de mentions légales : préférence aux « mentions légales », jamais un autre site', function () {
    $base = 'https://www.zz-site.test/';
    $html = '<a href="/cgv">CGV</a> <a href="https://zz-autre.test/mentions-legales">Mentions légales</a>'
        . ' <a href="mailto:zz@zz-site.test">Mentions</a> <a href="#haut">Mentions légales</a>';

    expect(VerificationSite::lienMentions($html, $base))->toBe('https://www.zz-site.test/cgv')
        ->and(VerificationSite::lienMentions($html . '<a href="https://zz-site.test/legal/mentions-l%C3%A9gales">Infos</a>', $base))
        ->toBe('https://zz-site.test/legal/mentions-l%C3%A9gales')
        ->and(VerificationSite::lienMentions('<p>rien</p>', $base))->toBeNull()
        ->and(VerificationSite::mentionsParDefaut('zz-site.test/accueil'))->toBe('https://zz-site.test/mentions-legales');
});

test('SIREN prouvés par une page : SIRET et TVA acceptés, numéro collé refusé (règle de #305)', function () {
    $f = app(DomainFinderService::class);

    expect($f->sirensDansPage('<p>SIRET 940 000 001 00017</p>'))->toContain('940000001')
        ->and($f->sirensDansPage('<p>TVA FR12940000002</p>'))->toContain('940000002')
        ->and($f->sirensDansPage('<p>Tél. 0612 940000003</p>'))->not->toContain('940000003')
        ->and($f->sirensDansPage('<script>var s = "940000004";</script><p>rien</p>'))->toBe([]);
});

test('la vérification n est PAS inscrite au calendrier : seule la reprise d un passage continu demandé l est', function () {
    expect((string) file_get_contents(base_path('routes/console.php')))->not->toContain('crm:entreprises:verifier-sites');
});

test('SIGTERM : le paquet en cours est fini, le curseur gardé, puis la commande sort proprement', function () {
    $un = evsFiche($this->espace, 'zz-stop1.test', 'ZZ STOP UN');
    $deux = evsFiche($this->espace, 'zz-stop2.test', 'ZZ STOP DEUX');
    // Témoin : sans écoute dans la commande, le signal tombe ici et le second paquet est traité.
    pcntl_async_signals(true);
    $avant = pcntl_signal_get_handler(SIGTERM);
    pcntl_signal(SIGTERM, static function (): void {});
    Http::fake(function (Request $q) use ($un) {
        posix_kill(posix_getpid(), SIGTERM);

        return str_ends_with($q->url(), '/robots.txt') ? Http::response('', 404)
            : Http::response(evsPage('Accueil', 'SIREN ' . evsSiren($un)), 200, ['Content-Type' => 'text/html']);
    });

    try {
        $r = evsLancer(['--paquet' => '1']);
    } finally {
        pcntl_signal(SIGTERM, $avant);
    }

    expect($r['code'])->toBe(0)
        ->and($r['sortie'])->toContain('Arrêt demandé')
        ->and(evsMarqueur($un)['statut'] ?? null)->toBe(SiteMedia::VERIFIE)
        ->and(evsMarqueur($deux))->toBeNull()
        ->and(CurseurTraitement::lire($this->espace, VerificationSite::cleCurseur(null)))->toBe($un);
    // Arrêté par signal : le journal des passages ne dit pas « reussi ».
    $passage = DB::table('collecte_passages')->where('systeme', 'sites_entreprises')->first();
    expect($passage?->issue)->toBe('arrete_manuel')->and($passage?->motif_arret)->toBe('arret_demande');
});

// ── Réserves de relecture (#314) ────────────────────────────────────────────

/** Faux réseau avec redirections : URL → [code, corps, en-têtes]. */
function evsReseauBrut(array $reponses): void
{
    Http::fake(function (Request $q) use ($reponses) {
        $url = $q->url();
        if (str_ends_with($url, '/robots.txt')) {
            return Http::response('', 404);
        }
        if (isset($reponses[$url])) {
            [$code, $corps, $entetes] = $reponses[$url];

            return Http::response($corps, $code, $entetes);
        }

        return Http::response('', 404);
    });
}

test('R1 — accueil redirigé (301) vers un AUTRE domaine qui porte le SIREN → non conforme (redirection), jamais vérifié', function () {
    $id = evsFiche($this->espace, 'zz-devine.test', 'ZZ DEVINE FICTIF');
    evsReseauBrut([
        'https://zz-devine.test/' => [301, '', ['Location' => 'https://zz-annuaire.test/societe/zz-devine']],
        'https://zz-annuaire.test/societe/zz-devine' => [200, evsPage('Annuaire', 'ZZ DEVINE FICTIF — SIREN ' . evsSiren($id), '<a href="/mentions-legales">Mentions légales</a>'), ['Content-Type' => 'text/html']],
        'https://zz-annuaire.test/mentions-legales' => [200, evsPage('Mentions', 'SIREN ' . evsSiren($id)), ['Content-Type' => 'text/html']],
    ]);

    evsLancer();

    expect(evsMarqueur($id))->toMatchArray(['statut' => SiteMedia::NON_CONFORME, 'motif' => VerificationSite::MOTIF_REDIRECTION])
        ->and(evsEstNonVerifie($id))->toBeTrue();
    // Les mentions du site d'ARRIVÉE ne sont jamais lues.
    Http::assertNotSent(fn (Request $q): bool => $q->url() === 'https://zz-annuaire.test/mentions-legales');
});

test('R1 — mentions légales redirigées vers un autre domaine portant le SIREN → non conforme', function () {
    $id = evsFiche($this->espace, 'zz-mredir.test', 'ZZ MREDIR FICTIF');
    evsReseauBrut([
        'https://zz-mredir.test/' => [200, evsPage('Accueil', 'Bienvenue.', '<a href="/mentions-legales">Mentions légales</a>'), ['Content-Type' => 'text/html']],
        'https://zz-mredir.test/mentions-legales' => [302, '', ['Location' => 'https://zz-groupe.test/legal']],
        'https://zz-groupe.test/legal' => [200, evsPage('Légal', 'SIREN ' . evsSiren($id)), ['Content-Type' => 'text/html']],
    ]);

    evsLancer();

    expect(evsMarqueur($id))->toMatchArray(['statut' => SiteMedia::NON_CONFORME, 'motif' => VerificationSite::MOTIF_REDIRECTION])
        ->and(evsEstNonVerifie($id))->toBeTrue();
});

test('R1 — redirection sur le MÊME domaine (http → https, sans www → www) reste acceptée', function () {
    $id = evsFiche($this->espace, 'zz-meme.test', 'ZZ MEME FICTIF', ['website' => 'http://zz-meme.test/']);
    evsReseauBrut([
        'http://zz-meme.test/' => [301, '', ['Location' => 'https://www.zz-meme.test/accueil']],
        'https://www.zz-meme.test/accueil' => [200, evsPage('Accueil', 'SIREN ' . evsSiren($id)), ['Content-Type' => 'text/html']],
    ]);

    evsLancer();

    expect(evsMarqueur($id))->toMatchArray(['statut' => SiteMedia::VERIFIE, 'preuve' => VerificationSite::PREUVE_ACCUEIL]);
});

test('R1 — règle pure : arrivée sur un autre domaine enregistrable ou chez un parkeur refusée', function () {
    expect(VerificationSite::motifArrivee('https://zz-a.test/', 'https://www.zz-a.test/x'))->toBeNull()
        ->and(VerificationSite::motifArrivee('http://zz-a.test/', 'https://boutique.zz-a.test/'))->toBeNull()
        ->and(VerificationSite::motifArrivee('https://zz-a.test/', 'https://zz-b.test/'))->toBe(VerificationSite::MOTIF_REDIRECTION)
        ->and(VerificationSite::motifArrivee('https://zz-a.test/', 'https://zz-a.test.zz-b.test/'))->toBe(VerificationSite::MOTIF_REDIRECTION)
        ->and(VerificationSite::motifArrivee('https://zz-a.test/', 'pas une url'))->not->toBeNull();
});

test('R2 — la purge du mémoire n efface pas une adresse que le paquet en cours va lire', function () {
    config(['crm.verifier_sites.cache_max' => 2]);
    $a = evsFiche($this->espace, 'zz-commun.test', 'ZZ COMMUN A');
    $b = evsFiche($this->espace, 'zz-un.test', 'ZZ UN');
    $c = evsFiche($this->espace, 'zz-commun.test', 'ZZ COMMUN C');
    $d = evsFiche($this->espace, 'zz-deux.test', 'ZZ DEUX');
    evsReseau([
        'https://zz-commun.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($a) . ' et ' . evsSiren($c)),
        'https://zz-un.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($b)),
        'https://zz-deux.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($d)),
    ]);

    $r = evsLancer(['--paquet' => '2']);

    foreach ([$a, $b, $c, $d] as $id) {
        expect(evsMarqueur($id)['statut'] ?? null)->toBe(SiteMedia::VERIFIE);
    }
    expect($r['sortie'])->toMatch('/erreurs \(non marquées\)\D+0\b/u');
});

test('R3 — --dry-run n exécute AUCUN UPDATE (même annulé) ni transaction d écriture : SELECT count(*) au même WHERE', function () {
    $id = evsFiche($this->espace, 'zz-blanc2.test', 'ZZ A BLANC DEUX');
    evsReseau(['https://zz-blanc2.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($id))]);
    $requetes = [];
    $transactions = 0;
    DB::listen(function ($q) use (&$requetes): void {
        $requetes[] = strtolower(ltrim($q->sql));
    });
    DB::getEventDispatcher()?->listen(TransactionBeginning::class, function () use (&$transactions): void {
        $transactions++;
    });

    $r = evsLancer(['--dry-run' => true]);

    // V1-23 : le passage « essai » est noté au journal commun `collecte_passages` (mode essai) ; c'est la seule écriture admise.
    $ecritures = array_filter($requetes, fn (string $s): bool => preg_match('/^(update|insert|delete|set local)\b/', $s) === 1 && ! str_contains($s, '"collecte_passages"'));
    expect($r['code'])->toBe(0)
        ->and($ecritures)->toBe([])
        ->and($transactions)->toBe(0)
        ->and(array_filter($requetes, fn (string $s): bool => str_contains($s, 'select count(*)') && str_contains($s, 'website = ?')))->not->toBe([])
        ->and($r['sortie'])->toMatch('/vérifiés\D+1\b/u')
        ->and(evsMarqueur($id))->toBeNull();
});

test('option R6 — un marqueur au même statut et à la même version n est pas réécrit ; une autre version l est', function () {
    $meme = evsFiche($this->espace, 'zz-inchange.test', 'ZZ INCHANGE', ['metadata' => json_encode([SiteFiable::CLE => [
        'statut' => SiteMedia::NON_CONFORME, 'url' => 'https://zz-inchange.test/', 'le' => '2026-01-01', 'v' => VerificationSite::VERSION,
    ]])]);
    $ancienne = evsFiche($this->espace, 'zz-ancienne.test', 'ZZ ANCIENNE', ['metadata' => json_encode([SiteFiable::CLE => [
        'statut' => SiteMedia::NON_CONFORME, 'url' => 'https://zz-ancienne.test/', 'le' => '2026-01-01', 'v' => 0,
    ]])]);
    evsReseau([
        'https://zz-inchange.test/' => evsPage('Accueil', 'Rien.'),
        'https://zz-ancienne.test/' => evsPage('Accueil', 'Rien.'),
    ]);
    $miseAJour = [];
    DB::listen(function ($q) use (&$miseAJour): void {
        if (preg_match('/^\s*update companies/i', $q->sql) === 1) {
            $miseAJour[] = $q->bindings;
        }
    });

    $r = evsLancer();

    expect(evsMarqueur($meme)['le'] ?? null)->toBe('2026-01-01')
        ->and(evsMarqueur($ancienne))->toMatchArray(['statut' => SiteMedia::NON_CONFORME, 'v' => VerificationSite::VERSION])
        ->and(evsMarqueur($ancienne)['le'] ?? null)->toBe('2026-10-06')
        ->and($miseAJour)->toHaveCount(1)
        ->and($r['sortie'])->toMatch('/inchangés[^\n]*?\D+1\b/u');
});

test('R5 — une fiche créée pendant le lancement ne fait pas échouer le comptage avant = après', function () {
    $id = evsFiche($this->espace, 'zz-pendant.test', 'ZZ PENDANT');
    $espace = $this->espace;
    $cree = false;
    evsReseau(['https://zz-pendant.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($id))], [], function () use (&$cree, $espace): void {
        if (! $cree) {
            $cree = true;
            F::fiche($espace, 'ZZ SAISIE PENDANT LE LANCEMENT', ['website' => null]);
        }
    });

    $r = evsLancer();

    expect($r['code'])->toBe(0)
        ->and($r['sortie'])->toContain('identique')
        ->and(evsMarqueur($id)['statut'] ?? null)->toBe(SiteMedia::VERIFIE);
});

test('R8 — avec --forcer, --jusqua passe minuit (22:00 → 01:00 le lendemain)', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-06 22:00:00', 'Europe/Paris'));
    $id = evsFiche($this->espace, 'zz-nuit.test', 'ZZ NUIT');
    evsReseau(['https://zz-nuit.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($id))]);

    $r = evsLancer(['--forcer' => true, '--jusqua' => '01:00']);

    expect($r['code'])->toBe(0)
        ->and($r['sortie'])->not->toContain('Arrêt à')
        ->and(evsMarqueur($id)['statut'] ?? null)->toBe(SiteMedia::VERIFIE);
});

test('R9 — le SIREN d une AUTRE entreprise ne prouve rien ; un SIREN écrit avec des points prouve', function () {
    $autre = evsFiche($this->espace, 'zz-autre-siren.test', 'ZZ AUTRE SIREN');
    $points = evsFiche($this->espace, 'zz-points.test', 'ZZ POINTS');
    $tiers = F::fiche($this->espace, 'ZZ TIERS', ['website' => null]);
    evsReseau([
        'https://zz-autre-siren.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($tiers)),
        'https://zz-points.test/' => evsPage('Accueil', 'SIREN ' . implode('.', str_split(evsSiren($points), 3))),
    ]);

    evsLancer();

    expect(evsMarqueur($autre)['statut'] ?? null)->toBe(SiteMedia::NON_CONFORME)
        ->and(evsMarqueur($points)['statut'] ?? null)->toBe(SiteMedia::VERIFIE);
});

test('journal d interruption : la classe de l exception seulement, jamais son message (SQL et valeurs)', function () {
    expect((string) file_get_contents(app_path('Console/Commands/CrmEntreprisesVerifierSites.php')))
        ->not->toContain("['exception' => \$interruption]");
});

// ── Un site remplacé ne libère pas les personnes de l'ancien ────────────────

test('site remplacé à la main, SIREN prouvé : la personne de l ancien site reste en quarantaine ; site deviné d origine : elle sort', function (bool $remplace, bool $parLesMentions) {
    $id = evsFiche($this->espace, 'zz-nouveau.test', 'ZZ REMPLACEE', $remplace ? ['field_origins' => json_encode(['website' => 'manual'])] : []);
    F::contact($this->espace, $id, 'Zoe', 'ZZ-Ancienne', ['email' => 'zoe@zz-ancien.test', 'email_status' => 'valid', 'discovery_source' => 'mentions-legales']);
    $quarantaine = static fn (): bool => DB::table('contacts')->join('companies', 'companies.id', '=', 'contacts.company_id')->where('companies.id', $id)
        ->whereNull('contacts.deleted_at')->whereRaw(QuarantaineSite::personneSql('contacts', 'companies'))->exists();
    $preuve = evsPage('Mentions', 'SIREN ' . evsSiren($id));
    evsReseau($parLesMentions
        ? ['https://zz-nouveau.test/' => evsPage('Accueil', '<a href="/mentions-legales">Mentions légales</a>'), 'https://zz-nouveau.test/mentions-legales' => $preuve]
        : ['https://zz-nouveau.test/' => $preuve]);

    // À blanc, le bilan dit déjà la même chose, et rien n'est écrit.
    $essai = evsLancer(['--dry-run' => true]);
    expect(evsMarqueur($id))->toBeNull();
    $reel = evsLancer();

    foreach ([$essai, $reel] as $r) {
        expect($r['code'])->toBe(0)->and(preg_match('/écartés [^|]*\|\s*' . ($remplace ? 1 : 0) . '\s*\|/u', $r['sortie']))->toBe(1);
    }
    expect($quarantaine())->toBe($remplace)->and(evsMarqueur($id) === null)->toBe($remplace);
})->with(['remplacé' => [true], 'TÉMOIN, deviné d origine' => [false]])->with(['accueil' => [false], 'mentions' => [true]]);

test('site remplacé à la main, rien à libérer : vérifié comme les autres', function () {
    $id = evsFiche($this->espace, 'zz-nouveau.test', 'ZZ REMPLACEE SEULE', ['field_origins' => json_encode(['website' => 'manual'])]);
    evsReseau(['https://zz-nouveau.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($id))]);

    evsLancer();

    expect(evsMarqueur($id)['statut'] ?? null)->toBe(SiteMedia::VERIFIE);
});

// ── La joignabilité enregistrée suit le verdict ─────────────────────────────

test('joignabilité : seule la fiche devenue vérifiée est recalculée ; à blanc, aucune', function () {
    $prouvee = evsFiche($this->espace, 'zz-suivi.test', 'ZZ SUIVIE', FicheJoignable::attributs('contact@zz-suivi.test', Joignabilite::EMAIL_NON_VERIFIE));
    // Reste douteuse : son état (volontairement faux) n'est pas relu.
    $douteuse = evsFiche($this->espace, 'zz-reste.test', 'ZZ RESTE', FicheJoignable::attributs('contact@zz-reste.test', Joignabilite::EMAIL_VALIDE));
    evsReseau([
        'https://zz-suivi.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($prouvee)),
        'https://zz-reste.test/' => evsPage('Accueil', 'Sans numéro.'),
    ]);

    evsLancer(['--dry-run' => true]);
    expect(FicheJoignable::etat($prouvee))->toBe(Joignabilite::EMAIL_NON_VERIFIE);

    expect(evsLancer()['code'])->toBe(0)
        ->and(FicheJoignable::etat($prouvee))->toBe(Joignabilite::EMAIL_VALIDE)
        ->and(FicheJoignable::etat($douteuse))->toBe(Joignabilite::EMAIL_VALIDE);
});

test('joignabilité : un recalcul en panne garde le verdict et le curseur, sans message au journal', function () {
    $id = evsFiche($this->espace, 'zz-panne.test', 'ZZ PANNE', FicheJoignable::attributs('contact@zz-panne.test', Joignabilite::EMAIL_NON_VERIFIE));
    evsReseau(['https://zz-panne.test/' => evsPage('Accueil', 'SIREN ' . evsSiren($id))]);
    config(['queue.default' => 'zz-file-absente']);
    $journal = Log::spy();

    expect(evsLancer()['code'])->toBe(0)
        ->and(evsMarqueur($id)['statut'] ?? null)->toBe(SiteMedia::VERIFIE)
        ->and(CurseurTraitement::lire($this->espace, VerificationSite::cleCurseur(null, null)))->toBe($id)
        ->and(FicheJoignable::etat($id))->toBe(Joignabilite::EMAIL_NON_VERIFIE);
    $journal->shouldHaveReceived('warning')->withArgs(static fn (string $message, array $contexte = []): bool => str_starts_with($message, 'Joignabilité')
        && array_keys($contexte) === ['genre', 'exception'])->once();
});

// ── Sous le rôle de production ──────────────────────────────────────────────

function evsApp(): Connection
{
    return DB::connection('pgsql_app');
}

test('sous axion_app : la sélection d un paquet passe par l index partiel ordonné, sans balayage séquentiel', function (bool $audience) {
    $espace = (string) Str::uuid();
    [$sql, $liaisons] = VerificationSite::selectionSql($espace, 0, 40, $audience ? 1 : null);
    evsApp()->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', $espace]);
    evsApp()->statement('SET enable_seqscan = off');

    // Plan d'une table SANS donnée : il dépend des statistiques laissées par les
    // tests précédents (un `ANALYZE` annulé garde `reltuples`) et d'une analyse
    // automatique en cours de route. État normalisé, autovacuum coupé, puis rendu.
    $proprietaire = DB::connection('pgsql_owner');
    $plan = StatistiquesPlanStables::figer($proprietaire, ['companies'], static function () use ($proprietaire, $sql, $liaisons): string {
        StatistiquesPlanStables::rendre($proprietaire, ['companies']);

        return implode("\n", array_map(
            static fn ($l): string => (string) array_values((array) $l)[0],
            evsApp()->select('EXPLAIN ' . $sql, $liaisons),
        ));
    }, $proprietaire);
    $proprietaire->disconnect();

    expect($plan)->toContain('idx_companies_site_non_verifie_id')
        ->and($plan)->not->toContain('Seq Scan on companies')
        ->and($plan)->not->toContain('Sort');
})->with(['toutes' => [false], 'audience' => [true]]);

test('curseurs_traitements : sécurité par espace activée ET forcée, politique stricte', function () {
    $t = DB::selectOne("SELECT relrowsecurity AS rls, relforcerowsecurity AS forcee FROM pg_class WHERE relname = 'curseurs_traitements'");
    $politique = DB::selectOne("SELECT qual, with_check FROM pg_policies WHERE tablename = 'curseurs_traitements'");

    expect($t)->not->toBeNull()
        ->and((bool) $t->rls)->toBeTrue()
        ->and((bool) $t->forcee)->toBeTrue()
        ->and($politique)->not->toBeNull()
        ->and((string) $politique->qual)->toContain('app.current_workspace_id')
        // Pas de repli permissif « contexte vide = tout voir ».
        ->and((string) $politique->qual)->not->toContain('IS NULL')
        ->and((string) $politique->with_check)->toContain('app.current_workspace_id');

    // Le rôle de production lit sans erreur (droits accordés), et ne voit rien hors contexte.
    evsApp()->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', (string) Str::uuid()]);
    expect(evsApp()->table('curseurs_traitements')->count())->toBe(0);
});

test('curseurs_traitements : le rôle de production ne peut ni DELETE ni TRUNCATE ; le retour arrière ne supprime rien', function () {
    $droits = DB::selectOne(
        "SELECT has_table_privilege('axion_app', 'curseurs_traitements', 'DELETE') AS del,
                has_table_privilege('axion_app', 'curseurs_traitements', 'TRUNCATE') AS tru,
                has_table_privilege('axion_app', 'curseurs_traitements', 'UPDATE') AS upd",
    );
    expect((bool) $droits->del)->toBeFalse()
        ->and((bool) $droits->tru)->toBeFalse()
        ->and((bool) $droits->upd)->toBeTrue()
        ->and((string) file_get_contents(database_path('migrations/2026_10_03_000070_curseurs_traitements.php')))
        ->not->toContain('DROP TABLE');
});

// ── Mode continu : jour et nuit, repris seul ────────────────────────────────

/** @param  list<string>  $lettres  @return array<string, int> des fiches dont la page porte le SIREN */
function evsProuvees(string $espace, array $lettres): array
{
    $ids = [];
    $pages = [];
    foreach ($lettres as $l) {
        $ids[$l] = evsFiche($espace, "zz-cont-{$l}.test", "ZZ CONTINU {$l}");
        $pages["https://zz-cont-{$l}.test/"] = evsPage('Accueil', 'SIREN ' . evsSiren($ids[$l]));
    }
    evsReseau($pages);

    return $ids;
}

function evsReprendre(array $options = []): int
{
    return Artisan::call('crm:entreprises:verification-continue-reprendre', $options);
}

test('hors fenêtre : accepté en continu, refusé sinon, et le parcours terminé clôt la demande', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-06 03:00:00', 'Europe/Paris'));
    $ids = evsProuvees($this->espace, ['a']);

    expect(evsLancer()['code'])->not->toBe(0)->and(evsMarqueur($ids['a']))->toBeNull();

    $r = evsLancer(['--continu' => true]);

    expect($r['code'])->toBe(0)
        ->and(evsMarqueur($ids['a'])['statut'] ?? null)->toBe(SiteMedia::VERIFIE)
        ->and(DemandeContinue::lire($this->espace))->toMatchArray(['active' => false, 'fin' => 'termine', 'vues' => 1, 'restantes' => 0, 'concurrence' => 16]);
});

test('continu : refusé avec --dry-run, --limite, --jusqua ou --forcer, sans rien enregistrer', function (array $options) {
    expect(evsLancer(['--continu' => true] + $options)['code'])->not->toBe(0)
        ->and(DemandeContinue::lire($this->espace))->toBeNull();
})->with([[['--dry-run' => true]], [['--limite' => '10']], [['--jusqua' => '18:00']], [['--forcer' => true]]]);

test('coupure (SIGTERM) : la demande reste active, la reprise repart au curseur jusqu au bout', function () {
    // Pas `evsProuvees` : le premier `Http::fake` posé l'emporte, et il faut ici l'espion du signal.
    $ids = ['a' => evsFiche($this->espace, 'zz-cont-a.test', 'ZZ CONTINU a'), 'b' => evsFiche($this->espace, 'zz-cont-b.test', 'ZZ CONTINU b')];
    pcntl_async_signals(true);
    $avant = pcntl_signal_get_handler(SIGTERM);
    pcntl_signal(SIGTERM, static function (): void {});
    $couper = true;
    Http::fake(function (Request $q) use (&$couper) {
        if ($couper) {
            posix_kill(posix_getpid(), SIGTERM);
        }

        return Http::response('', 404);
    });

    try {
        evsLancer(['--continu' => true, '--paquet' => '1']);
        $couper = false;
        expect(DemandeContinue::lire($this->espace))->toMatchArray(['active' => true, 'echecs' => 0, 'vues' => 1, 'restantes' => 1])
            ->and(evsMarqueur($ids['b']))->toBeNull();

        expect(evsReprendre())->toBe(0);
    } finally {
        pcntl_signal(SIGTERM, $avant);
    }

    expect(evsMarqueur($ids['b']))->not->toBeNull()
        ->and(DemandeContinue::lire($this->espace))->toMatchArray(['active' => false, 'fin' => 'termine', 'vues' => 2]);
});

test('sans demande, ou après --arreter : la reprise ne vérifie rien', function () {
    $ids = evsProuvees($this->espace, ['a']);

    expect(evsReprendre())->toBe(0)->and(evsMarqueur($ids['a']))->toBeNull();

    DemandeContinue::enregistrer($this->espace, ['paquet' => 40]);
    expect(evsReprendre(['--arreter' => true]))->toBe(0)
        ->and(evsReprendre())->toBe(0)
        ->and(evsMarqueur($ids['a']))->toBeNull()
        ->and(DemandeContinue::lire($this->espace))->toMatchArray(['active' => false, 'fin' => 'arrete']);
    Http::assertNothingSent();
});

test('arrêt demandé pendant le passage : le paquet est fini, le suivant ne part pas', function () {
    $ids = ['a' => evsFiche($this->espace, 'zz-cont-a.test', 'ZZ CONTINU a'), 'b' => evsFiche($this->espace, 'zz-cont-b.test', 'ZZ CONTINU b')];
    $espace = $this->espace;
    Http::fake(function (Request $q) use ($espace) {
        DemandeContinue::clore($espace, 'arrete');

        return Http::response('', 404);
    });

    $r = evsLancer(['--continu' => true, '--paquet' => '1']);

    expect($r['code'])->toBe(0)->and($r['sortie'])->toContain('arrêté à la demande')
        ->and(evsMarqueur($ids['b']))->toBeNull()
        ->and(DemandeContinue::lire($this->espace))->toMatchArray(['active' => false, 'fin' => 'arrete']);
});

test('trois essais sans avancée : la demande est abandonnée avec une alerte, rien n est relu', function () {
    $ids = evsProuvees($this->espace, ['a']);
    $numero = DemandeContinue::enregistrer($this->espace, ['paquet' => 40]);
    DemandeContinue::noter($this->espace, $numero, ['echecs' => DemandeContinue::ESSAIS_MAX]);
    Log::spy();

    evsReprendre();

    expect(DemandeContinue::lire($this->espace))->toMatchArray(['active' => false, 'fin' => 'echecs'])
        ->and(evsMarqueur($ids['a']))->toBeNull();
    Log::shouldHaveReceived('critical')->once();
});

test('verrou tenu : la reprise n essaie rien et ne compte aucun essai', function () {
    $ids = evsProuvees($this->espace, ['a']);
    DemandeContinue::enregistrer($this->espace, ['paquet' => 40]);
    $verrou = DemandeContinue::verrou($this->espace);
    DB::select('SELECT pg_advisory_lock(hashtext(?))', [$verrou]);

    try {
        expect(evsReprendre())->toBe(0);
    } finally {
        DB::select('SELECT pg_advisory_unlock(hashtext(?))', [$verrou]);
    }

    expect(evsMarqueur($ids['a']))->toBeNull()
        ->and(DemandeContinue::lire($this->espace))->toMatchArray(['active' => true, 'echecs' => 0]);
});

test('continu : une fiche déjà jugée n est pas relue, sauf injoignable de plus de 30 jours', function () {
    $juger = function (string $hote, string $statut, string $le): int {
        return evsFiche($this->espace, $hote, 'ZZ ' . $hote, ['metadata' => json_encode([SiteFiable::CLE => [
            'statut' => $statut, 'url' => "https://{$hote}/", 'le' => $le, 'v' => VerificationSite::VERSION,
        ]])]);
    };
    $juger('zz-juge.test', SiteMedia::NON_CONFORME, '2026-01-01');
    $juger('zz-panne-recente.test', SiteMedia::INJOIGNABLE, '2026-09-20');
    $juger('zz-panne-ancienne.test', SiteMedia::INJOIGNABLE, '2026-08-01');
    $lues = [];
    evsReseau([], [], function (Request $q) use (&$lues): void {
        $lues[] = (string) parse_url($q->url(), PHP_URL_HOST);
    });

    $r = evsLancer(['--continu' => true]);

    expect(array_values(array_unique($lues)))->toBe(['zz-panne-ancienne.test'])
        ->and($r['sortie'])->toMatch('/déjà vues[^|]*\|\s*2\b/u');
});

test('continu : pause avant l annuaire officiel, demande gardée', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-06 14:55:00', 'Europe/Paris'));
    $ids = evsProuvees($this->espace, ['a']);

    $r = evsLancer(['--continu' => true]);

    expect($r['code'])->toBe(0)->and($r['sortie'])->toContain('reprise automatique')
        ->and(evsMarqueur($ids['a']))->toBeNull()
        ->and(DemandeContinue::lire($this->espace))->toMatchArray(['active' => true, 'echecs' => 0]);
});
