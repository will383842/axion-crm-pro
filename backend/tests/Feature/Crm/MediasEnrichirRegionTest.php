<?php

/**
 * MÉDIAS PAR RÉGION (V3-19), partie gratuite — `crm:medias:enrichir-region`.
 *
 * Gardes tenues ici :
 *  1. région obligatoire, interrupteur éteint par défaut, rien au planificateur ;
 *  2. site écrit seulement s'il est vide ET prouvé (nom et preuve de média, ou SIREN) ;
 *  3. e-mail de rédaction et téléphone : jamais opposés, jamais ceux d'une personne ;
 *  4. fiche protégée ou valeur saisie à la main : proposition, rien d'écrasé ;
 *  5. à blanc : aucune écriture, dans aucune table ;
 *  6. curseur, limite, fenêtre, verrou, disque ; annulation d'un lot.
 *
 * AUCUN réseau : `Http::fake`. Fixtures FICTIVES : noms « Zorglub », domaines
 * `.test` et `.fr` inventés jamais appelés, numéros en 01 99 (non attribués).
 */

use App\Crm\Collecte\RegistreCollectes;
use App\Crm\FichesProtegees;
use App\Crm\Medias\MediasRegion;
use App\Crm\Presse\SiteMedia;
use App\Crm\Propositions\Propositions;
use App\Crm\Sites\CurseurTraitement;
use App\Crm\Sites\GardeDisque;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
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
    // Mardi 6 octobre 2026, 10:00 à Paris : dans la fenêtre.
    Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00', 'Europe/Paris'));
    Sleep::fake();
    Http::preventStrayRequests();
});

afterEach(function () {
    Carbon::setTestNow();
});

/** @param array<string, mixed> $attrs */
function merMedia(string $espace, string $nom, array $attrs = []): int
{
    return (int) DB::table('media')->insertGetId($attrs + [
        'workspace_id' => $espace, 'name' => $nom, 'media_type' => 'presse_hebdo', 'media_family' => 'editorial',
        'region_code' => '84', 'source' => 'cppap', 'website_status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** Une société (forme 5710) éditrice du média. @param array<string, mixed> $attrs */
function merFiche(string $espace, array $attrs = []): int
{
    return F::fiche($espace, 'ZZ Editrice', $attrs + ['legal_form' => '5710']);
}

/**
 * Faux réseau : hôte → [accueil, mentions, contact] ; tout le reste en 404.
 *
 * @param  array<string, array{0: string, 1?: string, 2?: string}>  $sites
 * @param  list<string>  $demandes
 */
function merReseau(array $sites, array &$demandes = []): void
{
    Http::fake(function (Request $q) use ($sites, &$demandes) {
        $demandes[] = $q->url();
        $site = $sites[(string) parse_url($q->url(), PHP_URL_HOST)] ?? null;
        $corps = $site === null ? null : match (parse_url($q->url(), PHP_URL_PATH)) {
            '/' => $site[0] . '<a href="/mentions-legales">Mentions légales</a> <a href="/contact">Contact</a>',
            '/mentions-legales' => $site[1] ?? '',
            '/contact' => $site[2] ?? '',
            default => null,
        };

        return $corps === null ? Http::response('', 404)
            : Http::response("<!doctype html><html><head><meta charset=\"utf-8\"></head><body>{$corps}</body></html>", 200, ['Content-Type' => 'text/html; charset=utf-8']);
    });
}

/** L'accueil d'un vrai média au nom donné. */
function merAccueil(string $nom): string
{
    return "<h1>{$nom}</h1><p>Toute l'actualité de la semaine, par la rédaction.</p>";
}

/** @return array{code: int, sortie: string} */
function merLancer(array $options = []): array
{
    $code = Artisan::call('crm:medias:enrichir-region', $options + ['--region' => '84']);

    return ['code' => $code, 'sortie' => Artisan::output()];
}

function merLigne(int $id): object
{
    return DB::table('media')->where('id', $id)->first();
}

/** @return array<string, mixed>|null */
function merMarqueur(int $id): ?array
{
    return json_decode((string) merLigne($id)->socials, true)[MediasRegion::CLE] ?? null;
}

/** Une photo de TOUTES les tables que la commande sait écrire. */
function merPhoto(): string
{
    $photo = [];
    foreach (['media', 'companies', 'journalists', 'contacts', 'propositions_champs', 'business_events', 'curseurs_traitements', 'collecte_passages'] as $table) {
        $photo[$table] = DB::table($table)->get()->all();
    }

    return (string) json_encode($photo);
}

/** @return array<string, array{0: string, 1: string, 2: string}> */
function merZorglub(string $mentions = '<p>Éditeur : ZZ Editrice, tél. 01 99 00 00 01</p>', string $contact = '<p>redaction@zorglub-hebdo.fr contact@zorglub-hebdo.fr</p>'): array
{
    return ['zorglub-hebdo.fr' => [merAccueil('Zorglub Hebdo'), $mentions, $contact]];
}

/** Le nom qui donne le candidat `zorglub-hebdo.fr`. */
const MER_NOM = 'Zorglub Hebdo';

// ── Refus ───────────────────────────────────────────────────────────────────

test('région absente ou inconnue : refus, aucune requête, aucune écriture', function (?string $region) {
    merMedia($this->espace, MER_NOM);
    $avant = merPhoto();
    Http::fake();

    expect(merLancer(['--region' => $region])['code'])->toBe(1)->and(merPhoto())->toBe($avant);
    Http::assertNothingSent();
})->with([null, '', '99', 'Zorglubie']);

test('éteinte par défaut : refus d écrire sans aucune requête ; seul --dry-run lit', function () {
    config(['crm.enrichissement' => (require config_path('crm.php'))['enrichissement']]);
    expect(config('crm.enrichissement.medias_region_actif'))->toBeFalse();
    merMedia($this->espace, MER_NOM);
    $avant = merPhoto();
    $demandes = [];
    merReseau(merZorglub(), $demandes);

    $r = merLancer();
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('CRM_MEDIAS_ENRICHIR_ACTIF')->and($demandes)->toBe([]);

    expect(merLancer(['--dry-run' => true])['code'])->toBe(0)->and($demandes)->not->toBe([])->and(merPhoto())->toBe($avant);
});

test('hors fenêtre, verrou des sites pris, disque plein ou clé d empreinte absente : arrêt sans rien écrire', function () {
    merMedia($this->espace, MER_NOM);
    $avant = merPhoto();
    Http::fake();

    Carbon::setTestNow(Carbon::parse('2026-10-06 19:30:00', 'Europe/Paris'));
    expect(merLancer()['code'])->toBe(1);
    Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00', 'Europe/Paris'));

    // Le verrou est celui de `crm:entreprises:verifier-sites`, tenu par une AUTRE session.
    $cle = 'crm:entreprises:verifier-sites:' . $this->espace;
    DB::connection('pgsql_owner')->select('SELECT pg_advisory_lock(hashtext(?))', [$cle]);
    expect(merLancer()['code'])->toBe(1);
    DB::connection('pgsql_owner')->select('SELECT pg_advisory_unlock(hashtext(?))', [$cle]);

    app()->instance(GardeDisque::class, new GardeDisque('/', static fn (): float => 10.0, static fn (): float => 100.0));
    expect(merLancer()['code'])->toBe(GardeDisque::CODE_SORTIE);
    app()->forgetInstance(GardeDisque::class);

    config(['crm.provenance_tiers.cle_empreinte_telephone' => null]);
    expect(merLancer()['code'])->toBe(1)->and(merPhoto())->toBe($avant);
    Http::assertNothingSent();
});

test('jamais inscrite au calendrier ; au registre, système « presse » (elle lit des sites)', function () {
    expect((string) file_get_contents(base_path('routes/console.php')))->not->toContain('medias:enrichir-region')
        ->and(RegistreCollectes::systemeDeLaCommande('crm:medias:enrichir-region'))->toBe('presse')
        ->and(RegistreCollectes::HORS_COLLECTE)->not->toHaveKey('crm:medias:enrichir-region');
});

test('passage réel : une ligne au journal des collectes, système « presse », avec ses nombres et son issue', function () {
    merMedia($this->espace, MER_NOM);
    merReseau(merZorglub());
    expect(merLancer()['code'])->toBe(0);
    $p = DB::table('collecte_passages')->where('workspace_id', $this->espace)->sole();
    expect([$p->systeme, $p->mode, $p->declencheur, $p->issue, $p->motif_arret])->toBe(['presse', 'reel', 'commande', 'reussi', null])
        ->and($p->fin_le)->not->toBeNull()
        ->and(json_decode($p->compteurs, true))->toMatchArray(['lus' => 1, 'website_ecrits' => 1, 'code_sortie' => 0]);
});

// ── Site, e-mail, téléphone ─────────────────────────────────────────────────

test('site prouvé par le nom : site, e-mail de rédaction et téléphone écrits ; media:enrich ne repassera pas', function () {
    $fiche = merFiche($this->espace);
    $id = merMedia($this->espace, MER_NOM, ['company_id' => $fiche]);
    $ficheAvant = (array) DB::table('companies')->where('id', $fiche)->first();
    merReseau(merZorglub());

    $r = merLancer();

    $m = merLigne($id);
    expect($r['code'])->toBe(0)
        ->and($m->website)->toBe('https://zorglub-hebdo.fr/')->and($m->website_status)->toBe('found')
        ->and($m->website_method)->toBe(SiteMedia::METHODE)
        ->and($m->email)->toBe('redaction@zorglub-hebdo.fr')->and($m->phone)->toBe('0199000001')
        ->and(merMarqueur($id))->toMatchArray(['resultat' => 'site', 'region' => '84', 'preuve' => 'nom'])
        ->and(json_decode((string) $m->socials, true)['contacts_scraped_at'])->not->toBeNull()
        ->and((array) DB::table('companies')->where('id', $fiche)->first())->toBe($ficheAvant);
    // Rapport : des nombres, ni domaine ni adresse ni numéro.
    foreach (['zorglub', '@', '0199'] as $interdit) {
        expect(mb_strtolower($r['sortie']))->not->toContain($interdit);
    }
    // Journal : ni adresse ni numéro en clair.
    $trace = (string) DB::table('business_events')->where('action', MediasRegion::EVENEMENT)->value('context');
    expect($trace)->toContain('https:')->not->toContain('redaction@')->not->toContain('0199000001');
});

test('page au nom du média sans preuve de média : rien, sauf si le SIREN de l éditeur y figure', function () {
    $siren = F::siren();
    $sans = merMedia($this->espace, 'Zorglub Alpin');
    $avec = merMedia($this->espace, 'Zorglub Marin', ['siren' => $siren]);
    merReseau([
        'zorglubalpin.fr' => ['<h1>Zorglub Alpin</h1><p>Vente de skis.</p>'],
        'zorglubmarin.fr' => ['<h1>Bienvenue</h1><p>Site en travaux.</p>', "<p>SIREN {$siren}</p>"],
    ]);

    merLancer();

    expect(merLigne($sans)->website)->toBeNull()->and(merMarqueur($sans)['resultat'])->toBe('aucun')
        ->and(merLigne($avec)->website)->toBe('https://zorglubmarin.fr/')
        ->and(merLigne($avec)->website_method)->toBe(MediasRegion::METHODE_SIREN)
        ->and(merMarqueur($avec)['preuve'])->toStartWith('siren-');
});

test('domaine déjà site d un autre média, ou au nom d un autre : jamais pris', function () {
    merMedia($this->espace, 'Autre Titre', ['website' => 'https://www.zorglub-hebdo.fr/accueil', 'region_code' => '11']);
    $id = merMedia($this->espace, MER_NOM);
    merReseau(merZorglub() + ['zorglubhebdo.fr' => [merAccueil('Gazette Fictive')]]);

    merLancer();

    expect(merLigne($id)->website)->toBeNull()->and(merMarqueur($id)['resultat'])->toBe('aucun');
});

test('le site déjà vérifié sur la fiche du média est essayé d abord, et jugé à nouveau', function () {
    $fiche = merFiche($this->espace, ['metadata' => json_encode([SiteMedia::CLE => ['statut' => SiteMedia::VERIFIE, 'url' => 'https://zorglub.test/hebdo', 'v' => 1]])]);
    $id = merMedia($this->espace, MER_NOM, ['company_id' => $fiche]);
    Http::fake(['https://zorglub.test/hebdo' => Http::response('<title>Zorglub Hebdo</title><p>La rédaction</p>', 200, ['Content-Type' => 'text/html']), '*' => Http::response('', 404)]);

    merLancer();

    expect(merLigne($id)->website)->toBe('https://zorglub.test/hebdo');
});

test('périmètre : autre région, émission, production, portail déduit du NAF, site ou e-mail présent, corbeille, fiche fermée', function () {
    $ferme = merFiche($this->espace, ['insee_ferme_le' => '2026-01-01']);
    $nonDiffusible = merFiche($this->espace, ['insee_non_diffusible_le' => '2026-01-01']);
    foreach ([
        ['region_code' => '11'], ['media_type' => 'tv_emission'], ['media_type' => 'production_audiovisuelle', 'media_family' => 'audiovisual_production'],
        ['media_type' => 'portail_web', 'source' => 'naf-extract'], ['website' => 'https://deja.test'], ['email' => 'redaction@deja.test'],
        ['deleted_at' => now()], ['company_id' => $ferme], ['company_id' => $nonDiffusible], ['region_code' => null, 'department_code' => '75'],
    ] as $i => $attrs) {
        merMedia($this->espace, "Zorglub Exclu {$i}", $attrs);
    }
    merMedia(F::espace(), 'Zorglub Ailleurs');
    $avant = DB::table('media')->orderBy('id')->get()->all();
    Http::fake();

    expect(merLancer()['code'])->toBe(0)->and(DB::table('media')->orderBy('id')->get()->all())->toEqual($avant);
    Http::assertNothingSent();
});

test('région déduite du département ; --region accepte un sigle ; --types restreint ; type inconnu refusé', function () {
    $dep = merMedia($this->espace, MER_NOM, ['region_code' => null, 'department_code' => '38']);
    $radio = merMedia($this->espace, 'Radio Zorglub', ['media_type' => 'radio']);
    merReseau(merZorglub());

    expect(merLancer(['--region' => 'AURA', '--types' => 'presse_hebdo'])['code'])->toBe(0)
        ->and(merLigne($dep)->website)->not->toBeNull()->and(merMarqueur($radio))->toBeNull()
        ->and(merLancer(['--types' => 'tv_emission'])['code'])->toBe(1);
});

// ── Personnes et oppositions ────────────────────────────────────────────────

test('adresse nominative : jamais écrite, seulement comptée ; aucun journaliste créé', function () {
    $id = merMedia($this->espace, MER_NOM);
    merReseau(merZorglub('', '<p>Zoé Fictive, journaliste : zoe.fictive@zorglub-hebdo.fr</p>'));

    $r = merLancer();

    expect(merLigne($id)->website)->not->toBeNull()->and(merLigne($id)->email)->toBeNull()
        ->and(DB::table('journalists')->count())->toBe(0)
        ->and((string) DB::table('business_events')->pluck('context'))->not->toContain('fictive')
        ->and($r['sortie'])->toMatch('/nominatives[^|]*\|\s*1\s/');
});

test('adresse opposée (STOP, liste de suppression, journaliste opposé ou effacé) : jamais écrite', function (string $cas) {
    $id = merMedia($this->espace, MER_NOM);
    $adresse = 'redaction@zorglub-hebdo.fr';
    if ($cas === 'stop') {
        DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($adresse), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    } elseif ($cas === 'suppression') {
        ListeSuppression::inscrire($adresse, 'hard_bounce', 'test');
    } else {
        $j = DB::table('journalists')->insertGetId(['workspace_id' => $this->espace, 'last_name' => 'Fictive', 'email' => $adresse, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
        // Marques posées directement : la ligne seule doit suffire, sans `opt_out`.
        DB::table('journalists')->where('id', $j)->update($cas === 'journaliste' ? ['opt_out' => true] : ['deleted_at' => now()]);
    }
    merReseau(merZorglub('', "<p>{$adresse}</p>"));

    merLancer();

    expect(merLigne($id)->website)->not->toBeNull()->and(merLigne($id)->email)->toBeNull();
})->with(['stop', 'suppression', 'journaliste', 'efface']);

test('numéro opposé, d un contact qui refuse, ou d un journaliste connu : jamais écrit', function (string $cas) {
    $fiche = merFiche($this->espace);
    $id = merMedia($this->espace, MER_NOM, ['company_id' => $fiche]);
    match ($cas) {
        'opt_out' => DB::table('opt_out')->insert(['phone' => '+33199000001', 'scope' => 'business', 'source' => 'test', 'created_at' => now()]),
        'contact' => F::contact($this->espace, $fiche, 'Zoé', 'Fictive', ['phone' => '+33 1 99 00 00 01', 'metadata' => json_encode(['opposition_presse_le' => '2026-01-01'])]),
        default => DB::table('journalists')->insert(['workspace_id' => $this->espace, 'last_name' => 'Fictive', 'phone' => '01.99.00.00.01', 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]),
    };
    merReseau(merZorglub());

    merLancer();

    expect(merLigne($id)->email)->toBe('redaction@zorglub-hebdo.fr')->and(merLigne($id)->phone)->toBeNull();
})->with(['opt_out', 'contact', 'journaliste']);

test('éditeur opposé (organisation, adresse, plainte) : ni site, ni e-mail, ni téléphone ; un rebond dur ne ferme que l adresse', function (string $cas, bool $libre) {
    $adresse = 'stop@zz-editrice.test';
    $fiche = merFiche($this->espace, ['email_generic' => $adresse]);
    $id = merMedia($this->espace, MER_NOM, ['company_id' => $fiche]);
    match ($cas) {
        'organisation' => F::opposerOrganisation($this->espace, (string) DB::table('companies')->where('id', $fiche)->value('siren')),
        'autre espace' => F::opposerOrganisation(F::espace('zz-autre'), (string) DB::table('companies')->where('id', $fiche)->value('siren')),
        'désinscription' => DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($adresse), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]),
        default => ListeSuppression::inscrire($adresse, $cas, 'test'),
    };
    $avant = merLigne($id);
    merReseau(merZorglub());

    $r = merLancer();

    if ($libre) {
        expect(merLigne($id)->website)->not->toBeNull()->and(merLigne($id)->email)->toBe('redaction@zorglub-hebdo.fr')->and(merLigne($id)->phone)->toBe('0199000001');

        return;
    }
    // La ligne n'est pas touchée, le refus est compté (site, adresse, numéro) et tracé sans aucune valeur : le média n'est pas repris.
    $traces = DB::table('business_events')->where('resource_type', 'media')->where('resource_id', (string) $id)->pluck('context', 'action')->all();
    expect(merLigne($id))->toEqual($avant)->and($r['code'])->toBe(0)->and($r['sortie'])->toMatch('/numéros refusés[^|]*\|\s*[3-9]\s/')
        ->and(array_keys($traces))->toBe([MediasRegion::EVENEMENT_SANS_SITE])->and(implode('', $traces))->not->toContain('zorglub')
        ->and(DB::table('propositions_champs')->count())->toBe(0);
})->with([
    'organisation' => ['organisation', false], 'désinscription' => ['désinscription', false], 'plainte' => [ListeSuppression::PLAINTE, false],
    'rebond dur' => [ListeSuppression::REBOND_DUR, true], 'témoin : opposée ailleurs' => ['autre espace', true],
]);

test('éditeur personne physique ou de forme inconnue : jamais de téléphone', function (?string $forme) {
    $id = merMedia($this->espace, MER_NOM, ['company_id' => $forme === 'sans fiche' ? null : merFiche($this->espace, ['legal_form' => $forme])]);
    merReseau(merZorglub());

    merLancer();

    expect(merLigne($id)->email)->toBe('redaction@zorglub-hebdo.fr')->and(merLigne($id)->phone)->toBeNull();
})->with(['1000', null, 'sans fiche']);

// ── Jamais d'écrasement ─────────────────────────────────────────────────────

test('fiche protégée (hors presse) : rien n est écrit sur le média, trois propositions', function () {
    $fiche = merFiche($this->espace);
    F::proteger($this->espace, $fiche, FichesProtegees::TAG_CONSOLE_CLIENT);
    $id = merMedia($this->espace, MER_NOM, ['company_id' => $fiche]);
    merReseau(merZorglub());

    merLancer();

    $m = merLigne($id);
    expect([$m->website, $m->email, $m->phone])->toBe([null, null, null])->and(merMarqueur($id)['resultat'])->toBe('propose')
        ->and(DB::table('propositions_champs')->where('entite_id', $fiche)->where('origine', Propositions::ORIGINE_SITE_VERIFIE)->orderBy('champ')->pluck('valeur_proposee', 'champ')->all())
        ->toBe(['email_generic' => 'redaction@zorglub-hebdo.fr', 'phone' => '0199000001', 'website' => 'https://zorglub-hebdo.fr/']);
});

test('l étiquette de la presse harmonisée n empêche pas d écrire sur la ligne média', function () {
    $fiche = merFiche($this->espace);
    F::proteger($this->espace, $fiche, FichesProtegees::TAG_PRESSE);
    $id = merMedia($this->espace, MER_NOM, ['company_id' => $fiche]);
    merReseau(merZorglub());

    merLancer();

    expect(merLigne($id)->website)->not->toBeNull()->and(DB::table('propositions_champs')->count())->toBe(0);
});

test('téléphone saisi à la main sur la fiche, ou déjà présent sur le média : intact, proposition', function () {
    $fiche = merFiche($this->espace, ['phone' => '0199000077', 'field_origins' => json_encode(['phone' => 'manual'])]);
    $id = merMedia($this->espace, MER_NOM, ['company_id' => $fiche]);
    $autreFiche = merFiche($this->espace);
    $autre = merMedia($this->espace, 'Zorglub Marin', ['company_id' => $autreFiche, 'phone' => '01 99 00 00 88']);
    merReseau(merZorglub() + ['zorglubmarin.fr' => [merAccueil('Zorglub Marin'), '<p>Tél. 01 99 00 00 02</p>']]);

    merLancer();

    expect(merLigne($id)->phone)->toBeNull()->and(merLigne($id)->website)->not->toBeNull()
        ->and(DB::table('companies')->where('id', $fiche)->value('phone'))->toBe('0199000077')
        ->and(merLigne($autre)->phone)->toBe('01 99 00 00 88')
        ->and(DB::table('propositions_champs')->where('champ', 'phone')->orderBy('entite_id')->pluck('valeur_proposee', 'entite_id')->all())
        ->toBe([$fiche => '0199000001', $autreFiche => '0199000002']);
});

test('fiche qui porte plusieurs médias : le conflit est compté, jamais proposé à l éditeur', function () {
    $fiche = merFiche($this->espace);
    merMedia($this->espace, 'Zorglub Voisin', ['company_id' => $fiche, 'region_code' => '11']);
    $id = merMedia($this->espace, MER_NOM, ['company_id' => $fiche, 'phone' => '0199000088']);
    merReseau(merZorglub());

    merLancer();

    expect(merLigne($id)->phone)->toBe('0199000088')->and(DB::table('propositions_champs')->count())->toBe(0);
});

test('site rempli pendant la lecture : écarté, jamais écrasé', function () {
    $id = merMedia($this->espace, MER_NOM);
    Http::fake(function (Request $q) use ($id) {
        DB::table('media')->where('id', $id)->update(['website' => 'https://saisi.test']);

        return str_ends_with($q->url(), 'robots.txt') ? Http::response('', 404)
            : Http::response(merAccueil('Zorglub Hebdo'), 200, ['Content-Type' => 'text/html; charset=utf-8']);
    });

    merLancer();

    expect(merLigne($id)->website)->toBe('https://saisi.test')->and(merLigne($id)->email)->toBeNull()
        ->and(DB::table('business_events')->count())->toBe(0);
});

// ── À blanc, curseur, annulation ────────────────────────────────────────────

test('à blanc : mêmes nombres que le passage réel, et aucune écriture dans aucune table', function () {
    $fiche = merFiche($this->espace);
    merMedia($this->espace, MER_NOM, ['company_id' => $fiche]);
    merMedia($this->espace, 'Zorglub Perdu');
    merReseau(merZorglub());
    $avant = merPhoto();
    $ecritures = [];
    DB::listen(function ($q) use (&$ecritures) {
        if (preg_match('/^\s*(insert|update|delete|truncate)\b/i', $q->sql) === 1) {
            $ecritures[] = $q->sql;
        }
    });

    $blanc = merLancer(['--dry-run' => true]);
    expect($blanc['code'])->toBe(0)->and($ecritures)->toBe([])->and(merPhoto())->toBe($avant)
        ->and($blanc['sortie'])->toContain('À BLANC')->toMatch('/avec un site\s*\|\s*0\s*\|\s*0\s/');

    $reel = merLancer();
    $compteurs = static fn (string $s): array => preg_match_all('/^\| (sites|médias|e-mails|téléphones)[^|]*\|\s*\d+\s*\|$/mu', $s, $m) > 0 ? $m[0] : [];
    expect($compteurs($blanc['sortie']))->not->toBe([])->toBe($compteurs($reel['sortie']))
        ->and($reel['sortie'])->toMatch('/avec un site\s*\|\s*0\s*\|\s*1\s/');
});

test('--limite puis reprise au curseur, propre à la région ; un média cherché n est jamais repris', function () {
    $ids = [merMedia($this->espace, 'Zorglub Alpin'), merMedia($this->espace, 'Zorglub Marin'), merMedia($this->espace, 'Zorglub Urbain')];
    $demandes = [];
    merReseau([], $demandes);

    merLancer(['--limite' => '1']);
    expect(array_map(merMarqueur(...), $ids))->sequence(fn ($m) => $m->not->toBeNull(), fn ($m) => $m->toBeNull(), fn ($m) => $m->toBeNull())
        ->and(CurseurTraitement::lire($this->espace, MediasRegion::cleCurseur('84', null)))->toBe($ids[0])
        ->and(CurseurTraitement::lire($this->espace, MediasRegion::cleCurseur('11', null)))->toBeNull();

    merLancer();
    expect(merMarqueur($ids[2]))->not->toBeNull();

    $demandes = [];
    merLancer(['--depuis-debut' => true]);
    expect($demandes)->toBe([]);
});

test('annuler un lot : le site, l e-mail et le numéro écrits sont retirés, une valeur changée depuis est gardée', function () {
    $fiche = merFiche($this->espace);
    $id = merMedia($this->espace, MER_NOM, ['company_id' => $fiche, 'socials' => json_encode(['press_kit' => true])]);
    $perdu = merMedia($this->espace, 'Zorglub Perdu');
    merReseau(merZorglub());
    merLancer();
    $lot = (string) DB::table('business_events')->where('action', MediasRegion::EVENEMENT)->value('context->lot');
    DB::table('media')->where('id', $id)->update(['phone' => '0199000099']);
    config(['crm.enrichissement.medias_region_actif' => false]); // on peut revenir en arrière une fois éteint

    $avant = merPhoto();
    expect(merLancer(['--region' => null, '--annuler' => $lot, '--dry-run' => true])['code'])->toBe(0)->and(merPhoto())->toBe($avant);
    expect(merLancer(['--region' => null, '--annuler' => $lot])['code'])->toBe(0);

    $m = merLigne($id);
    expect([$m->website, $m->website_status, $m->website_method, $m->email, $m->phone])->toBe([null, 'pending', null, null, '0199000099'])
        ->and(json_decode((string) $m->socials, true))->toBe(['press_kit' => true])
        ->and(merMarqueur($perdu))->toBeNull()
        ->and(DB::table('business_events')->where('action', MediasRegion::EVENEMENT_ANNULATION)->count())->toBeGreaterThan(0)
        ->and(merLancer(['--region' => null, '--annuler' => (string) Str::uuid()])['code'])->toBe(1);
});

test('sous le rôle de production (RLS) : écrit dans son espace, jamais dans un autre', function () {
    $proprio = DB::connection('pgsql_owner');
    $app = DB::connection('pgsql_app');
    [$a, $b] = [(string) Str::uuid(), (string) Str::uuid()];
    foreach ([$a => 'mer-a', $b => 'mer-b'] as $espace => $slug) {
        $proprio->table('workspaces')->insert(['id' => $espace, 'slug' => $slug, 'name' => 'ZZ', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $proprio->table('media')->insert(['workspace_id' => $espace, 'name' => MER_NOM, 'media_type' => 'presse_hebdo', 'media_family' => 'editorial', 'region_code' => '84', 'source' => 'cppap', 'created_at' => now(), 'updated_at' => now()]);
    }
    config(['crm.ingest.business_workspace' => 'mer-a']);
    merReseau(merZorglub());
    $precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_app');
    // Tout ce que la commande écrit est annulé : le journal est en ajout seul, on ne pourrait pas le retirer.
    $app->beginTransaction();
    try {
        WorkspaceContext::clear();
        expect(DB::selectOne('SELECT current_user AS u')->u)->toBe('axion_app')->and(merLancer()['code'])->toBe(0);
        $lire = static fn (string $e): ?string => WorkspaceContext::run($e, static fn (): ?string => DB::table('media')->where('workspace_id', $e)->value('email'));
        expect($lire($a))->toBe('redaction@zorglub-hebdo.fr')->and($lire($b))->toBeNull();
    } finally {
        $app->rollBack();
        WorkspaceContext::clear();
        DB::setDefaultConnection($precedente);
        $app->disconnect();
        $proprio->table('media')->whereIn('workspace_id', [$a, $b])->delete();
        $proprio->table('workspaces')->whereIn('id', [$a, $b])->delete();
        $proprio->disconnect();
    }
});

test('--plafond-usd : accepté, la dépense est nulle et les écritures ne changent pas ; sans lui, rien n en est dit', function () {
    $id = merMedia($this->espace, 'Zorglub Hebdo', ['company_id' => merFiche($this->espace)]);
    merReseau(merZorglub());

    $sans = merLancer(['--dry-run' => true]);
    $avec = merLancer(['--plafond-usd' => '200']);

    expect($sans['sortie'])->not->toContain('dollar')
        ->and($avec['code'])->toBe(0)
        ->and($avec['sortie'])->toContain('Dépense : 0 dollar (aucun service payant). Plafond demandé : 200 dollars.')
        ->and(merLigne($id)->website)->not->toBeNull();
});

test('--plafond-usd : une valeur qui n est pas un montant positif est refusée, rien n est lu ni écrit', function (string $valeur) {
    merMedia($this->espace, 'Zorglub Hebdo');
    $demandes = [];
    merReseau(merZorglub(), $demandes);
    $avant = merPhoto();

    $r = merLancer(['--plafond-usd' => $valeur]);

    expect($r['code'])->not->toBe(0)->and($demandes)->toBe([])->and(merPhoto())->toBe($avant);
})->with(['0', '-1', 'abc', '1.5']);

test('SIGTERM : le paquet en cours est validé, puis arrêt propre ; la relance reprend au curseur', function () {
    if (! extension_loaded('pcntl') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('pcntl absent de cette machine.');
    }
    $un = merMedia($this->espace, 'Zorglub Hebdo', ['company_id' => merFiche($this->espace)]);
    $deux = merMedia($this->espace, 'Zorglub Matin');
    $envoye = false;
    Http::fake(function () use (&$envoye) {
        if (! $envoye) {
            $envoye = posix_kill(posix_getpid(), SIGTERM);
        }

        return Http::response('', 404);
    });
    $avant = pcntl_signal_get_handler(SIGTERM);
    pcntl_signal(SIGTERM, static function (): void {}); // sans la commande, le signal ne tue pas l'essai
    try {
        $r = merLancer(['--paquet' => '1']);
    } finally {
        pcntl_signal(SIGTERM, $avant);
    }

    expect($r['code'])->toBe(0)
        ->and($r['sortie'])->toContain('Arrêt demandé : reprise au curseur au prochain lancement.')
        ->and(merMarqueur($un))->not->toBeNull()
        ->and(merMarqueur($deux))->toBeNull()
        ->and(CurseurTraitement::lire($this->espace, MediasRegion::cleCurseur('84', null)))->toBe($un);
});
