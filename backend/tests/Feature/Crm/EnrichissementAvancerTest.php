<?php

/**
 * V3-18 — `crm:enrichissement:avancer` et `crm:enrichissement:rapport`.
 * Aucun réseau, données fictives. Les étapes gratuites sont les commandes
 * existantes, réellement jouées.
 */

use App\Crm\Propositions\Propositions;
use App\Crm\Sites\ArbitrageClaude;
use App\Crm\Sites\CurseurTraitement;
use App\Crm\Sites\EmailSiteVerifie;
use App\Crm\Sites\FicheEnvoyable;
use App\Crm\Sites\GardeDisque;
use App\Crm\Sites\ReleveCible;
use App\Crm\Sites\TelephoneSiteVerifie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ClaudeFixtures as C;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const AVA = 'crm:enrichissement:avancer';

beforeEach(function () {
    $this->espace = C::preparer();
});

afterEach(fn () => Carbon::setTestNow());

function avaFiche(string $espace, string $nom, array $attrs = []): int
{
    return C::sansResultat($espace, $nom, $attrs + ['metadata' => '{}']);
}

function avaPage(int $id, string $suite = ''): string
{
    return 'SIREN ' . C::ligne($id)->siren . ' ' . $suite;
}

test('un paquet : étape gratuite, puis Claude pour ce qui reste, puis e-mail et téléphone des sites prouvés, curseurs remis', function () {
    $gratuite = avaFiche($this->espace, 'ZZ GRATUITE FICTIVE');
    $payante = avaFiche($this->espace, 'ZZ PAYANTE FICTIVE');
    // Les relevés gratuits ont déjà dépassé ces fiches : sans ciblage, elles ne seraient jamais relues.
    CurseurTraitement::ecrire($this->espace, EmailSiteVerifie::TRAITEMENT, 999_999_999);
    CurseurTraitement::ecrire($this->espace, TelephoneSiteVerifie::TRAITEMENT, 888_888_888);
    C::reseau([C::rend(['adresses' => ['https://zz-par-claude.test/']])], [
        'https://zzgratuitefictive.test/' => avaPage($gratuite, 'contact@zzgratuitefictive.test Tél. 01 99 00 00 41'),
        'https://zz-par-claude.test/' => avaPage($payante, 'contact@zz-par-claude.test Tél. 01 99 00 00 42'),
    ]);

    $r = C::lancer(AVA);

    expect($r['code'])->toBe(0)->and(C::$envois)->toHaveCount(1)
        ->and(C::ligne($gratuite))->toMatchObject(['website_method' => 'candidat-prouve', 'email_generic' => 'contact@zzgratuitefictive.test', 'phone' => '0199000041'])
        ->and(C::ligne($payante))->toMatchObject(['website_method' => 'claude-prouve', 'email_generic' => 'contact@zz-par-claude.test', 'phone' => '0199000042'])
        ->and(CurseurTraitement::lire($this->espace, EmailSiteVerifie::TRAITEMENT))->toBe(999_999_999)
        ->and(CurseurTraitement::lire($this->espace, TelephoneSiteVerifie::TRAITEMENT))->toBe(888_888_888)
        ->and($r['sortie'])->not->toContain('zz-par-claude')->not->toContain('0199')->not->toContain((string) C::ligne($payante)->siren);
});

test('--sans-claude, ou interrupteur de la recherche éteint : étapes gratuites seulement', function (array $options, bool $actif) {
    config(['crm.enrichissement.claude_recherche_web_active' => $actif]);
    $id = avaFiche($this->espace, 'ZZ SANS CLAUDE');
    C::reseau([C::rend(['adresses' => []])]);

    expect(C::lancer(AVA, $options)['code'])->toBe(0)->and(C::$envois)->toBe([])->and(C::marqueur($id))->toMatchArray(['etape' => 'candidats', 'resultat' => 'aucun']);
})->with(['option' => [['--sans-claude' => true], true], 'interrupteur' => [[], false]]);

test('étape gratuite éteinte : refus ; jamais au planificateur', function () {
    config(['crm.enrichissement.recherche_site_active' => false]);
    avaFiche($this->espace, 'ZZ ETEINTE');
    C::reseau([]);

    expect(C::lancer(AVA)['code'])->toBe(1)->and(C::$pages)->toBe([])
        ->and((string) file_get_contents(base_path('routes/console.php')))->not->toContain('crm:enrichissement:');
});

test('--dry-run, tout éteint : aucun appel, aucun site lu, aucune écriture, coût maximal', function () {
    config(['crm.enrichissement' => ['payant_actif' => false, 'recherche_site_active' => false, 'claude_recherche_web_active' => false, 'claude_arbitrage_actif' => false]]);
    avaFiche($this->espace, 'ZZ BLANC');
    C::sansResultat($this->espace, 'ZZ BLANC DEUX');
    C::reseau([]);
    $ecritures = 0;
    DB::listen(function ($q) use (&$ecritures) {
        $ecritures += preg_match('/^\s*(update|insert|delete)\b/i', $q->sql);
    });

    $r = C::lancer(AVA, ['--dry-run' => true]);

    expect($r['code'])->toBe(0)->and($ecritures)->toBe(0)->and(C::$envois)->toBe([])->and(C::$pages)->toBe([])
        ->and($r['sortie'])->toContain('Fiches : 2 au plus')->toContain('Coût maximal estimé : 0,03 $');
});

test('arrêt de Claude : les étapes gratuites continuent, son code est rendu à la fin', function (Closure $regler, array $api, int $code) {
    $regler();
    foreach (range(1, 45) as $i) {
        $dernier = avaFiche($this->espace, "ZZ SUITE {$i} FICTIVE");
    }
    C::reseau($api);

    $r = C::lancer(AVA);

    expect($r['code'])->toBe($code)->and(C::marqueur($dernier))->toMatchArray(['etape' => 'candidats', 'resultat' => 'aucun'])
        ->and($r['sortie'])->toMatch('/fiches cherchées\D+45\b/u');
})->with([
    'budget' => [fn () => config(['crm.claude.plafond_execution_usd' => 0.001]), [[500, []]], 3],
    'erreur API' => [fn () => null, [[500, []]], 5],
    'plus de clé' => [fn () => null, [[402, []]], 6],
]);

test('--plafond-usd : abaisse seulement, et vaut pour toute l exécution', function () {
    foreach (range(1, 3) as $i) {
        C::sansResultat($this->espace, "ZZ PLAFOND {$i}");
    }
    C::reseau([C::rend(['adresses' => []], ['input_tokens' => 50_000, 'output_tokens' => 300, 'server_tool_use' => ['web_search_requests' => 1]])]);

    expect(C::lancer(AVA, ['--plafond-usd' => '6'])['code'])->toBe(1)
        ->and(C::lancer(AVA, ['--plafond-usd' => '-1'])['code'])->toBe(1)
        ->and(C::$envois)->toBe([])
        ->and(C::lancer(AVA, ['--plafond-usd' => '0.032'])['code'])->toBe(3)
        ->and(C::$envois)->toHaveCount(2);

    config(['crm.claude.plafond_execution_usd' => 1]);
    expect(C::lancer(AVA, ['--plafond-usd' => '2'])['code'])->toBe(1);
});

test('lot courant : le premier où il reste du travail ; --lot et --limite bornent', function () {
    $lot3 = avaFiche($this->espace, 'ZZ LOT TROIS', ['effectif_range' => '02']);
    $lot2 = avaFiche($this->espace, 'ZZ LOT DEUX', ['effectif_range' => '03']);
    // Vidée à la main : jamais marquée, elle reste en tête du lot 1 sans bloquer la suite.
    avaFiche($this->espace, 'ZZ LOT UN', ['field_origins' => '{"website":"manual"}']);
    C::reseau([]);

    expect(C::lancer(AVA, ['--sans-claude' => true, '--limite' => '1'])['code'])->toBe(0)
        ->and(C::marqueur($lot2))->toHaveKey('etape')->and(C::marqueur($lot3))->toBe([])
        ->and(C::lancer(AVA, ['--sans-claude' => true, '--lot' => '1'])['code'])->toBe(0)->and(C::marqueur($lot3))->toBe([])
        ->and(C::lancer(AVA, ['--lot' => '9'])['code'])->toBe(1);
});

test('disque plein : code 4 ; autre traitement en cours : refus', function () {
    avaFiche($this->espace, 'ZZ DISQUE');
    C::reseau([]);
    app()->instance(GardeDisque::class, new GardeDisque('/', static fn (): float => 14.0, static fn (): float => 100.0));
    expect(C::lancer(AVA)['code'])->toBe(4)->and(C::$pages)->toBe([]);

    app()->instance(GardeDisque::class, new GardeDisque('/', static fn (): float => 50.0, static fn (): float => 100.0));
    config(['database.connections.zz_autre' => config('database.connections.pgsql')]);
    DB::connection('zz_autre')->select('SELECT pg_advisory_lock(hashtext(?))', ['crm:entreprises:verifier-sites:' . $this->espace]);
    try {
        expect(C::lancer(AVA)['code'])->toBe(1)->and(C::$pages)->toBe([]);
    } finally {
        DB::purge('zz_autre');
    }
});

test('SIGTERM pendant l appel : la fiche est finie, ni autre fiche ni autre lot', function () {
    $id = C::sansResultat($this->espace, 'ZZ SIGNAL');
    $autre = C::sansResultat($this->espace, 'ZZ SIGNAL DEUX');
    $lot2 = avaFiche($this->espace, 'ZZ SIGNAL LOT', ['effectif_range' => '03']);
    C::reseau([function (): array {
        posix_kill(getmypid(), SIGTERM);

        return C::rend(['adresses' => []]);
    }]);

    expect(C::lancer(AVA)['code'])->toBe(0)->and(C::$envois)->toHaveCount(1)->and(C::marqueur($id)['etape'])->toBe('claude')
        ->and(C::marqueur($autre)['etape'])->toBe('candidats')->and(C::marqueur($lot2))->toBe([]);
});

test('curseur resté déplacé par un arrêt brutal : rétabli au lancement suivant', function () {
    $id = C::prouvee($this->espace, 'ZZ BRUTAL', 'https://zz-brutal.test/');
    CurseurTraitement::ecrire($this->espace, EmailSiteVerifie::TRAITEMENT, 777);
    $pendant = null;
    $releve = new ReleveCible($this->espace, function () use (&$pendant): int {
        $pendant ??= CurseurTraitement::lire($this->espace, EmailSiteVerifie::TRAITEMENT);

        return 0;
    }, app(FicheEnvoyable::class));
    $releve->fiche($id);
    expect($pendant)->toBe($id - 1)->and(CurseurTraitement::lire($this->espace, EmailSiteVerifie::TRAITEMENT))->toBe(777);

    // L'arrêt brutal : curseur déplacé, sauvegarde en base (valeur + 1), personne pour remettre.
    CurseurTraitement::ecrire($this->espace, EmailSiteVerifie::TRAITEMENT, 5);
    CurseurTraitement::ecrire($this->espace, 'enrichissement:avancer:sauvegarde:' . EmailSiteVerifie::TRAITEMENT, 778);
    C::reseau([]);
    C::lancer(AVA);
    expect(CurseurTraitement::lire($this->espace, EmailSiteVerifie::TRAITEMENT))->toBe(777);
});

test('rapport : lecture seule, des nombres, ni nom, ni domaine, ni SIREN, ni alias', function () {
    $prouvee = C::prouvee($this->espace, 'ZZ RAPPORT', 'https://zz-rapport.test/');
    C::probable($this->espace, 'ZZ RAPPORT DEUX', ['https://zz-candidat.test/']);
    app(Propositions::class)->proposerAutomatisme($this->espace, Propositions::ENTREPRISE, $prouvee, 'website', 'https://zz-propose.test/', Propositions::ORIGINE_SITE_VERIFIE, ArbitrageClaude::REFERENCE);
    DB::table('depenses_claude_jour')->insert(['jour' => '2026-10-05', 'poste' => 'arbitrage', 'reserve_micro' => 1_230_000, 'reel_micro' => 1_000_000, 'appels' => 7]);
    $ecritures = 0;
    DB::listen(function ($q) use (&$ecritures) {
        $ecritures += preg_match('/^\s*(update|insert|delete)\b/i', $q->sql);
    });

    $r = C::lancer('crm:enrichissement:rapport');

    expect($r['code'])->toBe(0)->and($ecritures)->toBe(0)
        ->and($r['sortie'])->toMatch('/claude\D+probable\D+1\b/u')->toMatch('/cherchés par Claude\D+1\b/u')->toMatch('/en attente\D+1\b/u')->toMatch('/arbitrage\D+7\D+1,23\D+1,00/u')
        ->and($r['sortie'])->not->toContain('RAPPORT')->not->toContain('.test')->not->toContain((string) C::ligne($prouvee)->siren)->not->toContain('compte_a');
});
