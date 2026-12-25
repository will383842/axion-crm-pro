<?php

/**
 * LE TABLEAU étape × événement de l'enrichissement par Claude (V3-17, V3-18).
 * Aucun réseau (`Http::fake`), données fictives.
 *
 * Tenu ici, à chaque case : jamais deux paiements pour la même réponse ; jamais
 * une fiche écartée sans avoir été lue ; jamais un envoi ni une écriture après
 * une opposition ; une fiche fautive ne bloque ni la tête, ni la réserve.
 *
 * Étapes : A recherche, B arbitrage, C extraction, avancer (gratuite puis A).
 */

use App\Console\Commands\CrmEnrichissementAvancer;
use App\Crm\Claude\AppelClaude;
use App\Crm\Claude\ArretClaude;
use App\Crm\Claude\BudgetClaude;
use App\Crm\Claude\RotationCles;
use App\Crm\Presse\LecturePageAccueil;
use App\Crm\Propositions\Propositions;
use App\Crm\Scraping\EmailMxValidator;
use App\Crm\Sites\ArbitrageClaude;
use App\Crm\Sites\CandidatsSite;
use App\Crm\Sites\EssaisFiche;
use App\Crm\Sites\ExtractionClaude;
use App\Crm\Sites\FicheEnvoyable;
use App\Crm\Sites\PerimetreEnrichissement;
use App\Crm\Sites\PreuveSiren;
use App\Crm\Sites\RechercheSiteClaude;
use App\Crm\Sites\ReleveCible;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Services\Domain\DomainFinderService;
use App\Services\Email\EmailConfidenceService;
use App\Support\ListeSuppression;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\CasNombreux;
use Tests\Support\ClaudeFixtures as C;
use Tests\Support\DnsFictif;
use Tests\TestCase;

uses(TestCase::class, CasNombreux::class);

beforeEach(function () {
    $this->espace = C::preparer();
    DnsFictif::muet();
});

afterEach(function () {
    Carbon::setTestNow();
    DnsFictif::reel();
});

const TAB_COMMANDES = [
    'A' => ['crm:entreprises:chercher-site-claude', []],
    'B' => ['crm:entreprises:arbitrer-site-claude', ['--etape' => 'arbitrage']],
    'C' => ['crm:entreprises:arbitrer-site-claude', ['--etape' => 'extraction']],
    'avancer' => ['crm:enrichissement:avancer', []],
];

function tabSite(int $n): string
{
    return "https://zz-tab{$n}.test/";
}

function tabFiche(string $etape, string $espace, int $n, array $attrs = []): int
{
    $nom = "ZZ TAB{$n} FICTIVE";

    return match ($etape) {
        'A' => C::sansResultat($espace, $nom, $attrs),
        'B' => C::probable($espace, $nom, [tabSite($n)], $attrs),
        'C' => C::prouvee($espace, $nom, tabSite($n), $attrs),
        'avancer' => C::sansResultat($espace, $nom, $attrs + ['metadata' => '{}']),
    };
}

/** La bonne réponse de l'API, pour la fiche nommée dans la dernière consigne. */
function tabReponse(string $etape): Closure
{
    return static function () use ($etape): array {
        $consigne = (string) C::$envois[count(C::$envois) - 1]['messages'][0]['content'];
        preg_match('/zz[ -]?tab(\d+)/i', $consigne, $m);
        $n = (int) $m[1];

        return C::rend(match ($etape) {
            'B' => ['verdict' => 'oui'],
            'C' => ['email' => "contact@zz-tab{$n}.test", 'telephone' => sprintf('01 99 00 01 %02d', $n)],
            default => ['adresses' => [tabSite($n)]],
        });
    };
}

function tabPage(int $id, int $n): string
{
    return 'SIREN ' . C::ligne($id)->siren . "<p>contact@zz-tab{$n}.test</p><p>Tél. " . sprintf('01 99 00 01 %02d', $n) . '</p>';
}

/** @return array{code: int, sortie: string} */
function tabLancer(string $etape, array $options = []): array
{
    return C::lancer(TAB_COMMANDES[$etape][0], TAB_COMMANDES[$etape][1] + $options);
}

/** Nouveau réseau, compteurs d'envois gardés. */
function tabReseau(array $api, array $pages = []): void
{
    Http::swap(new Factory);
    C::reseau($api, $pages);
}

function tabFinie(string $etape, int $id): bool
{
    $metadata = json_decode((string) C::ligne($id)->metadata, true);

    return match ($etape) {
        'B' => ($metadata[PerimetreEnrichissement::MARQUEUR]['etape'] ?? '') === 'arbitrage',
        'C' => isset($metadata[ExtractionClaude::MARQUEUR]),
        default => ($metadata[PerimetreEnrichissement::MARQUEUR]['etape'] ?? '') === 'claude',
    };
}

/** Ce que l'étape a écrit pour la fiche : site, coordonnée ou proposition. */
function tabEcrit(string $etape, int $id): bool
{
    return match ($etape) {
        'B' => DB::table('propositions_champs')->where('entite', Propositions::ENTREPRISE)->where('entite_id', $id)->exists(),
        'C' => C::ligne($id)->email_generic !== null || C::ligne($id)->phone !== null,
        default => C::ligne($id)->website !== null,
    };
}

function tabEnvoisPour(int $n): int
{
    return count(array_filter(C::$envois, static fn (array $e): bool => preg_match("/zz[ -]?tab{$n}\\b/i", (string) $e['messages'][0]['content']) === 1));
}

function tabOpposer(int $id): void
{
    DB::table('opt_out')->insert(['phone' => '+33199000931', 'scope' => 'business', 'source' => 'essai', 'created_at' => now()]);
    DB::table('companies')->where('id', $id)->update(['linkedin_url' => null, 'signals' => json_encode(['contact_channels' => ['phones' => ['01 99 00 09 31']]])]);
}

dataset('etapes', ['A', 'B', 'C', 'avancer']);
dataset('pannes', [
    '503' => ['503'],
    'délai dépassé' => ['délai'],
]);

// ── Pannes des sites ─────────────────────────────────────────────────────────

test('panne d un site : fiche non marquée, les autres finies, code 0 ; au retour du site, finie sans second paiement', function (string $etape, string $panne) {
    $panne = $panne === '503' ? [503, ''] : static fn () => throw new ConnectionException('cURL error 28: Operation timed out');
    $ids = [];
    $pages = [];
    foreach (range(1, 3) as $n) {
        $ids[$n] = tabFiche($etape, $this->espace, $n);
        $pages[tabSite($n)] = tabPage($ids[$n], $n);
    }
    tabReseau([tabReponse($etape)], [tabSite(1) => $panne] + $pages);

    $r = tabLancer($etape);

    expect($r['code'])->toBe(0)
        ->and(tabFinie($etape, $ids[1]))->toBeFalse()->and(tabEcrit($etape, $ids[1]))->toBeFalse()
        ->and(tabFinie($etape, $ids[2]))->toBeTrue()->and(tabEcrit($etape, $ids[3]))->toBeTrue()
        // A a payé la réponse avant de lire le site ; B et C lisent le site d'abord.
        ->and(tabEnvoisPour(1))->toBe(in_array($etape, ['A', 'avancer'], true) ? 1 : 0);

    tabReseau([tabReponse($etape)], $pages);
    expect(tabLancer($etape)['code'])->toBe(0)
        ->and(tabFinie($etape, $ids[1]))->toBeTrue()->and(tabEcrit($etape, $ids[1]))->toBeTrue()
        ->and(tabEnvoisPour(1))->toBe(1)->and(C::$envois)->toHaveCount(3)
        ->and(C::ligne($ids[1])->metadata)->not->toContain('essais_claude')->not->toContain(RechercheSiteClaude::PAYEE);
})->with('etapes')->with('pannes');

test('dix pannes de suite : arrêt, code 1, aucune fiche marquée ; à la reprise, chaque fiche n est payée qu une fois', function (string $etape) {
    $ids = $pages = $enPanne = [];
    foreach (range(1, 12) as $n) {
        $ids[$n] = tabFiche($etape, $this->espace, $n);
        $pages[tabSite($n)] = tabPage($ids[$n], $n);
        $enPanne[tabSite($n)] = [503, ''];
    }
    tabReseau([tabReponse($etape)], $enPanne);

    $r = tabLancer($etape);

    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('de suite')
        ->and(array_filter($ids, fn (int $id): bool => tabFinie($etape, $id)))->toBe([])
        ->and(C::$envois)->toHaveCount(in_array($etape, ['A', 'avancer'], true) ? 10 : 0);

    tabReseau([tabReponse($etape)], $pages);
    expect(tabLancer($etape)['code'])->toBe(0)
        ->and(array_filter($ids, fn (int $id): bool => ! tabFinie($etape, $id) || ! tabEcrit($etape, $id)))->toBe([])
        ->and(C::$envois)->toHaveCount(12);
})->with('etapes');

test('DNS : en panne, la fiche n est pas marquée ; domaine qui n existe pas, elle est jugée', function (string $etape, bool $panne) {
    $id = tabFiche($etape, $this->espace, 1);
    tabReseau([tabReponse($etape)]);
    $ancien = getenv('SSRF_GUARD_REQUIRE_DNS');
    putenv('SSRF_GUARD_REQUIRE_DNS=1');
    try {
        $claude = new AppelClaude($this->espace, new BudgetClaude, RotationCles::depuisConfig(), fn (): bool => false);
        $preuve = new PreuveSiren(new LecturePageAccueil(1, 1, 0), app(DomainFinderService::class), fn (): array|false => $panne ? false : []);
        $fiches = app(FicheEnvoyable::class);
        $propositions = app(Propositions::class);
        match ($etape) {
            'A' => (new RechercheSiteClaude($this->espace, $claude, $preuve, $fiches))->traiter(1, null, fn (): bool => false),
            'B' => (new ArbitrageClaude($this->espace, $claude, $preuve, $fiches, $propositions))->traiter(null, fn (): bool => false),
            'C' => (new ExtractionClaude($this->espace, $claude, $preuve, $fiches, $propositions, app(EmailMxValidator::class), app(EmailConfidenceService::class)))->traiter(null, fn (): bool => false),
        };
    } finally {
        putenv($ancien === false ? 'SSRF_GUARD_REQUIRE_DNS' : "SSRF_GUARD_REQUIRE_DNS={$ancien}");
    }

    expect(tabFinie($etape, $id))->toBe(! $panne)->and(tabEcrit($etape, $id))->toBeFalse();
})->with(['A', 'B', 'C'])->with(['DNS en panne' => [true], 'domaine inexistant' => [false]]);

test('site toujours en panne : mise au repos après trois jours, jamais jugée, puis reprise trente jours plus tard', function (string $etape) {
    $id = tabFiche($etape, $this->espace, 1);
    tabReseau([tabReponse($etape)], [tabSite(1) => [503, '']]);
    foreach (range(1, 3) as $jour) {
        foreach (['matin', 'soir'] as $moment) { // le même jour : ne compte pas deux fois
            $lues = count(C::$pages);
            tabLancer($etape);
            // Le troisième soir, elle est déjà au repos.
            expect(count(C::$pages) > $lues)->toBe($jour < 3 || $moment === 'matin');
        }
        Carbon::setTestNow(Carbon::now()->addDay());
    }
    $lues = count(C::$pages);
    tabLancer($etape);
    expect(array_filter(array_slice(C::$pages, $lues), fn (string $u): bool => str_starts_with($u, tabSite(1))))->toBe([])
        ->and(tabFinie($etape, $id))->toBeFalse();

    Carbon::setTestNow(Carbon::now()->addDays(33)); // un mardi à dimanche près : --forcer
    tabReseau([tabReponse($etape)], [tabSite(1) => tabPage($id, 1)]);
    tabLancer($etape, ['--forcer' => true]);
    expect(tabFinie($etape, $id))->toBeTrue()->and(tabEnvoisPour(1))->toBe(1);
})->with(['A', 'B', 'C']);

test('fiche sans SIREN : jamais envoyée, jamais marquée, la suivante est faite', function (string $etape) {
    $sans = tabFiche($etape, $this->espace, 1, ['siren' => null, 'foreign_id' => 'zz-etranger-1', 'country_code' => 'BE']);
    $id = tabFiche($etape, $this->espace, 2);
    tabReseau([tabReponse($etape)], [tabSite(2) => tabPage($id, 2)]);

    expect(tabLancer($etape)['code'])->toBe(0)->and(tabEnvoisPour(1))->toBe(0)->and(tabFinie($etape, $sans))->toBeFalse()->and(tabFinie($etape, $id))->toBeTrue();
})->with('etapes');

// ── Pannes de l'API ──────────────────────────────────────────────────────────

test('coupure ou 400 qui revient toujours sur une fiche : code 5, la suivante passe d abord, puis la fiche est mise au repos', function (string $etape, string $erreur) {
    $ids = $pages = [];
    foreach ([1, 2] as $n) {
        $ids[$n] = tabFiche($etape, $this->espace, $n);
        $pages[tabSite($n)] = tabPage($ids[$n], $n);
    }
    $bonne = tabReponse($etape);
    tabReseau([static function () use ($bonne, $erreur): array {
        if (preg_match('/tab1\b/i', (string) C::$envois[count(C::$envois) - 1]['messages'][0]['content']) !== 1) {
            return $bonne();
        }

        return $erreur === 'coupure' ? throw new ConnectionException('coupure') : [400, ['error' => ['type' => 'invalid_request_error', 'message' => 'x']]];
    }], $pages);

    expect(tabLancer($etape)['code'])->toBe(5)->and(tabFinie($etape, $ids[1]))->toBeFalse()->and(tabFinie($etape, $ids[2]))->toBe($etape === 'avancer' ? tabFinie($etape, $ids[2]) : false);
    $erreur === 'coupure' ? expect(C::reserve())->toBeGreaterThan(0) : expect(C::reserve())->toBe(0);

    // La fiche fautive n'est plus en tête : l'autre est finie.
    expect(tabLancer($etape)['code'])->toBe(5)->and(tabFinie($etape, $ids[2]))->toBeTrue()->and(tabEcrit($etape, $ids[2]))->toBeTrue()
        ->and(tabLancer($etape)['code'])->toBe(5)->and(tabEnvoisPour(1))->toBe(3);

    $reserve = C::reserve();
    expect(tabLancer($etape)['code'])->toBe(0)->and(tabEnvoisPour(1))->toBe(3)->and(tabEnvoisPour(2))->toBe(1)
        ->and(C::reserve())->toBe($reserve)->and(tabFinie($etape, $ids[1]))->toBeFalse();
})->with('etapes')->with(['coupure', '400']);

test('429 : une pause, la même fiche repart ; deux 429 : code 5, rien de réservé, la fiche n est pas mise en cause', function (string $etape) {
    $id = tabFiche($etape, $this->espace, 1);
    $pages = [tabSite(1) => tabPage($id, 1)];
    tabReseau([[429, []]], $pages);
    foreach (range(1, 4) as $i) {
        expect(tabLancer($etape)['code'])->toBe(5);
    }
    expect(C::reserve())->toBe(0)->and(tabFinie($etape, $id))->toBeFalse()->and(C::$envois)->toHaveCount(8);

    tabReseau([[429, []], tabReponse($etape)], $pages);
    expect(tabLancer($etape)['code'])->toBe(0)->and(tabEcrit($etape, $id))->toBeTrue();
    Sleep::assertSlept(static fn ($d): bool => (int) $d->totalSeconds === 60, 5);
})->with('etapes');

test('réponse illisible : payée, marquée, jamais repayée ; la troisième de suite arrête', function (string $etape) {
    $ids = $pages = [];
    foreach (range(1, 4) as $n) {
        $ids[$n] = tabFiche($etape, $this->espace, $n);
        $pages[tabSite($n)] = tabPage($ids[$n], $n);
    }
    tabReseau([C::rend('ceci n est pas du JSON')], $pages);

    expect(tabLancer($etape)['code'])->toBe(5)->and(C::$envois)->toHaveCount(3)
        ->and(tabFinie($etape, $ids[1]))->toBeTrue()->and(tabEcrit($etape, $ids[1]))->toBeFalse()->and(tabFinie($etape, $ids[4]))->toBeFalse();

    tabReseau([tabReponse($etape)], $pages);
    expect(tabLancer($etape)['code'])->toBe(0)->and(tabEnvoisPour(1))->toBe(1)->and(tabFinie($etape, $ids[4]))->toBeTrue();
})->with('etapes');

test('phrase avant le JSON, ou JSON coupé par des citations : la réponse payée est lue', function (string $etape, array $blocs) {
    $id = tabFiche($etape, $this->espace, 1);
    $textes = array_map(static fn (string $t): array => ['type' => 'text', 'text' => $t], $blocs);
    tabReseau([[200, ['usage' => ['input_tokens' => 10, 'output_tokens' => 5], 'content' => [
        ['type' => 'text', 'text' => 'Je cherche le site.'], ['type' => 'server_tool_use', 'name' => 'web_search'],
        ['type' => 'web_search_tool_result', 'content' => [['type' => 'web_search_result', 'url' => tabSite(1)]]], ...$textes,
    ]]]], [tabSite(1) => tabPage($id, 1)]);

    expect(tabLancer($etape)['code'])->toBe(0)->and(C::ligne($id)->website)->toBe(tabSite(1))->and(C::$envois)->toHaveCount(1);
})->with(['A', 'avancer'])->with([
    'phrase' => [['Voici ce que j ai trouvé.', '{"adresses":["https://zz-tab1.test/"]}']],
    'citations' => [['{"adresses":["https://', 'zz-tab1.test/', '"]}']],
    'phrase et citations' => [['Voici.', '{"adresses":["https://', 'zz-tab1.test/"]}']],
]);

test('recherche web indisponible chez Claude : la fiche n a pas été cherchée, elle n est pas marquée', function () {
    $id = tabFiche('A', $this->espace, 1);
    tabReseau([[200, ['usage' => ['input_tokens' => 10, 'output_tokens' => 5], 'content' => [
        ['type' => 'web_search_tool_result', 'content' => ['type' => 'web_search_tool_result_error', 'error_code' => 'unavailable']],
        ['type' => 'text', 'text' => '{"adresses":[]}'],
    ]]]]);

    expect(tabLancer('A')['code'])->toBe(5)->and(tabFinie('A', $id))->toBeFalse();
});

// ── Oppositions ──────────────────────────────────────────────────────────────

test('opposition arrivée avant l envoi (après la sélection) : aucun envoi, rien d écrit, rien de réservé', function (string $etape) {
    $premiere = tabFiche($etape, $this->espace, 1);
    $seconde = tabFiche($etape, $this->espace, 2);
    $avant = null;
    $bonne = tabReponse($etape);
    $opposer = static function () use ($seconde, &$avant): void {
        if ($avant === null) {
            tabOpposer($seconde);
            $avant = C::ligne($seconde);
        }
    };
    // B et C : l'opposition arrive pendant la lecture du site de la fiche elle-même.
    tabReseau([static function () use ($bonne, $opposer, $etape): array {
        in_array($etape, ['A', 'avancer'], true) && $opposer();

        return $bonne();
    }], [
        tabSite(1) => tabPage($premiere, 1),
        tabSite(2) => static function () use ($opposer, $seconde): array {
            $opposer();

            return [200, tabPage($seconde, 2)];
        },
    ]);

    expect(tabLancer($etape)['code'])->toBe(0)->and($avant)->not->toBeNull()
        ->and(tabEnvoisPour(2))->toBe(0)->and(tabFinie($etape, $premiere))->toBeTrue()
        ->and((array) C::ligne($seconde))->toBe((array) $avant)
        ->and(C::reserve())->toBe((int) DB::table('depenses_claude_jour')->sum('reel_micro'));
})->with('etapes');

test('opposition arrivée pendant la pause d un 429, ou pendant qu une clé est refusée : pas de second envoi', function (string $etape, int $statut) {
    $id = tabFiche($etape, $this->espace, 1);
    $avant = null;
    tabReseau([static function () use ($id, &$avant, $statut): array {
        tabOpposer($id);
        $avant = C::ligne($id);

        return [$statut, []];
    }, tabReponse($etape)], [tabSite(1) => tabPage($id, 1)]);

    tabLancer($etape);

    expect(C::$envois)->toHaveCount(1)->and(C::reserve())->toBe(0)->and((array) C::ligne($id))->toBe((array) $avant)->and(tabEcrit($etape, $id))->toBeFalse();
})->with('etapes')->with([429, 401]);

test('opposition arrivée pendant l appel : la réponse est payée, rien n est écrit, rien n est renvoyé', function (string $etape) {
    $id = tabFiche($etape, $this->espace, 1);
    $avant = null;
    $bonne = tabReponse($etape);
    tabReseau([static function () use ($id, &$avant, $bonne): array {
        tabOpposer($id);
        $avant = C::ligne($id);

        return $bonne();
    }], [tabSite(1) => tabPage($id, 1)]);

    expect(tabLancer($etape)['code'])->toBe(0)->and(tabLancer($etape)['code'])->toBe(0)
        ->and(C::$envois)->toHaveCount(1)->and(tabEcrit($etape, $id))->toBeFalse()->and((array) C::ligne($id))->toBe((array) $avant);
})->with('etapes');

test('opposition arrivée avant l écriture, pendant la lecture de la preuve (A) : le site n est pas écrit', function (string $etape) {
    $id = tabFiche($etape, $this->espace, 1);
    $avant = null;
    tabReseau([tabReponse($etape)], [tabSite(1) => static function () use ($id, &$avant): array {
        tabOpposer($id);
        $avant = C::ligne($id);

        return [200, tabPage($id, 1)];
    }]);

    expect(tabLancer($etape)['code'])->toBe(0)->and(C::ligne($id)->website)->toBeNull()->and((array) C::ligne($id))->toBe((array) $avant);
})->with(['A', 'avancer']);

test('C : numéro ou adresse opposés pendant l appel : la valeur n est pas écrite, l autre l est', function () {
    $id = tabFiche('C', $this->espace, 1);
    $bonne = tabReponse('C');
    tabReseau([static function () use ($bonne): array {
        DB::table('opt_out')->insert(['phone' => '+33199000101', 'scope' => 'business', 'source' => 'essai', 'created_at' => now()]);

        return $bonne();
    }], [tabSite(1) => tabPage($id, 1)]);

    tabLancer('C');

    expect(C::ligne($id)->phone)->toBeNull()->and(C::ligne($id)->email_generic)->toBe('contact@zz-tab1.test')
        ->and(json_decode((string) C::ligne($id)->field_origins_at, true))->toHaveKey('email_generic')->not->toHaveKey('phone');
});

test('C : organisation opposée par son SIREN avant, pendant la lecture ou pendant l appel : rien n est écrit', function (string $moment, int $envois) {
    $id = tabFiche('C', $this->espace, 1, ['siren' => '732829320']);
    $opposer = function (string $quand) use ($moment): void {
        $quand === $moment && app(RegistreOppositionManuel::class)->inscrire($this->espace, 'organisation', '732829320', 'zz', 'zz');
    };
    $bonne = tabReponse('C');
    $opposer('avant');
    tabReseau([static function () use ($bonne, $opposer): array {
        $opposer('appel');

        return $bonne();
    }], [tabSite(1) => static function () use ($opposer, $id): array {
        $opposer('lecture');

        return [200, tabPage($id, 1)];
    }]);

    expect(tabLancer('C')['code'])->toBe(0)->and(C::$envois)->toHaveCount($envois)
        ->and(tabEcrit('C', $id))->toBeFalse()->and(tabFinie('C', $id))->toBeFalse();
})->with(['avant' => ['avant', 0], 'pendant la lecture' => ['lecture', 0], 'pendant l appel' => ['appel', 1]]);

function tabExtraction(string $espace): ExtractionClaude
{
    return new ExtractionClaude(
        $espace,
        new AppelClaude($espace, new BudgetClaude, RotationCles::depuisConfig(), fn (): bool => false),
        new PreuveSiren(new LecturePageAccueil(1, 1, 0), app(DomainFinderService::class)),
        app(FicheEnvoyable::class),
        app(Propositions::class),
        app(EmailMxValidator::class),
        app(EmailConfidenceService::class),
    );
}

test('C : une adresse n est retenue que si l organisation de la fiche (SIREN) n est pas opposée', function () {
    app(RegistreOppositionManuel::class)->inscrire($this->espace, 'organisation', '732829320', 'zz', 'zz');
    $extraction = tabExtraction($this->espace);
    $adresse = 'contact@zz-tab1.test';

    expect($extraction->email($adresse, $adresse, tabSite(1), '732829320'))->toBeNull()
        ->and($extraction->email($adresse, $adresse, tabSite(1), '552100554'))->toBe($adresse);
});

test('C : un numéro n est retenu que si l organisation de la fiche (SIREN) n est pas opposée', function () {
    app(RegistreOppositionManuel::class)->inscrire($this->espace, 'organisation', '732829320', 'zz', 'zz');
    $extraction = tabExtraction($this->espace);
    $texte = 'Tél. 01 99 00 01 01';

    expect($extraction->telephone('01 99 00 01 01', $texte, "<p>{$texte}</p>", false, '732829320'))->toBeNull()
        ->and($extraction->telephone('01 99 00 01 01', $texte, "<p>{$texte}</p>", false, '552100554'))->toBe('0199000101');
});

test('organisation opposée par son SIREN pendant l appel payé : rien n est écrit, et la fiche n est jamais repayée', function (string $etape) {
    $id = tabFiche($etape, $this->espace, 1, ['siren' => '732829320']);
    $suivante = tabFiche($etape, $this->espace, 2);
    $avant = null;
    $bonne = tabReponse($etape);
    tabReseau([function () use ($id, &$avant, $bonne): array {
        app(RegistreOppositionManuel::class)->inscrire($this->espace, 'organisation', '732829320', 'zz', 'zz');
        $avant = C::ligne($id);

        return $bonne();
    }, $bonne], [tabSite(1) => tabPage($id, 1), tabSite(2) => tabPage($suivante, 2)]);

    expect(tabLancer($etape)['code'])->toBe(0);
    foreach ([1, 40] as $jours) { // le lendemain, puis après le repos
        Carbon::setTestNow(Carbon::now()->addDays($jours));
        expect(tabLancer($etape, ['--forcer' => true])['code'])->toBe(0);
    }

    expect($avant)->not->toBeNull()->and(tabEnvoisPour(1))->toBe(1)->and(tabEcrit($etape, $id))->toBeFalse()
        ->and((array) C::ligne($id))->toBe((array) $avant)
        ->and(tabEcrit($etape, $suivante))->toBeTrue()->and(tabEnvoisPour(2))->toBe(1);
})->with('etapes');

test('site saisi à la main ou déclaré, puis vidé : jamais lu, envoyé, écrit ni proposé, à chaque lancement', function (string $etape, string $origine) {
    $id = tabFiche($etape, $this->espace, 1, ['field_origins' => json_encode(['website' => $origine])]);
    $suivante = tabFiche($etape, $this->espace, 2);
    $avant = C::ligne($id);
    tabReseau([tabReponse($etape)], [tabSite(1) => tabPage($id, 1), tabSite(2) => tabPage($suivante, 2)]);

    foreach (range(1, 2) as $fois) {
        expect(tabLancer($etape)['code'])->toBe(0);
    }

    expect(tabEnvoisPour(1))->toBe(0)->and(implode(' ', C::$pages))->not->toContain('tab1')
        ->and((array) C::ligne($id))->toBe((array) $avant)->and(tabEcrit('B', $id))->toBeFalse()
        ->and(tabEcrit($etape, $suivante))->toBeTrue();
})->with(['A', 'B', 'avancer'])->with(['manual', 'declared']);

test('étape gratuite : opposition arrivée avant ou pendant la lecture : aucune page lue ou rien d écrit', function (bool $avantLecture) {
    $id = tabFiche('avancer', $this->espace, 1);
    $hote = 'https://' . CandidatsSite::domaines('ZZ TAB1 FICTIVE', null, null, null)[0] . '/';
    $avantLecture && tabOpposer($id);
    $avant = C::ligne($id);
    tabReseau([], [$hote => static function () use ($id, &$avant): array {
        tabOpposer($id);
        $avant = C::ligne($id);

        return [200, 'SIREN ' . C::ligne($id)->siren];
    }]);

    expect(C::lancer('crm:entreprises:chercher-site-sans-site', ['--lot' => '1'])['code'])->toBe(0)
        ->and(count(C::$pages) > 0)->toBe(! $avantLecture)->and((array) C::ligne($id))->toBe((array) $avant);
})->with(['avant' => [true], 'pendant' => [false]]);

// ── Arrêt brutal ─────────────────────────────────────────────────────────────

test('arrêt brutal après le paiement, avant l écriture finale : la réponse payée est reprise, sans nouvel appel', function (string $etape) {
    $id = tabFiche($etape, $this->espace, 1);
    $pages = [tabSite(1) => tabPage($id, 1)];
    $couper = true;
    DB::listen(function ($q) use (&$couper) {
        // L'écriture finale : le site prouvé (A) ou la proposition (B).
        if ($couper && (str_contains($q->sql, 'website_method = ?') || preg_match('/^insert into "propositions_champs"/i', $q->sql) === 1)) {
            throw new RuntimeException('arrêt brutal');
        }
    });
    tabReseau([tabReponse($etape)], $pages);
    expect(tabLancer($etape)['code'])->toBe(1)->and(C::$envois)->toHaveCount(1)->and(tabEcrit($etape, $id))->toBeFalse()->and(tabFinie($etape, $id))->toBeFalse();

    $couper = false;
    expect(tabLancer($etape)['code'])->toBe(0)->and(C::$envois)->toHaveCount(1)->and(tabEcrit($etape, $id))->toBeTrue();
})->with(['A', 'B', 'avancer']);

test('arrêt brutal pendant l appel : l essai est compté et la réservation gardée AVANT l envoi', function (string $etape) {
    $id = tabFiche($etape, $this->espace, 1);
    $vu = null;
    $bonne = tabReponse($etape);
    $poste = ['A' => 'recherche-web', 'avancer' => 'recherche-web', 'B' => 'arbitrage', 'C' => 'extraction'][$etape];
    tabReseau([static function () use ($id, &$vu, $bonne, $poste): array {
        $vu = [json_decode((string) C::ligne($id)->metadata, true)[EssaisFiche::cle($poste)]['n'] ?? 0, C::reserve($poste) > 0];

        return $bonne();
    }], [tabSite(1) => tabPage($id, 1)]);

    tabLancer($etape);

    expect($vu)->toBe([1, true]);
})->with('etapes');

test('B : un avis payé n est pas repayé quand un autre candidat est en panne', function () {
    $id = C::probable($this->espace, 'ZZ TAB1 FICTIVE', ['https://zz-tab1.test/', 'https://zz-tab2.test/']);
    tabReseau([C::rend(['verdict' => 'non'])], ['https://zz-tab1.test/' => 'Un site', 'https://zz-tab2.test/' => [503, '']]);
    tabLancer('B');
    expect(tabFinie('B', $id))->toBeFalse()->and(C::$envois)->toHaveCount(1);

    tabReseau([C::rend(['verdict' => 'oui'])], ['https://zz-tab1.test/' => 'Un site', 'https://zz-tab2.test/' => 'Un autre']);
    tabLancer('B');
    expect(C::$envois)->toHaveCount(2)->and(DB::table('propositions_champs')->where('entite_id', $id)->pluck('valeur_proposee')->all())->toBe(['https://zz-tab2.test/']);
});

// ── La tête de file et l'avance ──────────────────────────────────────────────

test('--limite : les fiches jamais envoyées ne la consomment pas', function (string $etape) {
    foreach ([1, 2, 3] as $n) {
        tabOpposer(tabFiche($etape, $this->espace, $n));
    }
    $id = tabFiche($etape, $this->espace, 4);
    tabReseau([tabReponse($etape)], [tabSite(4) => tabPage($id, 4)]);

    expect(tabLancer($etape, ['--limite' => '1'])['code'])->toBe(0)->and(tabFinie($etape, $id))->toBeTrue();
})->with('etapes');

/**
 * Une fiche dont le site est en panne, en tête de file.
 *
 * @param  string  $etat  « neuve » : jamais essayée ; « payée » : essayée hier, réponse payée gardée (A, B), sinon essai compté ;
 *                        « repos fini » : trois essais, le dernier il y a quarante jours, réponse payée gardée
 */
function tabEnPanne(string $etape, string $espace, int $n, string $etat, array $attrs = []): int
{
    $poste = ['A' => 'recherche-web', 'avancer' => 'recherche-web', 'B' => 'arbitrage', 'C' => 'extraction', 'gratuite' => 'gratuite'][$etape];
    // En « avancer », une réponse payée suppose l'étape gratuite déjà passée.
    $id = tabFiche(['gratuite' => 'avancer', 'avancer' => $etat === 'neuve' ? 'avancer' : 'A'][$etape] ?? $etape, $espace, $n, $attrs);
    if ($etat === 'neuve') {
        return $id;
    }
    $metadata = json_decode((string) C::ligne($id)->metadata, true);
    $metadata[EssaisFiche::cle($poste)] = $etat === 'payée' ? ['n' => 1, 'le' => '2026-10-05'] : ['n' => 3, 'le' => '2026-08-27'];
    if (in_array($etape, ['A', 'avancer'], true)) {
        $metadata[RechercheSiteClaude::PAYEE] = ['adresses' => [tabSite($n)], 'le' => '2026-08-27'];
    } elseif ($etape === 'B') {
        $metadata[PerimetreEnrichissement::MARQUEUR] = ['candidats' => ["https://zz-lu{$n}.test/", tabSite($n)], 'avis' => ["https://zz-lu{$n}.test/" => 'non']] + $metadata[PerimetreEnrichissement::MARQUEUR];
    }
    DB::table('companies')->where('id', $id)->update(['metadata' => json_encode($metadata)]);

    return $id;
}

/** @return list<string> les adresses que l'étape gratuite essaie */
function tabGratuites(int $n): array
{
    return array_map(static fn (string $h): string => "https://{$h}/", CandidatsSite::domaines("ZZ TAB{$n} FICTIVE", null, null, null));
}

/** Les pages : fiches `$enPanne` en 503, la fiche `$n` saine. */
function tabPages(string $etape, array $enPanne, int $id, int $n): array
{
    $pages = [];
    foreach ($enPanne as $k) {
        $pages += array_fill_keys($etape === 'gratuite' ? tabGratuites($k) : [tabSite($k)], [503, '']);
    }

    return $pages + [($etape === 'gratuite' ? tabGratuites($n)[0] : tabSite($n)) => tabPage($id, $n)];
}

test('sites en panne en tête : les fiches neuves saines, avant et après, sont finies au plus tard au deuxième lancement, rien n est payé deux fois', function (string $etape, int $combien, string $etat) {
    $commande = $etape === 'gratuite' ? 'avancer' : $etape;
    $avant = tabFiche($commande, $this->espace, 50);
    foreach (range(1, $combien) as $n) {
        $ids[$n] = tabEnPanne($etape, $this->espace, $n, $etat);
    }
    $apres = tabFiche($commande, $this->espace, 51);
    tabReseau([tabReponse($commande)], tabPages($etape, array_keys($ids), $avant, 50) + tabPages($etape, [], $apres, 51));

    tabLancer($commande);

    // Le deuxième lancement, rejoué depuis le même point pour chaque délai.
    $depart = Carbon::now();
    $envois = C::$envois;
    foreach (['le même jour' => $depart->copy()->addHour(), 'le lendemain' => $depart->copy()->addDay(), 'après le repos' => $depart->copy()->addDays(31)] as $relance => $quand) {
        DB::beginTransaction();
        C::$envois = $envois;
        Carbon::setTestNow($quand);
        tabLancer($commande, ['--forcer' => true]);

        foreach ([50 => $avant, 51 => $apres] as $n => $id) {
            expect(tabEcrit($commande, $id))->toBeTrue($relance)->and($etape === 'gratuite' || tabFinie($commande, $id))->toBeTrue($relance)
                ->and(tabEnvoisPour($n))->toBe($etape === 'gratuite' ? 0 : 1, $relance);
        }
        // Une fiche en panne : payée une fois en A si elle ne l'était pas, jamais en B, en C ni à l'étape gratuite ; jamais jugée.
        expect(max(array_map(tabEnvoisPour(...), array_keys($ids))))->toBeLessThanOrEqual((int) (in_array($etape, ['A', 'avancer'], true) && $etat === 'neuve'), $relance)
            ->and(array_filter($ids, fn (int $id): bool => tabFinie($commande, $id) || tabEcrit($commande, $id)))->toBe([], $relance);
        DB::rollBack();
    }
})->with(['A', 'B', 'C', 'avancer', 'gratuite'])->with([9, 10, 11])->with(['neuve', 'payée', 'repos fini']);

test('dix sites en panne dans le lot 1 : la fiche saine du lot 2 est finie au deuxième lancement', function (string $etape) {
    foreach (range(1, 10) as $n) {
        tabEnPanne($etape, $this->espace, $n, 'neuve');
    }
    $commande = $etape === 'gratuite' ? 'avancer' : $etape;
    $neuve = tabFiche($commande, $this->espace, 50, ['effectif_range' => '03']);
    tabReseau([tabReponse($commande)], tabPages($etape, range(1, 10), $neuve, 50));

    expect(tabLancer($commande)['code'])->toBe(1)->and(tabLancer($commande)['code'])->toBe(0)->and(tabEcrit($commande, $neuve))->toBeTrue();
})->with(['A', 'avancer', 'gratuite']);

test('dix sites en panne à l arbitrage : l extraction de la fiche saine est faite au deuxième lancement', function () {
    foreach (range(1, 10) as $n) {
        tabFiche('B', $this->espace, $n);
    }
    $neuve = tabFiche('C', $this->espace, 50);
    tabReseau([tabReponse('C')], tabPages('B', range(1, 10), $neuve, 50));
    $commande = TAB_COMMANDES['B'][0];

    expect(C::lancer($commande)['code'])->toBe(1)->and(C::lancer($commande)['code'])->toBe(0)->and(tabFinie('C', $neuve))->toBeTrue();
});

test('étape gratuite : la panne est comptée une fois par jour, au repos après trois jours, compteur retiré à la fin ; personne physique comprise', function () {
    $id = tabFiche('avancer', $this->espace, 1, ['legal_form' => '1000']);
    $essais = fn (): array => json_decode((string) C::ligne($id)->metadata, true)[EssaisFiche::cle('gratuite')] ?? [];
    tabReseau([], tabPages('gratuite', [1], $id, 50));
    foreach (range(1, 3) as $jour) {
        tabLancer('avancer');
        tabLancer('avancer');
        expect($essais()['n'])->toBe($jour);
        Carbon::setTestNow(Carbon::now()->addDay());
    }
    $lues = count(C::$pages);
    tabLancer('avancer', ['--forcer' => true]);
    expect(count(C::$pages))->toBe($lues)->and(C::marqueur($id))->toBe([])->and((string) C::ligne($id)->updated_at)->toStartWith('2026-01-01');

    Carbon::setTestNow(Carbon::now()->addDays(31));
    tabReseau([]);
    tabLancer('avancer', ['--forcer' => true]);
    expect(C::marqueur($id)['resultat'])->toBe('aucun')->and($essais())->toBe([]);
});

test('A : une réponse payée puis coupée par un arrêt brutal passe avant les fiches jamais essayées', function () {
    $neuve = tabFiche('A', $this->espace, 1);
    $payee = tabEnPanne('A', $this->espace, 2, 'payée');
    DB::table('companies')->where('id', $payee)->update(['metadata' => DB::raw("metadata - '" . EssaisFiche::cle('recherche-web') . "'")]);
    tabReseau([tabReponse('A')], [tabSite(1) => tabPage($neuve, 1), tabSite(2) => tabPage($payee, 2)]);

    tabLancer('A', ['--limite' => '1']);

    expect(tabFinie('A', $payee))->toBeTrue()->and(tabFinie('A', $neuve))->toBeFalse()->and(C::$envois)->toBe([]);
});

test('étape gratuite, lancée par avancer : une fiche déjà connue en panne est lue après la fiche neuve', function () {
    tabEnPanne('gratuite', $this->espace, 1, 'payée');
    $neuve = tabFiche('avancer', $this->espace, 50);
    tabReseau([], tabPages('gratuite', [1], $neuve, 50));

    tabLancer('avancer', ['--sans-claude' => true]);

    $rang = fn (int $n): int|false => array_search(tabGratuites($n)[0], C::$pages, true);
    expect($rang(50))->toBeInt()->and($rang(1))->toBeInt()->toBeGreaterThan($rang(50));
});

test('A : une réponse payée dont le site était en panne passe après une fiche jamais essayée', function () {
    $payee = tabEnPanne('A', $this->espace, 1, 'payée');
    $neuve = tabFiche('A', $this->espace, 2);
    tabReseau([tabReponse('A')], [tabSite(1) => tabPage($payee, 1), tabSite(2) => tabPage($neuve, 2)]);

    tabLancer('A', ['--limite' => '1']);

    expect(tabFinie('A', $neuve))->toBeTrue()->and(tabFinie('A', $payee))->toBeFalse()->and(C::$envois)->toHaveCount(1);
});

test('avancer : plus de 40 fiches en 503 puis une bonne : chacune lue une seule fois, la bonne est trouvée', function () {
    $pages = [];
    foreach (range(1, 45) as $n) {
        $ids[$n] = tabFiche('avancer', $this->espace, $n);
        $pages['https://' . CandidatsSite::domaines("ZZ TAB{$n} FICTIVE", null, null, null)[0] . '/'] = [503, ''];
    }
    $bonne = tabFiche('avancer', $this->espace, 46);
    $pages['https://' . ($hote = CandidatsSite::domaines('ZZ TAB46 FICTIVE', null, null, null)[0]) . '/'] = 'SIREN ' . C::ligne($bonne)->siren;
    expect(count(CandidatsSite::domaines('ZZ TAB1 FICTIVE', null, null, null)))->toBeGreaterThan(1); // un autre candidat répond : le réseau n'est pas en cause
    tabReseau([], $pages);

    $r = tabLancer('avancer', ['--sans-claude' => true]);
    $lectures = array_count_values(C::$pages);

    expect($r['code'])->toBe(0)->and(C::ligne($bonne)->website)->toBe("https://{$hote}/")
        ->and(max(array_intersect_key($lectures, array_filter($pages, 'is_array'))))->toBe(1)
        ->and(array_filter($ids, fn (int $id): bool => C::marqueur($id) !== []))->toBe([]);
});

test('avancer : quarante fiches sans SIREN puis une bonne : la bonne est faite', function () {
    foreach (range(1, 41) as $n) {
        tabFiche('avancer', $this->espace, $n, ['siren' => null, 'foreign_id' => "zz-etranger-{$n}", 'country_code' => 'BE']);
    }
    $id = tabFiche('avancer', $this->espace, 50);
    tabReseau([tabReponse('avancer')], [tabSite(50) => tabPage($id, 50)]);

    expect(tabLancer('avancer')['code'])->toBe(0)->and(tabFinie('avancer', $id))->toBeTrue()->and(tabEcrit('avancer', $id))->toBeTrue();
});

test('avancer : dix fiches de suite entièrement en panne à l étape gratuite : arrêt, code 1', function () {
    foreach (range(1, 12) as $n) {
        tabFiche('avancer', $this->espace, $n);
    }
    Http::swap(new Factory);
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    expect(tabLancer('avancer')['code'])->toBe(1)->and(C::$envois)->toBe([]);
});

test('avancer transmet l heure d arrêt aux étapes gratuites', function (array $options, ?string $attendue) {
    $id = tabFiche('avancer', $this->espace, 1);
    $hote = CandidatsSite::domaines('ZZ TAB1 FICTIVE', null, null, null)[0];
    tabReseau([], ["https://{$hote}/" => tabPage($id, 1)]);
    $espion = new class extends CrmEnrichissementAvancer
    {
        /** @var list<array<string, mixed>> */
        public static array $appels = [];

        public function callSilently($command, array $arguments = [])
        {
            self::$appels[] = $arguments;

            return parent::callSilently($command, $arguments);
        }
    };
    $espion::$appels = [];
    app(Kernel::class)->registerCommand($espion);

    expect(tabLancer('avancer', $options + ['--sans-claude' => true])['code'])->toBe(0)
        ->and(count($espion::$appels))->toBeGreaterThan(1)
        ->and(array_unique(array_map(fn (array $a): ?string => $a['--jusqua'] ?? null, $espion::$appels)))->toBe([$attendue]);
})->with([
    'demandée' => [['--jusqua' => '11:30'], '11:30'],
    'fin de fenêtre' => [[], '19:00'],
]);

test('C : page contact en panne : la page d accueil ne suffit pas à conclure, ni payée ni marquée', function () {
    $id = tabFiche('C', $this->espace, 1);
    tabReseau([tabReponse('C')], [tabSite(1) => '<a href="/contact">Contact</a> contact@zz-tab1.test', tabSite(1) . 'contact' => [503, '']]);

    expect(tabLancer('C')['code'])->toBe(0)->and(C::$envois)->toBe([])->and(tabFinie('C', $id))->toBeFalse();
});

test('C : ni nom de personne, ni numéro ou adresse opposés dans ce qui part ; tout opposé : aucun appel', function () {
    DB::table('opt_out')->insert(['phone' => '+33199000931', 'scope' => 'business', 'source' => 'essai', 'created_at' => now()]);
    ListeSuppression::inscrire('info@zz-tab1.test', ListeSuppression::PLAINTE, 'essai');
    $id = tabFiche('C', $this->espace, 1);
    $tout = tabFiche('C', $this->espace, 2);
    tabReseau([tabReponse('C')], [
        tabSite(1) => '<p>Zzprenom ZZPERSONNE vous accueille</p><p>Zzprenom ZZPERSONNE, contact@zz-tab1.test</p><p>Standard Zzautre : 01 99 00 01 01 ou 01 99 00 09 31</p><p>info@zz-tab1.test</p><p>Mme Zzprenom : 01 99 00 00 55</p>',
        tabSite(2) => '<p>Tél. 01.99.00.09.31</p>',
    ]);

    tabLancer('C');

    expect(C::$envois)->toHaveCount(1)
        ->and(C::consignes())->toContain('contact@zz-tab1.test')->toContain('Standard')->toContain('01 99 00 01 01')
        ->not->toContain('Zzprenom')->not->toContain('ZZPERSONNE')->not->toContain('Zzautre')->not->toContain('09 31')->not->toContain('00 55')->not->toContain('info@')
        ->and(C::ligne($id))->toMatchObject(['phone' => '0199000101', 'email_generic' => 'contact@zz-tab1.test'])
        ->and(json_decode((string) C::ligne($id)->field_origins_at, true))->toHaveKeys(['phone', 'email_generic'])
        ->and(tabFinie('C', $tout))->toBeTrue();
});

test('relevé des coordonnées : une fiche opposée après la preuve du site n est pas relevée', function () {
    $id = tabFiche('C', $this->espace, 1);
    $lancees = [];
    $releve = new ReleveCible($this->espace, function (string $commande) use (&$lancees): int {
        $lancees[] = $commande;

        return 0;
    }, app(FicheEnvoyable::class));
    $releve->fiche($id);
    expect($lancees)->toHaveCount(2);

    tabOpposer($id);
    $releve->fiche($id);
    expect($lancees)->toHaveCount(2);
});

test('étape gratuite : --fiches borne le paquet ; une liste invalide est refusée', function () {
    $une = tabFiche('avancer', $this->espace, 1);
    $deux = tabFiche('avancer', $this->espace, 2);
    tabReseau([]);
    $commande = 'crm:entreprises:chercher-site-sans-site';

    expect(C::lancer($commande, ['--lot' => '1', '--fiches' => '1 OR 1=1'])['code'])->toBe(1)
        ->and(C::lancer($commande, ['--lot' => '1', '--fiches' => (string) $deux])['code'])->toBe(0)
        ->and(C::marqueur($une))->toBe([])->and(C::marqueur($deux)['resultat'])->toBe('aucun');
});

test('ArretClaude dit si la fiche est en cause', function () {
    expect((new ArretClaude('x', ArretClaude::API, true))->ficheEnCause)->toBeTrue()->and((new ArretClaude('x', ArretClaude::BUDGET))->ficheEnCause)->toBeFalse();
});
