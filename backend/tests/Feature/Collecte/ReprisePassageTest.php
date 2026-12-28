<?php

/*
 * Passage réel d'un gros site, lu en PLUSIEURS reprises : budget = pause, jamais « réussi » ; chaque page une seule fois ; aucune absence
 * datée avant la fin ; plafonds comptés d'une reprise à l'autre. Site factice (`Http::fake`, exemple.test), fiches inventées.
 * Le temps est celui de l'application : chaque attente entre deux requêtes (30 s : 18 requêtes par lancement) avance l'horloge, sans vraie attente.
 */

use App\Jobs\PassageRecetteJob;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Carbon::setTestNow('2026-12-16 10:00:00');
    Sleep::fake(syncWithCarbon: true);
    config(['collecte.sites_reel_enabled' => true, 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @param  array<string, mixed>  $plus  réglages du site
 * @param  array<string, mixed>|null  $decouverte
 * @return array{0: string, 1: string, 2: string} [espace, site actif, passage ouvert]
 */
function rprSite(array $plus = [], ?array $decouverte = null): array
{
    [$ws, $site] = [(string) Str::uuid(), (string) Str::uuid()];
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Rpr', 'slug' => 'rpr-' . substr($ws, 0, 8)]);
    WorkspaceContext::set($ws);
    DB::table('collecte_sites')->insert($plus + ['id' => $site, 'workspace_id' => $ws, 'domaine' => 'exemple.test', 'statut' => 'actif', 'delai_ms' => 30_000, 'concurrence' => 1, 'plage_horaire' => '00:00-23:59']);
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'version' => 1, 'format' => 'recette.v2', 'moteur' => 'http', 'origine' => 'developpeur', 'auteur' => 'test', 'empreinte' => str_repeat('a', 64), 'definition' => json_encode([
        'format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => $decouverte ?? ['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => 'https://exemple.test/liste?p={n}', 'max_pages' => 500, 'arret_si_vide' => true]],
        'fiche' => ['champs' => $decouverte === null || $decouverte['mode'] !== 'api_json'
            ? ['nom' => [['css' => 'h1']], 'telephone' => [['regex' => '0[1-9](?:[ .]?\d{2}){4}']]]
            : ['nom' => [['api_json' => 'nom']], 'telephone' => [['api_json' => 'tel']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
    ])]);

    return [$ws, $site, rprPassage($ws, $site)];
}

function rprPassage(string $ws, string $site): string
{
    $id = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'ecran', 'recette_version' => 1]);

    return $id;
}

function rprTel(int $n): string
{
    return sprintf('04 00 00 %02d %02d', intdiv($n, 100), $n % 100);
}

/**
 * Site factice : les fiches `$fiches`, `$parPage` par page de liste. `$codes` : numéro de fiche => code HTTP (0 : page sans coordonnée).
 *
 * @param  list<int>  $fiches
 * @param  array<int, int>  $codes
 * @return ArrayObject<string, int> chemin => nombre de lectures
 */
function rprFauxSite(array $fiches, array $codes = [], int $parPage = 50): ArrayObject
{
    $lues = new ArrayObject;
    $pages = array_chunk($fiches, $parPage);
    Http::swap(new Factory);
    Http::fake(function (Request $r) use ($lues, $pages, $fiches, $codes) {
        $chemin = (string) preg_replace('#^https://exemple\.test#', '', $r->url());
        $lues[$chemin] = ($lues[$chemin] ?? 0) + 1;
        $html = ['Content-Type' => 'text/html'];
        if ($chemin === '/robots.txt') {
            return Http::response('', 404);
        }
        if (preg_match('#^/api\?p=(\d+)$#', $chemin, $m)) {
            return Http::response((string) json_encode(array_map(static fn (int $n): array => ['nom' => "Agent {$n}", 'tel' => rprTel($n)], $pages[(int) $m[1] - 1] ?? [])), 200, ['Content-Type' => 'application/json']);
        }
        if (preg_match('#^/liste\?p=(\d+)$#', $chemin, $m)) {
            return Http::response(implode('', array_map(static fn (int $n): string => '<a href="/fiche/' . $n . '">f</a>', $pages[(int) $m[1] - 1] ?? [])), 200, $html);
        }
        $n = (int) basename($chemin);
        $code = $codes[$n] ?? (in_array($n, $fiches, true) ? 200 : 404);

        return $code === 0 ? Http::response('<p>Page en travaux</p>', 200, $html)
            : Http::response('<h1>Agent ' . $n . '</h1><p>' . rprTel($n) . '</p>', $code, $html);
    });

    return $lues;
}

/** Joue le job une fois et rend la ligne du passage, compteurs décodés. */
function rprJouer(string $ws, string $site, string $passage): stdClass
{
    (new PassageRecetteJob($site, $passage, 'ecran'))->pourEspace($ws)->handle();
    WorkspaceContext::set($ws);
    $p = DB::table('collecte_passages')->where('id', $passage)->first();
    $p->c = json_decode($p->compteurs, true);

    return $p;
}

/** Ce que fait le bouton « Reprendre » : le MÊME passage repart. */
function rprReprendre(string $passage): void
{
    expect(DB::table('collecte_passages')->where('id', $passage)->where('issue', 'pause')->update(['issue' => 'en_cours', 'motif_arret' => 'reprise_demandee', 'fin_le' => null]))->toBe(1);
}

/** Reprend jusqu'à ce que le passage ne soit plus en pause. @return array{0: stdClass, 1: int} [dernier état, nombre de lancements] */
function rprJusquAuBout(string $ws, string $site, string $passage, ?Closure $enPause = null, int $max = 12): array
{
    for ($i = 1; $i <= $max; $i++) {
        $p = rprJouer($ws, $site, $passage);
        if ($p->issue !== 'pause') {
            return [$p, $i];
        }
        $enPause !== null && $enPause($p);
        rprReprendre($passage);
    }

    throw new RuntimeException('la reprise tourne en rond');
}

/** @return list<int> nombres de lectures différents de 1, parmi les pages de fiches lues */
function rprRelues(ArrayObject $lues): array
{
    return array_values(array_filter($lues->getArrayCopy(), static fn (int $n, string $c): bool => $n !== 1 && str_starts_with($c, '/fiche/'), ARRAY_FILTER_USE_BOTH));
}

it('120 pages lues en plusieurs reprises : chaque page une seule fois, puis « réussi »', function () {
    [$ws, $site, $id] = rprSite(['delai_ms' => 10_000]);
    $lues = rprFauxSite(range(1, 120));

    [$p, $lancements] = rprJusquAuBout($ws, $site, $id, function (stdClass $p): void {
        expect($p->motif_arret)->toBe('budget')->and($p->c['presence_complete'])->toBe(0);
    });

    expect($lancements)->toBe(3)->and($p->issue)->toBe('reussi')->and($p->motif_arret)->toBeNull()
        ->and(rprRelues($lues))->toBe([])->and(count(array_filter(array_keys($lues->getArrayCopy()), static fn (string $c): bool => str_starts_with($c, '/fiche/'))))->toBe(120)
        ->and($lues['/liste?p=1'])->toBe(1)->and($lues['/liste?p=4'])->toBe(1) // la liste trouvée est gardée pour la reprise
        ->and($p->c['fiches'])->toBe(120)->and($p->c['crees'])->toBe(120)->and($p->c['presence_complete'])->toBe(1)
        ->and($p->c)->not->toHaveKey('reprise_position')
        ->and(DB::table('commerciaux_collectes')->count())->toBe(120);
});

it('budget atteint : pause et jamais « réussi », après avoir lu pendant toute la durée permise', function () {
    [$ws, $site, $id] = rprSite();
    $lues = rprFauxSite(range(1, 40));
    $debut = Carbon::now();
    $p = rprJouer($ws, $site, $id);

    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('budget')->and($p->c['fiches'])->toBe(15)
        ->and($debut->diffInSeconds(Carbon::now()))->toBeGreaterThan(500)->toBeLessThanOrEqual(PassageRecetteJob::DUREE_MAX)
        ->and(array_sum($lues->getArrayCopy()))->toBe(18);
});

it('fin de la plage horaire au milieu du site : pause aussi, la reprise lit la suite', function () {
    [$ws, $site, $id] = rprSite(['plage_horaire' => '09:00-10:05']); // il est 10 h 00
    $lues = rprFauxSite(range(1, 40));
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('hors_plage')->and($p->c['fiches'])->toBeGreaterThan(0);

    Carbon::setTestNow('2026-12-17 09:00:00');
    rprReprendre($id);
    [$p] = rprJusquAuBout($ws, $site, $id);
    expect($p->issue)->toBe('reussi')->and(rprRelues($lues))->toBe([])->and($p->c['fiches'])->toBe(40);
});

it('pages sans fiche exploitable, supprimées ou en erreur : jamais relues, et la reprise avance', function () {
    [$ws, $site, $id] = rprSite();
    $lues = rprFauxSite(range(1, 40), array_fill(1, 20, 0) + [21 => 404, 22 => 500]);
    [$p, $lancements] = rprJusquAuBout($ws, $site, $id);

    expect($lancements)->toBe(3)->and($p->issue)->toBe('reussi')->and($p->c['fiches'])->toBe(18)->and(rprRelues($lues))->toBe([]);
});

it('aucune absence datée avant la fin ; à la fin du passage complet, la fiche disparue l\'est', function () {
    [$ws, $site, $premier] = rprSite();
    rprFauxSite(range(1, 31));
    rprJusquAuBout($ws, $site, $premier);
    $absentes = fn (): array => DB::table('commerciaux_collectes')->whereNotNull('absente_depuis')->pluck('nom')->all();
    expect(DB::table('commerciaux_collectes')->count())->toBe(31)->and($absentes())->toBe([]);

    rprFauxSite(range(1, 30));
    $pauses = 0;
    [$p] = rprJusquAuBout($ws, $site, rprPassage($ws, $site), function () use ($absentes, &$pauses): void {
        $pauses++;
        expect($absentes())->toBe([])->and(DB::table('commerciaux_collectes_vues')->whereNotNull('disparue_le')->count())->toBe(0);
    });

    expect($pauses)->toBeGreaterThan(0)->and($p->c['presence_complete'])->toBe(1)->and($p->c['disparues'])->toBe(1)->and($absentes())->toBe(['Agent 31']);
});

it('page en erreur pendant la PREMIÈRE lecture : le passage repris reste incomplet, personne n\'est daté', function () {
    [$ws, $site, $premier] = rprSite();
    rprFauxSite(range(1, 31));
    rprJusquAuBout($ws, $site, $premier);
    rprFauxSite(range(1, 30), [3 => 500]);
    [$p, $lancements] = rprJusquAuBout($ws, $site, rprPassage($ws, $site));

    expect($lancements)->toBeGreaterThan(1)->and($p->issue)->toBe('reussi')->and($p->c['presence_complete'])->toBe(0)
        ->and($p->motif_arret)->toStartWith('disparitions_non_marquees:')
        ->and(DB::table('commerciaux_collectes')->whereNotNull('absente_depuis')->count())->toBe(0);
});

it('budget épuisé pendant la relecture des fiches manquantes : pause, puis la reprise conclut', function () {
    [$ws, $site, $premier] = rprSite();
    rprFauxSite(range(1, 18));
    rprJusquAuBout($ws, $site, $premier);
    $lues = rprFauxSite(range(1, 13)); // robots.txt, 2 pages de liste, 13 fiches : reste 2 requêtes pour 5 relectures
    $id = rprPassage($ws, $site);
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->c['presence_complete'])->toBe(0)->and(DB::table('commerciaux_collectes')->whereNotNull('absente_depuis')->count())->toBe(0);

    rprReprendre($id);
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('reussi')->and($p->c['disparues'])->toBe(5)->and($lues['/fiche/1'])->toBe(1)->and($lues['/fiche/13'])->toBe(1);
});

it('plafonds comptés d\'une reprise à l\'autre : jamais une requête de plus', function (string $plafond, string $issue) {
    [$ws, $site, $id] = rprSite([$plafond => 25]);
    $lues = rprFauxSite(range(1, 40));
    [$p, $lancements] = rprJusquAuBout($ws, $site, $id);

    expect($lancements)->toBe(2)->and($p->issue)->toBe($issue)->and(array_sum($lues->getArrayCopy()))->toBe(25)
        ->and($p->c['presence_complete'])->toBe(0);
})->with([
    'du passage' => ['plafond_passage', 'arrete_plafond_passage'],
    'du jour' => ['plafond_jour', 'arrete_plafond_jour'],
]);

it('plafond du passage déjà atteint à la reprise : aucune requête', function () {
    [$ws, $site, $id] = rprSite();
    $lues = rprFauxSite(range(1, 40));
    rprJouer($ws, $site, $id);
    DB::table('collecte_sites')->where('id', $site)->update(['plafond_passage' => 18]);
    rprReprendre($id);

    expect(rprJouer($ws, $site, $id)->issue)->toBe('arrete_plafond_passage')->and(array_sum($lues->getArrayCopy()))->toBe(18);
});

it('refus du site pendant une reprise : arrêt, aucune requête de plus', function (int $code) {
    [$ws, $site, $id] = rprSite();
    $lues = rprFauxSite(range(1, 40), [20 => $code]);
    [$p] = rprJusquAuBout($ws, $site, $id);

    expect($p->issue)->toBe('arrete_refus_site')->and($p->motif_arret)->toBe('http_' . $code)->and($lues['/fiche/20'])->toBe(1)->and(isset($lues['/fiche/21']))->toBeFalse();
})->with([403, 429]);

it('liste gardée perdue : elle est relue, mais aucune fiche ne l\'est', function () {
    [$ws, $site, $id] = rprSite();
    $lues = rprFauxSite(range(1, 40));
    [$p] = rprJusquAuBout($ws, $site, $id, fn () => Cache::flush());

    expect($p->issue)->toBe('reussi')->and($p->c['fiches'])->toBe(40)->and($p->c['presence_complete'])->toBe(1)->and(rprRelues($lues))->toBe([])->and($lues['/liste?p=1'])->toBeGreaterThan(1);
});

it('liste perdue ET changée entre deux reprises : la lecture avance, mais le passage reste incomplet', function () {
    [$ws, $site, $id] = rprSite();
    rprFauxSite(range(1, 40));
    $premiere = rprJouer($ws, $site, $id);
    Cache::flush();
    rprReprendre($id);
    $lues = rprFauxSite(array_values(array_diff(range(1, 40), [1, $premiere->c['fiches']]))); // deux fiches retirées, dont la dernière lue
    [$p] = rprJusquAuBout($ws, $site, $id);

    expect($p->issue)->toBe('reussi')->and($p->c['presence_complete'])->toBe(0)->and($p->motif_arret)->toBe('disparitions_non_marquees:lecture_precedente')
        ->and(isset($lues['/fiche/2']))->toBeFalse()->and($lues['/fiche/40'])->toBe(1);
});

it('liste plus longue qu\'un budget : sa lecture reprend où elle s\'est arrêtée', function (array $decouverte, string $chemin) {
    [$ws, $site, $id] = rprSite([], $decouverte);
    $lues = rprFauxSite(range(1, 25), [], 1);
    [$p] = rprJusquAuBout($ws, $site, $id);

    expect($p->issue)->toBe('reussi')->and($p->c['fiches'])->toBe(25)->and(rprRelues($lues))->toBe([])
        ->and($lues[$chemin . '1'])->toBe(1)->and($lues[$chemin . '25'])->toBe(1);
})->with([
    'pages HTML' => [['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => 'https://exemple.test/liste?p={n}', 'max_pages' => 500, 'arret_si_vide' => true]], '/liste?p='],
    'pages JSON' => [['mode' => 'api_json', 'depart' => 'https://exemple.test/api?p={n}', 'pagination' => ['max_pages' => 500, 'arret_si_vide' => true]], '/api?p='],
]);
