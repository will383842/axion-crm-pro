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

const RCAUTO_DOM = 'a.example.test';

function rcautoJour(int $decalage = 0): DateTimeImmutable
{
    return (new DateTimeImmutable('2026-11-10 12:00:00', new DateTimeZone('Europe/Paris')))->modify("{$decalage} days");
}

function rcautoEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Ra', 'slug' => 'ra-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    AccordFeuVert::sortirDesTemoins($id);

    return $id;
}

/** `$nombre` boîtes (quatre par défaut) sur le domaine, chacune avec `$veilles` jours à 150 envois. @return list<string> */
function rcautoBoites(string $ws, int $veilles, string $domaine = RCAUTO_DOM, int $nombre = 4): array
{
    $ids = [];
    for ($i = 1; $i <= $nombre; $i++) {
        $ids[] = $id = (string) Str::uuid();
        WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->insert([
            'id' => $id, 'workspace_id' => $ws, 'adresse' => "b{$i}@{$domaine}", 'hote' => 'smtp.example.test', 'port' => 587,
            'identifiants_chiffres' => 'chiffre-de-test',
        ]));
        for ($j = 1; $j <= $veilles; $j++) {
            app(DepotChauffe::class)->incrementer($ws, $id, rcautoJour(-$j), 'autre', 'envoyes', 150);
        }
    }
    // Le domaine n'est mesuré par les freins que s'il a au moins un compteur.
    app(DepotChauffe::class)->incrementer($ws, $ids[0], rcautoJour(), 'autre', 'envoyes', 1);

    return $ids;
}

/** Garde au réglage `$palier` ; au-dessus de 3, le relèvement est journalisé avant toute l'histoire de chauffe. */
function rcautoGarde(string $ws, int $palier): GardeChauffe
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
function rcautoRebonds(string $ws, string $domaine = RCAUTO_DOM, int $jour = 0): void
{
    for ($i = 1; $i <= 3; $i++) {
        app(DepotChauffe::class)->compterRetour($ws, "r-{$domaine}-{$jour}-{$i}", 'rebonds_durs', rcautoJour($jour), 'gmail', $domaine);
    }
}

/** @return list<object> */
function rcautoReculs(string $ws): array
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_chauffe_reculs')->where('workspace_id', $ws)->orderBy('id')->get()->all());
}

/** @return list<object> */
function rcautoJournal(string $ws): array
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'chauffe_recul_auto')->orderBy('id')->get()->all());
}

function rcautoPause(string $ws, string $domaine = RCAUTO_DOM): ?string
{
    return app(DepotChauffe::class)->domaineEnPause($ws, $domaine);
}

function rcautoPlafond(GardeChauffe $g, string $ws, string $boite): int
{
    return $g->limites($ws, $boite, 'b1@' . RCAUTO_DOM, rcautoJour(), 0, 0.5)['domaine'];
}

test('palier_3_aucun_recul : au réglage 3, le frein pose la pause et rien d\'autre', function () {
    $ws = rcautoEspace();
    rcautoBoites($ws, 55);
    rcautoRebonds($ws);
    expect(rcautoGarde($ws, 3)->evaluerDomaines($ws, rcautoJour()))->toBe([RCAUTO_DOM])
        ->and(rcautoPause($ws))->not->toBeNull()
        ->and(rcautoReculs($ws))->toBe([])
        ->and(rcautoJournal($ws))->toBe([]);
});

test('recul_journalise : auteur automatique, le plafond baisse et la pause reste', function () {
    $ws = rcautoEspace();
    $ids = rcautoBoites($ws, 55);
    $g = rcautoGarde($ws, 12);
    expect(rcautoPlafond($g, $ws, $ids[0]))->toBe(500);
    rcautoRebonds($ws);
    expect($g->evaluerDomaines($ws, rcautoJour()))->toBe([RCAUTO_DOM]);

    $reculs = rcautoReculs($ws);
    expect($reculs)->toHaveCount(1)
        ->and($reculs[0]->ressource_type)->toBe('domaine')
        ->and($reculs[0]->ressource)->toBe(RCAUTO_DOM)
        ->and($reculs[0]->auteur)->toBe('automatique')
        ->and((string) $reculs[0]->date_recul)->toBe('2026-11-10');
    $journal = rcautoJournal($ws);
    expect($journal)->toHaveCount(1)
        ->and($journal[0]->auteur)->toBe('automatique')
        ->and(json_decode((string) $journal[0]->details, true))->toEqual(['domaine' => RCAUTO_DOM, 'motif' => rcautoPause($ws)])
        ->and(rcautoPlafond($g, $ws, $ids[0]))->toBe(250)
        ->and(rcautoPause($ws))->not->toBeNull();
});

test('un_seul_recul_par_jour : pause levée puis reposée le même jour = un recul ; le lendemain = un autre', function () {
    $ws = rcautoEspace();
    rcautoBoites($ws, 55);
    $g = rcautoGarde($ws, 12);
    rcautoRebonds($ws);
    $g->evaluerDomaines($ws, rcautoJour());
    $g->evaluerDomaines($ws, rcautoJour()); // pause déjà active : rien de plus
    expect(app(DepotChauffe::class)->leverPauseDomaine($ws, RCAUTO_DOM, 'test', rcautoJour()))->toBeTrue()
        ->and($g->evaluerDomaines($ws, rcautoJour()))->toBe([RCAUTO_DOM])
        ->and(rcautoReculs($ws))->toHaveCount(1)
        ->and(rcautoJournal($ws))->toHaveCount(1);

    Carbon::setTestNow(Carbon::parse('2026-11-11 11:00:00', 'UTC'));
    app(DepotChauffe::class)->leverPauseDomaine($ws, RCAUTO_DOM, 'test', rcautoJour(1));
    rcautoRebonds($ws, jour: 1);
    expect($g->evaluerDomaines($ws, rcautoJour(1)))->toBe([RCAUTO_DOM])
        ->and(rcautoReculs($ws))->toHaveCount(2)
        ->and(rcautoJournal($ws))->toHaveCount(2);
});

test('en_p1_pas_d_erreur_et_pause_gardee', function () {
    $ws = rcautoEspace();
    rcautoBoites($ws, 0);
    rcautoRebonds($ws);
    expect(rcautoGarde($ws, 12)->evaluerDomaines($ws, rcautoJour()))->toBe([RCAUTO_DOM])
        ->and(rcautoPause($ws))->not->toBeNull()
        ->and(rcautoReculs($ws))->toBe([])
        ->and(rcautoJournal($ws))->toBe([]);
});

test('autre_domaine_intact', function () {
    $ws = rcautoEspace();
    rcautoBoites($ws, 55);
    rcautoBoites($ws, 55, 'b.example.test');
    rcautoRebonds($ws);
    expect(rcautoGarde($ws, 12)->evaluerDomaines($ws, rcautoJour()))->toBe([RCAUTO_DOM])
        ->and(array_column(rcautoReculs($ws), 'ressource'))->toBe([RCAUTO_DOM])
        ->and(rcautoPause($ws, 'b.example.test'))->toBeNull();
});

test('indésirable chez un témoin du domaine : même frein, même recul', function () {
    $ws = rcautoEspace();
    rcautoBoites($ws, 55);
    expect(rcautoGarde($ws, 12)->indesirableTemoinDomaine($ws, 'A.example.test', rcautoJour()))->toBeTrue()
        ->and(array_column(rcautoReculs($ws), 'ressource'))->toBe([RCAUTO_DOM]);
});

test('une pause demandée à la main (hors frein) ne fait pas reculer', function () {
    $ws = rcautoEspace();
    rcautoBoites($ws, 55);
    rcautoGarde($ws, 12);
    app(DepotChauffe::class)->pauseDomaine($ws, RCAUTO_DOM, 'Pause demandée par le propriétaire', 'test', rcautoJour());
    expect(rcautoReculs($ws))->toBe([]);
});

test('réglage au-dessus de 3 mais relèvement pas encore journalisé : le recul joue quand même (le plus strict)', function () {
    $ws = rcautoEspace();
    rcautoBoites($ws, 55);
    rcautoRebonds($ws);
    config(['envoi.chauffe_palier_max' => 8]);
    app()->forgetInstance(GardeChauffe::class);
    app(GardeChauffe::class)->evaluerDomaines($ws, rcautoJour());
    expect(rcautoReculs($ws))->toHaveCount(1);
});

test('échec de l\'écriture du recul : la pause est gardée, les autres domaines sont évalués, aucun recul sans trace', function () {
    $ws = rcautoEspace();
    rcautoBoites($ws, 55);
    rcautoBoites($ws, 55, 'b.example.test');
    rcautoRebonds($ws);
    rcautoRebonds($ws, 'b.example.test');
    DB::listen(function ($q): void {
        if (str_starts_with($q->sql, 'insert into "envoi_journal_commandes"') && in_array('chauffe_recul_auto', $q->bindings, true)) {
            throw new RuntimeException('écriture refusée (essai)');
        }
    });
    expect(rcautoGarde($ws, 12)->evaluerDomaines($ws, rcautoJour()))->toBe([RCAUTO_DOM, 'b.example.test'])
        ->and(rcautoPause($ws))->not->toBeNull()
        ->and(rcautoPause($ws, 'b.example.test'))->not->toBeNull()
        ->and(rcautoReculs($ws))->toBe([]);
});

/** @return array{boite: int, domaine: int} */
function rcautoLimites(GardeChauffe $g, string $ws, string $boite): array
{
    return $g->limites($ws, $boite, 'b1@' . RCAUTO_DOM, rcautoJour(), 0, 0.5);
}

/** 17 veilles : domaine et boîtes au quatrième palier ; puis frein, donc recul au troisième. */
test('recul du quatrième au troisième palier : le quota par boîte ne monte jamais', function (int $nombre, int $attendu) {
    $ws = rcautoEspace();
    $ids = rcautoBoites($ws, 17, nombre: $nombre);
    $g = rcautoGarde($ws, 12);
    $avant = rcautoLimites($g, $ws, $ids[0]);
    expect($avant['boite'])->toBe($attendu)->and($avant['domaine'])->toBe(100);

    rcautoRebonds($ws);
    expect($g->evaluerDomaines($ws, rcautoJour()))->toBe([RCAUTO_DOM])
        ->and(rcautoReculs($ws))->toHaveCount(1);

    $apres = rcautoLimites($g, $ws, $ids[0]);
    expect($apres['boite'])->toBeLessThanOrEqual($avant['boite'])
        ->and($apres['domaine'])->toBeLessThanOrEqual($avant['domaine']);
})->with(['5 boîtes' => [5, 20], '10 boîtes' => [10, 10]]);

test('témoin à 4 boîtes : après le recul, la boîte garde les 25 du troisième palier', function () {
    $ws = rcautoEspace();
    $ids = rcautoBoites($ws, 17);
    $g = rcautoGarde($ws, 12);
    expect(rcautoLimites($g, $ws, $ids[0]))->toBe(['boite' => 25, 'domaine' => 100]);
    rcautoRebonds($ws);
    $g->evaluerDomaines($ws, rcautoJour());
    expect(rcautoReculs($ws))->toHaveCount(1)
        ->and(rcautoLimites($g, $ws, $ids[0]))->toBe(['boite' => 25, 'domaine' => 50]);
});

test('témoin au palier maximal 3 : 10 boîtes, quotas inchangés', function () {
    $ws = rcautoEspace();
    $ids = rcautoBoites($ws, 17, nombre: 10);
    expect(rcautoLimites(rcautoGarde($ws, 3), $ws, $ids[0]))->toBe(['boite' => 25, 'domaine' => 75]);
});
