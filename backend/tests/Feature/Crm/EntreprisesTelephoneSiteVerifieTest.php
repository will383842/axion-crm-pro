<?php

/**
 * LE TÉLÉPHONE AFFICHÉ SUR UN SITE VÉRIFIÉ (V3-16) —
 * `crm:entreprises:telephone-site-verifie`.
 *
 * Mêmes pages, même lecteur, même verrou et même fenêtre que
 * `crm:entreprises:email-site-verifie`. Gardes tenues ici :
 *  1. numéro français normalisé, écrit sur `phone` vide, origine `site-verifie` ;
 *  2. jamais un numéro surtaxé, de l'hébergeur, d'un prestataire, ni opposé ;
 *  3. valeur présente, déclarée ou fiche protégée : PROPOSITION, fiche intacte ;
 *  4. entreprise individuelle (ou forme inconnue) : donnée personnelle, rien
 *     n'est lu, écrit ni proposé ;
 *  5. interrupteur éteint : refus d'écrire ; `--dry-run` : aucune écriture ;
 *  6. curseur et reprise, garde disque (code 4), robots.txt, redirection.
 *
 * AUCUN réseau : `Http::fake`. Fixtures FICTIVES : noms « ZZ », domaines
 * `.example`, numéros en 01 99 (tranche non attribuée).
 */

use App\Crm\FichesProtegees;
use App\Crm\Presse\SiteMedia;
use App\Crm\Propositions\Propositions;
use App\Crm\ProvenanceTiers\EmpreinteTelephone;
use App\Crm\Sites\CurseurTraitement;
use App\Crm\Sites\GardeDisque;
use App\Crm\Sites\SiteFiable;
use App\Crm\Sites\TelephoneSiteVerifie;
use App\Crm\Sites\VerificationSite;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\ListeSuppression;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config([
        'crm.ingest.business_workspace' => 'axion-ia', 'crm.enrichissement.recherche_site_active' => true,
        'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4),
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

/** Une société (forme 5710) au site prouvé par le SIREN dans ses mentions légales. */
function tsvFiche(string $espace, string $hote, string $nom, array $attrs = []): int
{
    return F::fiche($espace, $nom, $attrs + [
        'website' => "https://{$hote}/", 'website_method' => 'guess', 'legal_form' => '5710',
        'metadata' => json_encode([SiteFiable::CLE => [
            'statut' => SiteMedia::VERIFIE, 'url' => "https://{$hote}/", 'preuve' => VerificationSite::PREUVE_MENTIONS, 'le' => '2026-10-05', 'v' => 1,
        ]]),
    ]);
}

/**
 * Faux réseau : accueil type, puis le texte des mentions légales et de la page contact par hôte.
 *
 * @param  array<string, array{0: string, 1?: string}>  $sites  hôte → [mentions, contact]
 * @param  array<string, array{0: int, 1: string, 2?: array<string, string>}>  $autres  URL → réponse
 * @param  list<string>  $demandes
 */
function tsvReseau(array $sites, array $autres = [], array &$demandes = []): void
{
    Http::fake(function (Request $q) use ($sites, $autres, &$demandes) {
        $demandes[] = $q->url();
        if (isset($autres[$q->url()])) {
            [$code, $corps, $entetes] = $autres[$q->url()] + [2 => []];

            return Http::response($corps, $code, $entetes + ['Content-Type' => 'text/html']);
        }
        $site = $sites[(string) parse_url($q->url(), PHP_URL_HOST)] ?? null;
        $corps = $site === null ? null : match (parse_url($q->url(), PHP_URL_PATH)) {
            '/' => '<a href="/mentions-legales">Mentions légales</a> <a href="/contact">Contact</a>',
            '/mentions-legales' => $site[0],
            '/contact' => $site[1] ?? '',
            default => null,
        };

        return $corps === null ? Http::response('', 404)
            : Http::response("<!doctype html><html><body>{$corps}</body></html>", 200, ['Content-Type' => 'text/html; charset=utf-8']);
    });
}

/** @return array{code: int, sortie: string} */
function tsvLancer(array $options = []): array
{
    $code = Artisan::call('crm:entreprises:telephone-site-verifie', $options);

    return ['code' => $code, 'sortie' => Artisan::output()];
}

/** Un contact par fiche, au numéro du site, qui porte un refus. */
function tsvContactsMarques(string $ws, array $ids, string $marque): void
{
    foreach ($ids as $id) {
        DB::table('contacts')->insert([
            'workspace_id' => $ws, 'company_id' => $id, 'last_name' => 'ZZ', 'phone' => '+33 1 99 00 00 01',
            'metadata' => json_encode([$marque => '2026-10-01']), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

function tsvLigne(int $id): object
{
    return DB::table('companies')->where('id', $id)->first();
}

// ── Règles pures ─────────────────────────────────────────────────────────────

test('extraction : lien tel, texte, +33 et (0) : formes nationales, sans doublon', function () {
    $html = '<a href="tel:+33199000001">Appelez-nous</a><p>Tél. 01.99.00.00.01 ou +33 (0)1 99 00 00 02</p>'
        . '<p>0033 1 99 00 00 03</p><script>var t = "01 99 00 00 09";</script>';

    expect(array_keys(TelephoneSiteVerifie::numeros($html)))->toBe(['0199000001', '0199000002', '0199000003']);
});

test('outre-mer et premier groupe de quatre chiffres', function () {
    expect(array_keys(TelephoneSiteVerifie::numeros('<p>+262 262 00 00 01, 0692 00 00 02, 0590.00.00.03</p>')))
        ->toBe(['0262000001', '0692000002', '0590000003'])
        ->and(TelephoneSiteVerifie::numeros('<p>0892 00 00 01</p>'))->toBe(['0892000001' => TelephoneSiteVerifie::MOTIF_SURTAXE]);
});

test('ni SIRET, ni TVA, ni numéro étranger pris pour un téléphone', function () {
    $html = '<p>SIRET 940 000 001 00012 — 94000000100012 — TVA FR 01 990 000 012 — FR01990000012</p><p>+41 22 000 00 01 — +32 199 00 00 01 — +41 01 99 00 00 01</p>'
        . '<p>Publié le 01.02.2024 10 12, puis le 01/02/2024</p>';

    expect(TelephoneSiteVerifie::numeros($html))->toBe([]);
});

test('surtaxés, exemples et numéros gratuits : seuls les gratuits et les géographiques passent', function (string $numero, ?string $motif) {
    expect(TelephoneSiteVerifie::motifNumero($numero))->toBe($motif);
})->with([
    ['0810000001', TelephoneSiteVerifie::MOTIF_SURTAXE],
    ['0820000001', TelephoneSiteVerifie::MOTIF_SURTAXE],
    ['0899000001', TelephoneSiteVerifie::MOTIF_SURTAXE],
    ['0836000001', TelephoneSiteVerifie::MOTIF_SURTAXE],
    ['0800000001', null],
    ['0199000001', null],
    ['0123456789', TelephoneSiteVerifie::MOTIF_EXEMPLE],
    ['0100000000', TelephoneSiteVerifie::MOTIF_EXEMPLE],
]);

test('contexte : hébergeur, prestataire, autorité et fax rejetés ; le numéro de l éditeur reste', function (string $html, array $attendu) {
    expect(TelephoneSiteVerifie::numeros($html, true))->toBe($attendu);
})->with([
    'hébergeur après l éditeur' => [
        '<p>Éditeur : ZZ Acme, tél. 01 99 00 00 01</p><h2>Hébergeur</h2><p>ZZ Cloud, 2 rue Fictive</p><p>Tél : 01 99 00 00 02</p>',
        ['0199000001' => null, '0199000002' => TelephoneSiteVerifie::MOTIF_HEBERGEUR],
    ],
    'tout sur une ligne' => [
        '<p>Éditeur : ZZ Acme, tél. 01 99 00 00 01. Hébergeur : ZZ Cloud, tél. 01 99 00 00 02.</p>',
        ['0199000001' => null, '0199000002' => TelephoneSiteVerifie::MOTIF_HEBERGEUR],
    ],
    'hébergé par' => ['<p>Site hébergé par ZZ Cloud (01 99 00 00 02)</p>', ['0199000002' => TelephoneSiteVerifie::MOTIF_HEBERGEUR]],
    'hébergeur nommé après' => ['<p>ZZ Cloud 01 99 00 00 02 (hébergeur du site)</p>', ['0199000002' => TelephoneSiteVerifie::MOTIF_HEBERGEUR]],
    'marque connue' => ['<p>OVH SAS, tél. 01 99 00 00 02</p>', ['0199000002' => TelephoneSiteVerifie::MOTIF_HEBERGEUR]],
    'éditeur après l hébergeur' => [
        '<p>Hébergeur : ZZ Cloud</p><p>Éditeur du site : ZZ Acme, tél. 01 99 00 00 01</p>', ['0199000001' => null],
    ],
    'agence' => ['<p>Conception du site : ZZ Agence, 01 99 00 00 02</p>', ['0199000002' => TelephoneSiteVerifie::MOTIF_TIERS]],
    'CNIL' => ['<p>Vous pouvez saisir la CNIL au 01 99 00 00 02</p>', ['0199000002' => TelephoneSiteVerifie::MOTIF_TIERS]],
    'fax' => ['<p>Tél. 01 99 00 00 01 — Fax : 01 99 00 00 02</p>', ['0199000001' => null, '0199000002' => TelephoneSiteVerifie::MOTIF_FAX]],
    'service client de l hébergeur, éditeur en mobile' => [
        '<p>Éditeur : Menuiserie ZZ SARL, tél. 06 99 00 00 01</p><h2>Hébergeur</h2><p>ZZ Cloud, 10 rue Fictive</p><p>Service client : 01 99 00 00 03</p>',
        ['0699000001' => null, '0199000003' => TelephoneSiteVerifie::MOTIF_HEBERGEUR],
    ],
    'hébergement puis service client' => ['<p>Hébergement : ZZ Cloud, 10 rue Fictive. Service client : 01 99 00 00 02</p>', ['0199000002' => TelephoneSiteVerifie::MOTIF_HEBERGEUR]],
    'hébergeur puis nous contacter' => ['<p>Hébergeur : ZZ Cloud</p><p>Nous contacter : 01 99 00 00 02</p>', ['0199000002' => TelephoneSiteVerifie::MOTIF_HEBERGEUR]],
    'hébergeur éditeur de solutions web' => ['<p>Hébergeur : ZZ Cloud, éditeur de solutions web, tél 01 99 00 00 02</p>', ['0199000002' => TelephoneSiteVerifie::MOTIF_HEBERGEUR]],
    'rejeté une fois, rejeté partout' => [
        '<p>Tél. 01 99 00 00 02</p><p>Hébergeur : ZZ Cloud, 01 99 00 00 02</p>', ['0199000002' => TelephoneSiteVerifie::MOTIF_HEBERGEUR],
    ],
]);

test('« hébergement » touristique : le numéro de la page contact reste, celui des mentions non', function () {
    $html = '<p>Hébergement en gîte</p><p>01 99 00 00 01</p>';

    expect(TelephoneSiteVerifie::numeros($html, false))->toBe(['0199000001' => null])
        ->and(TelephoneSiteVerifie::numeros($html, true))->toBe(['0199000001' => TelephoneSiteVerifie::MOTIF_HEBERGEUR]);
});

test('préférence : fixe, puis mobile, puis numéro gratuit', function () {
    expect(TelephoneSiteVerifie::parPreference(['0800000001', '0699000001', '0199000001', '0199000002']))
        ->toBe(['0199000001', '0199000002', '0699000001', '0800000001']);
});

// ── La commande ──────────────────────────────────────────────────────────────

test('téléphone vide : le numéro du site est écrit, origine et page tracées, rapport muet', function () {
    $id = tsvFiche($this->espace, 'zz-acme.example', 'ZZ ACME', ['field_origins' => json_encode(['denomination' => 'insee'])]);
    tsvReseau(['zz-acme.example' => ['Éditeur : ZZ Acme.<h2>Hébergeur</h2>ZZ Cloud, 01 99 00 00 02', 'Téléphone : +33 1 99 00 00 01']]);

    $r = tsvLancer();
    $l = tsvLigne($id);

    expect($r['code'])->toBe(0)
        ->and($l->phone)->toBe('0199000001')
        ->and(json_decode((string) $l->field_origins, true))->toEqual(['denomination' => 'insee', 'phone' => 'site-verifie'])
        ->and(json_decode((string) $l->field_origins_at, true))->toEqual(['phone' => Carbon::now('UTC')->toIso8601String()])
        ->and(json_decode((string) $l->signals, true)[TelephoneSiteVerifie::CLE_SIGNAL])->toMatchArray(['url' => 'https://zz-acme.example/contact', 'le' => '2026-10-06'])
        ->and(json_encode($l->signals))->not->toContain('0199000001')
        ->and(DB::table('propositions_champs')->count())->toBe(0)
        ->and($r['sortie'])->toContain('Comptage des fiches : identique')
        ->and($r['sortie'])->toMatch('/rejetés : hébergeur du site\s*\|\s*1/')
        ->and($r['sortie'])->not->toContain('0199')->not->toContain('zz-acme');
});

test('le numéro de l hébergeur vu sur une page est refusé sur toutes', function () {
    $id = tsvFiche($this->espace, 'zz-heb.example', 'ZZ HEB');
    tsvReseau(['zz-heb.example' => ['Hébergeur : ZZ Cloud, 01 99 00 00 02', 'Assistance : 01 99 00 00 02']]);

    tsvLancer();

    expect(tsvLigne($id)->phone)->toBeNull();
});

test('surtaxé seul sur le site : rien d écrit ni de proposé', function () {
    $id = tsvFiche($this->espace, 'zz-surtaxe.example', 'ZZ SURTAXE');
    tsvReseau(['zz-surtaxe.example' => ['', 'Tél. 0 892 00 00 01 ou 08 92 00 00 01 ou +33 8 20 00 00 01']]);

    $r = tsvLancer();

    expect(tsvLigne($id)->phone)->toBeNull()
        ->and(DB::table('propositions_champs')->count())->toBe(0)
        ->and($r['sortie'])->toMatch('/rejetés : surtaxé\s*\|\s*2/');
});

test('valeur présente : proposition, fiche intacte, une seule fois ; même numéro autrement écrit : rien', function () {
    $conflit = tsvFiche($this->espace, 'zz-conflit.example', 'ZZ CONFLIT', ['phone' => '0199000009']);
    $meme = tsvFiche($this->espace, 'zz-meme.example', 'ZZ MEME', ['phone' => '+33 1 99 00 00 02']);
    tsvReseau([
        'zz-conflit.example' => ['', 'Tél. 01 99 00 00 01'],
        'zz-meme.example' => ['', 'Tél. 01 99 00 00 01, ou 01 99 00 00 02'],
    ]);

    tsvLancer();
    tsvLancer(['--depuis-debut' => true]);

    $p = DB::table('propositions_champs')->get();
    expect(tsvLigne($conflit)->phone)->toBe('0199000009')
        ->and(tsvLigne($meme)->phone)->toBe('+33 1 99 00 00 02')
        ->and($p)->toHaveCount(1)
        ->and($p[0]->entite_id)->toBe($conflit)
        ->and($p[0]->champ)->toBe('phone')
        ->and($p[0]->valeur_proposee)->toBe('0199000001')
        ->and($p[0]->origine)->toBe(Propositions::ORIGINE_SITE_VERIFIE);
});

test('champ déclaré ou retouché à la main, fiche protégée : proposition, jamais une écriture', function () {
    $ids = [
        tsvFiche($this->espace, 'zz-d.example', 'ZZ D', ['field_origins' => json_encode(['phone' => 'declared'])]),
        tsvFiche($this->espace, 'zz-m.example', 'ZZ M', ['field_origins' => json_encode(['phone' => 'manual'])]),
        tsvFiche($this->espace, 'zz-p.example', 'ZZ P'),
    ];
    F::lier($this->espace, $ids[2], F::tag($this->espace, FichesProtegees::TAG_FEDERATIONS));
    tsvReseau(array_fill_keys(['zz-d.example', 'zz-m.example', 'zz-p.example'], ['', '01 99 00 00 01']));

    tsvLancer();

    expect(DB::table('companies')->whereIn('id', $ids)->whereNotNull('phone')->count())->toBe(0)
        ->and(DB::table('propositions_champs')->whereIn('entite_id', $ids)->count())->toBe(3);
});

test('numéro opposé (opt_out, registre des oppositions, contact qui refuse les appels) : ni écrit ni proposé', function (Closure $opposer) {
    $vide = tsvFiche($this->espace, 'zz-op1.example', 'ZZ OP1');
    $pleine = tsvFiche($this->espace, 'zz-op2.example', 'ZZ OP2', ['phone' => '0199000009']);
    $opposer($this->espace, [$vide, $pleine]);
    tsvReseau(['zz-op1.example' => ['', '01 99 00 00 01'], 'zz-op2.example' => ['', '01 99 00 00 01']]);

    $r = tsvLancer();

    expect(tsvLigne($vide)->phone)->toBeNull()
        ->and(tsvLigne($pleine)->phone)->toBe('0199000009')
        ->and(DB::table('propositions_champs')->count())->toBe(0)
        ->and($r['sortie'])->toMatch('/rejetés : opposition\s*\|\s*2/');
})->with([
    'opt_out en clair, écrit en +33' => [fn () => DB::table('opt_out')->insert([
        'scope' => 'lettre', 'phone' => '+33199000001', 'source' => 'zz', 'created_at' => now(),
    ])],
    'opt_out par empreinte' => [fn () => DB::table('opt_out')->insert([
        'scope' => 'business', 'phone_hash' => EmpreinteTelephone::de('0199000001'), 'source' => 'zz', 'created_at' => now(),
    ])],
    'registre des oppositions' => [fn (string $ws) => DB::table('envoi_oppositions_registre')->insert([
        'workspace_id' => $ws, 'portee' => 'telephone', 'empreinte' => EmpreinteTelephone::de('+33199000001'), 'valeur' => null,
        'valeur_chiffree' => 'zz', 'motif' => 'zz', 'source' => 'manuel', 'auteur' => 'zz',
    ])],
    'contact de la fiche marqué' => [fn (string $ws, array $ids) => tsvContactsMarques($ws, $ids, 'telephone_ecarte_le')],
    'contact de la fiche opposé à la presse' => [fn (string $ws, array $ids) => tsvContactsMarques($ws, $ids, 'opposition_presse_le')],
    'contact resté sur une fiche absorbée' => [function (string $ws, array $ids): void {
        foreach ($ids as $id) {
            F::refusChezUneAbsorbee($ws, $id, '+33 1 99 00 00 01');
        }
    }],
]);

test('fiche dont l adresse est sur la liste de suppression, ou dont le téléphone est opposé : rien', function () {
    $adresse = tsvFiche($this->espace, 'zz-sup.example', 'ZZ SUP', ['email_generic' => 'contact@zz-sup.example']);
    $numero = tsvFiche($this->espace, 'zz-num.example', 'ZZ NUM', ['phone' => '0199000009']);
    ListeSuppression::inscrire('contact@zz-sup.example', ListeSuppression::PLAINTE, 'zz');
    DB::table('opt_out')->insert(['scope' => 'business', 'phone' => '0199000009', 'source' => 'zz', 'created_at' => now()]);
    tsvReseau(['zz-sup.example' => ['', '01 99 00 00 01'], 'zz-num.example' => ['', '01 99 00 00 02']]);

    tsvLancer();

    expect(tsvLigne($adresse)->phone)->toBeNull()
        ->and(DB::table('propositions_champs')->where('entite_id', $numero)->count())->toBe(0);
});

test('clé d empreinte absente : on ne sait pas si le numéro est opposé, rien n est écrit', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    $id = tsvFiche($this->espace, 'zz-cle.example', 'ZZ CLE');
    tsvReseau(['zz-cle.example' => ['', '01 99 00 00 01']]);

    $r = tsvLancer();

    expect($r['code'])->toBe(1)
        ->and(tsvLigne($id)->phone)->toBeNull()
        ->and(CurseurTraitement::lire($this->espace, TelephoneSiteVerifie::TRAITEMENT))->toBeNull();
});

test('entreprise individuelle ou forme inconnue : comptée, aucune page lue, rien d écrit', function () {
    $ids = [
        tsvFiche($this->espace, 'zz-ei.example', 'ZZ EI', ['legal_form' => '1000']),
        tsvFiche($this->espace, 'zz-inconnue.example', 'ZZ INCONNUE', ['legal_form' => null]),
    ];
    $demandes = [];
    tsvReseau(['zz-ei.example' => ['', '01 99 00 00 01'], 'zz-inconnue.example' => ['', '01 99 00 00 01']], [], $demandes);

    $r = tsvLancer();

    expect($demandes)->toBe([])
        ->and(DB::table('companies')->whereIn('id', $ids)->whereNotNull('phone')->count())->toBe(0)
        ->and(DB::table('propositions_champs')->count())->toBe(0)
        ->and($r['sortie'])->toMatch('/donnée personnelle\)\s*\|\s*2/');
});

test('site deviné non vérifié, fiche fermée ou non diffusible : hors portée, aucune requête', function () {
    F::fiche($this->espace, 'ZZ DEVINEE', ['website' => 'https://zz-dev.example/', 'website_method' => 'guess', 'legal_form' => '5710']);
    tsvFiche($this->espace, 'zz-fermee.example', 'ZZ FERMEE', ['insee_ferme_le' => '2026-01-01']);
    tsvFiche($this->espace, 'zz-nd.example', 'ZZ ND', ['insee_non_diffusible_le' => '2026-01-01']);
    $demandes = [];
    tsvReseau([], [], $demandes);

    tsvLancer();

    expect($demandes)->toBe([]);
});

test('interrupteur éteint : refus d écrire, aucune requête ; --dry-run lit et n écrit rien', function () {
    config(['crm.enrichissement.recherche_site_active' => false]);
    $vide = tsvFiche($this->espace, 'zz-blanc.example', 'ZZ BLANC');
    tsvFiche($this->espace, 'zz-blanc2.example', 'ZZ BLANC2', ['phone' => '0199000009']);
    $demandes = [];
    tsvReseau(['zz-blanc.example' => ['', '01 99 00 00 01'], 'zz-blanc2.example' => ['', '01 99 00 00 01']], [], $demandes);

    $r = tsvLancer(['--forcer' => true]);
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('CRM_RECHERCHE_SITE_ACTIVE')->and($demandes)->toBe([]);

    $ecritures = [];
    DB::listen(function ($q) use (&$ecritures) {
        if (preg_match('/^\s*(update|insert|delete)\b/i', $q->sql) === 1) {
            $ecritures[] = $q->sql;
        }
    });
    $r = tsvLancer(['--dry-run' => true, '--depuis-debut' => true]);
    expect($r['code'])->toBe(0)
        ->and($ecritures)->toBe([])
        ->and(tsvLigne($vide)->phone)->toBeNull()
        ->and($r['sortie'])->toMatch('/numéros écrits\s*\|\s*1/')
        ->and($r['sortie'])->toMatch('/conflits → propositions\s*\|\s*1/');
});

test('téléphone rempli pendant la lecture : écarté, jamais écrasé', function () {
    $id = tsvFiche($this->espace, 'zz-course.example', 'ZZ COURSE');
    Http::fake(function (Request $q) use ($id) {
        if (str_ends_with($q->url(), '/contact')) {
            DB::table('companies')->where('id', $id)->update(['phone' => '0199000009']);
        }

        return str_ends_with($q->url(), '/robots.txt') ? Http::response('', 404)
            : Http::response('<a href="/contact">Contact</a> 01 99 00 00 01', 200, ['Content-Type' => 'text/html']);
    });

    $r = tsvLancer();

    expect(tsvLigne($id)->phone)->toBe('0199000009')->and($r['sortie'])->toMatch('/écartées[^|]*\|\s*1/');
});

test('robots.txt et redirection hors domaine respectés, robot honnête', function () {
    $robots = tsvFiche($this->espace, 'zz-robots.example', 'ZZ ROBOTS');
    $redir = tsvFiche($this->espace, 'zz-redir.example', 'ZZ REDIR');
    $demandes = [];
    tsvReseau(['zz-robots.example' => ['', '01 99 00 00 01'], 'zz-redir.example' => ['', '']], [
        'https://zz-robots.example/robots.txt' => [200, "User-agent: *\nDisallow: /contact", ['Content-Type' => 'text/plain']],
        'https://zz-redir.example/contact' => [301, '', ['Location' => 'https://zz-annuaire.example/fiche']],
        'https://zz-annuaire.example/fiche' => [200, '01 99 00 00 01'],
    ], $demandes);

    tsvLancer();

    expect($demandes)->not->toContain('https://zz-robots.example/contact')
        ->and(tsvLigne($robots)->phone)->toBeNull()
        ->and(tsvLigne($redir)->phone)->toBeNull();
    Http::assertNotSent(fn (Request $q): bool => ! str_contains($q->header('User-Agent')[0] ?? '', 'AxionCRM'));
});

test('curseur : reprise après --limite ; disque plein : code 4 ; hors fenêtre : refus ; options invalides', function () {
    $a = tsvFiche($this->espace, 'zz-a.example', 'ZZ A');
    $b = tsvFiche($this->espace, 'zz-b.example', 'ZZ B');
    tsvReseau(['zz-a.example' => ['', '01 99 00 00 01'], 'zz-b.example' => ['', '01 99 00 00 02']]);

    app()->instance(GardeDisque::class, new GardeDisque('/', static fn (): float => 14.0, static fn (): float => 100.0));
    expect(tsvLancer()['code'])->toBe(GardeDisque::CODE_SORTIE)->and(tsvLigne($a)->phone)->toBeNull();
    app()->instance(GardeDisque::class, new GardeDisque('/', static fn (): float => 50.0, static fn (): float => 100.0));

    tsvLancer(['--limite' => '1']);
    expect(tsvLigne($a)->phone)->toBe('0199000001')
        ->and(tsvLigne($b)->phone)->toBeNull()
        ->and(CurseurTraitement::lire($this->espace, TelephoneSiteVerifie::TRAITEMENT))->toBe($a);
    tsvLancer();
    expect(tsvLigne($b)->phone)->toBe('0199000002');

    expect(tsvLancer(['--paquet' => '0'])['code'])->toBe(1);
    Carbon::setTestNow(Carbon::parse('2026-10-06 21:00:00', 'Europe/Paris'));
    expect(tsvLancer()['code'])->toBe(1);
});

test('jamais inscrite au calendrier', function () {
    expect((string) file_get_contents(base_path('routes/console.php')))->not->toContain('telephone-site-verifie');
});

test('organisation opposée par son seul SIREN : ni écrit ni proposé ; une autre organisation et un autre espace ne sont pas bloqués', function () {
    $vide = tsvFiche($this->espace, 'zz-org1.example', 'ZZ ORG1', ['siren' => '732829320']);
    $autre = tsvFiche($this->espace, 'zz-org3.example', 'ZZ ORG3', ['siren' => '552100554']);
    $pleine = tsvFiche($this->espace, 'zz-org2.example', 'ZZ ORG2', ['siren' => '130005481', 'phone' => '0199000009']);
    $registre = app(RegistreOppositionManuel::class);
    $registre->inscrire($this->espace, 'organisation', '732829320', 'zz', 'zz');
    $registre->inscrire($this->espace, 'organisation', '130005481', 'zz', 'zz');
    $registre->inscrire(F::espace('zz-org-b'), 'organisation', '552100554', 'zz', 'zz');
    tsvReseau(array_fill_keys(['zz-org1.example', 'zz-org2.example', 'zz-org3.example'], ['', '01 99 00 00 01']));

    $r = tsvLancer();

    expect(tsvLigne($vide)->phone)->toBeNull()
        ->and(tsvLigne($pleine)->phone)->toBe('0199000009')
        ->and(tsvLigne($autre)->phone)->toBe('0199000001')
        ->and(DB::table('propositions_champs')->count())->toBe(0)
        ->and($r['sortie'])->toMatch('/rejetés : opposition\s*\|\s*2/');
});

test('organisation opposée ENTRE la lecture et l écriture : le champ vide le reste', function () {
    $id = tsvFiche($this->espace, 'zz-org1.example', 'ZZ ORG1', ['siren' => '732829320']);
    tsvReseau(['zz-org1.example' => ['', '01 99 00 00 01']]);
    // La transaction du paquet s'ouvre après le choix du numéro.
    $fait = false;
    Event::listen(TransactionBeginning::class, function () use (&$fait) {
        if (! $fait) {
            $fait = true;
            app(RegistreOppositionManuel::class)->inscrire($this->espace, 'organisation', '732829320', 'zz', 'zz');
        }
    });

    $r = tsvLancer();

    expect($fait)->toBeTrue()
        ->and(tsvLigne($id)->phone)->toBeNull()
        ->and($r['sortie'])->toMatch('/rejetés : opposition\s*\|\s*1/');
});
