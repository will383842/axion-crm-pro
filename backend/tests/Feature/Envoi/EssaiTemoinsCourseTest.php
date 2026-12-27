<?php

/**
 * Essai aux témoins : courses entre VRAIS processus (auto-commit, rôle applicatif, RLS réelle), donc pas de RefreshDatabase. Le témoin retiré, la
 * sortie des témoins et « Tout arrêter » passent pendant l'envoi ; aucun message ne part vers une adresse qui n'est plus permise.
 */

use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\JourEnvoi;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\RemplacementTemoin;
use App\Support\WorkspaceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\EspaceTemoins;
use Tests\TestCase;

uses(TestCase::class)->group('envoi');

beforeEach(function () {
    $this->dossier = sys_get_temp_dir() . '/essai-temoins-' . Str::random(12);
    mkdir($this->dossier);
    EspaceTemoins::reglages($this->dossier . '/pki');
    $this->precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');
    $this->ws = EspaceTemoins::creer();
    Artisan::call('envoi:sante');
    $this->attendus = array_map(EspaceTemoins::adresse(...), DepotSocleDb::FOURNISSEURS_TEMOINS);
});

afterEach(function () {
    WorkspaceContext::clear();
    EspaceTemoins::retirer($this->ws);
    DB::setDefaultConnection($this->precedente);
    Carbon::setTestNow();
    array_map(unlink(...), glob($this->dossier . '/*') ?: []);
    rmdir($this->dossier);
});

/** @return array{0: resource, 1: array<int, resource>} */
function etcLancer(object $t, string $commande = 'envoi:temoins-envoyer', string $point = ''): array
{
    $p = proc_open(
        [PHP_BINARY, base_path('tests/Support/essai-temoins-concurrent.php'), json_encode(['dossier' => $t->dossier, 'commande' => $commande, 'point' => $point, 'arguments' => ['workspace' => $t->ws, '--auteur' => 'testeur'] + ($commande === 'envoi:temoins-on' ? ['--motif' => 'Retour de test aux témoins.'] : [])])],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $tubes,
        base_path(),
        array_merge(getenv(), ['APP_ENV' => 'testing', 'ENVOI_REEL_ACTIF' => 'false', 'ENVOI_K1_ACTIF' => 'false']),
    );

    return [$p, $tubes];
}

/** @return array{code: int, sortie: string} */
function etcFinir(array $proc): array
{
    $sortie = stream_get_contents($proc[1][1]);
    $erreur = stream_get_contents($proc[1][2]);
    expect(proc_close($proc[0]))->toBe(0, $sortie . $erreur);
    $lignes = explode("\n", trim((string) $sortie));
    $json = json_decode((string) end($lignes), true);
    expect($json)->toBeArray($sortie . $erreur);

    return $json;
}

/** Lance l'essai, l'arrête au point demandé, joue `$pendant`, le laisse finir. */
function etcPendant(object $t, string $point, Closure $pendant): array
{
    $p = etcLancer($t, point: $point);
    for ($i = 0; $i < 3000 && ! file_exists($t->dossier . '/atteint'); $i++) {
        usleep(10_000);
        clearstatcache();
    }
    expect(file_exists($t->dossier . '/atteint'))->toBeTrue();
    try {
        $pendant();
    } finally {
        touch($t->dossier . '/continuer');
    }

    return etcFinir($p);
}

/** @return list<string> destinataires réellement remis à la passerelle distante */
function etcRecus(object $t): array
{
    return file_exists($t->dossier . '/recus') ? (file($t->dossier . '/recus', FILE_IGNORE_NEW_LINES) ?: []) : [];
}

/** Accord et journées vertes : `envoi:temoins-off` sera acceptée. */
function etcSortiePermise(string $ws): void
{
    AccordFeuVert::poser($ws);
    EspaceTemoins::prouver($ws, 'manuel.arrivee_boite');
    foreach (DepotSocleDb::FOURNISSEURS_TEMOINS as $f) {
        foreach ([0, 1, 2] as $recul) {
            AccordFeuVert::journee($ws, $f, $recul);
        }
    }
}

/** Les points que `etcSortiePermise` laisse rouges (hors arrivée) : sans eux, rien ne part après la sortie. */
function etcProuverLeReste(string $ws): void
{
    foreach (array_diff(EspaceTemoins::NON_PROUVES, ['manuel.arrivee_boite']) as $code) {
        EspaceTemoins::prouver($ws, $code);
    }
}

test('remplacement réussi, hors de toute transaction englobante : `lock_timeout` retrouve sa valeur', function () {
    $reglage = fn (): string => (string) DB::selectOne('SHOW lock_timeout')->lock_timeout;
    $avant = $reglage();
    app(RemplacementTemoin::class)->remplacer($this->ws, 'gmail', 'nouveau@boites.example.test', 'testeur');
    expect(DB::transactionLevel())->toBe(0)->and($reglage())->toBe($avant);
});

test('sans course : les six témoins sont servis sous le rôle applicatif', function () {
    $r = etcFinir(etcLancer($this));
    expect($r['code'])->toBe(0, $r['sortie'])->and(etcRecus($this))->toBe($this->attendus);
});

test('témoin retiré, ou remplacé par une autre boîte, entre la réservation et le dernier contrôle ⇒ rien ne part vers lui', function (bool $remplace) {
    $r = etcPendant($this, 'avant_controle', function () use ($remplace): void {
        $ligne = DB::table('envoi_temoins')->where('workspace_id', $this->ws)->where('fournisseur', 'gmail');
        expect($remplace ? $ligne->update(['empreinte' => EmpreinteTemoin::pourDecision('nouveau@boites.example.test')]) : $ligne->delete())->toBe(1);
        if ($remplace) { // un remplacement complet : l'accès de la nouvelle boîte est déposé et lu
            app(DepotAccesTemoins::class)->poser($this->ws, 'gmail', 'nouveau@boites.example.test', 'mot-de-passe-de-test');
            AccordFeuVert::prouverLectures($this->ws);
        }
    });
    // Retiré : il manque un fournisseur, donc un point du feu vert, et plus personne n'est servi. Remplacé : les cinq autres le sont.
    $servis = $remplace ? array_slice($this->attendus, 1) : [];
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('hors de la liste des témoins')->and(etcRecus($this))->toBe($servis)
        ->and((new DepotSocleDb)->injectesLe($this->ws, JourEnvoi::de()))->toBe(count($servis));
})->with(['retiré' => false, 'remplacé' => true]);

test('temoins-off passée avant le dernier contrôle : l’essai suit le feu vert en entier', function (bool $toutVert) {
    etcSortiePermise($this->ws);
    if ($toutVert) {
        etcProuverLeReste($this->ws);
    }
    $r = etcPendant($this, 'avant_controle', function (): void {
        $off = etcFinir(etcLancer($this, 'envoi:temoins-off'));
        expect($off['code'])->toBe(0, $off['sortie']);
    });
    expect($r['code'])->toBe($toutVert ? 0 : 1, $r['sortie'])->and(etcRecus($this))->toBe($toutVert ? $this->attendus : []);
})->with(['un point rouge : aucun message' => false, 'tout vert : les témoins sont servis' => true]);

test('accord retiré, ou remplacé sans nouvelle sortie, pendant l’essai après l’ouverture ⇒ aucun message', function (string $decision) {
    etcSortiePermise($this->ws);
    etcProuverLeReste($this->ws);
    expect(etcFinir(etcLancer($this, 'envoi:temoins-off'))['code'])->toBe(0);
    $r = etcPendant($this, 'avant_controle', fn () => AccordFeuVert::poser($this->ws, $decision));
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('sans feu vert en vigueur')->and(etcRecus($this))->toBe([]);
})->with(['retiré' => 'retire', 'remplacé' => 'accorde']);

test('temoins-on demandée pendant l’appel attend sa fin ; les témoins restent servis ensuite', function () {
    etcSortiePermise($this->ws);
    etcProuverLeReste($this->ws);
    expect(etcFinir(etcLancer($this, 'envoi:temoins-off'))['code'])->toBe(0);
    $on = null;
    $r = etcPendant($this, 'pendant_appel', function () use (&$on): void {
        $on = etcLancer($this, 'envoi:temoins-on');
        etcAttendre(fn (): bool => DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND NOT granted")->n > 0);
        expect((new DepotSocleDb)->modeTemoins($this->ws))->toBeFalse();
    });
    $sortieOn = etcFinir($on);
    expect($sortieOn['code'])->toBe(0, $sortieOn['sortie'])->and((new DepotSocleDb)->modeTemoins($this->ws))->toBeTrue()->and(etcRecus($this)[0])->toBe($this->attendus[0]);
    etcFinir(etcLancer($this));
    expect(etcRecus($this))->toBe($this->attendus);
});

test('temoins-off demandée pendant l’appel au serveur attend sa fin ; un point rouge retient ensuite les essais', function () {
    etcSortiePermise($this->ws);
    $off = null;
    $r = etcPendant($this, 'pendant_appel', function () use (&$off): void {
        $off = etcLancer($this, 'envoi:temoins-off');
        etcAttendre(fn (): bool => DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE locktype = 'advisory' AND NOT granted")->n > 0); // elle est bien au verrou
        expect((new DepotSocleDb)->modeTemoins($this->ws))->toBeTrue()->and(proc_get_status($off[0])['running'])->toBeTrue();
    });
    $sortieOff = etcFinir($off);
    // PostgreSQL donne le verrou rendu à qui l'attendait : la sortie passe avant le deuxième témoin.
    expect($sortieOff['code'])->toBe(0, $sortieOff['sortie'])->and((new DepotSocleDb)->modeTemoins($this->ws))->toBeFalse()->and($r['code'])->toBe(1)
        ->and(etcRecus($this))->toBe([$this->attendus[0]]);
});

test('un geste sur le feu vert ou les témoins en cours ⇒ l’essai est refusé sans attendre, aucun message', function () {
    $r = null;
    DB::transaction(function () use (&$r): void {
        DecisionFeuVert::verrouiller($this->ws);
        $r = etcFinir(etcLancer($this));
    });
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('geste sur le feu vert')->and(etcRecus($this))->toBe([]);
    expect(etcFinir(etcLancer($this))['code'])->toBe(0); // rien n'est perdu
});

test('« Tout arrêter » avant le dernier contrôle ⇒ aucun message', function () {
    $r = etcPendant($this, 'avant_controle', function (): void {
        $arret = etcFinir(etcLancer($this, 'envoi:tout-arreter'));
        expect($arret['code'])->toBe(0, $arret['sortie']);
    });
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('Tout arrêter')->and(etcRecus($this))->toBe([]);
});

test('« Tout arrêter » pendant l’appel n’attend pas l’essai ; seul le message déjà en route part', function () {
    $r = etcPendant($this, 'pendant_appel', function (): void {
        $arret = etcFinir(etcLancer($this, 'envoi:tout-arreter')); // fini AVANT que l'essai ne reparte
        expect($arret['code'])->toBe(0, $arret['sortie'])->and(etcRecus($this))->toBe([]);
    });
    expect($r['code'])->toBe(1)->and(etcRecus($this))->toBe([$this->attendus[0]]);
});

test('deux essais lancés ensemble ⇒ chaque témoin reçoit au plus un message', function () {
    $p = [etcLancer($this), etcLancer($this)];
    array_map(etcFinir(...), $p);
    etcFinir(etcLancer($this)); // ceux que le verrou a fait refuser
    $recus = etcRecus($this);
    sort($recus);
    $attendus = $this->attendus;
    sort($attendus);
    expect($recus)->toBe($attendus);
});

function etcAttendre(Closure $vrai): void
{
    for ($i = 0; $i < 1500 && ! $vrai(); $i++) {
        usleep(20_000);
    }
    expect($vrai())->toBeTrue();
}
