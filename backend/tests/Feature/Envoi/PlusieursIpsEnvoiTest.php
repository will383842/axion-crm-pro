<?php

/**
 * Plusieurs IP d'envoi : le CRM envoie à la passerelle l'IP liée au domaine (`envoi:domaine-ip`), jamais devinée ; avec une seule IP,
 * le corps envoyé reste celui d'avant. VRAIE passerelle (faux moteur) derrière un faux HTTP : aucun réseau, aucun envoi.
 */

use App\Envoi\Chauffe\DepotIps;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\NatureReport;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Sante\Constat;
use App\Envoi\Sante\EmetteurAlerteSante;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\Contrat\CommandeurServeur;
use App\Envoi\Serveur\Kumo\InterrogeurEtatHttps;
use App\Envoi\Serveur\Kumo\RegistreMemoire;
use App\Envoi\Serveur\Kumo\TransportHttpsSigne;
use App\Envoi\Serveur\ServeurEnvoiKumo;
use App\Envoi\Smtp\ResolveurHote;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Passerelle\FauxKumo;
use Passerelle\Requete;
use Passerelle\Sources;
use Passerelle\Stockage;
use Tests\TestCase;
use Tests\Unit\Envoi\DepotMemoire;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->dossier = sys_get_temp_dir() . '/envoi-ips-' . Str::random(8);
    mkdir($this->dossier);
    foreach (['ca', 'cert', 'cle'] as $n) {
        file_put_contents("{$this->dossier}/{$n}", "-----BEGIN FAKE-----\n-----END FAKE-----\n");
    }
    config([
        'crm.ingest.replay_store' => 'array',
        'envoi.serveur.secrets' => ['srv1' => 'secret-de-test'],
        'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test'],
        'envoi.serveur.ca_path' => $this->dossier . '/ca',
        'envoi.serveur.client_cert_path' => $this->dossier . '/cert',
        'envoi.serveur.client_key_path' => $this->dossier . '/cle',
        'envoi.serveur.tolere_transaction_englobante' => true,
        'envoi.smtp_tolere_transaction_englobante' => true,
        'envoi.reel_actif' => true, 'envoi.k1_actif' => true, // faux moteur seulement
    ]);
    app()->instance(ResolveurHote::class, new class implements ResolveurHote
    {
        public function resoudre(string $hote): array
        {
            return ['93.184.216.34'];
        }
    });
    app()->instance(EmetteurAlerteSante::class, $this->alertes = new class implements EmetteurAlerteSante
    {
        /** @var list<Constat> */
        public array $recues = [];

        public function alerter(string $workspaceId, string $source, Constat $constat): bool
        {
            $this->recues[] = $constat;

            return true;
        }
    });

    $espace = function (): string {
        $ws = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Ips', 'slug' => 'ips-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

        return $ws;
    };
    $this->ws = $espace();
    $this->autre = $espace();
    WorkspaceContext::run($this->ws, function () {
        DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']);
        foreach (['a', 'b'] as $d) {
            DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => "{$d}.example.test", 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
        }
    });
    $this->depot = new DepotIps;
    $this->ip = fn (string $ip, ?string $domaine = null) => [
        $this->depot->ajouter($this->ws, $ip, 'prospection', 'test'),
        $domaine === null ? null : $this->depot->lier($this->ws, $domaine, $ip, 'test'),
    ];

    spl_autoload_register($this->charger = static function (string $c): void {
        if (str_starts_with($c, 'Passerelle\\')) {
            require_once base_path('../infra/serveur-envoi/passerelle/src/' . str_replace('\\', '/', substr($c, 11)) . '.php');
        }
    });
    // Comme sur le serveur : chaque IP a son nom annoncé (`ehlo`).
    $this->sources = fn (array $s) => file_put_contents($this->dossier . '/sources', json_encode(
        array_combine(array_keys($s), array_map(static fn (string $ip, string $nom): array => ['ip' => $ip, 'ehlo' => "{$nom}.example.test"], $s, array_keys($s))),
        JSON_THROW_ON_ERROR,
    ));
    file_put_contents($this->dossier . '/limites', json_encode([
        'version' => 1, 'domaines_from' => ['a.example.test', 'b.example.test'], 'hotes_liens' => ['a.example.test'], 'domaines_interdits' => [], 'domaines_suspendus' => [],
        'plafonds' => ['jour' => 9, 'heure' => 9, 'domaine_jour' => 9, 'global_jour' => 9], 'debit_minute' => 9,
    ], JSON_THROW_ON_ERROR));
    chmod($this->dossier . '/limites', 0644);
    $this->moteur = new FauxKumo;
    $passerelle = new Passerelle\Passerelle(new Stockage(':memory:', fn (): int => time(), false), $this->moteur, [$this->ws => 'secret-de-test'], limites: $this->dossier . '/limites', sources: new Sources($this->dossier . '/sources'));
    $this->corps = [];
    Http::preventStrayRequests();
    Http::fake(['*' => function (Request $r) use ($passerelle) {
        $this->corps[] = json_decode($r->body(), true);
        $rep = $passerelle->traiter(new Requete($r->method(), (string) parse_url($r->url(), PHP_URL_PATH), $r->body(), array_change_key_case($r->headers())));

        return Http::response($rep->corps, $rep->statut, $rep->entetes);
    }]);
    $client = app(ClientServeurEnvoiHmac::class);
    $this->registre = new RegistreMemoire;
    $this->kumo = new ServeurEnvoiKumo($this->ws, 'srv1', new TransportHttpsSigne($client), new InterrogeurEtatHttps($client, $this->ws, 'srv1'), $this->registre, app(CommandeurServeur::class), new DepotMemoire, str_repeat('A', 40));
    $this->envoyer = function (string $domaine, string $cle = 'cle-1'): ResultatInjection {
        $partie = fn (string $type): string => "--=_essai\r\nContent-Type: text/{$type}; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nBonjour\r\n";
        $corps = "From: x@{$domaine}\r\nTo: temoin@example.test\r\nList-Unsubscribe: <https://a.example.test/u/x>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n"
            . "Subject: Bonjour\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"=_essai\"\r\n\r\n" . $partie('plain') . $partie('html') . "--=_essai--\r\n";
        $id = substr(md5($cle), 0, 8) . '-0000-4000-8000-000000000000';

        return $this->kumo->injecter(new MessageAEnvoyer($this->ws, 'temoin@example.test', "x@{$domaine}", 'Bonjour', $corps, $cle, $id, "rb-0123456789abcdef0123456789abcdef0123456789@bounce.{$domaine}"));
    };
    $this->attente = function (ResultatInjection $r, string $motif): void {
        expect($r->accepte)->toBeFalse()->and($r->incertain)->toBeFalse()->and($r->nature)->toBe(NatureReport::Attente);
        expect($this->moteur->appels)->toBe([]);
        expect($this->registre->lire($this->ws, 'cle-1')['etat'])->toBe('reporte');
        expect(array_map(fn (Constat $c): string => $c->code, $this->alertes->recues))->toBe(['injection_en_attente_' . $motif]);
    };
});

afterEach(function () {
    spl_autoload_unregister($this->charger);
    array_map('unlink', glob($this->dossier . '/*') ?: []);
    rmdir($this->dossier);
});

test('deux IP : chaque domaine part par SON IP', function () {
    ($this->sources)(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.2']);
    ($this->ip)('192.0.2.1', 'a.example.test');
    ($this->ip)('192.0.2.2', 'b.example.test');

    expect(($this->envoyer)('b.example.test')->accepte)->toBeTrue()
        ->and(($this->envoyer)('a.example.test', 'cle-2')->accepte)->toBeTrue()
        ->and(array_column($this->corps, 'source'))->toBe(['192.0.2.2', '192.0.2.1'])
        ->and(array_map(fn (array $a): string => $a['params']['source'], $this->moteur->appels))->toBe(['ip-2', 'ip-1']);
});

test('une seule IP, liée ou non, ou aucune : même corps qu’avant, sans source', function (Closure $preparer) {
    ($this->sources)(['ip-1' => '192.0.2.1']);
    $preparer($this);

    expect(($this->envoyer)('a.example.test')->accepte)->toBeTrue()
        ->and(array_keys($this->corps[0]))->toBe(['id_injection', 'mail_from', 'rcpt_to', 'message']);
})->with([
    'aucune' => [fn () => null],
    'une, liée' => [fn (object $t) => ($t->ip)('192.0.2.1', 'a.example.test')],
    'une, non liée' => [fn (object $t) => ($t->ip)('192.0.2.1')],
    'une ici, une dans un autre espace' => [function (object $t) {
        ($t->ip)('192.0.2.1', 'a.example.test');
        $t->depot->ajouter($t->autre, '192.0.2.2', 'prospection', 'test');
    }],
]);

test('deux IP, domaine sans IP : refus clair, aucune requête, jamais l’autre IP ; le même envoi repart une fois le domaine relié', function () {
    ($this->sources)(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.2']);
    ($this->ip)('192.0.2.1', 'a.example.test');
    ($this->ip)('192.0.2.2');

    ($this->attente)(($this->envoyer)('b.example.test'), 'domaine_sans_ip');
    Http::assertNothingSent();
    expect($this->alertes->recues[0]->detail)->toContain('envoi:domaine-ip');

    $this->depot->lier($this->ws, 'b.example.test', '192.0.2.2', 'test');
    expect(($this->envoyer)('b.example.test')->accepte)->toBeTrue()
        ->and($this->moteur->appels[0]['params']['source'])->toBe('ip-2');
});

test('IP du domaine retirée : refus, même s’il ne reste qu’une IP et qu’une source', function () {
    ($this->sources)(['ip-1' => '192.0.2.1']);
    ($this->ip)('192.0.2.1', 'a.example.test');
    ($this->ip)('192.0.2.2', 'b.example.test');
    $this->depot->retirer($this->ws, '192.0.2.2');

    ($this->attente)(($this->envoyer)('b.example.test'), 'domaine_sans_ip');
    Http::assertNothingSent();
});

test('une seule IP, retirée, encore liée au domaine : refus, aucune requête ; un domaine jamais lié garde le corps d’avant', function () {
    ($this->sources)(['ip-1' => '192.0.2.1']);
    ($this->ip)('192.0.2.1', 'a.example.test');
    $this->depot->retirer($this->ws, '192.0.2.1');

    ($this->attente)(($this->envoyer)('a.example.test'), 'domaine_sans_ip');
    Http::assertNothingSent();

    expect(($this->envoyer)('b.example.test', 'cle-2')->accepte)->toBeTrue()
        ->and(array_keys($this->corps[0]))->toBe(['id_injection', 'mail_from', 'rcpt_to', 'message']);
});

test('IP inconnue de la passerelle : attente et alerte, jamais une autre IP, contact non écarté', function () {
    ($this->sources)(['ip-1' => '192.0.2.1', 'ip-2' => '192.0.2.9']);
    ($this->ip)('192.0.2.1', 'a.example.test');
    ($this->ip)('192.0.2.2', 'b.example.test');

    ($this->attente)(($this->envoyer)('b.example.test'), 'source_inconnue');
    expect($this->corps)->toHaveCount(1)->and($this->alertes->recues[0]->detail)->toContain('sources.json');
});

test('liste des sources sans nom annoncé (ancienne forme) : rien ne part, et l’alerte dit quoi corriger', function () {
    file_put_contents($this->dossier . '/sources', '{"ip-1":"192.0.2.1"}');

    ($this->attente)(($this->envoyer)('a.example.test'), 'sources_invalides');
    expect($this->alertes->recues[0]->detail)->toContain('ehlo');
});

test('inventaire illisible : rien ne part et l’envoi reste rejouable, jamais une issue incertaine', function () {
    ($this->sources)(['ip-1' => '192.0.2.1']);
    Schema::rename('envoi_ips', 'envoi_ips_zz');

    // Point de reprise : l'erreur SQL n'abîme pas la transaction du test.
    $r = DB::transaction(function () {
        DB::statement('SAVEPOINT avant');
        $r = ($this->envoyer)('a.example.test');
        DB::statement('ROLLBACK TO SAVEPOINT avant');

        return $r;
    });
    ($this->attente)($r, 'ip_illisible');
    Http::assertNothingSent();
});
