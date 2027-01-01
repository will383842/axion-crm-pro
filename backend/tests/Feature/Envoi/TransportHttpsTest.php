<?php

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Contrat\EtatMessage;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\NatureReport;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\RefusDefinitifServeur;
use App\Envoi\Sante\Constat;
use App\Envoi\Sante\EmetteurAlerteSante;
use App\Envoi\Serveur\ClientServeurEnvoiHmac;
use App\Envoi\Serveur\Contrat\CommandeurServeur;
use App\Envoi\Serveur\Kumo\CoupureTransport;
use App\Envoi\Serveur\Kumo\EchecAuthentification;
use App\Envoi\Serveur\Kumo\InjectionRetiree;
use App\Envoi\Serveur\Kumo\InterrogeurEtatHttps;
use App\Envoi\Serveur\Kumo\RefusGardeFou;
use App\Envoi\Serveur\Kumo\RegistreMemoire;
use App\Envoi\Serveur\Kumo\TransportHttpsSigne;
use App\Envoi\Serveur\ServeurEnvoiKumo;
use App\Envoi\Serveur\ServeurEnvoiRefuse;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Smtp\ResolveurHote;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Passerelle\FauxKumo;
use Passerelle\Requete;
use Passerelle\Sources;
use Passerelle\Stockage;
use Tests\TestCase;
use Tests\Unit\Envoi\DepotMemoire;

uses(TestCase::class, RefreshDatabase::class);

const HTTPS_ID = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
const HTTPS_VERP = 'rb-0123456789abcdef0123456789abcdef0123456789@bounce.client.example.test';
const HTTPS_CORPS = "From: a@client.example.test\r\nTo: b@dest.example.test\r\nList-Unsubscribe: <https://client.example.test/u/x>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\nSubject: Bonjour\r\n\r\nCorps du message\r\n";

/** Réponse signée par la passerelle factice (liée au nonce et à l'espace de la requête). */
function httpsReponse(array $donnees, int $statut = 202, ?string $ws = null, array $entetes = []): Closure
{
    return function (Request $r) use ($donnees, $statut, $ws, $entetes) {
        $espace = $ws ?? $r->header('X-Envoi-Workspace')[0];
        $corps = json_encode($donnees + ['workspace_id' => $espace], JSON_THROW_ON_ERROR);
        $sig = SignatureEnvoi::signer('secret-de-test', SignatureEnvoi::chargeReponse($r->header('X-Envoi-Nonce')[0], $espace, $statut, $corps));

        return Http::response($corps, $statut, ['X-Envoi-Signature' => SignatureEnvoi::entete('1', $sig)] + $entetes);
    };
}

function httpsMessage(string $ws, ?string $id = HTTPS_ID, ?string $chemin = HTTPS_VERP): MessageAEnvoyer
{
    return new MessageAEnvoyer($ws, 'temoin@example.test', 'a@client.example.test', 'Bonjour', HTTPS_CORPS, 'cle-1', $id, $chemin);
}

beforeEach(function () {
    $pki = [];
    foreach (['ca', 'cert', 'cle'] as $n) {
        $f = (string) tempnam(sys_get_temp_dir(), 'envoi-c24-' . $n);
        file_put_contents($f, "-----BEGIN FAKE-----\n-----END FAKE-----\n");
        $pki[$n] = $f;
    }
    config([
        'crm.ingest.replay_store' => 'array',
        'envoi.serveur.secrets' => ['srv1' => 'secret-de-test'],
        'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test'],
        'envoi.serveur.ca_path' => $pki['ca'],
        'envoi.serveur.client_cert_path' => $pki['cert'],
        'envoi.serveur.client_key_path' => $pki['cle'],
        'envoi.serveur.tolere_transaction_englobante' => true,
    ]);
    app()->instance(ResolveurHote::class, new class implements ResolveurHote
    {
        public function resoudre(string $hote): array
        {
            return ['93.184.216.34'];
        }
    });
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'T', 'slug' => 'c24-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']));
    $this->transport = fn () => new TransportHttpsSigne(app(ClientServeurEnvoiHmac::class));
    config(['envoi.smtp_tolere_transaction_englobante' => true]);
    $this->rep = httpsReponse([]);
    Http::preventStrayRequests();
    Http::fake(['*' => fn (Request $r) => ($this->rep)($r)]);
});

function httpsOuvrir(): void
{
    config(['envoi.reel_actif' => true, 'envoi.k1_actif' => true]);
}

test('1. le message part TEL QUEL en base64, sans X-Envoi-Jeton ni reconstruction', function () {
    httpsOuvrir();
    $this->rep = httpsReponse(['id_injection' => HTTPS_ID, 'etat' => 'en_file']);
    $code = ($this->transport)()->envoyer(httpsMessage($this->ws), 'jeton', 'srv1');
    expect($code)->toBe(250);
    Http::assertSentCount(1);
    Http::assertSent(function (Request $r) {
        $c = json_decode($r->body(), true);

        return $r->url() === 'https://envoi.exemple.test' . SignatureEnvoi::CHEMIN_INJECTIONS
            && array_keys($c) === ['id_injection', 'mail_from', 'rcpt_to', 'message']
            && $c['id_injection'] === HTTPS_ID && $c['mail_from'] === HTTPS_VERP && $c['rcpt_to'] === 'temoin@example.test'
            && base64_decode($c['message'], true) === HTTPS_CORPS
            && str_contains(base64_decode($c['message']), 'List-Unsubscribe-Post: List-Unsubscribe=One-Click')
            && ! str_contains($r->body(), 'X-Envoi-Jeton') && ! str_contains(base64_decode($c['message']), 'X-Envoi-');
    });
});

test('2. chaque statut donne le bon code ou la bonne exception', function () {
    httpsOuvrir();
    $cas = [
        [429, ['code_smtp' => 451], 451],
        [422, ['erreur' => 'refus_definitif', 'code_smtp' => 550], 550],
    ];
    foreach ($cas as [$statut, $json, $attendu]) {
        $this->rep = httpsReponse($json, $statut);
        expect(($this->transport)()->envoyer(httpsMessage($this->ws), 'j', 'srv1'))->toBe($attendu);
    }
    $exceptions = [
        [503, ['erreur' => 'inconnue'], fn ($e) => $e instanceof CoupureTransport && $e->apresData === false],
        [504, ['erreur' => 'issue_incertaine'], fn ($e) => $e instanceof CoupureTransport && $e->apresData === true],
        [409, ['erreur' => 'id_injection_deja_utilise'], fn ($e) => $e instanceof CoupureTransport && $e->apresData === true],
        [409, ['erreur' => 'retire'], fn ($e) => $e instanceof InjectionRetiree],
        // ENV-L1B : refus des garde-fous du serveur, sans code SMTP (le message et le contact ne sont pas en cause).
        ...array_map(
            fn (array $c): array => [$c[0], ['erreur' => $c[1]], fn ($e) => $e instanceof RefusGardeFou && $e->motif === $c[1]],
            [[422, 'from_interdit'], [422, 'lien_interdit'], [429, 'plafond'], [429, 'pause_abus'], [429, 'debit'], [503, 'limites_indisponibles']],
        ),
    ];
    foreach ($exceptions as [$statut, $json, $verif]) {
        $this->rep = httpsReponse($json, $statut);
        try {
            ($this->transport)()->envoyer(httpsMessage($this->ws), 'j', 'srv1');
            $this->fail('exception attendue pour ' . $statut);
        } catch (Throwable $e) {
            expect($verif($e))->toBeTrue('statut ' . $statut . ' : ' . $e::class);
        }
    }
});

test('2d. 503 d’attente (pause, sources, indisponible, injection en cours) : report d’ATTENTE, jamais compté, même clé rejouée', function (string $erreur) {
    httpsOuvrir();
    $registre = new RegistreMemoire;
    $kumo = new ServeurEnvoiKumo($this->ws, 'srv1', ($this->transport)(), new InterrogeurEtatHttps(app(ClientServeurEnvoiHmac::class), $this->ws, 'srv1'), $registre, app(CommandeurServeur::class), new DepotMemoire, str_repeat('A', 40));
    $this->rep = httpsReponse(['erreur' => $erreur], 503);

    // Deux passages de suite, sans avancer l'horloge : aucun des deux ne doit devenir un report d'ÉCHEC (plafonné).
    foreach ([1, 2] as $passage) {
        $r = $kumo->injecter(httpsMessage($this->ws));
        expect($r->accepte)->toBeFalse()->and($r->incertain)->toBeFalse()->and($r->nature)->toBe(NatureReport::Attente, 'passage ' . $passage);
    }
    Http::assertSentCount(2);

    $this->rep = httpsReponse(['id_injection' => HTTPS_ID, 'etat' => 'en_file']);
    expect($kumo->injecter(httpsMessage($this->ws))->accepte)->toBeTrue();
})->with(['espace_en_pause', 'source_requise', 'sources_invalides', 'indisponible', 'injection_en_cours']);

test('2e. attente qui demande un humain : UNE alerte regroupée par espace et par cause, pas une par destinataire', function (string $erreur, int $attendu, ?Closure $pauseLocale = null) {
    httpsOuvrir();
    $pauseLocale !== null && $pauseLocale($this->ws);
    $alertes = new class implements EmetteurAlerteSante
    {
        /** @var list<array{string, string, Constat}> */
        public array $recues = [];

        public function alerter(string $workspaceId, string $source, Constat $constat): bool
        {
            $this->recues[] = [$workspaceId, $source, $constat];

            return true;
        }
    };
    app()->instance(EmetteurAlerteSante::class, $alertes);
    $depot = new DepotMemoire;
    $kumo = new ServeurEnvoiKumo($this->ws, 'srv1', ($this->transport)(), new InterrogeurEtatHttps(app(ClientServeurEnvoiHmac::class), $this->ws, 'srv1'), new RegistreMemoire, app(CommandeurServeur::class), $depot, str_repeat('A', 40));
    $this->rep = httpsReponse(['erreur' => $erreur], 503);
    $depot->temoins = ['temoin0@example.test', 'temoin1@example.test', 'temoin2@example.test'];

    foreach (['cle-1', 'cle-2', 'cle-3'] as $i => $cle) {
        $kumo->injecter(new MessageAEnvoyer($this->ws, "temoin{$i}@example.test", 'a@client.example.test', 'Bonjour', HTTPS_CORPS, $cle, (string) Str::uuid(), HTTPS_VERP));
    }

    Http::assertSentCount(3);
    expect($alertes->recues)->toHaveCount($attendu);
    if ($attendu === 1) {
        [$ws, $source, $constat] = $alertes->recues[0];
        expect($ws)->toBe($this->ws)->and($source)->toBe('srv1')->and($constat->code)->toBe('injection_en_attente_' . $erreur)
            ->and($constat->detail)->not->toContain('@'); // jamais d'adresse dans une alerte
    }
})->with([
    ['indisponible', 1],
    ['injection_en_cours', 1],
    ['source_requise', 1],
    ['sources_invalides', 1],
    'pause voulue : personne à prévenir' => ['espace_en_pause', 0, fn (string $ws) => (new DepotChauffe)->ouvrirPause($ws, 'plaintes_arret', null, new DateTimeImmutable)],
    'pause du serveur seul, aucune pause locale' => ['espace_en_pause', 1],
    'une pause d’une seule messagerie n’explique pas celle du serveur' => ['espace_en_pause', 1, fn (string $ws) => (new DepotChauffe)->ouvrirPause($ws, 'indesirable', 'gmail', new DateTimeImmutable)],
]);

test('2f. alerte d’attente en panne (cache ou émetteur) : toujours un report d’ATTENTE, jamais une issue incertaine', function (string $panne) {
    httpsOuvrir();
    if ($panne === 'cache') {
        Cache::shouldReceive('add')->andThrow(new RuntimeException('cache en panne'));
    } else {
        app()->instance(EmetteurAlerteSante::class, new class implements EmetteurAlerteSante
        {
            public function alerter(string $workspaceId, string $source, Constat $constat): bool
            {
                throw new RuntimeException('émetteur en panne');
            }
        });
    }
    $registre = new RegistreMemoire;
    $kumo = new ServeurEnvoiKumo($this->ws, 'srv1', ($this->transport)(), new InterrogeurEtatHttps(app(ClientServeurEnvoiHmac::class), $this->ws, 'srv1'), $registre, app(CommandeurServeur::class), new DepotMemoire, str_repeat('A', 40));
    $this->rep = httpsReponse(['erreur' => 'indisponible'], 503);

    $r = $kumo->injecter(httpsMessage($this->ws));
    expect($r->accepte)->toBeFalse()->and($r->incertain)->toBeFalse()->and($r->nature)->toBe(NatureReport::Attente);
    expect($registre->lire($this->ws, 'cle-1')['etat'])->toBe('reporte');
})->with(['cache', 'emetteur']);

test('2g. VRAIE passerelle : 503, puis même clé et message RECOMPOSÉ = accepté, un seul appel du moteur', function () {
    httpsOuvrir();
    spl_autoload_register($charger = static function (string $c): void {
        if (str_starts_with($c, 'Passerelle\\')) {
            require_once base_path('../infra/serveur-envoi/passerelle/src/' . str_replace('\\', '/', substr($c, 11)) . '.php');
        }
    });
    $sources = (string) tempnam(sys_get_temp_dir(), 'envoi-2g-');
    file_put_contents($sources, '{"ip-1":{"ip":"192.0.2.1","ehlo":"mx1.example.test"}}');
    // Garde-fous du serveur (ENV-L1B) : limites valides et seule forme de message admise. HTML sans balise : l'analyseur
    // HTML5 de la passerelle n'est pas dans le vendor du backend.
    $limites = $sources . '.limites.json';
    file_put_contents($limites, json_encode([
        'version' => 1, 'domaines_from' => ['client.example.test'], 'hotes_liens' => ['client.example.test'],
        'domaines_interdits' => [], 'domaines_suspendus' => [],
        'plafonds' => ['jour' => 9, 'heure' => 9, 'domaine_jour' => 9, 'global_jour' => 9], 'debit_minute' => 9,
    ], JSON_THROW_ON_ERROR));
    chmod($limites, 0644);
    $partie = fn (string $type): string => "--=_essai\r\nContent-Type: text/{$type}; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nBonjour\r\n";
    $brut = strstr(HTTPS_CORPS, "\r\n\r\n", true) . "\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"=_essai\"\r\n\r\n"
        . $partie('plain') . $partie('html') . "--=_essai--\r\n";
    $moteur = new FauxKumo;
    $passerelle = new Passerelle\Passerelle(new Stockage(':memory:', fn (): int => time(), false), $moteur, [$this->ws => 'secret-de-test'], limites: $limites, sources: new Sources($sources));
    $this->rep = function (Request $r) use ($passerelle) {
        $rep = $passerelle->traiter(new Requete($r->method(), (string) parse_url($r->url(), PHP_URL_PATH), $r->body(), array_change_key_case($r->headers())));

        return Http::response($rep->corps, $rep->statut, $rep->entetes);
    };
    $message = fn (string $jour): MessageAEnvoyer => new MessageAEnvoyer($this->ws, 'temoin@example.test', 'a@client.example.test', 'Bonjour', "Message-ID: <{$jour}@client.example.test>\r\n" . $brut, 'cle-1', HTTPS_ID, HTTPS_VERP);
    $kumo = new ServeurEnvoiKumo($this->ws, 'srv1', ($this->transport)(), new InterrogeurEtatHttps(app(ClientServeurEnvoiHmac::class), $this->ws, 'srv1'), new RegistreMemoire, app(CommandeurServeur::class), new DepotMemoire, str_repeat('A', 40));

    try {
        $moteur->echec = true;
        $r = $kumo->injecter($message('jour-1'));
        expect($r->nature)->toBe(NatureReport::Attente)->and($r->incertain)->toBeFalse();
        $moteur->echec = false;
        expect($kumo->injecter($message('jour-2'))->accepte)->toBeTrue();
        expect($kumo->injecter($message('jour-3'))->accepte)->toBeTrue(); // déjà accepté : rien ne repart
        expect($moteur->appels)->toHaveCount(1);
    } finally {
        spl_autoload_unregister($charger);
        unlink($sources);
        unlink($limites);
    }
});

test('2b. 401 non signé = EchecAuthentification ; 401 signé horloge = coupure avant envoi + journal critique ; délai = incertain', function () {
    httpsOuvrir();
    $this->rep = fn () => Http::response('{"erreur":"non_autorise"}', 401);
    expect(fn () => ($this->transport)()->envoyer(httpsMessage($this->ws), 'j', 'srv1'))->toThrow(EchecAuthentification::class);

    Log::spy();
    $this->rep = httpsReponse(['erreur' => 'horloge_hors_fenetre'], 401);
    try {
        ($this->transport)()->envoyer(httpsMessage($this->ws), 'j', 'srv1');
        $this->fail('coupure attendue');
    } catch (CoupureTransport $e) {
        expect($e->apresData)->toBeFalse();
    }
    Log::shouldHaveReceived('critical')->once();

    $this->rep = fn () => throw new ConnectionException('timeout');
    try {
        ($this->transport)()->envoyer(httpsMessage($this->ws), 'j', 'srv1');
        $this->fail('coupure attendue');
    } catch (CoupureTransport $e) {
        expect($e->apresData)->toBeTrue();
    }
});

test('2c. code SMTP absent ou hors plage : refus, jamais inventé', function () {
    httpsOuvrir();
    $this->rep = httpsReponse(['code_smtp' => 250], 429);
    expect(fn () => ($this->transport)()->envoyer(httpsMessage($this->ws), 'j', 'srv1'))->toThrow(ServeurEnvoiRefuse::class);
    $this->rep = httpsReponse([], 422);
    expect(fn () => ($this->transport)()->envoyer(httpsMessage($this->ws), 'j', 'srv1'))->toThrow(ServeurEnvoiRefuse::class);
});

test('3. sans idInjection ou sans chemin de retour : refus local, AUCUNE requête', function () {
    httpsOuvrir();
    $this->rep = httpsReponse([]);
    expect(fn () => ($this->transport)()->envoyer(httpsMessage($this->ws, null), 'j', 'srv1'))->toThrow(ServeurEnvoiRefuse::class);
    expect(fn () => ($this->transport)()->envoyer(httpsMessage($this->ws, HTTPS_ID, null), 'j', 'srv1'))->toThrow(ServeurEnvoiRefuse::class);
    Http::assertNothingSent();
});

test('4. interrupteurs éteints (défaut) : aucune requête, injection reportée', function () {
    $this->rep = httpsReponse([]);
    expect(fn () => ($this->transport)()->envoyer(httpsMessage($this->ws), 'j', 'srv1'))->toThrow(ServeurEnvoiRefuse::class);
    $kumo = new ServeurEnvoiKumo($this->ws, 'srv1', ($this->transport)(), new InterrogeurEtatHttps(app(ClientServeurEnvoiHmac::class), $this->ws, 'srv1'), new RegistreMemoire, app(CommandeurServeur::class), new DepotMemoire, str_repeat('A', 40));
    $r = $kumo->injecter(httpsMessage($this->ws, HTTPS_ID, HTTPS_VERP));
    expect($r->accepte)->toBeFalse();
    Http::assertNothingSent();
});

test('5. réponse signée pour un autre espace : refus', function () {
    httpsOuvrir();
    $this->rep = httpsReponse(['id_injection' => HTTPS_ID, 'etat' => 'en_file'], 202, (string) Str::uuid());
    expect(fn () => ($this->transport)()->envoyer(httpsMessage($this->ws), 'j', 'srv1'))->toThrow(ServeurEnvoiRefuse::class);
});

function httpsScenario6(object $t): void
{
    config(['envoi.reel_actif' => true, 'envoi.k1_actif' => true]);
    $t->rep = httpsReponse(['id_injection' => HTTPS_ID, 'etat' => 'en_file']);
    expect(($t->transport)()->envoyer(httpsMessage($t->ws), 'j', 'srv1'))->toBe(250);
    // Source de l'espace B (ou inexistante) : « source inconnue », aucune requête de plus.
    $autre = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $autre, 'name' => 'B', 'slug' => 'c24b-' . substr($autre, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    WorkspaceContext::run($autre, fn () => DB::table('envoi_serveurs')->insert(['workspace_id' => $autre, 'source' => 'srvb', 'url_base' => 'https://zz.invalid']));
    config(['envoi.serveur.secrets' => ['srv1' => 'secret-de-test', 'srvb' => 'secret-b'], 'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test', 'srvb' => 'https://b.exemple.test']]);
    expect(fn () => ($t->transport)()->envoyer(httpsMessage($t->ws), 'j', 'srvb'))->toThrow(ServeurEnvoiRefuse::class, 'source inconnue');
    Http::assertSentCount(1);
}

test('6. preparer() lit les serveurs de l\'espace seulement (propriétaire)', function () {
    httpsScenario6($this);
});

test('6b. idem sous le rôle applicatif pgsql_app', function () {
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    httpsScenario6($this);
});

test('7. ServeurEnvoiKumo : 409 retire = opposition, compteur 5xx inchangé, état echec ; identifiant C1 repris', function () {
    httpsOuvrir();
    $registre = new RegistreMemoire;
    $kumo = new ServeurEnvoiKumo($this->ws, 'srv1', ($this->transport)(), new InterrogeurEtatHttps(app(ClientServeurEnvoiHmac::class), $this->ws, 'srv1'), $registre, app(CommandeurServeur::class), new DepotMemoire, str_repeat('A', 40));
    $this->rep = httpsReponse(['erreur' => 'retire'], 409);
    try {
        $kumo->injecter(httpsMessage($this->ws));
        $this->fail('opposition attendue');
    } catch (EnvoiRefuse $e) {
        expect($e->estOpposition())->toBeTrue($e->getMessage());
    }
    $ligne = $registre->lire($this->ws, 'cle-1');
    expect($ligne['etat'])->toBe('echec')->and($ligne['id'])->toBe(HTTPS_ID)->and($ligne['jeton'])->toBe(str_replace('-', '', HTTPS_ID));
    expect($registre->compter5xx($this->ws, 0))->toBe(0);

    // 422 définitif : compté comme 5xx, contrairement à « retire ».
    $this->rep = httpsReponse(['erreur' => 'refus_definitif', 'code_smtp' => 550], 422);
    expect(fn () => $kumo->injecter(new MessageAEnvoyer($this->ws, 'temoin@example.test', 'a@client.example.test', 'S', HTTPS_CORPS, 'cle-2', '1a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', HTTPS_VERP)))->toThrow(RefusDefinitifServeur::class);
    expect($registre->compter5xx($this->ws, 0))->toBe(1);
});

test('8. InterrogeurEtatHttps : en_file/refuse/retire/incertain/inconnu', function () {
    httpsOuvrir();
    $i = new InterrogeurEtatHttps(app(ClientServeurEnvoiHmac::class), $this->ws, 'srv1');
    foreach (['en_file' => EtatMessage::EnFile, 'refuse' => EtatMessage::Refuse, 'retire' => EtatMessage::Refuse, 'incertain' => EtatMessage::Inconnu, 'inconnu' => EtatMessage::Inconnu, 'autre' => EtatMessage::Inconnu] as $etat => $attendu) {
        $this->rep = httpsReponse(['id_injection' => HTTPS_ID, 'etat' => $etat], 200);
        expect($i->etat(HTTPS_ID))->toBe($attendu);
    }
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_starts_with($r->url(), 'https://envoi.exemple.test/v1/injections/' . HTTPS_ID));
});

test('429 debit : le délai Retry-After du serveur est transmis ; illisible ou absent, il est nul', function (array $entetes, ?int $attendu) {
    httpsOuvrir();
    $this->rep = httpsReponse(['erreur' => 'debit'], 429, null, $entetes);
    try {
        ($this->transport)()->envoyer(httpsMessage($this->ws), 'j', 'srv1');
        $this->fail('refus attendu');
    } catch (RefusGardeFou $e) {
        expect($e->motif)->toBe('debit')->and($e->reessayerDansSecondes)->toBe($attendu);
    }
})->with([
    'secondes' => [['Retry-After' => '60'], 60],
    'absent' => [[], null],
    'date' => [['Retry-After' => 'Wed, 23 Dec 2026 10:00:00 GMT'], null],
    'négatif' => [['Retry-After' => '-5'], null],
    'démesuré' => [['Retry-After' => '99999999999999999999'], null],
]);
