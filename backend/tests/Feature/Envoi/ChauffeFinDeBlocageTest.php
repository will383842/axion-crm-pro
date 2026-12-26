<?php

use App\Envoi\Chauffe\BudgetChauffe;
use App\Envoi\Chauffe\CourbeChauffe;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\DepotIps;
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
 * Fin de blocage sans saut : pendant les 7 jours d'une plainte le compteur est tenu, puis la montée reprend jour par jour.
 * Jamais au-dessus de l'ancien calcul. Au palier maximal 3, rien ne change. Données fictives, aucun envoi.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-10 11:00:00', 'UTC'));
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire(['example.test' => 'gmail']));
});

afterEach(fn () => Carbon::setTestNow());

const FB_DOM = 'fb.example.test';
const FB_IP = '10.0.0.1';

/** Jour civil à `$d` jours d'aujourd'hui ; l'horloge le suit (la base refuse le futur). */
function fbJour(int $d = 0): DateTimeImmutable
{
    return (new DateTimeImmutable('2026-11-10', new DateTimeZone('Europe/Paris')))->modify("{$d} days");
}

function fbHorloge(int $d): void
{
    Carbon::setTestNow(Carbon::parse(fbJour($d)->format('Y-m-d') . ' 11:00:00', 'UTC'));
}

function fbEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Fb', 'slug' => 'fb-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    AccordFeuVert::sortirDesTemoins($id);

    return $id;
}

/** @return list<string> $n boîtes b1… avec `$veilles` jours à `$parJour` envois */
function fbBoites(string $ws, int $n, int $veilles, int $parJour = 38): array
{
    $ids = [];
    for ($i = 1; $i <= $n; $i++) {
        $ids[] = $id = (string) Str::uuid();
        WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->insert([
            'id' => $id, 'workspace_id' => $ws, 'adresse' => "b{$i}@" . FB_DOM, 'hote' => 'smtp.example.test', 'port' => 587,
            'identifiants_chiffres' => 'chiffre-de-test',
        ]));
        for ($j = 1; $j <= $veilles; $j++) {
            app(DepotChauffe::class)->incrementer($ws, $id, fbJour(-$j), 'autre', 'envoyes', $parJour);
        }
    }

    return $ids;
}

function fbPlainte(string $ws, string $boite, int $d): void
{
    app(DepotChauffe::class)->incrementer($ws, $boite, fbJour($d), 'autre', 'plaintes');
}

function fbRecul(string $ws, int $d): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_chauffe_reculs')->insert([
        'workspace_id' => $ws, 'ressource_type' => 'domaine', 'ressource' => FB_DOM, 'motif' => 'test', 'auteur' => 'test', 'date_recul' => fbJour($d)->format('Y-m-d'),
    ]));
}

function fbIp(string $ws): void
{
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => FB_DOM, 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
    $depot = app(DepotIps::class);
    $depot->ajouter($ws, FB_IP, 'prospection', 'test');
    $depot->lier($ws, FB_DOM, FB_IP, 'test');
}

function fbIpNoter(string $ws, int $n, int $d): void
{
    app(DepotChauffe::class)->incrementer($ws, FB_IP, fbJour($d), 'autre', 'envoyes', $n, BudgetChauffe::RESSOURCE_IP);
}

function fbGarde(string $ws, int $palier): GardeChauffe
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

/** @return array{boite: int, domaine: int} */
function fbLimites(GardeChauffe $g, string $ws, string $boite, int $d): array
{
    return $g->limites($ws, $boite, 'b1@' . FB_DOM, fbJour($d), 0, 0.5);
}

/**
 * Envoie au plafond du jour 0 au jour `$jours - 1`, plaintes aux jours `$plaintes`.
 *
 * @param  list<string>  $ids
 * @param  list<int>  $plaintes
 * @return list<array{boite: int, domaine: int}>
 */
function fbMontee(GardeChauffe $g, string $ws, array $ids, int $jours, array $plaintes = []): array
{
    $vus = [];
    for ($d = 0; $d < $jours; $d++) {
        fbHorloge($d);
        if (in_array($d, $plaintes, true)) {
            fbPlainte($ws, $ids[0], $d);
        }
        $vus[] = $l = fbLimites($g, $ws, $ids[0], $d);
        foreach ($ids as $id) {
            app(DepotChauffe::class)->incrementer($ws, $id, fbJour($d), 'autre', 'envoyes', min($l['boite'], intdiv($l['domaine'], count($ids))));
        }
    }

    return $vus;
}

/** @param list<int> $valeurs @return list<array{int, int}> paliers successifs [valeur, nombre de jours] */
function fbSeries(array $valeurs): array
{
    $series = [];
    foreach ($valeurs as $v) {
        if ($series !== [] && $series[count($series) - 1][0] === $v) {
            $series[count($series) - 1][1]++;
        } else {
            $series[] = [$v, 1];
        }
    }

    return $series;
}

test('trois_semaines_de_plaintes_puis_silence_un_seul_palier_a_la_fois', function () {
    $ws = fbEspace();
    $ids = fbBoites($ws, 4, 24);
    $series = fbSeries(array_column(fbMontee(fbGarde($ws, 12), $ws, $ids, 37, [0, 7, 14]), 'domaine'));
    // Tenu à 150 jusqu'au jour 20, puis 150 le premier jour libre, puis un palier tous les 5 jours.
    expect($series)->toBe([[150, 22], [200, 5], [250, 5], [300, 5]]);
});

test('plaintes_repetees_ne_relevent_pas_le_palier', function () {
    $ws = fbEspace();
    $ids = fbBoites($ws, 4, 24);
    $vus = fbMontee(fbGarde($ws, 12), $ws, $ids, 17, [0, 5, 10]);
    expect(array_unique(array_column($vus, 'domaine')))->toBe([150]);
});

test('ip_300_puis_500_cinq_jours', function () {
    $ws = fbEspace();
    $ids = fbBoites($ws, 1, 0);
    fbIp($ws);
    for ($j = 1; $j <= 39; $j++) {
        fbIpNoter($ws, 200, -$j);
    }
    $g = fbGarde($ws, 12);
    $vus = [];
    for ($d = 0; $d < 14; $d++) {
        fbHorloge($d);
        if ($d === 0) {
            fbPlainte($ws, $ids[0], 0);
        }
        $vus[] = $n = (int) $g->limiteIp($ws, FB_IP, fbJour($d), 0.5);
        fbIpNoter($ws, $n, $d);
    }
    expect(fbSeries($vus))->toBe([[300, 8], [500, 5], [750, 1]]);
});

test('boite_10_puis_18_jamais_25 : au-dessus du palier 3, la boîte reste cinq jours à 18', function () {
    $ws = fbEspace();
    $ids = fbBoites($ws, 1, 0);
    $vus = fbMontee(fbGarde($ws, 8), $ws, $ids, 14, [0]);
    expect(fbSeries(array_column($vus, 'boite')))->toBe([[10, 8], [18, 5], [25, 1]]);
});

test('defaut_inchange : au palier maximal 3, la boîte suit exactement l\'ancien calcul, plaintes comprises', function () {
    $ws = fbEspace();
    $ids = fbBoites($ws, 1, 0);
    $vus = fbMontee(fbGarde($ws, 3), $ws, $ids, 14, [0]);
    // Valeurs relevées sur le code d'avant ce lot (le saut 10 → 25 au jour 7 reste : voir ESCALADE dans la PR).
    expect(fbSeries(array_column($vus, 'boite')))->toBe([[10, 7], [18, 3], [25, 4]])
        ->and(array_column($vus, 'domaine'))->toBe(array_map(fn (array $l): int => 3 * $l['boite'], $vus));
});

test('sans_plainte_identique : au palier 12, la montée est celle d\'avant', function () {
    $ws = fbEspace();
    $ids = fbBoites($ws, 4, 24);
    $vus = fbMontee(fbGarde($ws, 12), $ws, $ids, 17);
    expect(fbSeries(array_column($vus, 'domaine')))->toBe([[150, 1], [200, 5], [250, 5], [300, 5], [350, 1]]);
});

/**
 * L'ancien calcul (compteur non tenu, palier de la dernière plainte), refait avec les seules fonctions de la courbe.
 */
function fbAncienJour(string $ws, string $type, string $ressource, DateTimeImmutable $jour, int $palier): int
{
    $depot = app(DepotChauffe::class);
    $releve = new DateTimeImmutable('2026-01-01', new DateTimeZone('Europe/Paris'));
    $reculs = $depot->reculsDe($ws, $type, $ressource, $jour);
    $plainte = $depot->dernierJourPlainte($ws, $jour);
    if ($type === 'boite') {
        $reculs = $depot->reculsDe($ws, BudgetChauffe::RESSOURCE_DOMAINE, FB_DOM, $jour);
        $jours = CourbeChauffe::joursEffectifs($depot->volumesParJour($ws, $ressource, $jour, BudgetChauffe::RESSOURCE_DOMAINE), 0.5, false, $reculs, $releve);
        $jc = min(CourbeChauffe::jourDeChauffeAvecReculs($jours, $reculs, $jour, null, $releve), 5 * $palier);
        $suite = CourbeChauffe::PALIERS_DOMAINE_HAUTS;
        $jp = $plainte === null ? null : CourbeChauffe::jourDeChauffeAvecReculs($jours, $reculs, $plainte, null, $releve);
        $fin = $jp === null || $jp > 35 ? null : (int) (ceil($jp / 5) * 5);

        return $fin === null ? $jc : min($jc, $fin);
    }
    $ip = $type === BudgetChauffe::RESSOURCE_IP;
    $suite = $ip ? CourbeChauffe::PALIERS_IP_HAUTS : CourbeChauffe::PALIERS_DOMAINE_HAUTS;
    $max = CourbeChauffe::dernierJourDuPalier($palier, $suite);
    $total = fn (int $j): int => $ip ? CourbeChauffe::quotaIpHaut($j, 2500) : CourbeChauffe::quotaDomaineHaut($j, 500);
    $jours = CourbeChauffe::joursEffectifsHauts($depot->volumesRessource($ws, $type, $ressource, $jour), 0.5, $reculs, $total, $max, $releve);
    $jc = CourbeChauffe::jourDeChauffeAvecReculs($jours, $reculs, $jour, $max, $releve);
    if ($plainte === null) {
        return $jc;
    }
    $jp = CourbeChauffe::jourDeChauffeAvecReculs($jours, $reculs, $plainte, $max, $releve);
    for ($p = 1; $p < 12; $p++) {
        $fin = CourbeChauffe::dernierJourDuPalier($p, $suite);
        if ($fin !== null && $jp <= $fin) {
            return min($jc, $fin);
        }
    }

    return $jc;
}

test('jamais_au_dessus_de_l_ancien_calcul : grille d\'histoires, plaintes et reculs', function (int $graine) {
    mt_srand($graine);
    $palier = [4, 5, 8, 12][$graine % 4];
    $ws = fbEspace();
    $ids = fbBoites($ws, 4, 0);
    fbIp($ws);
    $debut = -mt_rand(20, 60);
    for ($d = $debut; $d < 0; $d++) {
        if (mt_rand(1, 10) === 1) {
            continue;
        }
        $n = [8, 38, 150][mt_rand(0, 2)];
        foreach ($ids as $id) {
            app(DepotChauffe::class)->incrementer($ws, $id, fbJour($d), 'autre', 'envoyes', $n);
        }
        fbIpNoter($ws, $n * 4, $d);
    }
    foreach (range(1, mt_rand(1, 5)) as $k) {
        fbPlainte($ws, $ids[0], mt_rand($debut, 0));
    }
    foreach (array_unique([mt_rand($debut, 0), mt_rand($debut, 0)]) as $d) {
        fbRecul($ws, $d);
    }
    $g = fbGarde($ws, $palier);
    foreach ([0, 3, 7, 9] as $d) {
        fbHorloge($d);
        $l = fbLimites($g, $ws, $ids[0], $d);
        $dom = fbAncienJour($ws, BudgetChauffe::RESSOURCE_DOMAINE, FB_DOM, fbJour($d), $palier);
        $boite = fbAncienJour($ws, 'boite', $ids[0], fbJour($d), $palier);
        $ip = fbAncienJour($ws, BudgetChauffe::RESSOURCE_IP, FB_IP, fbJour($d), $palier);
        $boiteAvant = min(CourbeChauffe::quotaBoiteEtendu($boite), 150);
        $domaineAvant = $dom > 15 ? CourbeChauffe::quotaDomaineHaut($dom, 500) : 3 * min($boiteAvant, 25);
        expect($l['boite'])->toBeLessThanOrEqual($boiteAvant)
            ->and($l['domaine'])->toBeLessThanOrEqual($domaineAvant)
            ->and((int) $g->limiteIp($ws, FB_IP, fbJour($d), 0.5))->toBeLessThanOrEqual(CourbeChauffe::quotaIpHaut($ip, 2500));
    }
})->with(range(1, 16));

test('plainte_en_p1_puis_recul_jamais_plus_haut_qu_avant', function () {
    $ws = fbEspace();
    $ids = fbBoites($ws, 4, 12);
    fbPlainte($ws, $ids[0], -9); // jour de chauffe 4 (P1)
    fbRecul($ws, -6);            // le compteur non tenu est en P2
    $g = fbGarde($ws, 12);
    $avant = fbAncienJour($ws, 'boite', $ids[0], fbJour(), 12);
    expect(fbLimites($g, $ws, $ids[0], 0)['boite'])->toBeLessThanOrEqual(CourbeChauffe::quotaBoiteEtendu($avant));
});
