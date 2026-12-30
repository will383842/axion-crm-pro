<?php

/**
 * LE DÉBIT de la vérification des sites : plus de requêtes à la fois (24 au plus, 16 en continu), sans jamais deux à la fois vers un même
 * site ni plus de deux vers une même adresse ; un frein qui redescend par paliers ; le débit et la fin estimée notés pour « etat ».
 *
 * Contre de VRAIS serveurs locaux (lents) : rien ne sort de la machine. Fixtures FICTIVES : noms « ZZ », domaines `.test`, adresses des
 * plages réservées à la documentation.
 */

use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Sites\ChargeMachine;
use App\Crm\Sites\DemandeContinue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\DnsFictif;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\SiteLent;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['crm.ingest.business_workspace' => 'axion-ia']);
    $this->espace = (string) (DB::table('workspaces')->where('slug', 'axion-ia')->value('id') ?? Str::uuid());
    if (! DB::table('workspaces')->where('id', $this->espace)->exists()) {
        DB::table('workspaces')->insert([
            'id' => $this->espace, 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}',
            'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00', 'Europe/Paris'));
    Sleep::fake();
    vsdCharge(0.0);
});

afterEach(function () {
    Carbon::setTestNow();
    DnsFictif::reel();
    if (isset($this->sites)) {
        $this->sites->arreter();
    }
});

/** @return array<string, string> hôte → adresse : `$parAdresse` hôtes par adresse d'essai */
function vsdTable(int $hotes, int $parAdresse): array
{
    $table = [];
    for ($i = 0; $i < $hotes; $i++) {
        $table["zz-{$i}.test"] = '203.0.113.' . (10 + intdiv($i, $parAdresse));
    }

    return $table;
}

/** @param array<string, string> $table @return list<string> */
function vsdUrls(array $table): array
{
    return array_map(static fn (string $h): string => "http://{$h}/", array_keys($table));
}

function vsdLecteur(int $concurrence, int $timeout = 5): LecturePageAccueil
{
    return new LecturePageAccueil($concurrence, $timeout, 0, static function (int $ms): void {});
}

/** La charge par cœur que lit le frein, à la place de celle du poste qui joue l'essai. */
function vsdCharge(float $parCoeur): void
{
    app()->instance(ChargeMachine::class, new ChargeMachine(static fn (): float => $parCoeur));
}

/** Des fiches au site deviné. */
function vsdFiches(string $espace, array $hotes): void
{
    foreach ($hotes as $h) {
        F::fiche($espace, 'ZZ DEBIT ' . $h, ['website' => "http://{$h}/", 'website_method' => 'guess']);
    }
}

test('16 requêtes à la fois vers des adresses différentes, jamais davantage', function () {
    DnsFictif::adresses($table = vsdTable(40, 1));
    $this->sites = SiteLent::demarrer(150);

    $r = vsdLecteur(16)->lire(vsdUrls($table), true);

    $pointe = $this->sites->pointes(static fn (): string => 'tout')['tout'];
    expect(collect($r)->where('statut', 'site'))->toHaveCount(40)
        ->and($pointe)->toBeGreaterThan(8)->toBeLessThanOrEqual(16);
});

test('plusieurs sites sur une même adresse : deux à la fois au plus, les autres adresses ne sont pas retenues', function () {
    DnsFictif::adresses($table = vsdTable(24, 8));
    $this->sites = SiteLent::demarrer(100);

    $r = vsdLecteur(16)->lire(vsdUrls($table), true);

    $parAdresse = $this->sites->pointes(static fn (string $h): string => $table[$h]);
    expect(collect($r)->where('statut', 'site'))->toHaveCount(24)
        ->and(max($parAdresse))->toBe(2)
        ->and($this->sites->pointes(static fn (): string => 'tout')['tout'])->toBeGreaterThan(2)->toBeLessThanOrEqual(6);
});

test('un même site (avec ou sans www, sous-domaine) : une requête à la fois', function () {
    $table = ['zz-site.test' => '203.0.113.1', 'www.zz-site.test' => '203.0.113.2', 'boutique.zz-site.test' => '203.0.113.3'];
    DnsFictif::adresses($table);
    $this->sites = SiteLent::demarrer(80);

    $r = vsdLecteur(16)->lire(vsdUrls($table), true);

    expect(collect($r)->where('statut', 'site'))->toHaveCount(3)
        ->and($this->sites->pointes(static fn (): string => 'site')['site'])->toBe(1);
});

test('chaque nom n est résolu qu une fois pour robots.txt puis la page', function () {
    DnsFictif::adresses($table = vsdTable(3, 1));
    $this->sites = SiteLent::demarrer(1);
    $lecteur = vsdLecteur(4);

    $lecteur->lire(vsdUrls($table), true);

    expect(DnsFictif::$demandes)->toHaveCount(6) // une demande A et une AAAA par nom
        ->and($lecteur->mesures())->toMatchArray(['requetes' => 6, 'delais_depasses' => 0]);
});

test('la commande accepte 24 requêtes à la fois, pas 25', function () {
    Http::fake();

    expect(Artisan::call('crm:entreprises:verifier-sites', ['--concurrence' => '24']))->toBe(0)
        ->and(Artisan::call('crm:entreprises:verifier-sites', ['--concurrence' => '25']))->toBe(1);
});

test('en continu : 16 requêtes à la fois par défaut, paquets de 128, débit et fin estimée notés', function () {
    Http::fake(['*' => Http::response('', 404)]);
    vsdFiches($this->espace, ['zz-a.test', 'zz-b.test']);

    Artisan::call('crm:entreprises:verifier-sites', ['--continu' => true]);

    expect(DemandeContinue::lire($this->espace))->toMatchArray([
        'concurrence' => 16, 'paquet' => 128, 'concurrence_courante' => 16, 'freins' => 0, 'vues' => 2,
    ])->toHaveKeys(['debit_heure', 'fin_estimee']);
});

test('reprise d une demande d avant ce changement : 6 devient 16 ; un 3 choisi est gardé', function (int $avant, int $attendu) {
    Http::fake(['*' => Http::response('', 404)]);
    vsdFiches($this->espace, ['zz-a.test']);
    // La demande telle que l'écrivait la version précédente : ni marque de réglage, ni compteurs de débit.
    DemandeContinue::enregistrer($this->espace, ['paquet' => 40, 'concurrence' => $avant, 'delai' => 1500, 'timeout' => 5]);

    Artisan::call('crm:entreprises:verification-continue-reprendre');

    expect(DemandeContinue::lire($this->espace))->toMatchArray(['concurrence_courante' => $attendu, 'vues' => 1]);
})->with([[6, 16], [3, 3]]);

test('frein : charge trop haute, la commande redescend 16 → 8 → 6 puis s y tient, et le compte', function () {
    config(['crm.verifier_sites.charge_max_par_coeur' => -1.0]);
    Http::fake(['*' => Http::response('', 404)]);
    vsdFiches($this->espace, ['zz-a.test', 'zz-b.test', 'zz-c.test', 'zz-d.test']);

    Artisan::call('crm:entreprises:verifier-sites', ['--continu' => true, '--paquet' => '1']);

    expect(DemandeContinue::lire($this->espace))->toMatchArray(['concurrence' => 16, 'concurrence_courante' => 6, 'freins' => 2])
        ->and(Artisan::output())->toMatch('/paliers descendus[^|]*\|\s*2\b/u');
});

test('frein : la limite d usine est de deux par cœur, juste au-dessus la commande redescend', function (float $charge, int $attendu) {
    vsdCharge($charge);
    Http::fake(['*' => Http::response('', 404)]);
    vsdFiches($this->espace, ['zz-a.test']);

    Artisan::call('crm:entreprises:verifier-sites', ['--continu' => true]);

    expect(DemandeContinue::lire($this->espace))->toMatchArray(['concurrence_courante' => $attendu]);
})->with([[2.0, 16], [2.1, 8]]);

test('la charge lue sans essai est celle de la machine, par cœur', function () {
    // Entre deux lectures directes : la charge peut changer pendant l'essai.
    $avant = (float) sys_getloadavg()[0] / ChargeMachine::coeurs();
    $lue = (new ChargeMachine)->parCoeur();
    $apres = (float) sys_getloadavg()[0] / ChargeMachine::coeurs();

    expect($lue)->toBeGreaterThanOrEqual(min($avant, $apres))->toBeLessThanOrEqual(max($avant, $apres))
        ->and(ChargeMachine::coeurs())->toBe(max(1, preg_match_all('/^processor\b/m', (string) @file_get_contents('/proc/cpuinfo'))));
});

test('frein : trop de délais dépassés, la commande redescend', function () {
    config(['crm.verifier_sites.charge_max_par_coeur' => 1000.0, 'crm.verifier_sites.delais_min_requetes' => 4]);
    $hotes = ['zz-a.test', 'zz-b.test', 'zz-c.test', 'zz-d.test'];
    DnsFictif::adresses(array_combine($hotes, ['203.0.113.1', '203.0.113.2', '203.0.113.3', '203.0.113.4']));
    $this->sites = SiteLent::demarrer(2500);
    vsdFiches($this->espace, $hotes);

    Artisan::call('crm:entreprises:verifier-sites', ['--continu' => true, '--timeout' => '1']);

    expect(DemandeContinue::lire($this->espace))->toMatchArray(['concurrence_courante' => 8, 'freins' => 1, 'delais_depasses' => 4]);
});

test('frein : le calme revenu, la commande remonte d un palier, jamais au-dessus de la demande', function () {
    config(['crm.verifier_sites.charge_max_par_coeur' => 1000.0, 'crm.verifier_sites.paquets_calmes' => 2]);
    Http::fake(['*' => Http::response('', 404)]);
    vsdFiches($this->espace, ['zz-a.test', 'zz-b.test', 'zz-c.test', 'zz-d.test', 'zz-e.test', 'zz-f.test']);
    $numero = DemandeContinue::enregistrer($this->espace, ['paquet' => 1, 'concurrence' => 16, 'reglage' => 2]);
    DemandeContinue::noter($this->espace, $numero, ['concurrence_courante' => 6]);

    Artisan::call('crm:entreprises:verification-continue-reprendre');

    expect(DemandeContinue::lire($this->espace))->toMatchArray(['concurrence_courante' => 16, 'vues' => 6]);
});

test('réseau encombré à 24 à la fois : mêmes résultats qu à 6, les délais dépassés sont relus au calme', function () {
    DnsFictif::adresses($table = vsdTable(24, 1));
    $this->sites = SiteLent::demarrer(100, [], 6);
    $statuts = static fn (array $r): array => array_map(static fn (array $l): array => [$l['statut'], $l['cause'] ?? null], $r);

    $calme = $statuts(vsdLecteur(6, 1)->lire(vsdUrls($table), true));
    $presse = $statuts(($lecteur = vsdLecteur(24, 1))->lire(vsdUrls($table), true));

    expect($presse)->toEqual($calme)
        ->and(collect($presse)->where(0, 'site'))->toHaveCount(24)
        ->and($lecteur->mesures()['delais_depasses'])->toBeGreaterThan(0)
        ->and($lecteur->mesures()['relues'])->toBe($lecteur->mesures()['delais_depasses']);
});

test('un site muet est relu une seule fois, puis injoignable ; à 6 à la fois, aucune relecture', function (int $concurrence, int $demandes) {
    DnsFictif::adresses(['zz-muet.test' => '203.0.113.1']);
    $this->sites = SiteLent::demarrer(60_000);

    $r = vsdLecteur($concurrence, 1)->lire(['http://zz-muet.test/'], true);

    expect($r['http://zz-muet.test/'])->toMatchArray(['statut' => 'injoignable', 'cause' => 'reseau'])
        ->and($this->sites->demandes())->toBe($demandes);
})->with([[24, 2], [6, 1]]);

test('de grosses pages : la mémoire ne grandit pas avec le paquet', function () {
    $hotes = array_map(static fn (int $i): string => "zz-{$i}.test", range(1, 60));
    DnsFictif::adresses(array_combine($hotes, array_map(static fn (int $i): string => "203.0.113.{$i}", range(1, 60))));
    $this->sites = SiteLent::demarrer(1, [], 0, 1_200_000);
    vsdFiches($this->espace, $hotes);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $avant = memory_get_usage();

    Artisan::call('crm:entreprises:verifier-sites', ['--continu' => true]);

    // 60 pages de 1,2 Mo gardées ensemble en feraient 72.
    expect(DemandeContinue::lire($this->espace))->toMatchArray(['vues' => 60, 'delais_depasses' => 0])
        ->and((memory_get_peak_usage() - $avant) / 1_000_000)->toBeLessThan(50);
});

test('frein : après une rechute, il faut deux fois plus de paquets calmes pour remonter', function () {
    config(['crm.verifier_sites.paquets_calmes' => 1]);
    // Un paquet par fiche : a et c sous une charge trop haute, les autres au calme.
    Http::fake(static function ($requete) {
        config(['crm.verifier_sites.charge_max_par_coeur' => preg_match('#//zz-[ac]\.#', $requete->url()) === 1 ? -1.0 : 1000.0]);

        return Http::response('', 404);
    });
    vsdFiches($this->espace, ['zz-a.test', 'zz-b.test', 'zz-c.test', 'zz-d.test']);

    Artisan::call('crm:entreprises:verifier-sites', ['--continu' => true, '--paquet' => '1']);

    // 16 → 8 (a) → 16 (b) → 8 (c) → 8 (d : un seul paquet calme ne suffit plus).
    expect(DemandeContinue::lire($this->espace))->toMatchArray(['concurrence_courante' => 8, 'freins' => 2, 'vues' => 4]);
});

test('débit : celui des derniers paquets, pas la moyenne depuis le début ; fin estimée à ce rythme', function () {
    $fiches = 0;
    $aux35 = null;
    // Cinq paquets rapides (déjà faits, ou site mort), puis une fiche par minute.
    Http::fake(function ($requete) use (&$fiches, &$aux35) {
        if (str_ends_with($requete->url(), '/robots.txt')) {
            if (++$fiches === 37) {
                $aux35 = DemandeContinue::lire($this->espace);
            }
            Carbon::setTestNow(Carbon::now()->addSeconds($fiches <= 5 ? 1 : 60));
        }

        return Http::response('', 404);
    });
    vsdFiches($this->espace, array_map(static fn (int $i): string => "zz-{$i}.test", range(1, 40)));

    Artisan::call('crm:entreprises:verifier-sites', ['--continu' => true, '--paquet' => '1']);

    // 36 fiches vues, 31 minutes et 5 secondes après 10:00 ; 4 restent, à une par minute.
    expect($aux35)->toMatchArray(['vues' => 36, 'restantes' => 4, 'debit_heure' => 60, 'fin_estimee' => '2026-10-06 10:35']);
});
