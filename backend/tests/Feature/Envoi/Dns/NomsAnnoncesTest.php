<?php

use App\Envoi\Dns\ResolveurDns;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Smtp\ResolveurHote;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Unit\Envoi\Dns\FauxResolveurDns;

uses(TestCase::class, RefreshDatabase::class);

require_once __DIR__ . '/../../../Unit/Envoi/Dns/FauxResolveurDns.php';

/*
 * `envoi:controle-dns` compare le DNS inverse au nom que le serveur d'envoi annonce depuis chaque IP (GET /v1/sante signé). HTTP
 * et DNS simulés : aucun réseau. Deux domaines, deux IP, deux noms.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::now('UTC')->startOfSecond());
    Sleep::fake();
    $this->pki = [];
    foreach (['ca', 'cert', 'cle'] as $n) {
        $this->pki[$n] = (string) tempnam(sys_get_temp_dir(), 'envoi-nom-' . $n);
        file_put_contents($this->pki[$n], "-----BEGIN FAKE-----\n-----END FAKE-----\n");
    }
    config([
        'envoi.reel_actif' => true, 'envoi.k1_actif' => true,
        'envoi.serveur.secrets' => ['srv1' => 'secret-de-test'], 'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test'],
        'envoi.serveur.ca_path' => $this->pki['ca'], 'envoi.serveur.client_cert_path' => $this->pki['cert'], 'envoi.serveur.client_key_path' => $this->pki['cle'],
        'envoi.serveur.tolere_transaction_englobante' => true,
        'envoi.dns.domaines' => [
            'un.example.test' => ['selecteur' => 'sel1', 'helo' => 'mx1.example.test', 'ip' => '192.0.2.10'],
            'deux.example.test' => ['selecteur' => 'sel1', 'helo' => 'mx2.example.test', 'ip' => '192.0.2.11'],
        ],
    ]);
    $this->app->instance(ResolveurHote::class, new class implements ResolveurHote
    {
        public function resoudre(string $hote): array
        {
            return ['93.184.216.34'];
        }
    });
    $dns = FauxResolveurDns::conforme('un.example.test', 'sel1', 'mx1.example.test', '192.0.2.10');
    $deux = FauxResolveurDns::conforme('deux.example.test', 'sel1', 'mx2.example.test', '192.0.2.11');
    foreach (['txt', 'a', 'ptr', 'mx', 'politiques'] as $t) {
        $dns->{$t} += $deux->{$t};
    }
    $this->app->instance(ResolveurDns::class, $dns);

    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'T', 'slug' => 'nom-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    WorkspaceContext::run($this->ws, function (): void {
        DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']);
        foreach (['un.example.test', 'deux.example.test'] as $nom) {
            DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => $nom, 'achete_le' => '2026-01-01']);
        }
    });
    nomsAnnoncesAdaptateur($this->ws, 'kumo');
});

afterEach(function () {
    Carbon::setTestNow();
    foreach ($this->pki as $f) {
        @unlink($f);
    }
});

function nomsAnnoncesAdaptateur(string $ws, string $adaptateur): void
{
    foreach (['un.example.test', 'deux.example.test'] as $nom) {
        WorkspaceContext::run($ws, fn () => DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, $nom, $adaptateur, 'auteur-test']));
    }
}

/** @param ?array<mixed> $noms null : la clé est absente de la réponse */
function nomsAnnoncesSignes(?array $noms): Closure
{
    return function (Request $r) use ($noms) {
        $ws = $r->header('X-Envoi-Workspace')[0];
        $corps = json_encode(['workspace_id' => $ws, 'mesures' => ['horloge_unix' => 1_780_000_000]] + ($noms === null ? [] : ['noms_annonces' => $noms]), JSON_THROW_ON_ERROR);
        $sig = SignatureEnvoi::signer('secret-de-test', SignatureEnvoi::chargeReponse($r->header('X-Envoi-Nonce')[0], $ws, 200, $corps));

        return Http::response($corps, 200, ['X-Envoi-Signature' => SignatureEnvoi::entete('1', $sig)]);
    };
}

/** @return array<string, array{bool, string}> domaine => [prêt, statut du point « DNS inverse = nom annoncé »] */
function nomsAnnoncesControler(string $ws): array
{
    Artisan::call('envoi:controle-dns');
    $lignes = WorkspaceContext::run($ws, fn () => DB::table('envoi_controles_dns')->where('workspace_id', $ws)->orderBy('id')->get());

    return $lignes->mapWithKeys(fn ($l) => [$l->domaine => [(bool) $l->pret, json_decode((string) $l->resultats, true)['ptr_egal_helo']]])->all();
}

test('deux IP qui annoncent chacune le nom de leur DNS inverse : les deux domaines sont prêts, un seul appel au serveur', function () {
    Http::fake(['*' => nomsAnnoncesSignes(['192.0.2.10' => 'mx1.example.test', '192.0.2.11' => 'mx2.example.test'])]);
    expect(nomsAnnoncesControler($this->ws))->toBe(['un.example.test' => [true, 'ok'], 'deux.example.test' => [true, 'ok']]);
    Http::assertSentCount(1);
});

test('deux IP qui annoncent le même nom : réglages parfaits, mais le second domaine n’est pas prêt', function () {
    Http::fake(['*' => nomsAnnoncesSignes(['192.0.2.10' => 'mx1.example.test', '192.0.2.11' => 'mx1.example.test'])]);
    expect(nomsAnnoncesControler($this->ws))->toBe(['un.example.test' => [true, 'ok'], 'deux.example.test' => [false, 'ko']])
        ->and(Artisan::output())->toContain('annonce un autre nom que le réglage')->not->toContain('mx1.example.test');
    $verifie = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->whereNotNull('spf_verifie_le')->pluck('nom')->all());
    expect($verifie)->toBe(['un.example.test']);
});

test('une seule IP : même règle, son nom est comparé à son DNS inverse', function (string $annonce, array $attendu) {
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->where('nom', 'deux.example.test')->update(['nom' => 'un-bis.example.test']));
    config(['envoi.dns.domaines' => ['un.example.test' => ['selecteur' => 'sel1', 'helo' => 'mx1.example.test', 'ip' => '192.0.2.10']]]);
    Http::fake(['*' => nomsAnnoncesSignes(['192.0.2.10' => $annonce])]);
    expect(nomsAnnoncesControler($this->ws)['un.example.test'])->toBe($attendu);
})->with([['mx1.example.test', [true, 'ok']], ['machine.example.test', [false, 'ko']]]);

test('nom absent, liste refusée ou mal formée : pas prêt, jamais un vert par défaut', function (?array $noms) {
    Http::fake(['*' => nomsAnnoncesSignes($noms)]);
    expect(nomsAnnoncesControler($this->ws))->toBe(['un.example.test' => [false, 'ko'], 'deux.example.test' => [false, 'ko']])
        ->and(Artisan::output())->toContain('ALERTE : le serveur');
})->with([
    'ancienne passerelle' => [null], 'vide' => [[]], 'IP inconnue' => [['192.0.2.99' => 'mx1.example.test']],
    'valeurs mal formées' => [['192.0.2.10' => 'sans-point', '192.0.2.11' => ['x'], 'pas-une-ip' => 'mx1.example.test']],
]);

test('serveur muet : trois essais, puis pas prêt ; une coupure brève ne ferme rien', function () {
    $appels = 0;
    $panne = 3;
    Http::fake(['*' => function (Request $r) use (&$appels, &$panne) {
        return ++$appels <= $panne ? Http::response('', 502) : nomsAnnoncesSignes(['192.0.2.10' => 'mx1.example.test', '192.0.2.11' => 'mx2.example.test'])($r);
    }]);
    expect(nomsAnnoncesControler($this->ws))->toBe(['un.example.test' => [false, 'ko'], 'deux.example.test' => [false, 'ko']])->and($appels)->toBe(3);

    [$appels, $panne] = [0, 1];
    expect(nomsAnnoncesControler($this->ws))->toBe(['un.example.test' => [true, 'ok'], 'deux.example.test' => [true, 'ok']])->and($appels)->toBe(2);
});

test('liaison éteinte : aucun appel, le réglage seul n’est jamais « ok »', function (string $interrupteur) {
    config([$interrupteur => false]);
    Http::fake();
    expect(nomsAnnoncesControler($this->ws))->toBe(['un.example.test' => [true, 'avert'], 'deux.example.test' => [true, 'avert']])
        ->and(Artisan::output())->toContain('nom annoncé pas encore lu');
    Http::assertNothingSent();
})->with(['envoi.reel_actif', 'envoi.k1_actif']);

test('domaine pas encore au serveur d’envoi : son nom est comparé s’il est connu, sinon averti sans bloquer', function () {
    nomsAnnoncesAdaptateur($this->ws, 'faux');
    Http::fake(['*' => nomsAnnoncesSignes(['192.0.2.10' => 'machine.example.test'])]);
    expect(nomsAnnoncesControler($this->ws))->toBe(['un.example.test' => [false, 'ko'], 'deux.example.test' => [true, 'avert']]);
});

test('aucun serveur actif, ou deux : aucune supposition, pas prêt', function (bool $deux) {
    WorkspaceContext::run($this->ws, fn () => $deux
        ? DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv2', 'url_base' => 'https://zz2.invalid'])
        : DB::table('envoi_serveurs')->where('workspace_id', $this->ws)->update(['actif' => false]));
    Http::fake();
    expect(nomsAnnoncesControler($this->ws))->toBe(['un.example.test' => [false, 'ko'], 'deux.example.test' => [false, 'ko']]);
    Http::assertNothingSent();
})->with([false, true]);
