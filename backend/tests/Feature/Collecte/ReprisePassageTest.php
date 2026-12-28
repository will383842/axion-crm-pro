<?php

/*
 * Passage réel d'un gros site, lu en PLUSIEURS reprises : budget = pause, jamais « réussi » ; chaque page une seule fois ; aucune absence
 * datée avant la fin ; plafonds comptés d'une reprise à l'autre. Site factice (`Http::fake`, exemple.test), fiches inventées.
 * Le temps est celui de l'application : chaque attente entre deux requêtes (30 s : 18 requêtes par lancement) avance l'horloge, sans vraie attente.
 */

use App\Jobs\PassageRecetteJob;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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
    DB::table('collecte_passages')->insert(['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'ecran', 'recette_version' => 1,
        'debut_le' => now()->toIso8601String()]); // l'heure de l'essai, pas celle de la base : le plafond du jour en dépend

    return $id;
}

function rprTel(int $n): string
{
    return sprintf('04 00 00 %02d %02d', intdiv($n, 100), $n % 100);
}

/**
 * Site factice : les fiches `$fiches`, `$parPage` par page de liste. `$avant` reçoit le chemin demandé, avant la réponse. `$codes` : numéro de fiche => code HTTP (0 : page sans coordonnée).
 *
 * @param  list<int>  $fiches
 * @param  array<int, int>  $codes
 * @return ArrayObject<string, int> chemin => nombre de lectures
 */
function rprFauxSite(array $fiches, array $codes = [], int $parPage = 50, ?Closure $avant = null): ArrayObject
{
    $lues = new ArrayObject;
    $pages = array_chunk($fiches, $parPage);
    Http::swap(new Factory);
    Http::fake(function (Request $r) use ($lues, $pages, $fiches, $codes, $avant) {
        $chemin = (string) preg_replace('#^https://exemple\.test#', '', $r->url());
        $lues[$chemin] = ($lues[$chemin] ?? 0) + 1;
        $avant !== null && $avant($chemin);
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
function rprJouer(string $ws, string $site, string $passage, ?string $file = null): stdClass
{
    (new PassageRecetteJob($site, $passage, 'ecran'))->pourEspace($ws)->onQueue($file)->handle();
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

it('plafond du passage compté d\'une reprise à l\'autre : jamais une requête de plus', function () {
    [$ws, $site, $id] = rprSite(['plafond_passage' => 25]);
    $lues = rprFauxSite(range(1, 40));
    [$p, $lancements] = rprJusquAuBout($ws, $site, $id);

    expect($lancements)->toBe(2)->and($p->issue)->toBe('arrete_plafond_passage')->and(array_sum($lues->getArrayCopy()))->toBe(25)
        ->and($p->c['presence_complete'])->toBe(0);
});

it('plafond du jour : pause ; reprise le même jour, rien n\'est lu ; le lendemain, la suite, jusqu\'au bout', function () {
    [$ws, $site, $id] = rprSite(['plafond_jour' => 25]);
    $lues = rprFauxSite(range(1, 40));
    $total = fn (): int => array_sum($lues->getArrayCopy());
    rprJouer($ws, $site, $id); // 18 requêtes, temps épuisé
    rprReprendre($id);
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('plafond_jour')->and($total())->toBe(25)->and($p->c['presence_complete'])->toBe(0);

    $requetes = $p->c['requetes'];
    rprReprendre($id);
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('plafond_jour')->and($total())->toBe(25)->and($p->c['requetes'])->toBe($requetes);

    Carbon::setTestNow('2026-12-17 10:00:00');
    rprReprendre($id);
    $p = rprJouer($ws, $site, $id);
    if ($p->issue === 'pause') { // 18 requêtes par lancement, 19 à faire
        rprReprendre($id);
        $p = rprJouer($ws, $site, $id);
    }
    expect($p->issue)->toBe('reussi')->and($p->c['fiches'])->toBe(40)->and(rprRelues($lues))->toBe([]);
});

it('plafond du jour sur une API : les pages reçues sont gardées, le lendemain lit la suite', function () {
    [$ws, $site, $id] = rprSite(['plafond_jour' => 5], ['mode' => 'api_json', 'depart' => 'https://exemple.test/api?p={n}', 'pagination' => ['max_pages' => 500, 'arret_si_vide' => true]]);
    $lues = rprFauxSite(range(1, 6), [], 1);
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('plafond_jour')->and($p->c['fiches'])->toBe(4);

    Carbon::setTestNow('2026-12-17 10:00:00');
    rprReprendre($id);
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('reussi')->and($p->c['fiches'])->toBe(6)->and($lues['/api?p=1'])->toBe(1);
});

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

it('liste perdue ET changée entre deux reprises : aucune page jamais lue n\'est sautée, et le passage reste incomplet', function (array $retirees) {
    [$ws, $site, $id] = rprSite();
    rprFauxSite(range(1, 40));
    expect(rprJouer($ws, $site, $id)->c['fiches'])->toBe(15);
    Cache::flush();
    rprReprendre($id);
    $lues = rprFauxSite(array_values(array_diff(range(1, 40), $retirees)));
    [$p] = rprJusquAuBout($ws, $site, $id);

    expect($p->issue)->toBe('reussi')->and($p->c['presence_complete'])->toBe(0)->and($p->motif_arret)->toBe('disparitions_non_marquees:lecture_precedente')
        ->and(isset($lues['/fiche/2']))->toBeFalse()->and(isset($lues['/fiche/14']))->toBeFalse()->and(rprRelues($lues))->toBe([]);
    foreach (range(16, 40) as $n) {
        expect($lues['/fiche/' . $n] ?? 0)->toBe(1, "fiche {$n}");
    }
})->with([
    'dernière page lue toujours là' => [[1]],
    'dernière page lue retirée aussi' => [[1, 15]],
]);

it('recette modifiée pendant la pause : la nouvelle liste est lue depuis son début, compteurs et plafond gardés', function () {
    [$ws, $site, $id] = rprSite(['plafond_passage' => 41]);
    rprFauxSite(range(1, 20));
    $avant = rprJouer($ws, $site, $id);
    expect($avant->issue)->toBe('pause')->and($avant->c['fiches'])->toBe(15);

    $recette = DB::table('collecte_recettes')->where('site_id', $site)->first();
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'version' => 2, 'empreinte' => str_repeat('b', 64)] + (array) $recette);
    rprReprendre($id);
    $lues = rprFauxSite(range(1, 20));
    $p = rprJouer($ws, $site, $id); // 18 requêtes, encore en pause : cette version-là se reprend normalement
    expect($p->issue)->toBe('pause')->and($lues['/fiche/1'])->toBe(1)->and($p->c['fiches'])->toBe(30);
    rprReprendre($id);
    $p = rprJouer($ws, $site, $id);

    expect($p->issue)->toBe('arrete_plafond_passage')->and(array_sum($lues->getArrayCopy()))->toBe(23)->and(rprRelues($lues))->toBe([]); // 18 + 23 = 41
});

it('pause demandée à l\'écran en pleine lecture, puis reprise : aucune page relue', function () {
    [$ws, $site, $id] = rprSite();
    $pause = fn () => DB::table('collecte_passages')->where('id', $id)->update(['issue' => 'pause', 'motif_arret' => 'pause_demandee']);
    $lues = rprFauxSite(range(1, 10), avant: static fn (string $chemin) => $chemin === '/fiche/4' && $pause());
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('pause_demandee')->and($p->c['fiches'])->toBe(4)->and($p->c['presence_complete'])->toBe(0);

    rprReprendre($id);
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('reussi')->and($p->c['fiches'])->toBe(10)->and($p->c['presence_complete'])->toBe(1)->and(rprRelues($lues))->toBe([]);
});

it('job tué pendant une deuxième lecture : le passage revient en pause, la reprise repart du dernier repère', function () {
    [$ws, $site, $id] = rprSite();
    $lues = rprFauxSite(range(1, 25), avant: static function (string $chemin) use ($ws, $site, $id): void {
        if ($chemin === '/fiche/20' && DB::table('collecte_passages')->where('id', $id)->value('motif_arret') === 'reprise_demandee') {
            (new PassageRecetteJob($site, $id, 'ecran'))->pourEspace($ws)->failed(); // la file l'appelle dans le processus qu'elle va tuer
            WorkspaceContext::set($ws);
        }
    });
    rprJouer($ws, $site, $id); // fiches 1 à 15
    rprReprendre($id);
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('erreur_passage')->and($p->c['reprise_position'])->toBe(15);

    DB::table('collecte_passages')->where('id', $id)->update(['issue' => 'en_cours', 'motif_arret' => null, 'fin_le' => null]);
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('reussi')->and($lues['/fiche/1'])->toBe(1)->and($lues['/fiche/15'])->toBe(1)->and($lues['/fiche/25'])->toBe(1)
        ->and(DB::table('commerciaux_collectes')->count())->toBe(25);
});

it('erreur imprévue pendant une reprise : pause aussi ; pendant une première lecture : échec, comme avant', function () {
    [$ws, $site, $id] = rprSite();
    rprFauxSite(range(1, 25));
    rprJouer($ws, $site, $id);
    rprReprendre($id);
    $casser = true;
    DB::listen(function ($q) use (&$casser): void {
        if ($casser && str_starts_with($q->sql, 'insert into "commerciaux_collectes"')) {
            throw new RuntimeException('panne simulée');
        }
    });
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('erreur_passage');

    DB::table('collecte_passages')->where('id', $id)->update(['issue' => 'arrete_manuel']);
    rprFauxSite(range(30, 35)); // fiches encore inconnues
    expect(rprJouer($ws, $site, rprPassage($ws, $site))->issue)->toBe('echec');
    $casser = false;
});

it('passage déjà en pause avant les repères de reprise : lu depuis le début, jusqu\'au bout', function () {
    [$ws, $site, $id] = rprSite();
    DB::table('collecte_passages')->where('id', $id)->update(['issue' => 'pause', 'motif_arret' => 'duree_max', 'compteurs' => '{"requetes": 5, "fiches": 3}']);
    rprReprendre($id);
    $lues = rprFauxSite(range(1, 10));
    $p = rprJouer($ws, $site, $id);

    expect($p->issue)->toBe('reussi')->and($p->c['fiches'])->toBe(10)->and($p->c['presence_complete'])->toBe(1)->and(rprRelues($lues))->toBe([]);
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

it('passage tué sans repère puis relancé : les requêtes déjà faites comptent dans le plafond du passage', function () {
    [$ws, $site, $id] = rprSite(['plafond_passage' => 25]);
    // Processus tué net pendant la première lecture : 20 requêtes notées, aucun repère de reprise.
    DB::table('collecte_passages')->where('id', $id)->update(['compteurs' => '{"requetes": 20, "jour_20261216": 20}']);
    $lues = rprFauxSite(range(1, 40));
    $p = rprJouer($ws, $site, $id);

    expect(array_sum($lues->getArrayCopy()))->toBe(5)->and($p->issue)->toBe('arrete_plafond_passage')->and($p->c['requetes'])->toBe(24); // 20 notées + liste et fiches lues (robots.txt hors compte)
});

it('API : arrêt « durée » au milieu d\'une page reçue, la reprise ne recompte aucune fiche', function () {
    [$ws, $site, $id] = rprSite(['delai_ms' => 2000], ['mode' => 'api_json', 'depart' => 'https://exemple.test/api?p={n}', 'pagination' => ['max_pages' => 500, 'arret_si_vide' => true]]);
    rprFauxSite(range(1, 60), [], 60); // une page de 60 : la première tranche (50) s'écrit en pleine page
    $lente = true;
    DB::listen(function ($q) use (&$lente): void {
        if ($lente && str_contains($q->sql, 'pg_advisory_xact_lock')) { // l'enregistrement de la première tranche
            $lente = false;
            Carbon::setTestNow(now()->addSeconds(PassageRecetteJob::DUREE_MAX + 1)); // enregistrement très lent
        }
    });
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('duree_max')->and($p->c['fiches'])->toBe(50);

    rprReprendre($id);
    [$p] = rprJusquAuBout($ws, $site, $id);
    expect($p->issue)->toBe('reussi')->and($p->c['fiches'])->toBe(60)->and($p->c['fiches_gardees'])->toBe(60)->and($p->c['pages'])->toBe(60)
        ->and($p->c)->not->toHaveKey('reprise_elements');
});

it('arrêt du serveur en pleine lecture : plus aucune requête, pause avec repère, puis reprise par la planification', function () {
    [$ws, $site, $id] = rprSite();
    $lues = rprFauxSite(range(1, 10), avant: static function (string $chemin): void {
        if ($chemin === '/fiche/4') {
            app('queue.worker')->shouldQuit = true; // ce que fait l'exécuteur à la réception de SIGTERM
        }
    });
    $p = rprJouer($ws, $site, $id, 'scrape:sites');
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('arret_serveur')->and($p->c['fiches'])->toBe(4)
        ->and(isset($lues['/fiche/5']))->toBeFalse()->and($p->c['reprise_position'])->toBe(4);

    app('queue.worker')->shouldQuit = false; // conteneur redémarré
    config(['collecte.sites_planifiee' => true]);
    collect(app(Schedule::class)->events())->firstOrFail(fn ($e) => $e->description === 'collecte-sites-passages')->run(app());
    WorkspaceContext::set($ws);
    $p = DB::table('collecte_passages')->where('id', $id)->first();

    expect($p->issue)->toBe('reussi')->and(json_decode($p->compteurs, true)['fiches'])->toBe(10)->and(rprRelues($lues))->toBe([])
        ->and(DB::table('collecte_passages')->where('site_id', $site)->count())->toBe(1);
});

it('arrêt du serveur pendant la relecture des fiches manquantes : pause, pas « réussi »', function () {
    [$ws, $site, $premier] = rprSite();
    rprFauxSite(range(1, 10));
    rprJusquAuBout($ws, $site, $premier);
    rprFauxSite(range(1, 8), avant: static function (string $chemin): void {
        if ($chemin === '/fiche/9' || $chemin === '/fiche/10') { // la première des deux relectures
            app('queue.worker')->shouldQuit = true;
        }
    });
    $p = rprJouer($ws, $site, rprPassage($ws, $site), 'scrape:sites');
    app('queue.worker')->shouldQuit = false;

    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('arret_serveur')->and($p->c['presence_complete'])->toBe(0);
});

it('hors file dédiée, un exécuteur qui se retire ne coupe pas la lecture : « réussi »', function () {
    [$ws, $site, $id] = rprSite();
    rprFauxSite(range(1, 10), avant: static function (string $chemin): void {
        if ($chemin === '/fiche/4') {
            app('queue.worker')->shouldQuit = true; // réduction du nombre d'exécuteurs de la file commune
        }
    });
    $p = rprJouer($ws, $site, $id);
    app('queue.worker')->shouldQuit = false;

    expect($p->issue)->toBe('reussi')->and($p->c['fiches'])->toBe(10);
});

/** Un départ de la tâche horaire des sites, réglage compris ; rend le passage. */
function rprTour(string $ws, string $passage): stdClass
{
    $e = collect(app(Schedule::class)->events())->firstOrFail(fn ($e) => $e->description === 'collecte-sites-passages');
    if ($e->filtersPass(app())) {
        $e->run(app());
    }
    WorkspaceContext::set($ws);

    return DB::table('collecte_passages')->where('id', $passage)->first();
}

it('passage planifié arrêté faute de temps : la tâche horaire le reprend seule, jusqu\'au bout', function () {
    [$ws, $site, $id] = rprSite();
    DB::table('collecte_passages')->where('id', $id)->update(['declencheur' => 'planifie']);
    $lues = rprFauxSite(range(1, 40));
    $p = rprJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('budget')->and($p->c['fiches'])->toBe(15);

    $avant = array_sum($lues->getArrayCopy());
    expect(rprTour($ws, $id)->issue)->toBe('pause')->and(array_sum($lues->getArrayCopy()))->toBe($avant); // réglage éteint

    config(['collecte.sites_planifiee' => true]);
    rprTour($ws, $id);
    $p = rprTour($ws, $id);
    expect($p->issue)->toBe('reussi')->and(json_decode($p->compteurs, true)['fiches'])->toBe(40)->and(rprRelues($lues))->toBe([])
        ->and(DB::table('collecte_passages')->where('site_id', $site)->count())->toBe(1);
});

it('plafond du jour atteint : la tâche horaire ne relance rien, le passage reste en pause', function () {
    [$ws, $site, $id] = rprSite(['plafond_jour' => 18]);
    DB::table('collecte_passages')->where('id', $id)->update(['declencheur' => 'planifie']);
    $lues = rprFauxSite(range(1, 40));
    rprJouer($ws, $site, $id);
    $avant = array_sum($lues->getArrayCopy());

    config(['collecte.sites_planifiee' => true]);
    $p = rprTour($ws, $id);
    expect($p->issue)->toBe('pause')->and(array_sum($lues->getArrayCopy()))->toBe($avant)
        ->and(DB::table('collecte_passages')->where('site_id', $site)->count())->toBe(1);
});

it('planification éteinte : un passage planifié encore en file ne démarre pas, et garde sa place', function () {
    [$ws, $site, $id] = rprSite();
    $lues = rprFauxSite(range(1, 10));

    (new PassageRecetteJob($site))->pourEspace($ws)->onQueue('scrape:sites')->handle(); // nouveau : rien n'est ouvert
    WorkspaceContext::set($ws);
    expect(DB::table('collecte_passages')->where('site_id', $site)->count())->toBe(1);

    DB::table('collecte_passages')->where('id', $id)->update(['declencheur' => 'planifie', 'motif_arret' => 'reprise_demandee']);
    (new PassageRecetteJob($site, $id))->pourEspace($ws)->onQueue('scrape:sites')->handle(); // repris : retour en pause
    WorkspaceContext::set($ws);
    $p = DB::table('collecte_passages')->where('id', $id)->first();
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('planification_eteinte')->and($lues->getArrayCopy())->toBe([]);

    config(['collecte.sites_planifiee' => true]);
    expect(rprTour($ws, $id)->issue)->toBe('reussi')->and(DB::table('collecte_passages')->where('site_id', $site)->count())->toBe(1);
});

it('les passages planifiés et les reprises après arrêt partent sur scrape:sites, jamais sur la file commune', function () {
    [$ws, , $id] = rprSite();
    DB::table('collecte_passages')->where('id', $id)->update(['issue' => 'pause', 'motif_arret' => 'arret_serveur']);
    $autre = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $autre, 'workspace_id' => $ws, 'domaine' => 'autre.test', 'statut' => 'actif', 'plage_horaire' => '00:00-23:59']);
    config(['collecte.sites_planifiee' => true]);
    Queue::fake();

    collect(app(Schedule::class)->events())->firstOrFail(fn ($e) => $e->description === 'collecte-sites-passages')->run(app());

    Queue::assertPushed(PassageRecetteJob::class, 2); // la reprise et le second site
    expect(Queue::pushed(PassageRecetteJob::class)->pluck('queue')->unique()->values()->all())->toBe(['scrape:sites']);
});
