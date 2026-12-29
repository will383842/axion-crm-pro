<?php

/*
 * ENV-L5B (suite serveur) — surveillance des hôtes de liens : listes noires, sonde HTTP, suspension et reprise manuelle.
 * Données fictives (*.example.test). Aucun réseau : faux résolveurs, `Http::fake` et `preventStrayRequests`.
 */

use App\Envoi\Dns\ResolveurDns as ResolveurAdresses;
use App\Envoi\Liens\DepotHotesLiens;
use App\Envoi\Liens\GardeLiens;
use App\Envoi\Liens\MotifLien;
use App\Envoi\Liens\RefusContenu;
use App\Envoi\ListesNoires\ResolveurDns;
use App\Models\User;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\ConfirmationForteAccordee;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const SL_DOMAINE = 'envoi.example.test';
const SL_SITE = 'principal.example.test';
const SL_HOTE = 'offre.example.test';

function slEspace(): string
{
    $ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'sl-' . Str::random(8), 'name' => 'Espace SL', 'settings' => ['produits' => ['envoi' => 'actif']]])->id;
    WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'd' . Str::lower(Str::random(6)) . '.example.test', 'achete_le' => '2026-01-01']));

    return $ws;
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00');
    Http::preventStrayRequests();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = slEspace();
    $this->user = User::create([
        'id' => (string) Str::uuid(), 'email' => 'sl-' . Str::random(6) . '@societe.example.test', 'name' => 'Compte Test',
        'password_hash' => Hash::make('MotDePasseDeTest2026!'), 'current_workspace_id' => $this->ws, 'first_login_completed_at' => now(),
        'totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_enabled_at' => now(),
    ]);
    setPermissionsTeamId($this->ws);
    $this->user->assignRole('owner');
    WorkspaceContext::set($this->ws);
    config([
        'envoi.liens.mode' => 'bloquer', 'envoi.liens.site_principal' => SL_SITE, 'envoi.liens.surveillance_active' => true,
        'envoi.liens.sonde_active' => false, 'envoi.liens.sonde_echecs_max' => 3, 'envoi.operateurs_plateforme' => [(string) $this->user->id],
    ]);
    slDns();
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
});

/** Faux résolveur des listes : points de test « listé » par défaut ; `null` = panne DNS. */
function slDns(array $reponses = [], array $serveurs = ['127.0.0.1']): object
{
    $faux = new class($reponses, $serveurs) implements ResolveurDns
    {
        /** @var list<string> */
        public array $vus = [];

        public function __construct(private array $r, private array $serveurs) {}

        public function adresses(): array
        {
            return $this->serveurs;
        }

        public function interroger(string $nom): array
        {
            $this->vus[] = $nom;
            $r = $this->r + ['dbltest.com.dbl.spamhaus.org' => ['127.0.1.2'], 'test.surbl.org.multi.surbl.org' => ['127.0.0.126']];

            return array_key_exists($nom, $r) ? ($r[$nom] ?? throw new RuntimeException('panne')) : [];
        }
    };
    app()->instance(ResolveurDns::class, $faux);

    return $faux;
}

/** Faux résolveur d'adresses de la sonde (IP publique par défaut). */
function slAdresses(array $a = []): void
{
    app()->instance(ResolveurAdresses::class, new class($a) implements ResolveurAdresses
    {
        public function __construct(private array $a) {}

        public function a(string $nom): array
        {
            return $this->a[$nom] ?? ['93.184.215.14'];
        }

        public function aaaa(string $nom): array
        {
            return [];
        }

        public function txt(string $nom): array
        {
            return [];
        }

        public function mx(string $nom): array
        {
            return [];
        }

        public function ptr(string $ip): array
        {
            return [];
        }

        public function politiqueMtaSts(string $domaine): ?string
        {
            return null;
        }
    });
}

function slEnregistrer($t, string ...$hotes): void
{
    (new DepotHotesLiens)->enregistrer($t->ws, $hotes);
}

function slHote($t, string $hote = SL_HOTE): ?stdClass
{
    return DB::table('envoi_liens_hotes')->where('workspace_id', $t->ws)->where('hote', $hote)->first();
}

/** Rend le refus, ou null si le message passe. Le premier mail à froid avec lien est toujours refusé : on joue l'étape 2. */
function slPorte($t, string $corps, int $rang = 2): ?RefusContenu
{
    $ins = (object) ['id' => (string) Str::uuid(), 'sequence_id' => (string) Str::uuid(), 'entreprise_id' => 0, 'empreinte_adresse' => hash('sha256', 'x@cible.example.test')];
    try {
        (new GardeLiens)->exiger($t->ws, $ins, $rang, "Subject: s\r\n\r\n{$corps}", 'example.test', []);
    } catch (RefusContenu $e) {
        return $e;
    }

    return null;
}

function slReprise($t, int $id, array $corps = ['motif' => 'Hôte sorti de la liste'])
{
    ConfirmationForteAccordee::poser(app());

    return $t->actingAs($t->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])
        ->postJson("/api/v1/envoi/liens/hotes/{$id}/reprise", $corps, ['Origin' => 'http://localhost']);
}

// --- (1) blocage imposé -------------------------------------------------------------------------------------------------

test('L5B-S : envoi réel actif => le blocage s\'impose même en « avertir »', function () {
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.mode' => 'avertir']);
    expect(slPorte($this, 'https://ailleurs.test/x'))->toBeNull();
    config(['envoi.reel_actif' => true]);
    expect(slPorte($this, 'https://ailleurs.test/x'))->not->toBeNull();
});

// --- (2) listes noires --------------------------------------------------------------------------------------------------

test('L5B-S : tout est éteint par défaut, et planifié toutes les 15 minutes et chaque heure', function () {
    $defauts = (function () {
        return require config_path('envoi.php');
    })();
    expect($defauts['liens']['surveillance_active'])->toBeFalse()->and($defauts['liens']['sonde_active'])->toBeFalse();

    config(['envoi.liens.surveillance_active' => false]);
    $dns = slDns();
    $this->artisan('envoi:liens:listes')->assertSuccessful();
    $this->artisan('envoi:liens:sonde')->assertSuccessful();
    expect($dns->vus)->toBe([])->and(DB::table('envoi_liens_hotes')->count())->toBe(0);

    $taches = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'envoi:liens:'));
    expect($taches->map->expression->values()->all())->toBe(['*/15 * * * *', '7 * * * *']);
    foreach ($taches as $t) {
        expect($t->filtersPass(app()))->toBeFalse();
    }
});

test('L5B-S : le site principal et les hôtes des séquences actives sont surveillés dans chaque espace', function () {
    $sid = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $sid, 'workspace_id' => $this->ws, 'nom' => 'S', 'fenetre_debut' => 9, 'fenetre_fin' => 17]);
    DB::table('envoi_sequence_etapes')->insert(['workspace_id' => $this->ws, 'sequence_id' => $sid, 'rang' => 1, 'delai_jours_ouvres' => 0, 'sujet' => 's', 'corps' => 'Voir https://' . SL_HOTE . '/a et https://192.0.2.4/x']);
    $autre = slEspace();
    $dns = slDns();
    $this->artisan('envoi:liens:listes')->assertSuccessful();

    expect(DB::table('envoi_liens_hotes')->where('workspace_id', $this->ws)->orderBy('hote')->pluck('hote')->all())->toBe([SL_HOTE, SL_SITE])
        ->and(DB::table('envoi_liens_hotes')->where('workspace_id', $autre)->pluck('hote')->all())->toBe([SL_SITE])
        // Un hôte présent dans deux espaces n'est interrogé qu'une fois ; ses domaines parents aussi.
        ->and(count(array_keys($dns->vus, SL_SITE . '.dbl.spamhaus.org')))->toBe(1)
        ->and($dns->vus)->toContain('example.test.multi.surbl.org')
        ->and(slHote($this)->liste_statut)->toBe('non_liste');
});

test('L5B-S : hôte listé (DBL ou SURBL, lui-même ou son domaine) => suspendu, UNE alerte, trace', function (string $nom, string $code) {
    Log::spy();
    slEnregistrer($this, SL_HOTE);
    slDns([$nom => [$code]]);
    $this->artisan('envoi:liens:listes');
    $this->artisan('envoi:liens:listes');

    expect(slHote($this)->suspendu_le)->not->toBeNull()->and(slHote($this)->liste_statut)->toBe('liste')
        ->and(DB::table('envoi_liens_controles')->where('hote_id', slHote($this)->id)->where('nature', 'suspension')->count())->toBe(1)
        ->and(DB::table('business_events')->where('action', 'envoi.liens.hote_suspendu')->where('resource_id', (string) slHote($this)->id)->count())->toBe(1);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m, array $c = []) => ($c['hote'] ?? null) === SL_HOTE)->once();
})->with([
    'DBL' => [SL_HOTE . '.dbl.spamhaus.org', '127.0.1.2'],
    'SURBL' => [SL_HOTE . '.multi.surbl.org', '127.0.0.64'],
    'domaine parent' => ['example.test.multi.surbl.org', '127.0.0.8'],
]);

test('L5B-S : réponse douteuse ou panne => jamais « listé », attente au-delà de la tolérance', function (array $reponses, array $serveurs) {
    slEnregistrer($this, SL_HOTE);
    slDns();
    $this->artisan('envoi:liens:listes')->assertSuccessful();
    expect(slPorte($this, 'https://' . SL_HOTE . '/a'))->toBeNull();

    slDns($reponses, $serveurs);
    Carbon::setTestNow(now()->addMinutes(15));
    $this->artisan('envoi:liens:listes')->assertFailed();
    expect(slHote($this)->liste_statut)->toBe('douteux')->and(slHote($this)->suspendu_le)->toBeNull()
        ->and(slPorte($this, 'https://' . SL_HOTE . '/a'))->toBeNull(); // un seul raté ne retient rien

    Carbon::setTestNow(now()->addMinutes(45));
    $this->artisan('envoi:liens:listes');
    $refus = slPorte($this, 'https://' . SL_HOTE . '/a');
    expect($refus?->attente)->toBeTrue()->and(slHote($this)->suspendu_le)->toBeNull();
})->with([
    'refus DBL (résolveur public)' => [[SL_HOTE . '.dbl.spamhaus.org' => ['127.255.255.254']], ['127.0.0.1']],
    'requête IP refusée' => [[SL_HOTE . '.dbl.spamhaus.org' => ['127.0.1.255']], ['127.0.0.1']],
    'SURBL accès refusé' => [[SL_HOTE . '.multi.surbl.org' => ['127.0.0.1']], ['127.0.0.1']],
    'adresse quelconque (DNS menteur)' => [[SL_HOTE . '.multi.surbl.org' => ['203.0.113.9']], ['127.0.0.1']],
    'panne DNS' => [[SL_HOTE . '.dbl.spamhaus.org' => null], ['127.0.0.1']],
    'point de test muet' => [['test.surbl.org.multi.surbl.org' => []], ['127.0.0.1']],
    'serveur de noms public' => [[], ['8.8.8.8']],
]);

test('L5B-S : un point de test muet disqualifie une réponse « listé » de SA zone', function () {
    slEnregistrer($this, SL_HOTE);
    slDns(['dbltest.com.dbl.spamhaus.org' => [], SL_HOTE . '.dbl.spamhaus.org' => ['127.0.1.2']]);
    $this->artisan('envoi:liens:listes');
    expect(slHote($this)->liste_statut)->toBe('douteux')->and(slHote($this)->suspendu_le)->toBeNull();
});

test('L5B-S : hôte suspendu => aucun message qui le porte ne part, même en « avertir », même écrit nu', function () {
    slEnregistrer($this, SL_HOTE, 'sain.example.test');
    slDns([SL_HOTE . '.dbl.spamhaus.org' => ['127.0.1.4']]);
    $this->artisan('envoi:liens:listes');
    config(['envoi.liens.mode' => 'avertir', 'envoi.liens.surveillance_active' => false]);

    foreach (['https://' . SL_HOTE . '/a', 'Voir ' . SL_HOTE, 'https://www.' . SL_HOTE . '/a'] as $corps) {
        expect(slPorte($this, $corps)?->attente)->toBeTrue($corps);
    }
    expect(slPorte($this, 'https://sain.example.test/a'))->toBeNull();
    // Le même hôte dans un autre espace, non suspendu, n'est pas concerné.
    $this->ws = slEspace();
    WorkspaceContext::set($this->ws);
    expect(slPorte($this, 'https://' . SL_HOTE . '/a'))->toBeNull();
});

test('L5B-S : hôte jamais contrôlé => attente, et l\'hôte est à enregistrer ; en « avertir », rien ne bloque et il est enregistré', function () {
    $refus = slPorte($this, 'https://' . SL_HOTE . '/a');
    expect($refus?->attente)->toBeTrue()->and($refus?->hotesAVerifier)->toBe([SL_HOTE]);
    config(['envoi.liens.mode' => 'avertir']);
    expect(slPorte($this, 'https://' . SL_HOTE . '/a'))->toBeNull()->and(slHote($this))->not->toBeNull();
});

// --- reprise manuelle ----------------------------------------------------------------------------------------------------

test('L5B-S reprise : jamais automatique ; opérateur + contrôle favorable ; tracée', function () {
    slEnregistrer($this, SL_HOTE);
    slDns([SL_HOTE . '.dbl.spamhaus.org' => ['127.0.1.2']]);
    $this->artisan('envoi:liens:listes');
    $id = (int) slHote($this)->id;
    slReprise($this, $id)->assertStatus(409)->assertJsonPath('error', 'encore_liste');

    Carbon::setTestNow(now()->addMinutes(15));
    slDns();
    $this->artisan('envoi:liens:listes');
    expect(slHote($this)->liste_statut)->toBe('non_liste')->and(slHote($this)->suspendu_le)->not->toBeNull()
        ->and(slPorte($this, 'https://' . SL_HOTE . '/a'))->not->toBeNull();

    slReprise($this, $id, ['motif' => 'court'])->assertStatus(422);
    slReprise($this, $id)->assertOk()->assertJsonPath('suspendu_le', null)->assertJsonPath('hote', SL_HOTE);
    WorkspaceContext::set($this->ws);
    $trace = DB::table('envoi_liens_controles')->where('hote_id', $id)->where('nature', 'reprise')->first();
    expect($trace->auteur)->toBe((string) $this->user->id)->and($trace->motif)->toBe('Hôte sorti de la liste')
        ->and(DB::table('business_events')->where('action', 'envoi.liens.hote_repris')->count())->toBe(1)
        ->and(slPorte($this, 'https://' . SL_HOTE . '/a'))->toBeNull();
    slReprise($this, $id)->assertStatus(409)->assertJsonPath('error', 'pas_suspendu');
});

test('L5B-S reprise refusée : non opérateur, sans code, jeton d\'API, hôte d\'un autre espace', function () {
    slEnregistrer($this, SL_HOTE);
    DB::table('envoi_liens_hotes')->where('hote', SL_HOTE)->update(['suspendu_le' => now()->subHour(), 'non_liste_le' => now()]);
    $id = (int) slHote($this)->id;
    $url = "/api/v1/envoi/liens/hotes/{$id}/reprise";
    $corps = ['motif' => 'Hôte sorti de la liste'];

    $this->actingAs($this->user)->withSession(['2fa_passed_at' => now()->toIso8601String()])->postJson($url, $corps, ['Origin' => 'http://localhost'])
        ->assertForbidden()->assertJsonPath('error', 'confirmation_requise');
    config(['envoi.operateurs_plateforme' => []]);
    slReprise($this, $id)->assertForbidden()->assertJsonPath('error', 'operateur_requis');
    config(['envoi.operateurs_plateforme' => [(string) $this->user->id]]);

    $autre = slEspace();
    $idAutre = WorkspaceContext::run($autre, function () use ($autre): int {
        (new DepotHotesLiens)->enregistrer($autre, [SL_HOTE]);
        DB::table('envoi_liens_hotes')->where('workspace_id', $autre)->update(['suspendu_le' => now()->subHour(), 'non_liste_le' => now()]);

        return (int) DB::table('envoi_liens_hotes')->where('workspace_id', $autre)->value('id');
    });
    slReprise($this, $idAutre)->assertNotFound();
    $this->getJson("/api/v1/envoi/liens/hotes/{$idAutre}/controles")->assertNotFound();

    $jeton = $this->user->createToken('test')->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($jeton)->postJson($url, $corps)->assertForbidden();
    expect(DB::table('envoi_liens_hotes')->whereNull('suspendu_le')->where('hote', SL_HOTE)->count())->toBe(0);
});

test('L5B-S lecture : hôtes de l\'espace seulement, puis historique d\'un hôte', function () {
    slEnregistrer($this, SL_HOTE);
    $this->artisan('envoi:liens:listes');
    WorkspaceContext::run($autre = slEspace(), fn () => (new DepotHotesLiens)->enregistrer($autre, ['cache.example.test']));
    $this->actingAs($this->user)->withSession(['2fa_passed_at' => now()->toIso8601String()]);
    $r = $this->getJson('/api/v1/envoi/liens/hotes')->assertOk()->assertJsonPath('surveillance_active', true)->assertJsonPath('sonde_active', false);
    expect(array_column($r->json('data'), 'hote'))->toBe([SL_HOTE, SL_SITE])
        ->and($r->json('data.0'))->toHaveKeys(['id', 'hote', 'liste_statut', 'liste_controle_le', 'suspendu_le', 'suspension_motif', 'sonde_statut', 'sonde_controle_le', 'repris_le', 'reprise_possible']);
    $this->getJson('/api/v1/envoi/liens/hotes/' . $r->json('data.0.id') . '/controles')->assertOk()
        ->assertJsonPath('data.0.nature', 'listes')->assertJsonPath('data.0.resultat', 'non_liste');
});

test('L5B-S lecture : « peut_reprendre » suit le droit d\'opérateur de la plateforme', function () {
    slEnregistrer($this, SL_HOTE);
    $this->actingAs($this->user)->withSession(['2fa_passed_at' => now()->toIso8601String()]);
    config(['envoi.operateurs_plateforme' => [(string) $this->user->id]]);
    $this->getJson('/api/v1/envoi/liens/hotes')->assertOk()->assertJsonPath('peut_reprendre', true);
    config(['envoi.operateurs_plateforme' => []]);
    $this->getJson('/api/v1/envoi/liens/hotes')->assertOk()->assertJsonPath('peut_reprendre', false);
});

// --- (3) sonde HTTP -------------------------------------------------------------------------------------------------------

test('L5B-S sonde : N échecs de suite => « lien injoignable » ; un succès efface le motif', function () {
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true]);
    slEnregistrer($this, SL_HOTE);
    slAdresses();
    $etat = 503;
    Http::fake(['https://' . SL_HOTE . '/*' => function () use (&$etat) {
        return Http::response('', $etat);
    }, '*' => Http::response('', 404)]);

    for ($i = 1; $i <= 3; $i++) {
        expect(slHote($this)->sonde_statut)->not->toBe('injoignable');
        $this->artisan('envoi:liens:sonde');
        Carbon::setTestNow(now()->addHour());
    }
    expect(slHote($this)->sonde_statut)->toBe('injoignable');
    $refus = slPorte($this, 'https://' . SL_HOTE . '/a');
    // Test modifié : pourquoi (relecture de #1043, remarque 1) — un hôte muet n'est pas une faute du message : on réessaie dans 2 h, pas 24.
    expect($refus?->attente)->toBeTrue()->and($refus?->motifs)->toBe(['Lien injoignable : « ' . SL_HOTE . ' ».']);

    $etat = 302; // une redirection prouve que l'hôte répond ; elle n'est jamais suivie
    $this->artisan('envoi:liens:sonde');
    expect(slHote($this)->sonde_statut)->toBe('joignable')->and(slPorte($this, 'https://' . SL_HOTE . '/a'))->toBeNull();
});

test('L5B-S sonde : aucun hôte joignable au même passage => panne de NOTRE côté, personne n\'est déclaré injoignable', function () {
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true]);
    slEnregistrer($this, SL_HOTE);
    slAdresses();
    Http::fake(fn () => throw new ConnectionException('délai dépassé'));
    for ($i = 0; $i < 5; $i++) {
        $this->artisan('envoi:liens:sonde')->assertFailed();
        Carbon::setTestNow(now()->addHour());
    }
    expect(slHote($this)->sonde_statut)->toBe('douteux')->and((int) slHote($this)->sonde_echecs)->toBe(0)
        ->and(slPorte($this, 'https://' . SL_HOTE . '/a')?->attente)->toBeTrue();
});

test('L5B-S sonde : SSRF — aucune requête vers une adresse non publique ; connexion épinglée, sans redirection, sans corps, délais courts', function () {
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true]);
    slEnregistrer($this, 'interne.example.test', 'mixte.example.test', 'vide.example.test');
    slAdresses(['interne.example.test' => ['10.0.0.5'], 'mixte.example.test' => ['93.184.215.14', '169.254.169.254'], 'vide.example.test' => []]);
    $vues = [];
    Http::fake(function ($requete, array $options) use (&$vues) {
        $vues[] = [$requete->method(), $requete->url(), $options];

        return Http::response('', 200);
    });
    $this->artisan('envoi:liens:sonde');

    expect($vues)->toHaveCount(1)->and($vues[0][0])->toBe('HEAD')->and($vues[0][1])->toBe('https://' . SL_SITE . '/');
    $o = $vues[0][2];
    expect($o['allow_redirects'])->toBeFalse()->and($o['timeout'])->toBeLessThanOrEqual(10)->and($o['connect_timeout'])->toBeLessThanOrEqual(5)
        ->and($o['proxy'])->toBe('')->and($o['curl'][CURLOPT_RESOLVE])->toBe([SL_SITE . ':443:93.184.215.14'])
        ->and($o['curl'][CURLOPT_MAXFILESIZE])->toBeLessThanOrEqual(65536);
});

// --- relecture de #1043 : lien de désinscription, alertes, robustesse ------------------------------------------------------

/** Message complet : en-tête `List-Unsubscribe`, et le même lien dans le corps si `$dansLeCorps`. */
function slPorteDesinscription($t, bool $dansLeCorps): ?RefusContenu
{
    $lien = 'https://' . SL_HOTE . '/d/jeton';
    $ins = (object) ['id' => (string) Str::uuid(), 'sequence_id' => (string) Str::uuid(), 'entreprise_id' => 0, 'empreinte_adresse' => hash('sha256', 'x@cible.example.test')];
    try {
        (new GardeLiens)->exiger($t->ws, $ins, 1, "Subject: s\r\nList-Unsubscribe: <{$lien}>,\r\n <mailto:stop@envoi.example.test>\r\n\r\nBonjour" . ($dansLeCorps ? "\r\nSe désinscrire : {$lien}" : ''), 'example.test', []);
    } catch (RefusContenu $e) {
        return $e;
    }

    return null;
}

test('L5B-S : lien de désinscription mort ou suspendu => le message est RETENU, dans les deux modes', function (string $mode, bool $dansLeCorps, array $etat, MotifLien $motif) {
    config(['envoi.liens.mode' => $mode, 'envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true]);
    slEnregistrer($this, SL_HOTE);
    DB::table('envoi_liens_hotes')->where('hote', SL_HOTE)->update(['joignable_le' => now()]);
    expect(slPorteDesinscription($this, $dansLeCorps))->toBeNull();

    DB::table('envoi_liens_hotes')->where('hote', SL_HOTE)->update($etat);
    $refus = slPorteDesinscription($this, $dansLeCorps);
    expect($refus?->attente)->toBeTrue()->and($refus?->motifs)->toBe([$motif->texte(SL_HOTE)]);
})->with(['bloquer', 'avertir'])->with(['corps et en-tête' => true, 'en-tête seul' => false])->with([
    'mort' => [['sonde_statut' => 'injoignable'], MotifLien::LienInjoignable],
    'suspendu' => [['suspendu_le' => '2026-12-15 09:00:00+00'], MotifLien::HoteSuspendu],
]);

test('L5B-S : un lien ordinaire mort ne retient rien en « avertir » ; en « bloquer », un motif de contenu garde ses 24 h', function () {
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true, 'envoi.liens.mode' => 'avertir']);
    slEnregistrer($this, SL_HOTE);
    DB::table('envoi_liens_hotes')->where('hote', SL_HOTE)->update(['sonde_statut' => 'injoignable']);
    expect(slPorte($this, 'https://' . SL_HOTE . '/a'))->toBeNull();
    config(['envoi.liens.mode' => 'bloquer']);
    $refus = slPorte($this, 'https://' . SL_HOTE . '/a et https://bit.ly/x');
    expect($refus?->attente)->toBeFalse()->and($refus?->motifs)->toContain(MotifLien::LienInjoignable->texte(SL_HOTE), MotifLien::Raccourcisseur->texte('bit.ly'));
});

test('L5B-S : une tâche de surveillance en échec => UNE alerte critique, répétée une fois par heure au plus', function (string $commande) {
    Log::spy();
    $tache = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, $commande));
    $finir = fn (int $code) => $tache->finish(app(), $code);
    $alertes = fn (int $n) => Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, $commande))->times($n);

    $finir(0);
    Log::shouldNotHaveReceived('critical');
    $finir(1);
    $finir(1);
    $alertes(1);
    Carbon::setTestNow(now()->addMinutes(61));
    $finir(1);
    $alertes(2);
})->with(['envoi:liens:listes', 'envoi:liens:sonde']);

test('L5B-S : alerte de suspension perdue (processus tué après l\'écriture) => refaite au passage suivant, une seule fois', function () {
    slEnregistrer($this, SL_HOTE);
    slDns([SL_HOTE . '.dbl.spamhaus.org' => ['127.0.1.2']]);
    $recues = 0;
    $tue = true;
    Log::listen(function ($e) use (&$recues, &$tue) {
        if ($e->level === 'critical' && ($e->context['hote'] ?? null) === SL_HOTE) {
            if ($tue) {
                $tue = false;
                throw new RuntimeException('processus tué');
            }
            $recues++;
        }
    });
    $this->artisan('envoi:liens:listes');
    expect(slHote($this)->suspendu_le)->not->toBeNull()->and($recues)->toBe(0); // la suspension tient, l'alerte manque
    $this->artisan('envoi:liens:listes');
    $this->artisan('envoi:liens:listes');
    expect($recues)->toBe(1)->and(DB::table('business_events')->where('action', 'envoi.liens.hote_suspendu')->count())->toBe(1);
});

test('L5B-S sonde : un hôte devenu injoignable => UNE alerte critique par panne', function () {
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true, 'envoi.liens.sonde_echecs_max' => 1]);
    slEnregistrer($this, SL_HOTE);
    slAdresses();
    $etat = 503;
    Http::fake(['https://' . SL_HOTE . '/*' => function () use (&$etat) {
        return Http::response('', $etat);
    }, '*' => Http::response('', 200)]);
    Log::spy();
    $alertes = fn (int $n) => Log::shouldHaveReceived('critical')->withArgs(fn (string $m, array $c = []) => ($c['hote'] ?? null) === SL_HOTE)->times($n);
    foreach ([503, 503, 200, 503, 503] as $i => $etat) {
        $this->artisan('envoi:liens:sonde');
        Carbon::setTestNow(now()->addHour());
        $alertes($i < 3 ? 1 : 2);
    }
});

test('L5B-S : un espace en erreur n\'arrête pas le contrôle des autres, et la commande le dit', function () {
    $sain = slEspace();
    DB::unprepared("CREATE FUNCTION zz_panne() RETURNS trigger LANGUAGE plpgsql AS \$f\$ BEGIN IF NEW.workspace_id = '{$this->ws}' THEN RAISE EXCEPTION 'panne'; END IF; RETURN NEW; END \$f\$;
        CREATE TRIGGER zz_panne BEFORE INSERT ON envoi_liens_hotes FOR EACH ROW EXECUTE FUNCTION zz_panne();");
    $autre = slEspace();
    $this->artisan('envoi:liens:listes')->assertFailed();
    expect(DB::table('envoi_liens_hotes')->where('liste_statut', 'non_liste')->pluck('workspace_id')->sort()->values()->all())
        ->toBe(collect([$sain, $autre])->sort()->values()->all());
});

test('L5B-S sonde : durée totale bornée ; les hôtes non sondés passent les premiers au passage suivant', function () {
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true]);
    $hotes = array_map(fn (int $i) => sprintf('h%03d.example.test', $i), range(1, 80));
    slEnregistrer($this, ...$hotes);
    slAdresses();
    $debut = now();
    Http::fake(function () {
        Carbon::setTestNow(now()->addSeconds(8)); // un hôte muet : 8 s en https, 8 s en http

        throw new ConnectionException('délai dépassé');
    });
    $this->artisan('envoi:liens:sonde')->assertFailed();
    expect($debut->diffInSeconds(now()))->toBeLessThanOrEqual(616);
    $restants = DB::table('envoi_liens_hotes')->where('workspace_id', $this->ws)->whereNull('sonde_controle_le')->pluck('hote')->all();
    expect($restants)->not->toBe([]);

    Carbon::setTestNow(now()->addHour());
    $vus = [];
    Http::swap((new Factory)->preventStrayRequests()->fake(function ($requete) use (&$vus) {
        $vus[] = parse_url($requete->url(), PHP_URL_HOST);

        return Http::response('', 200);
    }));
    $this->artisan('envoi:liens:sonde')->assertSuccessful();
    expect(array_diff($restants, array_slice($vus, 0, count($restants))))->toBe([])->and($vus)->toHaveCount(81);
});

test('L5B-S reprise : un contrôle favorable ANCIEN ne suffit pas', function () {
    slEnregistrer($this, SL_HOTE);
    DB::table('envoi_liens_hotes')->where('hote', SL_HOTE)->update(['liste_statut' => 'non_liste', 'suspendu_le' => now()->subDays(3), 'non_liste_le' => now()->subHours(2)]);
    $id = (int) slHote($this)->id;
    slReprise($this, $id)->assertStatus(409)->assertJsonPath('error', 'encore_liste');
    WorkspaceContext::set($this->ws);
    DB::table('envoi_liens_hotes')->where('hote', SL_HOTE)->update(['non_liste_le' => now()->subMinutes(10)]);
    slReprise($this, $id)->assertOk();
});

// --- schéma -----------------------------------------------------------------------------------------------------------------

test('L5B-S schéma : journal en ajout seul, hôte jamais supprimé, retour refusé dès qu\'une ligne existe', function () {
    slEnregistrer($this, SL_HOTE);
    $this->artisan('envoi:liens:listes');
    $essai = fn (Closure $f) => fn () => DB::transaction($f);
    expect($essai(fn () => DB::table('envoi_liens_controles')->update(['resultat' => 'liste'])))->toThrow(QueryException::class)
        ->and($essai(fn () => DB::table('envoi_liens_controles')->delete()))->toThrow(QueryException::class)
        ->and($essai(fn () => DB::table('envoi_liens_hotes')->delete()))->toThrow(QueryException::class);
    $migration = require database_path('migrations/2026_12_22_000840_envoi_liens_surveillance.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
});

test('L5B-S sonde : une panne de NOTRE côté n\'efface pas « injoignable » : le lien de désinscription mort retient toujours, même en « avertir »', function () {
    config(['envoi.liens.surveillance_active' => false, 'envoi.liens.sonde_active' => true, 'envoi.liens.mode' => 'avertir']);
    slEnregistrer($this, 'stop.example.test');
    DB::table('envoi_liens_hotes')->where('hote', 'stop.example.test')->update(['sonde_statut' => 'injoignable', 'sonde_echecs' => 3]);
    slAdresses();
    Http::fake(fn () => throw new ConnectionException('délai dépassé'));
    $this->artisan('envoi:liens:sonde')->assertFailed();

    $ins = (object) ['id' => (string) Str::uuid(), 'sequence_id' => (string) Str::uuid(), 'entreprise_id' => 0, 'empreinte_adresse' => hash('sha256', 'x@cible.example.test')];
    $brut = "Subject: s\r\nList-Unsubscribe: <https://stop.example.test/d/abc>\r\n\r\nSe désinscrire : https://stop.example.test/d/abc";
    expect(slHote($this, 'stop.example.test')->sonde_statut)->toBe('injoignable')
        ->and(fn () => (new GardeLiens)->exiger($this->ws, $ins, 2, $brut, 'example.test', []))->toThrow(RefusContenu::class);
});
