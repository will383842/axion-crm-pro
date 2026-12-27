<?php

/**
 * Contrôle des listes noires depuis un CONTENEUR : le code interroge lui-même le résolveur dédié de `LISTES_NOIRES_RESOLVEUR`, sans
 * passer par le relais DNS de Docker. Vrai aller-retour UDP vers un faux résolveur de la boucle locale ; rien ne sort de la machine.
 */

use App\Envoi\ListesNoires\DetecteurResolveurPublic;
use App\Envoi\ListesNoires\ResolveurDedie;
use App\Envoi\ListesNoires\ResolveurDns;
use App\Envoi\ListesNoires\SurveillanceListes;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->serveurs = [];
    $this->demarrer = function (string ...$options): string {
        $p = proc_open([PHP_BINARY, base_path('tests/Support/faux_dns_serveur.php'), ...$options], [1 => ['pipe', 'w']], $tubes);
        $port = trim((string) fgets($tubes[1]));
        $this->serveurs[] = $p;
        expect($port)->toMatch('/^\d+$/');

        return '127.0.0.1:' . $port;
    };
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'Dns', 'slug' => 'dns-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $this->domaine = fn (string $nom) => WorkspaceContext::run($this->ws, fn () => DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => $nom, 'achete_le' => '2026-01-01']));
    $this->controler = function (string $resolveur, int $code): string {
        config(['envoi.listes_noires.resolveur' => $resolveur]);
        app()->forgetInstance(SurveillanceListes::class);
        $this->artisan('envoi:listes-noires:controler')->assertExitCode($code);
        $l = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_controles_listes')->where('workspace_id', $this->ws)->orderByDesc('id')->first());

        return $l->statut . ':' . ($l->reponse ?? '');
    };
});

afterEach(function () {
    foreach ($this->serveurs as $p) {
        proc_terminate($p);
        proc_close($p);
    }
});

test('résolveur dédié qui résout les listes : contrôle vert, quel que soit le resolv.conf du conteneur', function () {
    ($this->domaine)('propre.example.test');
    expect(($this->controler)(($this->demarrer)(), 0))->toBe('non_liste:');
});

test('résolveur dédié : un domaine listé est vu et mis en pause', function () {
    ($this->domaine)('liste.example.test');
    expect(($this->controler)(($this->demarrer)(), 0))->toBe('liste:127.0.1.2');
});

test('adresse vide, publique, relais Docker ou illisible : rouge, avec sa raison et son explication', function (string $adresse, string $raison) {
    ($this->domaine)('propre.example.test');
    // Envoi allumé : envoi éteint, l'absence de résolveur n'est qu'un rappel quotidien (DomainesEnAttenteTest).
    config(['envoi.reel_actif' => true]);
    Log::spy();
    expect(($this->controler)($adresse, 1))->toBe('non_fiable:' . $raison);
    $explication = DetecteurResolveurPublic::EXPLICATIONS[$raison];
    expect($explication)->toContain('LISTES_NOIRES_RESOLVEUR');
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m): bool => str_contains($m, $explication))->once();

    $this->artisan('envoi:listes-noires:controler')->expectsOutputToContain($explication)->assertExitCode(1);
})->with([
    'vide' => ['', 'resolveur_absent'],
    'espaces' => ['  ', 'resolveur_absent'],
    'relais Docker' => ['127.0.0.11', 'resolveur_relais_docker'],
    'relais Docker avec port' => ['127.0.0.11:53', 'resolveur_relais_docker'],
    'public connu' => ['9.9.9.9', 'resolveur_public'],
    'public' => ['203.0.113.7:53', 'resolveur_public'],
    'IPv4 cachée en IPv6' => ['::ffff:127.0.0.11', 'resolveur_public'],
    'nom' => ['unbound', 'resolveur_invalide'],
    'port nul' => ['127.0.0.1:0', 'resolveur_invalide'],
    'port trop grand' => ['127.0.0.1:65536', 'resolveur_invalide'],
    'liste' => ['127.0.0.1,9.9.9.9', 'resolveur_invalide'],
]);

test('adresse locale mais listes non résolues (refus de la liste, liste muette, « listé » pour tout) : rouge', function (array $options, string $raison) {
    ($this->domaine)('propre.example.test');
    expect(($this->controler)(($this->demarrer)(...$options), 1))->toBe('non_fiable:' . $raison);
})->with([
    'refus résolveur public' => [['positif=127.255.255.254'], 'sonde_ko'],
    'positif sans verdict' => [['positif=203.0.113.9'], 'sonde_ko'],
    'négatif listé' => [['negatif=127.0.1.2'], 'sonde_negative_ko'],
    'négatif détourné' => [['negatif=203.0.113.9'], 'sonde_negative_ko'],
]);

test('réponse d’erreur de la liste : jamais « non listé »', function (string $nom) {
    ($this->domaine)($nom . '.example.test');
    expect(($this->controler)(($this->demarrer)(), 1))->toBe('non_fiable:erreur_dns');
})->with(['servfail', 'refuse', 'vide', 'tronque']);

test('lecture directe : NXDOMAIN = liste vide ; toute autre issue = exception, dans un délai borné', function () {
    $r = new ResolveurDedie(($this->demarrer)(), delaiMs: 150, essais: 2);
    expect($r->interroger('absent.example.test'))->toBe([])
        ->and($r->interroger('alias.example.test'))->toBe([]) // NXDOMAIN derrière un alias : toujours aucune adresse
        ->and($r->interroger('LISTE.example.test'))->toBe(['127.0.1.2']);
    foreach (['servfail', 'refuse', 'vide', 'tronque', 'illisible', 'autre-id', 'autre-question', 'autre-classe', 'autre-opcode', 'contredit', 'muet', 'accentué'] as $nom) {
        $debut = hrtime(true);
        expect(fn () => $r->interroger($nom . '.example.test'))->toThrow(RuntimeException::class);
        expect((hrtime(true) - $debut) / 1e6)->toBeLessThan(1000, $nom);
    }
});

test('résolveur injoignable ou adresse refusée : exception, jamais une liste vide', function (string $adresse) {
    expect(fn () => (new ResolveurDedie($adresse, delaiMs: 150))->interroger('a.example.test'))->toThrow(RuntimeException::class);
})->with(['', '127.0.0.1:1', '127.0.0.11', '9.9.9.9', 'unbound']);

test('formes d’adresse acceptées', function (string $adresse, array $lues) {
    expect((new ResolveurDedie($adresse))->adresses())->toBe($lues)
        ->and(DetecteurResolveurPublic::raison($lues))->toBeNull();
})->with([
    ['10.0.0.53', ['10.0.0.53']], [' 172.20.0.53:5335 ', ['172.20.0.53']], ['fd00::53', ['fd00::53']], ['[fd00::53]:5335', ['fd00::53']],
]);

test('fc::1 n’est pas une adresse privée (00fc::/16)', fn () => expect(DetecteurResolveurPublic::estPublic('fc::1'))->toBeTrue());

test('le service lié est le résolveur dédié, réglé par LISTES_NOIRES_RESOLVEUR, vide par défaut', function () {
    expect(app(ResolveurDns::class))->toBeInstanceOf(ResolveurDedie::class)
        ->and(config('envoi.listes_noires.resolveur'))->toBe('')
        ->and((string) file_get_contents(base_path('config/envoi.php')))->toContain("env('LISTES_NOIRES_RESOLVEUR', '')")
        ->and((string) file_get_contents(base_path('../.env.example')))->toMatch('/^LISTES_NOIRES_RESOLVEUR=$/m')
        ->and((string) file_get_contents(base_path('../docs/envoi/resolveur-listes-noires.md')))->toContain('LISTES_NOIRES_RESOLVEUR');
});
