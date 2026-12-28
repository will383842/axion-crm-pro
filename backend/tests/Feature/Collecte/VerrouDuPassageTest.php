<?php

/*
 * Verrou de lecture d'un site pendant un passage plus long que lui, plafond du jour pendant et après le passage, arrêt brutal.
 * Site factice (`Http::fake`, exemple.test), horloge avancée par le faux site : une page lente dure `$pas` secondes.
 */

use App\Crm\Collecte\Moteur\LecturesDuJour;
use App\Jobs\PassageRecetteJob;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Cache\LockTimeoutException;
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
    Sleep::fake(); // attente entre deux requêtes notée au lieu d'être dormie ; vraie attente : TransportRythmeTest
    config(['collecte.sites_reel_enabled' => true, 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]);
});

afterEach(fn () => Carbon::setTestNow());

/** @return array{0: string, 1: string} [espace, site actif] */
function vpSite(int $plafondJour = 1000): array
{
    [$ws, $site] = [(string) Str::uuid(), (string) Str::uuid()];
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Vp', 'slug' => 'vp-' . substr($ws, 0, 8)]);
    WorkspaceContext::set($ws);
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 'exemple.test', 'statut' => 'essai', 'delai_ms' => 1000, 'concurrence' => 2,
        'plafond_jour' => $plafondJour, 'plage_horaire' => '00:00-23:59']);
    DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'version' => 1, 'format' => 'recette.v2', 'moteur' => 'http', 'origine' => 'developpeur', 'auteur' => 'test', 'empreinte' => str_repeat('a', 64), 'definition' => json_encode([
        'format' => 'recette.v2', 'site' => 'exemple.test', 'moteur' => 'http',
        'decouverte' => ['mode' => 'pagination', 'filtre_url' => '/fiche/\d+$', 'pagination' => ['modele' => 'https://exemple.test/liste?p={n}', 'max_pages' => 1, 'arret_si_vide' => true]],
        'fiche' => ['champs' => ['nom' => [['css' => 'h1']], 'telephone' => [['regex' => '0[1-9](?:[ .]?\d{2}){4}']]]],
        'controle' => ['champs_attendus' => ['nom', 'telephone'], 'seuil_casse_pct' => 50],
    ])]);
    DB::table('collecte_sites')->where('id', $site)->update(['statut' => 'actif']);

    return [$ws, $site];
}

/** 6 requêtes : robots.txt, la liste, 4 fiches. `$aChaque` reçoit le numéro de la requête (dès 1), avant la réponse. */
function vpFauxSite(Closure $aChaque): void
{
    $n = 0;
    Http::swap(new Factory);
    Http::fake(function (Request $r) use (&$n, $aChaque) {
        $aChaque(++$n);
        $chemin = (string) parse_url($r->url(), PHP_URL_PATH);
        if ($chemin === '/robots.txt') {
            return Http::response('', 404);
        }
        $corps = $chemin === '/liste'
            ? implode('', array_map(static fn (int $i): string => '<a href="/fiche/' . $i . '">f</a>', range(1, 4)))
            : '<h1>Agent ' . basename($chemin) . '</h1><p>04 00 00 00 0' . basename($chemin) . '</p>';

        return Http::response($corps, 200, ['Content-Type' => 'text/html']);
    });
}

function vpAvancer(int $secondes): void
{
    Carbon::setTestNow(Carbon::now()->addSeconds($secondes));
}

function vpLibre(string $site): bool
{
    try {
        return LecturesDuJour::sous($site, static fn (): bool => true);
    } catch (LockTimeoutException) {
        return false;
    }
}

function vpJouer(string $ws, string $site, ?string $passage = null): stdClass
{
    (new PassageRecetteJob($site, $passage, $passage === null ? 'planifie' : 'ecran'))->pourEspace($ws)->handle();
    WorkspaceContext::set($ws);
    $p = DB::table('collecte_passages')->where('site_id', $site)->when($passage !== null, fn ($q) => $q->where('id', $passage))->orderByDesc('debut_le')->first();
    $p->c = json_decode($p->compteurs, true);

    return $p;
}

it('un passage plus long que le verrou garde le site pour lui jusqu\'au bout, puis le rend', function () {
    [$ws, $site] = vpSite();
    $libre = [];
    vpFauxSite(function () use ($site, &$libre): void {
        vpAvancer(90); // 6 requêtes : 540 s, plus de deux fois la durée du verrou
        $libre[] = vpLibre($site);
    });

    expect(vpJouer($ws, $site)->issue)->toBe('reussi')
        ->and($libre)->toBe(array_fill(0, 6, false))
        ->and(vpLibre($site))->toBeTrue();
    Sleep::assertSequence(array_fill(0, 2, Sleep::for(1000)->milliseconds())); // politesse : 6 requêtes, par fenêtres de 2
});

it('verrou perdu puis pris par une autre lecture : le passage s\'arrête avant sa requête suivante et ne rend pas le verrou de l\'autre', function () {
    [$ws, $site] = vpSite();
    $autre = null;
    vpFauxSite(function (int $n) use ($site, &$autre): void {
        if ($n === 4) {
            vpAvancer(LecturesDuJour::VERROU_SECONDES + 1); // ce passage n'a plus donné signe de vie : le site est libre, sans attendre plus
            $autre = Cache::lock('collecte:site-lecture:' . $site, 60);
            expect($autre->get())->toBeTrue();
        }
    });
    $p = vpJouer($ws, $site);

    Http::assertSentCount(4);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('verrou_perdu')->and($p->c['fiches_gardees'])->toBe(2) // ce qui est lu est gardé
        ->and($autre->release())->toBeTrue();
});

/**
 * À la requête 4, ce passage perd son verrou, puis il est repris à l'écran par un AUTRE job, qui lit encore quand le premier finit.
 *
 * @return array{0: string, 1: string, 2: string, 3: Closure(): bool} [espace, site, passage, l'autre job a-t-il encore son verrou et son jeton]
 */
function vpReprisParUnAutre(?Closure $ensuite = null): array
{
    [$ws, $site] = vpSite();
    $id = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'ecran', 'recette_version' => 1]);
    $autre = null;
    vpFauxSite(function (int $n) use ($ws, $site, $id, &$autre, $ensuite): void {
        if ($n === 4) {
            vpAvancer(LecturesDuJour::VERROU_SECONDES + 1);
            DB::table('collecte_passages')->where('id', $id)->update(['issue' => 'en_cours', 'motif_arret' => 'reprise_demandee', 'fin_le' => null]);
            $autre = Cache::lock('collecte:site-lecture:' . $site, LecturesDuJour::VERROU_SECONDES);
            expect($autre->get())->toBeTrue();
            Cache::put('collecte:site-lecture-passage:' . $site, $id . '|' . $autre->owner(), LecturesDuJour::VERROU_SECONDES);
            $ensuite !== null && $ensuite($ws, $site, $id);
        }
    });

    return [$ws, $site, $id, function () use ($site, $id, &$autre): bool {
        return LecturesDuJour::tenuPar($site, $id) && $autre?->release() === true && Cache::forget('collecte:site-lecture-passage:' . $site);
    }];
}

it('verrou perdu et MÊME passage repris par un autre job : le premier ne le clôt pas, l\'autre le lit jusqu\'au bout', function () {
    [$ws, $site, $id, $autreEnPlace] = vpReprisParUnAutre();
    $p = vpJouer($ws, $site, $id);

    Http::assertSentCount(4);
    expect($p->issue)->toBe('en_cours')->and($p->motif_arret)->toBe('reprise_demandee')->and($p->fin_le)->toBeNull()
        ->and($autreEnPlace())->toBeTrue();

    vpFauxSite(static function (): void {});
    expect(vpJouer($ws, $site, $id)->issue)->toBe('reussi');
});

it('arrêt brutal après un verrou perdu : le passage repris par un autre job reste ouvert', function (bool $avecPassage) {
    [$ws, $site, $id, $autreEnPlace] = vpReprisParUnAutre(function (string $ws, string $site, string $id) use ($avecPassage): void {
        (new PassageRecetteJob($site, $avecPassage ? $id : null))->pourEspace($ws)->failed();
        WorkspaceContext::set($ws);
        expect(DB::table('collecte_passages')->where('id', $id)->value('issue'))->toBe('en_cours');
    });
    expect(vpJouer($ws, $site, $id)->issue)->toBe('en_cours')->and($autreEnPlace())->toBeTrue();
})->with(['passage nommé' => true, 'tous les passages ouverts du site' => false]);

it('arrêt brutal constaté par un autre processus : le passage est clos même si le jeton du mort traîne encore', function () {
    [$ws, $site] = vpSite();
    $id = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'ecran', 'recette_version' => 1]);
    Cache::put('collecte:site-lecture-passage:' . $site, $id . '|mort', LecturesDuJour::VERROU_SECONDES);

    (new PassageRecetteJob($site, $id))->pourEspace($ws)->failed();
    WorkspaceContext::set($ws);
    expect(DB::table('collecte_passages')->where('id', $id)->value('issue'))->toBe('echec');
});

it('le plafond du jour compte les requêtes du passage en cours, une par une', function () {
    [$ws, $site] = vpSite();
    $faits = [];
    vpFauxSite(function () use ($ws, $site, &$faits): void {
        $faits[] = LecturesDuJour::faits($ws, $site);
    });
    vpJouer($ws, $site);

    expect($faits)->toBe(range(1, 6))->and(LecturesDuJour::faits($ws, $site))->toBe(6);
});

it('arrêt brutal (délai de la file dépassé) : verrou rendu tout de suite, requêtes déjà faites gardées dans le plafond du jour', function () {
    [$ws, $site] = vpSite(6);
    $libre = null;
    vpFauxSite(function (int $n) use ($ws, $site, &$libre): void {
        if ($n === 4) { // la file appelle `failed()` dans le processus qu'elle va tuer
            (new PassageRecetteJob($site))->pourEspace($ws)->failed();
            WorkspaceContext::set($ws);
            $libre = vpLibre($site);
        }
    });
    $p = vpJouer($ws, $site);
    expect($libre)->toBeTrue()->and($p->issue)->toBe('echec')->and($p->motif_arret)->toBe('erreur_passage')->and($p->c['requetes'])->toBe(4)
        ->and(LecturesDuJour::faits($ws, $site))->toBe(4);
    Http::assertSentCount(4);

    $lues = 0;
    vpFauxSite(function (int $n) use (&$lues): void {
        $lues = $n;
    });
    $id = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'ecran', 'recette_version' => 1]);
    $p = vpJouer($ws, $site, $id);
    expect($p->issue)->toBe('pause')->and($p->motif_arret)->toBe('plafond_jour')->and($lues)->toBe(2); // 4 + 2 = plafond de 6
});

it('un passage repris, même ouvert la veille, compte chaque requête au jour où elle est faite', function () {
    [$ws, $site] = vpSite();
    $id = (string) Str::uuid();
    DB::table('collecte_passages')->insert(['id' => $id, 'workspace_id' => $ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'reel', 'declencheur' => 'ecran', 'recette_version' => 1, 'debut_le' => '2026-12-16T09:00:00Z']);
    $reprendre = fn () => DB::table('collecte_passages')->where('id', $id)->update(['issue' => 'en_cours', 'motif_arret' => null, 'fin_le' => null]);
    $rien = static function (): void {};

    vpFauxSite($rien);
    vpJouer($ws, $site, $id);
    $reprendre();
    LecturesDuJour::sous($site, fn () => vpJouer($ws, $site, $id)); // verrou occupé : rien n'est lu, rien n'est oublié
    expect(LecturesDuJour::faits($ws, $site))->toBe(6);

    $reprendre();
    vpFauxSite($rien);
    vpJouer($ws, $site, $id);
    expect(LecturesDuJour::faits($ws, $site))->toBe(12);

    Carbon::setTestNow('2026-12-17 10:00:00');
    expect(LecturesDuJour::faits($ws, $site))->toBe(0);
    $reprendre();
    vpFauxSite($rien);
    vpJouer($ws, $site, $id);
    expect(LecturesDuJour::faits($ws, $site))->toBe(6);
});
