<?php

/**
 * Mémoire durable des requêtes signées (2/2) : Redis d'abord, la table `canaux_requetes_vues` ensuite, sur les quatre canaux qui gardent
 * une mémoire. Valeurs de fixture seulement. Les canaux sont pris au plus court : une requête ACCEPTÉE y reçoit sa réponse sans rien écrire.
 */

use App\Support\MemoireAntiRejeu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const MDR_FENETRE = 300;
/** canal => [chemin, réponse acceptée, réponse « déjà reçue », réponse « mémoire indisponible »] */
const MDR_CANAUX = [
    'espace-apporteur' => ['/api/internal/espace-apporteur/v1/ping', [200, null], [409, ''], [503, '']],
    'site-sync/gdpr' => ['/api/internal/site-sync/gdpr', [503, 'ingest_disabled'], [401, '{"error":"stale_signature"}'], [503, '{"error":"replay_guard_unavailable"}']],
    'ne-pas-demarcher' => ['/api/internal/ne-pas-demarcher', [503, 'canal_ferme'], [401, '{"error":"stale_signature"}'], [503, '{"error":"replay_guard_unavailable"}']],
    'collecte' => ['/api/internal/collecte/v1/tirer', [503, 'espace_inconnu'], [401, '{"erreur":"non_autorise"}'], [503, '{"erreur":"memoire_indisponible"}']],
];

function mdrSecret(string $emetteur): string
{
    return hash('sha256', 'mdr-fixture-' . $emetteur);
}

function mdrReglages(): array
{
    return [
        'crm.ingest.max_clock_skew_seconds' => MDR_FENETRE, 'crm.ingest.replay_store' => 'array',
        'crm.ingest.enabled' => false, 'crm.ingest.hmac_secret' => mdrSecret('site'), 'crm.ne_pas_demarcher.enabled' => false,
        'crm.espace_apporteur.mode' => 'actif', 'crm.espace_apporteur.entrant_secrets' => 'k1:' . mdrSecret('espace'),
        'crm.collecte.enabled' => true, 'crm.collecte.hmac_secret' => mdrSecret('collecte'), 'crm.collecte.workspace_slug' => 'mdr-absent',
    ];
}

/** @return array{chemin: string, serveur: array<string, string>, corps: string} une même graine rend exactement la même requête */
function mdrRequete(string $canal, string $graine, ?int $ts = null, ?string $chemin = null): array
{
    $chemin ??= MDR_CANAUX[$canal][0];
    $ts ??= time();
    $serveur = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if (in_array($canal, ['site-sync/gdpr', 'ne-pas-demarcher'], true)) {
        $corps = json_encode(['essai' => $graine]);

        return ['chemin' => $chemin, 'corps' => $corps, 'serveur' => $serveur + [
            'HTTP_X_SITE_TIMESTAMP' => (string) $ts, 'HTTP_X_SITE_SIGNATURE' => hash_hmac('sha256', "{$ts}.{$corps}", mdrSecret('site'))]];
    }
    $corps = '{"executeur":"essai"}';
    $nonce = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(hash('md5', $graine), 4));
    $prefixe = $canal === 'collecte' ? 'HTTP_X_COLLECTE_' : 'HTTP_X_ESPACE_';

    return ['chemin' => $chemin, 'corps' => $corps, 'serveur' => $serveur + ['HTTP_X_ESPACE_KID' => 'k1', $prefixe . 'TIMESTAMP' => (string) $ts,
        $prefixe . 'NONCE' => $nonce, $prefixe . 'SIGNATURE' => hash_hmac('sha256', "{$ts}.POST {$chemin}.{$nonce}.{$corps}", mdrSecret($canal === 'collecte' ? 'collecte' : 'espace'))]];
}

function mdrEnvoyer(array $r): TestResponse
{
    return test()->call('POST', $r['chemin'], [], [], [], $r['serveur'], $r['corps']);
}

/** Réponse acceptée : le code et un mot du corps. */
function mdrAcceptee(string $canal, int $code, string $corps): bool
{
    [$attendu, $mot] = MDR_CANAUX[$canal][1];

    return $code === $attendu && ($mot === null || str_contains($corps, $mot));
}

/** Les sous-processus écrivent pour de bon : leurs lignes sont retirées par une connexion hors de la transaction de l'essai. */
function mdrNettoyer(): void
{
    DB::connection('pgsql_owner')->table('canaux_requetes_vues')->delete();
    DB::purge('pgsql_owner');
}

/** Envoie les requêtes EN MÊME TEMPS, chacune dans son processus. @return list<array{role: string, code: int, corps: string}> */
function mdrEnsemble(array ...$requetes): array
{
    $c = config('database.connections.pgsql');
    $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'ENVOI_REEL_ACTIF' => 'false', 'CRM_DB_APP_ROLE_ENABLED' => 'true', 'CACHE_STORE' => 'array',
        'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'], 'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'],
        'DB_PASSWORD' => (string) $c['password'], 'LOG_CHANNEL' => 'null', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync']);
    $ouvriers = [];
    foreach ($requetes as $r) {
        $p = proc_open(
            [PHP_BINARY, base_path('tests/Support/ouvrier_requete_signee.php'), json_encode($r + ['reglages' => mdrReglages()], JSON_THROW_ON_ERROR)],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $tubes,
            base_path(),
            $env,
        );
        $ouvriers[] = [$p, $tubes];
    }
    foreach ($ouvriers as [, $tubes]) {
        expect(fgets($tubes[1]))->toBe("pret\n");
    }
    foreach ($ouvriers as [, $tubes]) {
        fwrite($tubes[0], "partez\n");
    }

    return array_map(function (array $o): array {
        $brut = stream_get_contents($o[1][1]) . stream_get_contents($o[1][2]);
        proc_close($o[0]);

        return json_decode($brut, true) ?? throw new RuntimeException($brut);
    }, $ouvriers);
}

beforeEach(fn () => config(mdrReglages()));

test('requête acceptée, cache vidé, même requête : refusée avec le code habituel', function (string $canal) {
    $requete = mdrRequete($canal, 'a');
    $premiere = mdrEnvoyer($requete);
    expect(mdrAcceptee($canal, $premiere->getStatusCode(), $premiere->getContent()))->toBeTrue($premiere->getContent());

    Cache::store('array')->flush();
    $seconde = mdrEnvoyer($requete);

    expect([$seconde->getStatusCode(), $seconde->getContent()])->toBe(MDR_CANAUX[$canal][2]);
})->with(array_keys(MDR_CANAUX));

test('table ou cache indisponible : 503, jamais un passage', function (string $canal, string $panne) {
    $panne === 'table'
        ? DB::statement('ALTER TABLE canaux_requetes_vues RENAME TO canaux_requetes_vues_absente')
        : config(['crm.ingest.replay_store' => 'magasin-inexistant']);
    $reponse = mdrEnvoyer(mdrRequete($canal, 'a'));
    if ($panne === 'table') {
        DB::statement('ALTER TABLE canaux_requetes_vues_absente RENAME TO canaux_requetes_vues');
    }

    expect([$reponse->getStatusCode(), $reponse->getContent()])->toBe(MDR_CANAUX[$canal][3]);
})->with(array_keys(MDR_CANAUX))->with(['table', 'cache']);

test('deux requêtes différentes passent', function (string $canal) {
    foreach (['a', 'b'] as $graine) {
        $reponse = mdrEnvoyer(mdrRequete($canal, $graine));
        expect(mdrAcceptee($canal, $reponse->getStatusCode(), $reponse->getContent()))->toBeTrue($reponse->getContent());
    }
    expect(DB::table('canaux_requetes_vues')->where('canal', $canal)->count())->toBe(2);
})->with(array_keys(MDR_CANAUX));

test('horodatage en avance : la ligne dure plus que la validité de la requête, et le ménage ne la retire pas', function (string $canal) {
    $ts = time() + MDR_FENETRE - 5;
    $requete = mdrRequete($canal, 'a', $ts);
    $premiere = mdrEnvoyer($requete);
    expect(mdrAcceptee($canal, $premiere->getStatusCode(), $premiere->getContent()))->toBeTrue($premiere->getContent());

    $expire = (int) DB::scalar('SELECT extract(epoch FROM expire_le)::bigint FROM canaux_requetes_vues');
    expect($expire)->toBeGreaterThan($ts + MDR_FENETRE);

    Artisan::call('canaux:requetes-vues-nettoyer');
    $this->travel(3 * MDR_FENETRE)->seconds(); // le cache a expiré ; l'horodatage, lu sur l'horloge réelle, est encore valide
    $seconde = mdrEnvoyer($requete);
    expect([$seconde->getStatusCode(), $seconde->getContent()])->toBe(MDR_CANAUX[$canal][2]);
})->with(array_keys(MDR_CANAUX));

test('deux envois simultanés de la même requête : un seul passe', function (string $canal) {
    $requete = mdrRequete($canal, 'ensemble');
    $rendus = mdrEnsemble($requete, $requete);
    mdrNettoyer();
    $passees = array_filter($rendus, fn (array $r): bool => mdrAcceptee($canal, $r['code'], $r['corps']));
    $refusees = array_filter($rendus, fn (array $r): bool => [$r['code'], $r['corps']] === MDR_CANAUX[$canal][2]);

    expect($rendus[0]['role'])->toBe('axion_app')
        ->and($passees)->toHaveCount(1, json_encode($rendus))
        ->and($refusees)->toHaveCount(1, json_encode($rendus));
})->with(array_keys(MDR_CANAUX));

test('le traitement échoue et annule sa transaction : la requête reste connue', function () {
    $requete = mdrRequete('collecte', 'echec', chemin: '/api/internal/essai-echec');
    $codes = [mdrEnsemble($requete)[0]['code'], mdrEnsemble($requete)[0]['code']];
    mdrNettoyer();

    expect($codes)->toBe([500, 401]);
});

test('la même requête est en cours d’écriture ailleurs : attente courte, puis 503', function () {
    $requete = mdrRequete('collecte', 'verrou');
    $autre = DB::connection('pgsql_owner');
    $autre->beginTransaction();
    $autre->insert("INSERT INTO canaux_requetes_vues VALUES ('collecte', ?, now())", [hash('sha256', $requete['serveur']['HTTP_X_COLLECTE_NONCE'])]);
    $debut = microtime(true);
    $rendu = mdrEnsemble($requete)[0];
    $duree = microtime(true) - $debut;
    $autre->rollBack();
    mdrNettoyer();

    expect([$rendu['code'], $rendu['corps']])->toBe(MDR_CANAUX['collecte'][3])
        ->and($duree)->toBeGreaterThan(0.9)->toBeLessThan(10.0);
});

test('une transaction déjà ouverte ne rendrait pas l’écriture durable : refus hors des essais', function () {
    $avant = app()['env'];
    app()['env'] = 'production';
    try {
        expect(fn () => MemoireAntiRejeu::premiereFois('collecte', 'essai:', hash('sha256', 'a'), 60))->toThrow(LogicException::class);
    } finally {
        app()['env'] = $avant;
    }
    expect(DB::table('canaux_requetes_vues')->count())->toBe(0);
});

test('site-sync, idempotent par event_id, n’écrit rien dans la table', function () {
    mdrEnvoyer(mdrRequete('site-sync/gdpr', 'a', chemin: '/api/internal/site-sync'))->assertStatus(503)->assertJsonPath('error', 'ingest_disabled');

    expect(DB::table('canaux_requetes_vues')->count())->toBe(0);
});

test('le ménage retire seulement les lignes expirées depuis plus d’un jour, par lots bornés', function () {
    $poser = fn (string $graine, string $age) => DB::insert("INSERT INTO canaux_requetes_vues VALUES ('essai', ?, now() - ?::interval)", [hash('sha256', $graine), $age]);
    $poser('valide', '-10 minutes');
    $poser('expiree', '23 hours');
    foreach (range(1, 5) as $i) {
        $poser("vieille{$i}", '25 hours');
    }

    expect(MemoireAntiRejeu::oublierExpirees(lot: 2, lots: 2))->toBe(4)
        ->and(Artisan::call('canaux:requetes-vues-nettoyer'))->toBe(0)
        ->and(DB::table('canaux_requetes_vues')->orderBy('expire_le')->pluck('empreinte')->all())->toBe([hash('sha256', 'expiree'), hash('sha256', 'valide')]);
});
