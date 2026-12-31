<?php

use App\Envoi\Chauffe\BudgetChauffe;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\PlafondsChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\EmpreinteTemoin;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\EspaceValide;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * Palier maximal de chauffe réglable côté serveur (défaut 3 = comportement inchangé) et plafond d'IP permanent au-dessus.
 * La garde est prise au conteneur : le réglage passe par la configuration, comme en service. Données fictives.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-10 11:00:00', 'UTC'));
    config(['envoi.cle_empreinte' => 'cle-de-test-seulement']);
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire(['example.test' => 'gmail']));
});

afterEach(fn () => Carbon::setTestNow());

function pmJour(int $avant = 0): DateTimeImmutable
{
    return (new DateTimeImmutable('2026-11-10', new DateTimeZone('Europe/Paris')))->modify("-{$avant} days");
}

function pmMaintenant(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-11-10 12:00:00', new DateTimeZone('Europe/Paris'));
}

function pmEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Pm', 'slug' => 'pm-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    AccordFeuVert::sortirDesTemoins($id);
    AccordFeuVert::famillesMesurees($id, pmMaintenant()); // ces essais portent sur les quotas, pas sur la mesure des témoins
    WorkspaceContext::run($id, fn () => DB::table('envoi_journal_commandes')->insert([
        'workspace_id' => $id, 'commande' => 'tableau_valide', 'auteur' => 'test', 'details' => '{}', 'jour' => '2026-11-10', 'cree_le' => '2026-11-10 08:00:00+01',
    ]));

    return $id;
}

/** Boîte `$local@$domaine` avec `$jours` veilles consécutives à `$parJour` envois. */
function pmBoite(string $ws, string $local, string $domaine = 'dom.example.test', int $jours = 0, int $parJour = 150): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::run($ws, fn () => DB::table('envoi_boites')->insert([
        'id' => $id, 'workspace_id' => $ws, 'adresse' => "{$local}@{$domaine}", 'hote' => 'smtp.example.test', 'port' => 587,
        'identifiants_chiffres' => 'chiffre-de-test',
    ]));
    for ($i = 1; $i <= $jours; $i++) {
        app(DepotChauffe::class)->incrementer($ws, $id, pmJour($i), 'autre', 'envoyes', $parJour);
    }

    return $id;
}

/** @return list<string> $n boîtes du domaine, chacune avec la même histoire */
function pmBoites(string $ws, int $n, int $jours, string $domaine = 'dom.example.test'): array
{
    $ids = [];
    for ($i = 1; $i <= $n; $i++) {
        $ids[] = pmBoite($ws, "b{$i}", $domaine, $jours);
    }

    return $ids;
}

function pmNoter(string $ws, string $boite, int $n): void
{
    app(DepotChauffe::class)->incrementer($ws, $boite, pmJour(), 'autre', 'envoyes', $n);
}

function pmIp(string $ws, string $domaine, string $ip = '10.0.0.1'): void
{
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $domaine, 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
    $depot = app(DepotIps::class);
    if (! in_array($ip, $depot->ipsParFlux($ws)['prospection'], true)) {
        $depot->ajouter($ws, $ip, 'prospection', 'test');
    }
    $depot->lier($ws, $domaine, $ip, 'test');
}

function pmIpNoter(string $ws, int $n, int $avant = 0): void
{
    app(DepotChauffe::class)->incrementer($ws, '10.0.0.1', pmJour($avant), 'autre', 'envoyes', $n, BudgetChauffe::RESSOURCE_IP);
}

function pmRecul(string $ws, string $domaine): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_chauffe_reculs')->insert([
        'workspace_id' => $ws, 'ressource_type' => 'domaine', 'ressource' => $domaine, 'motif' => 'test', 'auteur' => 'test', 'date_recul' => '2026-11-10',
    ]));
}

function pmGarde(mixed $palier): GardeChauffe
{
    config(['envoi.chauffe_palier_max' => $palier]);
    app()->forgetInstance(GardeChauffe::class);
    $garde = app(GardeChauffe::class);
    $garde->battre(pmMaintenant());

    return $garde;
}

/** @param array{boite: int, domaine: int, ip?: int} $enCours */
function pmRefus(GardeChauffe $garde, string $ws, string $adresse, array $enCours = ['boite' => 0, 'domaine' => 0]): ?string
{
    return $garde->refus(new MessageAEnvoyer($ws, 'x@example.test', $adresse, 'S', 'C', (string) Str::uuid()), pmJour(), pmMaintenant(), 'gmail', $enCours);
}

/** La boîte s'arrête exactement à `$quota` : n-1 envois notés passent, le suivant non. */
function pmBoiteVaut(GardeChauffe $garde, string $ws, string $boite, string $adresse, int $quota): void
{
    pmNoter($ws, $boite, $quota - 1);
    expect(pmRefus($garde, $ws, $adresse))->toBeNull();
    pmNoter($ws, $boite, 1);
    expect(pmRefus($garde, $ws, $adresse))->toBe(GardeChauffe::QUOTA_ATTEINT);
}

/** Le domaine s'arrête exactement à `$quota`, compté sur les AUTRES boîtes que celle qui envoie. */
function pmDomaineVaut(GardeChauffe $garde, string $ws, string $autre, string $adresse, int $quota): void
{
    pmNoter($ws, $autre, $quota - 1);
    expect(pmRefus($garde, $ws, $adresse))->toBeNull();
    pmNoter($ws, $autre, 1);
    expect(pmRefus($garde, $ws, $adresse))->toBe(GardeChauffe::QUOTA_DOMAINE_ATTEINT);
}

const PM_A = 'b1@dom.example.test';

test('defaut_10_18_25_et_75 : sans réglage, quotas par boîte inchangés', function (int $veilles, int $quota) {
    $ws = pmEspace();
    [$b] = pmBoites($ws, 1, $veilles);
    pmBoiteVaut(pmGarde(3), $ws, $b, PM_A, $quota);
})->with([[0, 10], [5, 18], [10, 25], [79, 25]]);

test('defaut_10_18_25_et_75 : domaine à 75 et aucun plafond d\'IP sans recul', function () {
    $ws = pmEspace();
    $ids = pmBoites($ws, 4, 79);
    pmIp($ws, 'dom.example.test');
    pmIpNoter($ws, 5000);
    pmDomaineVaut(pmGarde(3), $ws, $ids[1], PM_A, 75);
});

test('palier_8_jour_40_domaine_300_boite_75', function () {
    $ws = pmEspace();
    $ids = pmBoites($ws, 4, 39);
    $g = pmGardeRelevee($ws, 8);
    pmBoiteVaut($g, $ws, $ids[0], PM_A, 75);
    pmDomaineVaut($g, $ws, $ids[2], 'b2@dom.example.test', 300 - 75);
});

test('palier_12_jour_56_domaine_500_boite_125', function () {
    $ws = pmEspace();
    $ids = pmBoites($ws, 4, 55);
    $g = pmGardeRelevee($ws, 12);
    pmBoiteVaut($g, $ws, $ids[0], PM_A, 125);
    pmDomaineVaut($g, $ws, $ids[2], 'b2@dom.example.test', 500 - 125);
});

test('cinquieme_boite_toujours_500', function () {
    $ws = pmEspace();
    $ids = pmBoites($ws, 5, 55);
    $g = pmGardeRelevee($ws, 12);
    pmBoiteVaut($g, $ws, $ids[0], PM_A, 100);
    pmDomaineVaut($g, $ws, $ids[2], 'b2@dom.example.test', 500 - 100);
});

test('boite_neuve_10 : sur un domaine ancien, la boîte neuve reste à 10', function () {
    $ws = pmEspace();
    pmBoites($ws, 4, 55);
    $neuve = pmBoite($ws, 'neuve');
    pmBoiteVaut(pmGardeRelevee($ws, 12), $ws, $neuve, 'neuve@dom.example.test', 10);
});

test('ip_jeune_freine_quatre_domaines', function () {
    $ws = pmEspace();
    foreach (['a', 'b', 'c', 'd'] as $d) {
        pmBoites($ws, 1, 55, "{$d}.example.test");
        pmIp($ws, "{$d}.example.test");
    }
    $g = pmGardeRelevee($ws, 12);
    pmIpNoter($ws, 19);
    expect(pmRefus($g, $ws, 'b1@a.example.test'))->toBeNull();
    pmIpNoter($ws, 1);
    foreach (['a', 'b', 'c', 'd'] as $d) {
        expect(pmRefus($g, $ws, "b1@{$d}.example.test"))->toBe(GardeChauffe::QUOTA_IP_ATTEINT);
    }
});

test('ip_jeune : une réservation en vol compte sur le plafond permanent de l\'IP', function () {
    $ws = pmEspace();
    pmBoites($ws, 1, 55, 'a.example.test');
    pmIp($ws, 'a.example.test');
    $g = pmGardeRelevee($ws, 12);
    pmIpNoter($ws, 19);
    expect(pmRefus($g, $ws, 'b1@a.example.test', ['boite' => 0, 'domaine' => 0, 'ip' => 0]))->toBeNull()
        ->and(pmRefus($g, $ws, 'b1@a.example.test', ['boite' => 0, 'domaine' => 0, 'ip' => 1]))->toBe(GardeChauffe::QUOTA_IP_ATTEINT);
});

test('plainte_tient_le_palier', function (int $veilles, int $ilya, int $tenu) {
    $ws = pmEspace();
    $ids = pmBoites($ws, 4, $veilles);
    app(DepotChauffe::class)->incrementer($ws, $ids[0], pmJour($ilya), 'autre', 'plaintes');
    pmDomaineVaut(pmGardeRelevee($ws, 12), $ws, $ids[1], PM_A, $tenu);
})->with([
    'P7 tenu (jour 41)' => [40, 6, 250],
    'P9 tenu (jour 48)' => [47, 5, 350],
]);

test('un recul agit sous le palier maximal, même après une longue histoire', function (int $palier, int $avant, int $apres) {
    $ws = pmEspace();
    $ids = pmBoites($ws, 4, 70);
    $g = pmGardeRelevee($ws, $palier);
    pmNoter($ws, $ids[1], $apres);
    expect(pmRefus($g, $ws, PM_A))->toBeNull();
    pmRecul($ws, 'dom.example.test');
    expect($apres)->toBeLessThan($avant)->and(pmRefus($g, $ws, PM_A))->toBe(GardeChauffe::QUOTA_DOMAINE_ATTEINT);
})->with([[5, 150, 100], [12, 500, 250]]);

test('au-delà de P8, un jour ne compte qu\'à la moitié du palier réel', function () {
    $ws = pmEspace();
    $ids = pmBoites($ws, 1, 0);
    $depot = app(DepotChauffe::class);
    for ($i = 1; $i <= 60; $i++) {
        // 40 jours pleins puis 20 jours à 160 : sous la moitié de 350, ils ne font pas monter au-delà de P9.
        $depot->incrementer($ws, $ids[0], pmJour($i), 'autre', 'envoyes', $i > 20 ? 600 : 160);
    }
    $autre = pmBoite($ws, 'b2');
    pmDomaineVaut(pmGardeRelevee($ws, 12), $ws, $autre, PM_A, 350);
});

test('abc_zero_et_99_bornes : valeur illisible ou hors bornes = 3', function (mixed $valeur, int $attendu) {
    config(['envoi.chauffe_palier_max' => $valeur]);
    expect(PlafondsChauffe::palierMax())->toBe($attendu);
})->with([
    ['abc', 3], [0, 3], [99, 3], [2, 3], [13, 3], [-5, 3], ['8.5', 3], ['8abc', 3], [' ', 3], [null, 3], [true, 3], [8.0, 3],
    [3, 3], [4, 4], ['8', 8], [12, 12],
]);

test('le changement du réglage est journalisé une seule fois, avec la valeur avant et après', function () {
    $ws = pmEspace();
    $lignes = fn () => WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)
        ->where('commande', 'chauffe_palier_max')->orderBy('id')->get(['details', 'auteur']))->map(fn ($l) => json_decode((string) $l->details, true))->all();
    pmGarde(3)->evaluer($ws, pmMaintenant());
    expect($lignes())->toBe([]);
    pmGarde(8)->evaluer($ws, pmMaintenant());
    pmGarde(8)->evaluer($ws, pmMaintenant());
    expect($lignes())->toHaveCount(1)->and($lignes()[0])->toEqual(['avant' => 3, 'apres' => 8]);
    pmGarde(3)->evaluer($ws, pmMaintenant());
    pmGarde('abc')->evaluer($ws, pmMaintenant());
    expect($lignes())->toHaveCount(2)->and($lignes()[1])->toEqual(['avant' => 8, 'apres' => 3]);
});

/** Ligne de journal d'un changement de palier (celle qu'écrit la commande des freins). */
function pmReleve(string $ws, int $apres, string $jour = '2026-01-01', int $avant = 3, ?string $details = null): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->insert([
        'workspace_id' => $ws, 'commande' => 'chauffe_palier_max', 'auteur' => 'test', 'jour' => $jour,
        'details' => $details ?? json_encode(['avant' => $avant, 'apres' => $apres]),
    ]));
}

/** Garde sur un espace dont le relèvement à `$palier` est journalisé avant toute l'histoire de chauffe. */
function pmGardeRelevee(string $ws, int $palier): GardeChauffe
{
    pmReleve($ws, $palier);

    return pmGarde($palier);
}

/** Plafond du jour du domaine (frein humain au repos). */
function pmPlafond(GardeChauffe $g, string $ws, string $boite, DateTimeImmutable $jour, string $adresse = PM_A): int
{
    return $g->limites($ws, $boite, $adresse, $jour, 0, 0.5)['domaine'];
}

/**
 * Envoie au plafond jour après jour à partir d'aujourd'hui.
 *
 * @param  list<string>  $ids  boîtes b1, b2… du domaine
 * @return list<int> plafond du domaine, un par jour
 */
function pmMontee(GardeChauffe $g, string $ws, array $ids, int $jours): array
{
    $plafonds = [];
    for ($d = 0; $d < $jours; $d++) {
        $jour = pmJour()->modify("+{$d} days");
        Carbon::setTestNow(Carbon::parse($jour->format('Y-m-d') . ' 11:00:00', 'UTC')); // l'horloge avance : la base refuse le futur
        $plafonds[] = $p = pmPlafond($g, $ws, $ids[0], $jour);
        foreach ($ids as $i => $id) {
            $n = min($g->limites($ws, $id, 'b' . ($i + 1) . '@dom.example.test', $jour, 0, 0.5)['boite'], intdiv($p, count($ids)));
            app(DepotChauffe::class)->incrementer($ws, $id, $jour, 'autre', 'envoyes', $n);
        }
    }

    return $plafonds;
}

test('releve_jamais_de_saut : 25 veilles à 75 puis réglage à 12 => 100 au plus, puis palier par palier', function () {
    $ws = pmEspace();
    $ids = [pmBoite($ws, 'b1', jours: 25, parJour: 25), pmBoite($ws, 'b2', jours: 25, parJour: 25), pmBoite($ws, 'b3', jours: 25, parJour: 25)];
    $g = pmGarde(12);
    $g->evaluer($ws, pmMaintenant()); // le relèvement est journalisé ce jour
    $plafonds = pmMontee($g, $ws, $ids, 50);
    expect($plafonds[0])->toBeLessThanOrEqual(100)
        ->and(array_values(array_unique($plafonds)))->toBe([75, 100, 150, 200, 250, 300, 350, 400, 450, 500]);
    foreach ([100, 150, 200, 250, 300, 350, 400, 450] as $cran) {
        expect(count(array_keys($plafonds, $cran, true)))->toBe(5);
    }
});

test('retour à 3 puis remontée : la montée repart du palier 3', function () {
    $ws = pmEspace();
    $ids = pmBoites($ws, 4, 55);
    expect(pmPlafond(pmGardeRelevee($ws, 8), $ws, $ids[0], pmJour()))->toBe(300);
    pmGarde(3)->evaluer($ws, pmMaintenant());
    $g = pmGarde(8);
    $g->evaluer($ws, pmMaintenant());
    expect(pmPlafond($g, $ws, $ids[0], pmJour()))->toBe(75)
        ->and(array_slice(array_values(array_unique(pmMontee($g, $ws, $ids, 20))), 0, 4))->toBe([75, 100, 150, 200]);
});

test('boîte à 15 veilles sur un domaine au palier 12 : sa propre courbe tient, 50', function () {
    $ws = pmEspace();
    pmBoites($ws, 3, 55);
    $recente = pmBoite($ws, 'recente', jours: 15);
    pmBoiteVaut(pmGardeRelevee($ws, 12), $ws, $recente, 'recente@dom.example.test', 50);
});

test('au moindre doute sur le journal, volumes du palier 3', function (array $lignes) {
    $ws = pmEspace();
    $ids = pmBoites($ws, 4, 55);
    pmIp($ws, 'dom.example.test');
    pmIpNoter($ws, 5000);
    foreach ($lignes as $l) {
        pmReleve($ws, ...$l);
    }
    pmDomaineVaut(pmGarde(12), $ws, $ids[1], PM_A, 75);
})->with([
    'journal absent' => [[]],
    'details illisibles' => [[['apres' => 12, 'details' => 'pas du json']]],
    'dernière ligne différente du réglage' => [[['apres' => 8]]],
    'date dans le futur' => [[['apres' => 12, 'jour' => '2026-11-11']]],
    'chaîne incohérente' => [[['apres' => 12], ['apres' => 12, 'avant' => 13]]],
    'baisse sans relèvement connu' => [[['apres' => 12, 'avant' => 8, 'details' => '{"avant":13,"apres":12}']]],
]);

test('le journal d\'un autre espace ne relève rien ici', function () {
    $autre = pmEspace();
    pmReleve($autre, 12);
    $ws = pmEspace();
    $ids = pmBoites($ws, 4, 55);
    expect(pmPlafond(pmGarde(12), $ws, $ids[0], pmJour()))->toBe(75);
});

test('le journal du palier est lu une seule fois par passage, et jamais au défaut', function (int $palier, int $attendues) {
    $ws = pmEspace();
    $ids = pmBoites($ws, 4, 55);
    pmReleve($ws, 12);
    $g = pmGarde($palier);
    $lectures = 0;
    DB::listen(function ($q) use (&$lectures): void {
        $lectures += (int) (str_starts_with($q->sql, 'select') && in_array('chauffe_palier_max', $q->bindings, true));
    });
    for ($i = 0; $i < 3; $i++) {
        pmRefus($g, $ws, PM_A);
    }
    expect($lectures)->toBe($attendues);
})->with([[3, 0], [12, 1]]);

test('échec de l\'écriture au journal du palier : les freins sont quand même évalués', function () {
    $ws = pmEspace();
    $ids = pmBoites($ws, 1, 0);
    $depot = app(DepotChauffe::class);
    $depot->incrementer($ws, $ids[0], pmJour(), 'autre', 'envoyes', 100);
    $depot->incrementer($ws, $ids[0], pmJour(), 'autre', 'rebonds_durs', 50);
    DB::listen(function ($q): void {
        if (str_starts_with($q->sql, 'insert into "envoi_journal_commandes"') && in_array('chauffe_palier_max', $q->bindings, true)) {
            throw new RuntimeException('écriture refusée (essai)');
        }
    });
    expect(pmGarde(8)->evaluer($ws, pmMaintenant()))->not->toBe([]);
});

// ── Deux processus PHP réels, IP neuve sans aucun recul : seul le plafond permanent peut les départager ─────────────

const PM_OUVRIER = <<<'PHP'
<?php
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\PasserelleLocale;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tests\Support\ServeurAvantInjection;

require $argv[1] . '/tests/Support/garde_environnement_ouvrier.php';
require $argv[1] . '/vendor/autoload.php';
$app = require $argv[1] . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[, , $ws, $jour, $cle, $depart, $domaine] = $argv;
while (microtime(true) < (float) $depart) {
    usleep(500);
}
foreach (['envoi_sante_battement', 'envoi_boites', 'envoi_chauffe_jours', 'envoi_chauffe_reculs', 'envoi_ips', 'envoi_domaines'] as $t) {
    DB::statement("CREATE TEMP TABLE {$t} (LIKE public.{$t} INCLUDING ALL)");
}
$ip = Uuid::uuid5(Uuid::NAMESPACE_DNS, 'ip.' . $ws)->toString();
DB::statement("INSERT INTO envoi_ips (id, workspace_id, ref, flux, auteur) VALUES (?, ?, '10.0.0.1', 'prospection', 'test')", [$ip, $ws]);
DB::statement("INSERT INTO envoi_domaines (id, workspace_id, nom, achete_le, ip_id) VALUES (1, ?, ?, '2026-01-01', ?)", [$ws, $domaine, $ip]);
DB::statement("INSERT INTO envoi_boites (id, workspace_id, adresse, hote, port, identifiants_chiffres) VALUES (?, ?, ?, 'smtp.example.test', 587, 'chiffre-de-test')", [Uuid::uuid4()->toString(), $ws, "a@{$domaine}"]);
DB::statement("INSERT INTO envoi_chauffe_jours (workspace_id, boite, jour, fournisseur, envoyes, ressource_type) VALUES (?, 'ip:10.0.0.1', ?, 'autre', 19, 'ip')", [$ws, $jour]);
// L'envoi « dure » : la réservation est validée mais pas notée pendant que l'autre ouvrier passe ses portes. Sans cela, l'essai dépend du hasard :
// `envoi_chauffe_jours` est propre à chaque ouvrier, celui qui arrive après la note de l'autre ne la verrait pas.
$serveur = new ServeurAvantInjection(new FauxServeurEnvoi, static fn () => usleep(1_500_000));
$maintenant = new DateTimeImmutable($jour . ' 10:00:00', new DateTimeZone('Europe/Paris'));
$garde = new GardeChauffe(new DepotChauffe, new DepotSocleDb, new ResolveurEnMemoire(['example.test' => 'gmail']), null, palierMax: 12);
$passerelle = new PasserelleLocale($serveur, new DepotSocleDb, true, 300, fn () => $maintenant, $ws, 300, fn () => WorkspaceContext::current(), $garde);
$passerelle->sante();
$r = WorkspaceContext::run($ws, fn () => $passerelle->injecter(new MessageAEnvoyer($ws, 'temoin@example.test', "a@{$domaine}", 'S', 'C', $cle)));
echo json_encode(['accepte' => $r->accepte]), "\n";
PHP;

test('deux_ouvriers_ne_depassent_pas : IP neuve à 20 dont 19 notés, deux domaines au même instant => un seul passe', function () {
    $owner = DB::connection('pgsql_owner');
    $ws = (string) Str::uuid();
    $owner->table('workspaces')->insert(['id' => $ws, 'name' => 'ConcPm', 'slug' => 'concpm-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $owner->select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', $ws]);
    $owner->table('envoi_temoins')->insert(['workspace_id' => $ws, 'empreinte' => EmpreinteTemoin::calculer('temoin@example.test', 'cle-de-test-pm'), 'libelle' => 'test']);
    $owner->table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => 'chauffe_palier_max', 'auteur' => 'test', 'jour' => '2026-01-01', 'details' => '{"avant":3,"apres":12}']);
    $ouvrier = sys_get_temp_dir() . '/pm-ouvrier.php';
    file_put_contents($ouvrier, PM_OUVRIER);
    try {
        $depart = microtime(true) + 3;
        $env = array_merge(getenv(), ['ENVOI_CLE_EMPREINTE' => 'cle-de-test-pm', 'APP_ENV' => 'testing']);
        $procs = [];
        foreach (['a', 'b'] as $x) {
            $cmd = [PHP_BINARY, $ouvrier, base_path(), $ws, '2026-11-10', "cle-{$x}", (string) $depart, "{$x}.example.test"];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
            expect(is_resource($p))->toBeTrue();
            $procs[] = [$p, $pipes];
        }
        $acceptes = 0;
        foreach ($procs as [$p, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            expect(proc_close($p))->toBe(0, "ouvrier en échec : {$err} {$out}");
            $acceptes += (int) (json_decode(trim($out), true)['accepte'] ?? false);
        }
        expect($acceptes)->toBe(1)
            ->and($owner->table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'injection')->count())->toBe(1);
    } finally {
        EspaceValide::retirer($ws, '2026-11-10');
    }
});
