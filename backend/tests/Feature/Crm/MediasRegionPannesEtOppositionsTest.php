<?php

/**
 * MÉDIAS PAR RÉGION (V3-19) — les deux tableaux de la relecture de #1077.
 *
 *  1. ce que répond le site candidat × la suite : écrit, marqué « aucun »,
 *     repris au prochain passage, ou lot arrêté ;
 *  2. l'opposition × le moment où elle arrive : jamais écrit, jamais proposé.
 *
 * AUCUN réseau : `Http::fake`, et un résolveur simulé (`ExistenceDomaine`).
 * Fixtures FICTIVES : noms « Zorglub », numéros en 01 99 et 06 99.
 */

use App\Console\Commands\CrmMediasEnrichirRegion;
use App\Crm\Collecte\RegistreCollectes;
use App\Crm\FichesProtegees;
use App\Crm\Medias\ExistenceDomaine;
use App\Crm\Medias\MediasRegion;
use App\Crm\Medias\RechercheMediaRegion;
use App\Crm\Sites\CurseurTraitement;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Support\ListeSuppression;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\CasNombreux;
use Tests\Support\DnsFictif;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, CasNombreux::class);

const MRP_NOM = 'Zorglub Hebdo';
const MRP_ADRESSE = 'redaction@zorglub-hebdo.fr';
const MRP_NUMERO = '0199000001';

beforeEach(function () {
    config([
        'crm.ingest.business_workspace' => 'axion-ia', 'crm.enrichissement.medias_region_actif' => true,
        'crm.scrape_funnel.validate_mx' => false, 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('cle-fictive-', 4),
    ]);
    $this->espace = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Str::uuid());
    if (! DB::table('workspaces')->where('id', $this->espace)->exists()) {
        DB::table('workspaces')->insert([
            'id' => $this->espace, 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}',
            'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00', 'Europe/Paris'));
    Sleep::fake();
    Http::preventStrayRequests();
    DnsFictif::muet();

    // Un seul faux réseau, dont les réponses changent d'un passage à l'autre : hôte (ou « * ») → réponse.
    $this->reseau = [];
    $this->demandes = [];
    Http::fake(function (Request $q) {
        $hote = (string) parse_url($q->url(), PHP_URL_HOST);
        $chemin = (string) parse_url($q->url(), PHP_URL_PATH);
        $this->demandes[] = $hote . $chemin;
        $r = $this->reseau[$hote] ?? $this->reseau['*'] ?? '404';
        $r = $r instanceof Closure ? $r() : $r;
        if (is_array($r)) {
            $corps = [
                '/' => $r[0] . '<a href="/mentions-legales">Mentions légales</a> <a href="/contact">Contact</a>',
                '/mentions-legales' => $r[1] ?? '', '/contact' => $r[2] ?? '',
            ][$chemin] ?? '404';
            $r = in_array($corps, ['404', '503', 'delai'], true) ? $corps : ['page' => $corps];
        }
        $robots = $chemin === '/robots.txt';

        return match (true) {
            is_array($r) => Http::response('<!doctype html><html><head><meta charset="utf-8"></head><body>' . $r['page'] . '</body></html>', 200, ['Content-Type' => 'text/html; charset=utf-8']),
            in_array($r, ['delai', 'inexistant', 'resolveur'], true) => Http::failedConnection(),
            $r === 'certificat' => Http::failedConnection('cURL error 60: SSL certificate problem'),
            $r === 'robots-5xx' => Http::response('', $robots ? 503 : 404),
            $r === 'robots-gros' => Http::response($robots ? str_repeat('# ', 300_000) : '', $robots ? 200 : 404),
            $r === 'robots-interdit' => Http::response($robots ? "User-agent: *\nDisallow: /" : '', $robots ? 200 : 404),
            default => Http::response('', $robots ? 404 : (int) $r),
        };
    });
    // Le résolveur : [] = « ce nom n'existe pas », faux = pas de réponse, une ligne = il existe.
    app()->instance(ExistenceDomaine::class, new ExistenceDomaine(fn (string $hote): array|false => match ($this->reseau[$hote] ?? $this->reseau['*'] ?? '404') {
        'inexistant' => [], 'resolveur' => false, default => [['ip' => '192.0.2.10']],
    }));
});

afterEach(function () {
    Carbon::setTestNow();
    DnsFictif::reel();
});

/** @param array<string, mixed> $attrs */
function mrpMedia(string $espace, string $nom = MRP_NOM, array $attrs = []): int
{
    return (int) DB::table('media')->insertGetId($attrs + [
        'workspace_id' => $espace, 'name' => $nom, 'media_type' => 'presse_hebdo', 'media_family' => 'editorial',
        'region_code' => '84', 'source' => 'cppap', 'website_status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @return array{0: string, 1: string, 2: string} un vrai média : accueil, mentions, contact */
function mrpSite(string $nom = MRP_NOM, string $mentions = '<p>Éditeur : ZZ Editrice, tél. 01 99 00 00 01</p>', string $contact = '<p>redaction@zorglub-hebdo.fr</p>'): array
{
    return ["<h1>{$nom}</h1><p>Toute l'actualité de la semaine, par la rédaction.</p>", $mentions, $contact];
}

/** @return array{code: int, sortie: string} */
function mrpLancer(array $options = []): array
{
    $code = Artisan::call('crm:medias:enrichir-region', $options + ['--region' => '84']);

    return ['code' => $code, 'sortie' => Artisan::output()];
}

function mrpResultat(int $id): ?string
{
    return json_decode((string) DB::table('media')->where('id', $id)->value('socials'), true)[MediasRegion::CLE]['resultat'] ?? null;
}

function mrpCurseur(string $espace): int
{
    return CurseurTraitement::lire($espace, MediasRegion::cleCurseur('84', null)) ?? 0;
}

// ── Tableau 1 : ce que répond le site × la suite ────────────────────────────

test('tableau 1 : la réponse du site candidat décide de la suite', function (array $reseau, string $suite) {
    $siren = '940000001';
    $id = mrpMedia($this->espace, MRP_NOM, ['siren' => $siren]);
    $this->reseau = $reseau;

    $r = mrpLancer();

    expect($r['code'])->toBe(0)
        ->and(mrpResultat($id))->toBe(['ecrit' => 'site', 'marque' => 'aucun', 'repris' => null][$suite])
        ->and(DB::table('media')->where('id', $id)->value('website'))->toBe($suite === 'ecrit' ? 'https://zorglub-hebdo.fr/' : null)
        ->and($r['sortie'])->toMatch('/NON marqués[^|]*\|\s*' . ($suite === 'repris' ? 1 : 0) . '\s/');

    // Le passage suivant, réseau rétabli : seul un média non conclu est lu de nouveau, et trouvé.
    $this->reseau = ['zorglub-hebdo.fr' => mrpSite()];
    $this->demandes = [];
    mrpLancer();
    expect($this->demandes !== [])->toBe($suite === 'repris')
        ->and(mrpResultat($id))->toBe($suite === 'marque' ? 'aucun' : 'site');
})->with([
    'preuve trouvée (nom)' => [['zorglub-hebdo.fr' => mrpSite()], 'ecrit'],
    'preuve trouvée (SIREN)' => [['zorglub-hebdo.fr' => ['<h1>Bienvenue</h1>', '<p>SIREN 940 000 001</p>']], 'ecrit'],
    'page sans preuve' => [['*' => ['<h1>Autre chose</h1><p>Vente de skis.</p>']], 'marque'],
    'domaine inexistant' => [['*' => 'inexistant'], 'marque'],
    'page inexistante (404)' => [['*' => '404'], 'marque'],
    'robots.txt interdit la page' => [['*' => 'robots-interdit'], 'marque'],
    'autre SIREN' => [['*' => mrpSite(MRP_NOM, '<p>ZZ Homonyme, SIREN 940 000 777</p>')], 'marque'],
    'délai dépassé' => [['*' => 'delai'], 'repris'],
    'certificat invalide' => [['*' => 'certificat'], 'marque'],
    '5xx' => [['*' => '503'], 'repris'],
    'trop de demandes (429)' => [['*' => '429'], 'repris'],
    'robots.txt en 5xx' => [['*' => 'robots-5xx'], 'repris'],
    'robots.txt trop gros' => [['*' => 'robots-gros'], 'repris'],
    'résolveur en panne' => [['*' => 'resolveur'], 'repris'],
    'un candidat en panne, les autres inexistants' => [['*' => 'inexistant', 'zorglub-hebdo.fr' => 'delai'], 'repris'],
    'mentions légales en panne, SIREN à vérifier' => [['zorglub-hebdo.fr' => mrpSite(MRP_NOM, 'delai')], 'repris'],
    'un candidat en panne, un autre prouvé' => [['zorglubhebdo.fr' => 'delai', 'zorglub-hebdo.fr' => mrpSite()], 'ecrit'],
]);

test('tableau 1 : pannes en série, le lot s arrête, rien n est marqué, le curseur reste avant elles', function (string $panne, int $paquet) {
    $max = CrmMediasEnrichirRegion::PANNES_SUITE_MAX;
    $premier = mrpMedia($this->espace, 'Zorglub Alpin');
    $ids = array_map(fn (int $i): int => mrpMedia($this->espace, 'Zorglub Marin' . str_repeat('x', $i)), range(1, $max + 2));
    $this->reseau = ['zorglubalpin.fr' => mrpSite('Zorglub Alpin'), '*' => $panne];

    $r = mrpLancer(['--paquet' => (string) $paquet]);

    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('Arrêt :')->toMatch('/médias lus\s*\|\s*' . ($max + 1) . '\s/')
        ->and(mrpResultat($premier))->toBe('site')->and(array_filter(array_map(mrpResultat(...), $ids)))->toBe([])
        ->and(mrpCurseur($this->espace))->toBeGreaterThanOrEqual($premier)->toBeLessThan($ids[0]);
    $p = DB::table('collecte_passages')->where('workspace_id', $this->espace)->orderByDesc('debut_le')->first();
    expect([$p->systeme, $p->issue, $p->motif_arret])->toBe(['presse', 'echec', 'code de sortie 1']);

    $this->reseau = ['*' => '404'];
    expect(mrpLancer()['code'])->toBe(0)->and(array_unique(array_map(mrpResultat(...), $ids)))->toBe(['aucun']);
})->with(['delai', '503', 'resolveur', 'robots-5xx'])->with([20, 1]);

test('une seule réponse, même négative, prouve que le réseau marche : le lot continue', function () {
    $ids = array_map(fn (int $i): int => mrpMedia($this->espace, 'Zorglub Marin' . str_repeat('x', $i)), range(1, CrmMediasEnrichirRegion::PANNES_SUITE_MAX + 2));
    // `.fr` ne répond pas, `.com` n'existe pas.
    $this->reseau = ['*' => 'inexistant'];
    foreach (range(1, count($ids)) as $i) {
        $this->reseau['zorglubmarin' . str_repeat('x', $i) . '.fr'] = 'delai';
    }

    expect(mrpLancer()['code'])->toBe(0)->and(mrpCurseur($this->espace))->toBe(end($ids))->and(array_filter(array_map(mrpResultat(...), $ids)))->toBe([]);
});

test('à blanc, une panne n écrit rien ; les nouveaux passent avant les reprises, la plus ancienne d abord', function () {
    [$a, $b] = [mrpMedia($this->espace, 'Zorglub Alpin'), mrpMedia($this->espace, 'Zorglub Marin')];
    $this->reseau = ['*' => 'delai'];
    mrpLancer(['--dry-run' => true]);
    expect(DB::table('business_events')->count())->toBe(0);

    $this->reseau = ['*' => 'inexistant', 'zorglubalpin.fr' => 'delai', 'zorglubmarin.fr' => 'delai'];
    mrpLancer();
    $c = mrpMedia($this->espace, 'Zorglub Urbain');

    foreach ([[$c], [$c, $a], [$c, $a, $b]] as $attendus) {
        $this->reseau = ['*' => '404'];
        mrpLancer(['--limite' => '1']);
        expect(array_values(array_filter([$c, $a, $b], fn (int $id): bool => mrpResultat($id) !== null)))->toBe($attendus);
    }
});

test('page de contact en panne : le site est écrit, le manque est compté et noté', function () {
    $id = mrpMedia($this->espace);
    $this->reseau = ['zorglub-hebdo.fr' => mrpSite(MRP_NOM, '', '503')];

    expect(mrpLancer()['sortie'])->toMatch('/page de contact[^|]*\|\s*1\s/')->and(mrpResultat($id))->toBe('site')
        ->and(DB::table('media')->where('id', $id)->value('socials'))->toContain('"contacts": "panne"');
});

// ── Homonymes et mobiles ────────────────────────────────────────────────────

test('homonyme : un AUTRE SIREN seul sur les mentions rejette le site ; le sien, ou aucun, le garde', function (?string $siren, string $mentions, bool $garde) {
    $id = mrpMedia($this->espace, MRP_NOM, ['siren' => $siren]);
    $this->reseau = ['zorglub-hebdo.fr' => mrpSite(MRP_NOM, $mentions)];

    $r = mrpLancer();

    expect(DB::table('media')->where('id', $id)->value('website') !== null)->toBe($garde)
        ->and($r['sortie'])->toMatch('/SIREN d\'un autre[^|]*\|\s*' . ($garde ? 0 : 1) . '\s/');
})->with([
    'autre' => ['940000001', '<p>RCS Paris 940 000 777</p>', false],
    'les deux' => ['940000001', '<p>SIREN 940 000 001. Hébergeur : ZZ Cloud, SIREN 940 000 777</p>', true],
    'aucun, un téléphone' => ['940000001', '<p>Tél. 01 99 00 00 01</p>', true],
    'SIREN du média inconnu' => [null, '<p>RCS Paris 940 000 777</p>', true],
]);

test('SIREN annoncés par une page : SIREN, SIRET, RCS, TVA ; jamais un téléphone ni un nombre quelconque', function (string $html, array $attendus) {
    expect(RechercheMediaRegion::sirensDeclares($html))->toBe($attendus);
})->with([
    ['<td>SIREN</td><td>940&nbsp;000&nbsp;777</td>', ['940000777']],
    ['SIRET : 940 000 777 00012', ['940000777']],
    ['SIRET 94000077700012', ['940000777']],
    ['TVA intracommunautaire FR12940000777', ['940000777']],
    ['TVA : FR 12 940 000 777', ['940000777']],
    ['immatriculée au R.C.S. de Grenoble sous le numéro 940.000.777', ['940000777']],
    ['ZZ Editrice, 940 000 777 RCS Lyon', ['940000777']],
    ['SIREN 940 000 777 01 99 00 00 01', ['940000777']],
    ['Téléphone 01 99 00 00 01, dépôt légal 940000777', []],
    ['RCS en cours, tél. 0199000001 ou 01 99 00 00 01', []],
]);

test('un 06 ou 07 n est gardé que s il vient des mentions légales', function (string $mentions, string $contact, ?string $telephone, int $rejetes) {
    $id = mrpMedia($this->espace, MRP_NOM, ['company_id' => F::fiche($this->espace, 'ZZ Editrice', ['legal_form' => '5710'])]);
    $this->reseau = ['zorglub-hebdo.fr' => mrpSite(MRP_NOM, $mentions, $contact)];

    $r = mrpLancer();

    expect(DB::table('media')->where('id', $id)->value('phone'))->toBe($telephone)
        ->and($r['sortie'])->toMatch('/mobiles vus[^|]*\|\s*' . $rejetes . '\s/')->not->toContain('0699');
})->with([
    'mentions' => ['<p>Éditeur, tél. 06 99 00 00 01</p>', '', '0699000001', 0],
    'contact' => ['<p>Éditeur</p>', '<p>Tél. 06 99 00 00 01, 07 99 00 00 02</p>', null, 2],
    'les deux pages' => ['<p>Éditeur, tél. 06 99 00 00 01</p>', '<p>Tél. 06 99 00 00 01</p>', '0699000001', 0],
    'contact, avec un fixe' => ['<p>Éditeur</p>', '<p>Tél. 06 99 00 00 01 ou 01 99 00 00 02</p>', '0199000002', 1],
]);

// ── Tableau 2 : l'opposition × le moment ────────────────────────────────────

/** L'opposition `$quoi` arrive. `$fiche` est l'éditeur du média. */
function mrpOpposer(string $quoi, string $espace, int $media, int $fiche): void
{
    $registre = fn (string $siren) => DB::table('envoi_oppositions_registre')->insert([
        'workspace_id' => $espace, 'portee' => 'organisation', 'empreinte' => RegistreOppositionManuel::empreinte($siren), 'valeur' => $siren, 'motif' => 'test', 'auteur' => 'test',
    ]);
    match ($quoi) {
        'adresse' => DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(MRP_ADRESSE), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]),
        'numéro' => DB::table('opt_out')->insert(['phone' => '+33199000001', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]),
        'SIREN' => $registre((string) DB::table('companies')->where('id', $fiche)->whereNull('deleted_at')->value('siren')),
        'contact de la fiche' => F::contact($espace, $fiche, 'Zoé', 'Fictive', ['email' => MRP_ADRESSE, 'phone' => '+33 1 99 00 00 01', 'metadata' => json_encode(['opposition_presse_le' => '2026-01-01'])]),
        'journaliste' => DB::table('journalists')->insert(['workspace_id' => $espace, 'last_name' => 'Fictive', 'email' => MRP_ADRESSE, 'phone' => '01.99.00.00.01', 'opt_out' => true, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]),
        // Le média passe à une fiche dont l'organisation est opposée.
        'fiche changée' => (function () use ($espace, $media, $registre): void {
            $siren = F::siren();
            $registre($siren);
            DB::table('media')->where('id', $media)->update(['company_id' => F::fiche($espace, 'ZZ Opposee', ['legal_form' => '5710', 'siren' => $siren])]);
        })(),
        // L'éditeur devient une entreprise individuelle : son numéro est celui d'une personne.
        'personne physique' => DB::table('companies')->where('id', $fiche)->update(['legal_form' => '1000']),
    };
}

test('tableau 2 : une opposition, quel que soit le moment, n est jamais écrite ni proposée', function (string $quoi, array $interdits, string $moment, bool $protegee) {
    $fiche = F::fiche($this->espace, 'ZZ Editrice', ['legal_form' => '5710']);
    if ($protegee) {
        F::proteger($this->espace, $fiche, FichesProtegees::TAG_CONSOLE_CLIENT);
    }
    $id = mrpMedia($this->espace, MRP_NOM, ['company_id' => $fiche]);
    $suivant = mrpMedia($this->espace, 'Zorglub Marin');
    $fait = false;
    $opposer = function () use (&$fait, $quoi, $id, $fiche): void {
        if (! $fait) {
            $fait = true;
            mrpOpposer($quoi, $this->espace, $id, $fiche);
        }
    };
    $lu = false;
    $this->reseau = ['zorglub-hebdo.fr' => mrpSite(), 'zorglubmarin.fr' => function () use (&$lu, $moment, $opposer): array {
        $lu = true;
        if ($moment === 'pendant le paquet') {
            $opposer();
        }

        return mrpSite('Zorglub Marin');
    }];
    // Tout est lu : la première transaction qui s'ouvre est celle de l'écriture.
    Event::listen(TransactionBeginning::class, function () use (&$lu, $moment, $opposer): void {
        if ($lu && $moment === 'entre lecture et écriture') {
            $opposer();
        }
    });
    if ($moment === 'avant la lecture') {
        $opposer();
    }

    $r = mrpLancer();

    $m = DB::table('media')->where('id', $id)->first();
    $partout = [$m->email, $m->phone, ...DB::table('propositions_champs')->pluck('valeur_proposee')->all()];
    expect($fait)->toBeTrue()->and($r['code'])->toBe(0)
        ->and(array_values(array_intersect($interdits, $partout)))->toBe([])
        // Le reste du paquet est écrit : le contrôle n'arrête rien d'autre.
        ->and(DB::table('media')->where('id', $suivant)->value('website'))->toBe('https://zorglubmarin.fr/');
    // Ce qui n'est pas opposé reste écrit (ou proposé), et le refus est compté.
    if ($quoi === 'fiche changée') {
        return;
    }
    foreach (array_diff([MRP_ADRESSE, MRP_NUMERO], $interdits) as $permis) {
        expect($partout)->toContain($permis);
    }
    // (« Zorglub Marin », sans éditeur connu, compte aussi pour un téléphone non relevé.)
    // Organisation opposée (SIREN) : le site est refusé aussi, à écrire comme à proposer, et compté avec l'adresse et le numéro.
    $refus = count($interdits) + (int) ($quoi === 'SIREN');
    expect($r['sortie'])->toMatch($quoi === 'personne physique' ? '/personne physique\)\s*\|\s*2\s/' : '/numéros refusés[^|]*\|\s*' . $refus . '\s/');
    if ($quoi === 'SIREN') {
        expect(DB::table('propositions_champs')->count())->toBe(0)->and($m->website)->toBeNull();
    }
})->with([
    'adresse' => ['adresse', [MRP_ADRESSE]],
    'numéro' => ['numéro', [MRP_NUMERO]],
    'SIREN' => ['SIREN', [MRP_ADRESSE, MRP_NUMERO]],
    'contact de la fiche' => ['contact de la fiche', [MRP_ADRESSE, MRP_NUMERO]],
    'journaliste' => ['journaliste', [MRP_ADRESSE, MRP_NUMERO]],
    'fiche changée' => ['fiche changée', [MRP_ADRESSE, MRP_NUMERO]],
    'personne physique' => ['personne physique', [MRP_NUMERO]],
])->with(['avant la lecture', 'pendant le paquet', 'entre lecture et écriture'])->with(['à écrire' => false, 'à proposer' => true]);

test('organisation opposée à l instant de proposer : compté en opposition, jamais en « déjà proposés »', function () {
    $fiche = F::fiche($this->espace, 'ZZ Editrice', ['legal_form' => '5710']);
    F::proteger($this->espace, $fiche, FichesProtegees::TAG_CONSOLE_CLIENT);
    $id = mrpMedia($this->espace, MRP_NOM, ['company_id' => $fiche]);
    $this->reseau = ['zorglub-hebdo.fr' => mrpSite()];
    $base = DB::transactionLevel();
    $fait = false;
    // Le paquet, puis la proposition : l'opposition arrive après la relecture du paquet.
    Event::listen(TransactionBeginning::class, function () use (&$fait, $base, $id, $fiche): void {
        if (! $fait && DB::transactionLevel() > $base + 1) {
            $fait = true;
            mrpOpposer('SIREN', $this->espace, $id, $fiche);
        }
    });

    $r = mrpLancer();

    expect($fait)->toBeTrue()->and($r['code'])->toBe(0)->and(DB::table('propositions_champs')->count())->toBe(0)
        ->and($r['sortie'])->toMatch('/numéros refusés[^|]*\|\s*3\s/')->toMatch('/déjà proposés[^|]*\|\s*0\s/')->toMatch('/propositions ouvertes[^|]*\|\s*0\s/');
});

test('fiche changée pendant la lecture : rien n est écrit, le média est repris au passage suivant', function () {
    $id = mrpMedia($this->espace);
    $fiche = F::fiche($this->espace, 'ZZ Editrice', ['legal_form' => '5710']);
    $this->reseau = ['zorglub-hebdo.fr' => function () use ($id, $fiche): array {
        DB::table('media')->where('id', $id)->update(['company_id' => $fiche]);

        return mrpSite();
    }];

    mrpLancer();
    expect(DB::table('media')->where('id', $id)->value('website'))->toBeNull()->and(mrpResultat($id))->toBeNull();

    mrpLancer();
    expect(DB::table('media')->where('id', $id)->value('phone'))->toBe(MRP_NUMERO);
});

// ── Annulation et allumage ──────────────────────────────────────────────────

test('--annuler : dit qu il faut --depuis-debut, compte la corbeille ; un média annulé n est pas repris de lui-même', function () {
    [$id, $jete] = [mrpMedia($this->espace), mrpMedia($this->espace, 'Zorglub Marin')];
    // En panne d'abord : sa trace « à reprendre » ne doit pas survivre à l'annulation.
    $this->reseau = ['*' => 'inexistant', 'zorglub-hebdo.fr' => 'delai'];
    mrpLancer(['--limite' => '1']);
    $this->reseau = ['zorglub-hebdo.fr' => mrpSite(), 'zorglubmarin.fr' => mrpSite('Zorglub Marin')];
    mrpLancer();
    expect(mrpResultat($id))->toBe('site')->and(mrpResultat($jete))->toBe('site');
    $lot = (string) DB::table('business_events')->where('action', MediasRegion::EVENEMENT)->value('context->lot');
    DB::table('media')->where('id', $jete)->update(['deleted_at' => now()]);

    $r = mrpLancer(['--region' => null, '--annuler' => $lot]);
    expect($r['sortie'])->toContain('--depuis-debut')->toContain('Lot annulé : 1 médias')->toContain('1 médias à la corbeille')
        ->and(DB::table('media')->where('id', $jete)->value('website'))->not->toBeNull();

    $this->demandes = [];
    mrpLancer();
    expect($this->demandes)->toBe([]);
    mrpLancer(['--depuis-debut' => true]);
    expect(mrpResultat($id))->toBe('site');
});

test('la commande est dans le système « presse », et l interrupteur renvoie à la vérification avant allumage', function () {
    expect(RegistreCollectes::systemeDeLaCommande('crm:medias:enrichir-region'))->toBe('presse');
    foreach ([config_path('crm.php'), base_path('../.env.example')] as $fichier) {
        expect((string) file_get_contents($fichier))->toMatch('/medias:enrichir-region[^=]{0,300}crm:collecte:verifier-avant-allumage/u');
    }
});

test('domaine inexistant seulement si le résolveur l affirme pour IPv4 et IPv6', function (mixed $a, mixed $aaaa, bool $inexistant) {
    expect((new ExistenceDomaine(static fn (string $h, int $type): mixed => $type === DNS_A ? $a : $aaaa))->inexistant('zorglub.test'))->toBe($inexistant);
})->with([[[], [], true], [false, false, false], [[], false, false], [false, [], false], [[], [['ipv6' => '2001:db8::1']], false]]);

test('opposition levée : le média est repris au passage ordinaire, une seule fois ; tant qu elle tient, il n est ni relu ni retracé', function () {
    // Une demande d'opposition en attente ferme le média par l'adresse de sa fiche ; refusée, elle ne compte plus.
    $adresses = ['hebdo@zz-a.example', 'marin@zz-a.example'];
    foreach ($adresses as $adresse) {
        DB::table('rgpd_requests')->insert(['workspace_id' => $this->espace, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => $adresse, 'created_at' => now(), 'updated_at' => now()]);
    }
    $demande = fn (string $adresse, string $statut) => DB::table('rgpd_requests')->where('subject_email', $adresse)->update(['status' => $statut]);
    $traces = fn (int $id): int => DB::table('business_events')->where('resource_type', 'media')->where('resource_id', (string) $id)->count();
    $editeur = fn (string $adresse): int => F::fiche($this->espace, 'ZZ Editrice', ['legal_form' => '5710', 'email_generic' => $adresse]);
    $id = mrpMedia($this->espace, MRP_NOM, ['company_id' => $editeur($adresses[0])]);
    $autre = mrpMedia($this->espace, 'Zorglub Marin', ['company_id' => $editeur($adresses[1])]);
    $this->reseau = ['zorglub-hebdo.fr' => mrpSite(), 'zorglubmarin.fr' => mrpSite('Zorglub Marin')];
    mrpLancer();
    expect(mrpResultat($id))->toBeNull()->and($traces($id))->toBe(1)->and(mrpCurseur($this->espace))->toBeGreaterThanOrEqual($autre);

    // L'opposition tient : aucun réseau, aucune trace de plus.
    $this->demandes = [];
    mrpLancer();
    expect($this->demandes)->toBe([])->and($traces($id))->toBe(1);

    // Levée pour le premier seulement : le média opposé ne prend pas sa place dans la limite.
    $demande($adresses[0], 'rejected');
    mrpLancer(['--limite' => '1']);
    expect(mrpResultat($id))->toBe('site')->and(DB::table('media')->where('id', $id)->value('phone'))->toBe(MRP_NUMERO)
        ->and(DB::table('media')->where('id', $autre)->value('website'))->toBeNull()->and($traces($autre))->toBe(1);

    // Pas de boucle : une fois repris, il ne l'est plus.
    $this->demandes = [];
    mrpLancer();
    expect($this->demandes)->toBe([]);

    // Levée, puis en panne, puis de nouveau opposée : chaque passage conclut selon l'état du moment.
    $demande($adresses[1], 'rejected');
    $this->reseau = ['*' => 'delai'];
    mrpLancer();
    $demande($adresses[1], 'pending');
    $this->reseau = ['zorglubmarin.fr' => mrpSite('Zorglub Marin')];
    mrpLancer();
    expect(DB::table('media')->where('id', $autre)->value('website'))->toBeNull();
    $demande($adresses[1], 'rejected');
    mrpLancer();
    expect(DB::table('media')->where('id', $autre)->value('website'))->toBe('https://zorglubmarin.fr/');
});
