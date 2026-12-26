<?php

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * Recul automatique : au-dessus du palier 3, un frein qui met un domaine en pause fait aussi reculer ce domaine
 * d'un palier, une fois par jour. La pause reste levée à la main. Données fictives, aucun envoi.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-10 11:00:00', 'UTC'));
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire(['example.test' => 'gmail']));
});

afterEach(fn () => Carbon::setTestNow());

const RA_DOM = 'a.example.test';

function raJour(int $decalage = 0): DateTimeImmutable
{
    return (new DateTimeImmutable('2026-11-10 12:00:00', new DateTimeZone('Europe/Paris')))->modify("{$decalage} days");
}

function raEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Ra', 'slug' => 'ra-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    AccordFeuVert::sortirDesTemoins($id);

    return $id;
}

/** `$nombre` boîtes (quatre par défaut) sur le domaine, chacune avec `$veilles` jours à 150 envois. @return list<string> */
function raBoites(string $ws, int $veilles, string $domaine = RA_DOM, int $nombre = 4): array
{
    $ids = [];
    for ($i = 1; $i <= $nombre; $i++) {
        $ids[] = $id = (string) Str::uuid();
        WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->insert([
            'id' => $id, 'workspace_id' => $ws, 'adresse' => "b{$i}@{$domaine}", 'hote' => 'smtp.example.test', 'port' => 587,
            'identifiants_chiffres' => 'chiffre-de-test',
        ]));
        for ($j = 1; $j <= $veilles; $j++) {
            app(DepotChauffe::class)->incrementer($ws, $id, raJour(-$j), 'autre', 'envoyes', 150);
        }
    }
    // Le domaine n'est mesuré par les freins que s'il a au moins un compteur.
    app(DepotChauffe::class)->incrementer($ws, $ids[0], raJour(), 'autre', 'envoyes', 1);

    return $ids;
}

/** Garde au réglage `$palier` ; au-dessus de 3, le relèvement est journalisé avant toute l'histoire de chauffe. */
function raGarde(string $ws, int $palier): GardeChauffe
{
    if ($palier > 3) {
        WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->insert([
            'workspace_id' => $ws, 'commande' => 'chauffe_palier_max', 'auteur' => 'test', 'jour' => '2026-01-01',
            'details' => json_encode(['avant' => 3, 'apres' => $palier]),
        ]));
    }
    config(['envoi.chauffe_palier_max' => $palier]);
    app()->forgetInstance(GardeChauffe::class);

    return app(GardeChauffe::class);
}

/** Trois rebonds durs ce jour sur le domaine : le frein de domaine doit jouer. */
function raRebonds(string $ws, string $domaine = RA_DOM, int $jour = 0): void
{
    for ($i = 1; $i <= 3; $i++) {
        app(DepotChauffe::class)->compterRetour($ws, "r-{$domaine}-{$jour}-{$i}", 'rebonds_durs', raJour($jour), 'gmail', $domaine);
    }
}

/** @return list<object> */
function raReculs(string $ws): array
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_chauffe_reculs')->where('workspace_id', $ws)->orderBy('id')->get()->all());
}

/** @return list<object> */
function raJournal(string $ws): array
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'chauffe_recul_auto')->orderBy('id')->get()->all());
}

function raPause(string $ws, string $domaine = RA_DOM): ?string
{
    return app(DepotChauffe::class)->domaineEnPause($ws, $domaine);
}

function raPlafond(GardeChauffe $g, string $ws, string $boite): int
{
    return $g->limites($ws, $boite, 'b1@' . RA_DOM, raJour(), 0, 0.5)['domaine'];
}

test('palier_3_aucun_recul : au réglage 3, le frein pose la pause et rien d\'autre', function () {
    $ws = raEspace();
    raBoites($ws, 55);
    raRebonds($ws);
    expect(raGarde($ws, 3)->evaluerDomaines($ws, raJour()))->toBe([RA_DOM])
        ->and(raPause($ws))->not->toBeNull()
        ->and(raReculs($ws))->toBe([])
        ->and(raJournal($ws))->toBe([]);
});

test('recul_journalise : auteur automatique, le plafond baisse et la pause reste', function () {
    $ws = raEspace();
    $ids = raBoites($ws, 55);
    $g = raGarde($ws, 12);
    expect(raPlafond($g, $ws, $ids[0]))->toBe(500);
    raRebonds($ws);
    expect($g->evaluerDomaines($ws, raJour()))->toBe([RA_DOM]);

    $reculs = raReculs($ws);
    expect($reculs)->toHaveCount(1)
        ->and($reculs[0]->ressource_type)->toBe('domaine')
        ->and($reculs[0]->ressource)->toBe(RA_DOM)
        ->and($reculs[0]->auteur)->toBe('automatique')
        ->and((string) $reculs[0]->date_recul)->toBe('2026-11-10');
    $journal = raJournal($ws);
    expect($journal)->toHaveCount(1)
        ->and($journal[0]->auteur)->toBe('automatique')
        ->and(json_decode((string) $journal[0]->details, true))->toEqual(['domaine' => RA_DOM, 'motif' => raPause($ws)])
        ->and(raPlafond($g, $ws, $ids[0]))->toBe(250)
        ->and(raPause($ws))->not->toBeNull();
});

test('un_seul_recul_par_jour : pause levée puis reposée le même jour = un recul ; le lendemain = un autre', function () {
    $ws = raEspace();
    raBoites($ws, 55);
    $g = raGarde($ws, 12);
    raRebonds($ws);
    $g->evaluerDomaines($ws, raJour());
    $g->evaluerDomaines($ws, raJour()); // pause déjà active : rien de plus
    expect(app(DepotChauffe::class)->leverPauseDomaine($ws, RA_DOM, 'test', raJour()))->toBeTrue()
        ->and($g->evaluerDomaines($ws, raJour()))->toBe([RA_DOM])
        ->and(raReculs($ws))->toHaveCount(1)
        ->and(raJournal($ws))->toHaveCount(1);

    Carbon::setTestNow(Carbon::parse('2026-11-11 11:00:00', 'UTC'));
    app(DepotChauffe::class)->leverPauseDomaine($ws, RA_DOM, 'test', raJour(1));
    raRebonds($ws, jour: 1);
    expect($g->evaluerDomaines($ws, raJour(1)))->toBe([RA_DOM])
        ->and(raReculs($ws))->toHaveCount(2)
        ->and(raJournal($ws))->toHaveCount(2);
});

test('en_p1_pas_d_erreur_et_pause_gardee', function () {
    $ws = raEspace();
    raBoites($ws, 0);
    raRebonds($ws);
    expect(raGarde($ws, 12)->evaluerDomaines($ws, raJour()))->toBe([RA_DOM])
        ->and(raPause($ws))->not->toBeNull()
        ->and(raReculs($ws))->toBe([])
        ->and(raJournal($ws))->toBe([]);
});

test('autre_domaine_intact', function () {
    $ws = raEspace();
    raBoites($ws, 55);
    raBoites($ws, 55, 'b.example.test');
    raRebonds($ws);
    expect(raGarde($ws, 12)->evaluerDomaines($ws, raJour()))->toBe([RA_DOM])
        ->and(array_column(raReculs($ws), 'ressource'))->toBe([RA_DOM])
        ->and(raPause($ws, 'b.example.test'))->toBeNull();
});

test('indésirable chez un témoin du domaine : même frein, même recul', function () {
    $ws = raEspace();
    raBoites($ws, 55);
    expect(raGarde($ws, 12)->indesirableTemoinDomaine($ws, 'A.example.test', raJour()))->toBeTrue()
        ->and(array_column(raReculs($ws), 'ressource'))->toBe([RA_DOM]);
});

test('une pause demandée à la main (hors frein) ne fait pas reculer', function () {
    $ws = raEspace();
    raBoites($ws, 55);
    raGarde($ws, 12);
    app(DepotChauffe::class)->pauseDomaine($ws, RA_DOM, 'Pause demandée par le propriétaire', 'test', raJour());
    expect(raReculs($ws))->toBe([]);
});

test('réglage au-dessus de 3 mais relèvement pas encore journalisé : le recul joue quand même (le plus strict)', function () {
    $ws = raEspace();
    raBoites($ws, 55);
    raRebonds($ws);
    config(['envoi.chauffe_palier_max' => 8]);
    app()->forgetInstance(GardeChauffe::class);
    app(GardeChauffe::class)->evaluerDomaines($ws, raJour());
    expect(raReculs($ws))->toHaveCount(1);
});

test('échec de l\'écriture du recul : la pause est gardée, les autres domaines sont évalués, aucun recul sans trace', function () {
    $ws = raEspace();
    raBoites($ws, 55);
    raBoites($ws, 55, 'b.example.test');
    raRebonds($ws);
    raRebonds($ws, 'b.example.test');
    DB::listen(function ($q): void {
        if (str_starts_with($q->sql, 'insert into "envoi_journal_commandes"') && in_array('chauffe_recul_auto', $q->bindings, true)) {
            throw new RuntimeException('écriture refusée (essai)');
        }
    });
    expect(raGarde($ws, 12)->evaluerDomaines($ws, raJour()))->toBe([RA_DOM, 'b.example.test'])
        ->and(raPause($ws))->not->toBeNull()
        ->and(raPause($ws, 'b.example.test'))->not->toBeNull()
        ->and(raReculs($ws))->toBe([]);
});

/** @return array{boite: int, domaine: int} */
function raLimites(GardeChauffe $g, string $ws, string $boite): array
{
    return $g->limites($ws, $boite, 'b1@' . RA_DOM, raJour(), 0, 0.5);
}

/** 17 veilles : domaine et boîtes au quatrième palier ; puis frein, donc recul au troisième. */
test('recul du quatrième au troisième palier : le quota par boîte ne monte jamais', function (int $nombre, int $attendu) {
    $ws = raEspace();
    $ids = raBoites($ws, 17, nombre: $nombre);
    $g = raGarde($ws, 12);
    $avant = raLimites($g, $ws, $ids[0]);
    expect($avant['boite'])->toBe($attendu)->and($avant['domaine'])->toBe(100);

    raRebonds($ws);
    expect($g->evaluerDomaines($ws, raJour()))->toBe([RA_DOM])
        ->and(raReculs($ws))->toHaveCount(1);

    $apres = raLimites($g, $ws, $ids[0]);
    expect($apres['boite'])->toBeLessThanOrEqual($avant['boite'])
        ->and($apres['domaine'])->toBeLessThanOrEqual($avant['domaine']);
})->with(['5 boîtes' => [5, 20], '10 boîtes' => [10, 10]]);

test('témoin à 4 boîtes : après le recul, la boîte garde les 25 du troisième palier', function () {
    $ws = raEspace();
    $ids = raBoites($ws, 17);
    $g = raGarde($ws, 12);
    expect(raLimites($g, $ws, $ids[0]))->toBe(['boite' => 25, 'domaine' => 100]);
    raRebonds($ws);
    $g->evaluerDomaines($ws, raJour());
    expect(raReculs($ws))->toHaveCount(1)
        ->and(raLimites($g, $ws, $ids[0]))->toBe(['boite' => 25, 'domaine' => 50]);
});

test('témoin au palier maximal 3 : 10 boîtes, quotas inchangés', function () {
    $ws = raEspace();
    $ids = raBoites($ws, 17, nombre: 10);
    expect(raLimites(raGarde($ws, 3), $ws, $ids[0]))->toBe(['boite' => 25, 'domaine' => 75]);
});
