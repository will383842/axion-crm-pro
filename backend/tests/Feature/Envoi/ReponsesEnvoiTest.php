<?php

/**
 * U5 — « Envoyer la réponse » part vraiment, par la chaîne existante (contrôleur, départ réservé, passerelle, aiguilleur, client signé) ; seule la
 * passerelle distante est simulée. Requêtes jouées sous `axion_app` (RLS et droits réels). Aucun réseau, aucun envoi réel, données fictives.
 */

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Desinscription\EnvoiRetraitsDemandes;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\Exceptions\InjectionIncertaine;
use App\Envoi\Imap\ClasseRetour;
use App\Envoi\Imap\InscriptionsDuRetour;
use App\Envoi\Imap\RecepteurRetoursSequence;
use App\Envoi\Imap\RetourDetecte;
use App\Envoi\JourEnvoi;
use App\Envoi\Reponses\DepartReponse;
use App\Envoi\Reponses\EchangesEnvoyes;
use App\Envoi\Reponses\EnvoiReponse;
use App\Envoi\Reponses\PortesReponse;
use App\Envoi\Reponses\RefusDeRepondre;
use App\Envoi\Reponses\ServiceReponses;
use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Restauration\Rattrapage;
use App\Envoi\Restauration\TemoinBase;
use App\Envoi\Serveur\Acces\AccesServeur;
use App\Envoi\Serveur\Acces\DepotAccesServeur;
use App\Services\Rgpd\EchangesDuDemandeur;
use App\Services\Rgpd\FichesDuDemandeur;
use App\Services\Rgpd\GdprErasureService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Passerelle\Injection\Validateur;
use Tests\Support\AccordFeuVert;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\DoublonsFixtures;
use Tests\Support\EspaceReponse as E;
use Tests\Support\EspaceTemoins;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const REN_AUTRE = 'alexandra.autre@personne.example.test';
const REN_TEXTE = "Bonjour Alex,\n\nVoici les détails demandés : à très vite.";

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->pki = (string) tempnam(sys_get_temp_dir(), 'reponse-envoi');
    EspaceTemoins::reglages($this->pki);
    config(['envoi.serveur.tolere_transaction_englobante' => true, 'envoi.smtp_tolere_transaction_englobante' => true, 'envoi.plafond_jour' => 50, 'envoi.plafond_global_jour' => 50]);
    $this->recus = [];
    $this->serveur = fn () => null;
    $this->demandes = [];
    $this->delais = [];
    $this->etat = fn (string $id): array => [200, ['id_injection' => $id, 'etat' => 'inconnu']];
    EspaceTemoins::serveur(function ($r, string $a): ?array {
        $this->recus[] = ['a' => $a, 'cle' => json_decode($r->body(), true)['id_injection']] + E::lire((string) base64_decode(json_decode($r->body(), true)['message']));

        return ($this->serveur)($a);
    }, function ($r, array $options): ?array {
        $this->demandes[] = basename(parse_url($r->url(), PHP_URL_PATH));
        $this->delais[] = $options;

        return str_contains($r->url(), '/v1/injections/') ? ($this->etat)(end($this->demandes)) : null;
    });
    $this->ws = E::creer();
    Artisan::call('envoi:sante');
    $this->owner = E::compte($this->ws, 'owner');
    $this->ecrit = E::ecrite($this->ws);
    $this->id = E::repond($this->ws, $this->ecrit['message_id']);
    ServiceReponses::$niveauTolere = DB::transactionLevel();
});

afterEach(function () {
    ServiceReponses::$niveauTolere = 0;
    Carbon::setTestNow();
    WorkspaceContext::clear();
    @unlink($this->pki);
});

/** La requête de l'écran, sous le rôle applicatif. */
function renEnvoyer(object $t, ?string $cle = null, string $corps = REN_TEXTE, ?int $id = null, array $en_plus = []): TestResponse
{
    WorkspaceContext::clear();
    DB::statement('SET ROLE "' . config('database.connections.pgsql_app.username') . '"');
    try {
        return $t->actingAs($t->compte ?? $t->owner)->postJson('/api/v1/envoi/reponses/' . ($id ?? $t->id) . '/repondre', $en_plus + ['corps' => $corps, 'cle_rejeu' => $cle ?? (string) Str::uuid()]);
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** Refus : le bon code, sa phrase, au contrat, rien n'est parti ; et le même texte peut repartir. */
function renRefuse(object $t, string $code, ?string $cle = null): void
{
    $r = renEnvoyer($t, $cle)->assertStatus(409);
    expect($r->json('error'))->toBe($code)->and($r->json('message'))->toStartWith(EnvoiReponse::phrase($code))->not->toContain('example.test')
        ->and(ContratOpenApiEnvoi::ecartsReponse('reponses.yaml', '/envoi/reponses/{id}/repondre', 'post', 409, $r->json()))->toBe([])->and($t->recus)->toBe([])
        ->and(DB::table('envoi_departs')->where('issue', '<>', 'abandonne')->count())->toBe(0)->and(DB::table('envoi_registre_envois')->count())->toBe(0);
}

function renPhotoSequence(object $t): array
{
    return [(array) DB::table('envoi_inscriptions')->where('id', $t->ecrit['inscription'])->sole(), DB::table('envoi_messages')->count(), DB::table('envoi_inscriptions_evenements')->count()];
}

// ── De bout en bout ──────────────────────────────────────────────────────────

test('de bout en bout : la réponse reçue, écrite, envoyée ; la personne répond encore, et le fil se suit', function () {
    $avant = renPhotoSequence($this);
    $r = renEnvoyer($this, corps: REN_TEXTE)->assertOk();
    expect(ContratOpenApiEnvoi::ecarts('reponses.yaml', 'ReponseApresGeste', $r->json()))->toBe([])->and($this->recus)->toHaveCount(1);
    $m = $this->recus[0];
    expect($m['a'])->toBe(E::PERSONNE)->and($m['to'])->toBe(E::PERSONNE)->and($m['from'])->toEndWith('<' . E::boite($this->ws) . '>')->and($m['reply-to'])->toBe(E::boite($this->ws))
        ->and($m['subject'])->toBe('Re: Objet ZZ')->and($m['in-reply-to'])->toBe($this->ecrit['message_id'])->and($m['references'])->toBe($this->ecrit['message_id'])
        ->and($m['corps'])->toStartWith(str_replace("\n", "\r\n", REN_TEXTE))->not->toContain('{')->not->toContain('<p>')->and($m['html'])->not->toContain('{');
    // Une écriture humaine n'est pas une relance : rien n'a bougé dans la séquence.
    expect(renPhotoSequence($this))->toBe($avant);

    // Registre : le texte tapé, chiffré, au nom de la personne qui a écrit.
    $registre = DB::table('envoi_registre_envois')->sole();
    $depart = DB::table('envoi_departs')->sole();
    expect([$registre->origine, $registre->contact_id, $registre->entreprise_id, $registre->sequence_id, $depart->issue, $depart->user_id])->toBe(['individuel', $this->ecrit['contact'], $this->ecrit['entreprise'], null, 'parti', $this->owner->id])
        ->and(json_encode(DB::table('envoi_contenus_envoyes')->sole()))->not->toContain('détails');
    // Plafonds de la boîte : elle compte, comme tout message.
    $depot = new DepotChauffe;
    expect($depot->envoyesBoite($this->ws, $depot->boiteId($this->ws, E::boite($this->ws)), JourEnvoi::de()))->toBe(1)->and((new DepotSocleDb)->injectesLe($this->ws, JourEnvoi::de()))->toBe(1);
    // Journal : le geste et son auteur, jamais le contenu ni l'adresse.
    $trace = DB::table('business_events')->where('action', 'like', 'envoi.reponse.%')->sole();
    expect([$trace->action, $trace->actor_user_id, $trace->resource_id])->toBe(['envoi.reponse.envoyee', $this->owner->id, (string) $this->id])->and(json_encode($trace))->not->toContain('détails')->not->toContain('example.test');
    $this->actingAs($this->owner)->getJson("/api/v1/envoi/reponses/{$this->id}")->assertOk()->assertJsonPath('fil.2.etat', 'parti')->assertJsonPath('fil.2.de', E::boite($this->ws));

    // Elle répond à NOTRE réponse : retrouvée, et la suivante cite tout le fil, dans l'ordre.
    Carbon::setTestNow(now()->addMinutes(10));
    $this->id = E::repond($this->ws, $m['message-id'], 'Merci !');
    renEnvoyer($this, corps: 'Avec plaisir.')->assertOk();
    expect($this->recus)->toHaveCount(2)->and($this->recus[1]['in-reply-to'])->toBe($m['message-id'])->and($this->recus[1]['references'])->toBe($this->ecrit['message_id'] . ' ' . $m['message-id'])
        ->and($this->recus[1]['message-id'])->not->toBe($m['message-id']);
});

test('dossier d’accès, par la vraie chaîne : la réponse à NOTRE réponse suit la fiche à qui l’on écrivait, même si l’adresse a changé de mains', function () {
    renEnvoyer($this)->assertOk();
    Carbon::setTestNow(now()->addMinutes(10));
    E::repond($this->ws, $this->recus[0]['message-id'], 'Merci, suite du premier échange.');
    $lire = fn (): array => WorkspaceContext::run($this->ws, fn () => app(EchangesDuDemandeur::class)->lire($this->ws, E::PERSONNE, FichesDuDemandeur::lire(E::PERSONNE, $this->ws)));
    expect(array_column($lire()['reponses'], 'texte'))->toHaveCount(2)->toContain('Merci, suite du premier échange.')->and($lire()['a_verifier'])->toBe(0);

    DB::table('contacts')->where('id', $this->ecrit['contact'])->update(['email' => REN_AUTRE]);
    DoublonsFixtures::contact($this->ws, $this->ecrit['entreprise'], 'Zoe', 'ZZSUIVANTE', ['email' => E::PERSONNE]);
    expect($lire())->toBe(['messages' => [], 'reponses' => [], 'a_verifier' => 3]);
});

test('depuis un domaine réservé aux clients, à une fiche devenue cliente : la réponse part, seule la prospection est fermée', function () {
    config(['envoi.liens.domaines_clients' => [strtoupper(EspaceTemoins::domaine($this->ws))]]);
    DB::table('companies')->where('id', $this->ecrit['entreprise'])->update(['lifecycle_stage' => 'client']);
    renEnvoyer($this)->assertOk();
    expect($this->recus)->toHaveCount(1)->and($this->recus[0]['from'])->toContain(E::boite($this->ws));
});

test('le navigateur ne choisit rien : destinataire, boîte et objet qu’il envoie sont ignorés', function () {
    renEnvoyer($this, en_plus: ['a' => 'intrus@example.test', 'destinataire' => 'intrus@example.test', 'to' => 'intrus@example.test', 'boite_id' => 'x', 'de' => 'intrus@example.test', 'objet' => 'Autre'])->assertOk();
    expect(array_column($this->recus, 'a'))->toBe([E::PERSONNE])->and($this->recus[0]['subject'])->toBe('Re: Objet ZZ')->and($this->recus[0]['from'])->toContain(E::boite($this->ws));
});

test('le vrai contrôle d’entrée de la passerelle accepte ce message, dans la seule forme qu’elle admet ; le texte tapé reste du texte', function () {
    spl_autoload_register($charger = static function (string $c): void {
        if (str_starts_with($c, 'Passerelle\\')) {
            require_once base_path('../infra/serveur-envoi/passerelle/src/' . str_replace('\\', '/', substr($c, 11)) . '.php');
        }
    });
    $valides = [];
    try {
        EspaceTemoins::serveur(function ($r) use (&$valides): ?array {
            $valides[] = Validateur::valider((string) $r->body())['message'];

            return null;
        });
        renEnvoyer($this, corps: 'Si a < b & c, <b>lisez</b> ceci.')->assertOk();
    } finally {
        spl_autoload_unregister($charger);
    }
    $partie = 'charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n'; // forme exigée par `ControleAbus` (texte, puis HTML)
    expect($valides)->toHaveCount(1)->and($valides[0])->toMatch("~\r\nContent-Type: multipart/alternative; boundary=\"([^\"]+)\"\r\n.*?\r\n\r\n--\\1\r\nContent-Type: text/plain; {$partie}.*\r\n--\\1\r\nContent-Type: text/html; {$partie}.*\r\n--\\1--\r\n$~sD")
        ->and(E::lire($valides[0])['corps'])->toStartWith('Si a < b & c, <b>lisez</b> ceci.')->and(E::lire($valides[0])['html'])->toContain('Si a &lt; b &amp; c, &lt;b&gt;lisez&lt;/b&gt; ceci.');
});

test('objet : « Re: » une seule fois, ni retour à la ligne ni champ venus de l’objet reçu', function (string $recu, string $attendu) {
    expect(EnvoiReponse::objet($recu))->toBe($attendu);
})->with([['Bonjour', 'Re: Bonjour'], ['RE : Bonjour', 'RE : Bonjour'], ["Bon\r\nBcc: x@example.test", 'Re: Bon Bcc: x@example.test'], ['{{nom|x}}', 'Re: ((nom|x))'], ['', 'Re:'], ['Rep: x', 'Re: Rep: x']]);

// ── Une seule fois ───────────────────────────────────────────────────────────

test('même clé rejouée : reconnue, un seul message ; même texte sous une autre clé (page rechargée) : refusé ; un autre texte part', function () {
    $cle = (string) Str::uuid();
    renEnvoyer($this, $cle)->assertOk();
    renEnvoyer($this, $cle)->assertOk();
    renEnvoyer($this, $cle, 'Un autre texte')->assertStatus(409)->assertJsonPath('error', 'cle_autre_contenu');
    renEnvoyer($this, corps: ' ' . REN_TEXTE . "\n")->assertStatus(409)->assertJsonPath('error', 'deja_envoye');
    expect($this->recus)->toHaveCount(1);
    renEnvoyer($this, corps: 'Un complément.')->assertOk();
    expect($this->recus)->toHaveCount(2)->and($this->recus[0]['cle'])->not->toBe($this->recus[1]['cle']);
});

test('issue inconnue : dite, jamais rejouée, ni sous la même clé ni sous une autre', function () {
    $this->serveur = fn () => throw new ConnectionException('coupure');
    $cle = (string) Str::uuid();
    renEnvoyer($this, $cle)->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    $this->serveur = fn () => null;
    renEnvoyer($this, $cle)->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    expect($this->recus)->toHaveCount(1)->and(DB::table('envoi_departs')->sole()->issue)->toBe('en_cours')
        ->and(DB::table('business_events')->where('action', 'envoi.reponse.issue_inconnue')->count())->toBe(1)
        ->and(DB::table('envoi_messages_envoyes')->count())->toBe(2); // s'il est parti, un rebond ou une réponse le retrouvera
});

test('réponse du serveur illisible, alors qu’il a peut-être accepté : issue inconnue, un seul identifiant, jamais de second essai', function (Closure $reponse) {
    $appels = [];
    app()->forgetInstance(Factory::class);
    Http::clearResolvedInstances();
    Http::preventStrayRequests();
    Http::fake(['*' => function ($r) use (&$appels, $reponse) {
        $appels[] = json_decode($r->body(), true)['id_injection'] ?? null;

        return $reponse();
    }]);
    $cle = (string) Str::uuid();
    renEnvoyer($this, $cle)->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    Carbon::setTestNow(now()->addMinutes(30)); // le délai de nouvel essai du serveur est passé
    Artisan::call('envoi:sante');
    renEnvoyer($this, $cle)->assertJsonPath('error', 'depart_non_confirme');
    renEnvoyer($this)->assertJsonPath('error', 'depart_non_confirme');
    renEnvoyer($this, corps: 'Un autre texte.')->assertStatus(409)->assertJsonPath('error', 'reponse_en_cours');
    expect(array_filter($appels))->toHaveCount(1)->and(DB::table('envoi_departs')->sole()->issue)->toBe('en_cours')->and(DB::table('envoi_injections_locales')->where('cle_idempotence', 'like', 'reponse-%')->count())->toBe(1);
})->with(['502' => [fn () => Http::response('<html>Bad Gateway</html>', 502)], '500' => [fn () => Http::response('', 500)], '413' => [fn () => Http::response('', 413)],
    '202 sans signature' => [fn () => Http::response(['etat' => 'en_file'], 202)]]);

test('la passerelle elle-même ne sait pas : issue inconnue', function (Closure $panne) {
    $espion = new ServeurEspion(fn () => throw $panne());
    $this->app->instance(ServeurEnvoi::class, $espion);
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    expect($espion->appels)->toBe(1)->and(DB::table('envoi_departs')->sole()->issue)->toBe('en_cours');
})->with(['injection incertaine' => [fn () => new InjectionIncertaine(new RuntimeException('x'))], 'issue d’avant inconnue' => [fn () => EnvoiRefuse::issueIncertaine()], 'panne' => [fn () => new RuntimeException('x')]]);

test('arrêt avant l’appel, départ jamais confirmé : rien n’est parti, il ne bloque la conversation que dix minutes', function (int $minutes, bool $confirme, bool $part) {
    $cle = 'reponse-' . $this->id . '-' . Str::uuid();
    DB::table('envoi_departs')->insert(['workspace_id' => $this->ws, 'user_id' => $this->owner->id, 'cle_depart' => $cle, 'empreinte_destinataire' => str_repeat('a', 64), 'empreinte_message' => str_repeat('b', 64),
        'maj_le' => DB::raw("now() - interval '{$minutes} minutes'")]);
    $confirme && DB::table('envoi_journal_commandes')->insert(['workspace_id' => $this->ws, 'commande' => 'reponse_confirmee', 'auteur' => 'systeme', 'cle_idempotence' => $cle]);
    $r = renEnvoyer($this);
    $part ? $r->assertOk() : $r->assertStatus(409)->assertJsonPath('error', 'reponse_en_cours');
    expect($this->recus)->toHaveCount($part ? 1 : 0)->and(DB::table('envoi_departs')->where('cle_depart', $cle)->value('issue'))->toBe($part ? 'abandonne' : 'en_cours');
})->with(['récent' => [9, false, false], 'ancien' => [11, false, true], 'ancien mais confirmé : peut-être parti' => [600, true, false]]);

test('quelqu’un d’autre a répondu il y a moins de dix minutes : refus dit ; au-delà, ou par la même personne, ça part', function (bool $memePersonne, int $minutes, bool $part) {
    renEnvoyer($this)->assertOk();
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::table('envoi_departs')->update(['maj_le' => DB::raw("now() - interval '{$minutes} minutes'")]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    $this->compte = $memePersonne ? $this->owner : E::compte($this->ws, 'owner');
    $r = renEnvoyer($this, corps: 'Un complément.');
    $part ? $r->assertOk() : $r->assertStatus(409)->assertJsonPath('error', 'collegue_a_repondu');
    expect($this->recus)->toHaveCount($part ? 2 : 1);
})->with(['collègue, 9 minutes' => [false, 9, false], 'collègue, 11 minutes' => [false, 11, true], 'la même personne, tout de suite' => [true, 0, true]]);

test('arrêt juste après l’acceptation, registre pas encore écrit : la même clé le reconnaît et conclut, sans rien renvoyer', function () {
    $cle = (string) Str::uuid();
    $panne = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$panne): void {
        if ($panne && str_contains($sql, 'insert into "envoi_registre_envois"')) {
            throw new RuntimeException('arrêt');
        }
    });
    renEnvoyer($this, $cle);
    expect(DB::table('envoi_departs')->sole()->issue)->toBe('en_cours')->and(DB::table('envoi_registre_envois')->count())->toBe(0);
    $panne = false;
    renEnvoyer($this, $cle)->assertOk();
    expect($this->recus)->toHaveCount(1)->and(DB::table('envoi_departs')->sole()->issue)->toBe('parti')->and(DB::table('envoi_registre_envois')->count())->toBe(1);
});

test('le même départ conclu deux fois : une seule ligne au registre', function () {
    renEnvoyer($this)->assertOk();
    $qui = ['contact_id' => $this->ecrit['contact'], 'entreprise_id' => $this->ecrit['entreprise']];
    WorkspaceContext::run($this->ws, fn () => DepartReponse::inscrire($this->ws, DB::table('envoi_departs')->value('cle_depart'), now()->toIso8601String(), $qui, null));
    expect(DB::table('envoi_registre_envois')->count())->toBe(1);
});

test('refus certain du serveur : dit, rien n’est parti, et le même texte repart sous la même clé', function (array $reponse, string $code) {
    $cle = (string) Str::uuid();
    $this->serveur = fn () => $reponse;
    renEnvoyer($this, $cle)->assertStatus(409)->assertJsonPath('error', $code);
    expect(DB::table('envoi_departs')->sole()->issue)->toBe('abandonne')->and((new DepotSocleDb)->injectesLe($this->ws, JourEnvoi::de()))->toBe(0);
    $this->serveur = fn () => null;
    renEnvoyer($this, $cle)->assertOk();
    expect($this->recus)->toHaveCount(2)->and(DB::table('envoi_registre_envois')->count())->toBe(1);
})->with(['lien refusé par le serveur' => [[422, ['erreur' => 'lien_interdit']], 'contenu_refuse'], 'domaine refusé par le serveur' => [[422, ['erreur' => 'from_interdit']], 'serveur_attend'], 'espace en pause' => [[503, ['erreur' => 'espace_en_pause']], 'serveur_attend'],
    'report signé, avec son code' => [[429, ['code_smtp' => 450]], 'serveur_attend']]);

test('sans clé de rejeu, texte vide ou champ à remplir : refusé avant tout effet', function (array $corps, string $code) {
    WorkspaceContext::clear();
    $r = $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$this->id}/repondre", $corps + ['cle_rejeu' => (string) Str::uuid(), 'corps' => 'Bonjour'])->assertStatus(422);
    expect($r->json('error'))->toBe($code)->and($this->recus)->toBe([])->and(DB::table('envoi_departs')->count())->toBe(0);
})->with(['vide' => [['corps' => "  \n"], 'validation'], 'trop long' => [['corps' => str_repeat('a', EnvoiReponse::TEXTE_MAX + 1)], 'validation'], 'champ de l’écran' => [['corps' => 'Bonjour {prénom},'], 'champ_a_remplir'],
    'champ de l’envoi' => [['corps' => 'Bonjour {{prenom|vous}},'], 'champ_a_remplir'], 'caractère nul' => [['corps' => "a\0b"], 'validation']]);

test('sans clé de rejeu : refusé, un double clic enverrait deux messages', function () {
    $this->actingAs($this->owner)->postJson("/api/v1/envoi/reponses/{$this->id}/repondre", ['corps' => 'Bonjour'])->assertStatus(422);
    expect($this->recus)->toBe([]);
});

// ── Chaque porte, fermée une à une ───────────────────────────────────────────

test('chaque porte fermée, une à une : la vraie raison, rien ne part ; rouverte, le même texte part', function (string $code, Closure $fermer, ?Closure $rouvrir = null) {
    $cle = (string) Str::uuid();
    $fermer($this);
    renRefuse($this, $code, $cle);
    if ($rouvrir !== null) {
        $rouvrir($this);
        renEnvoyer($this, $cle)->assertOk();
        expect($this->recus)->toHaveCount(1);
    }
})->with([
    'envoi réel' => ['envoi_ferme_palier_0', fn () => config(['envoi.reel_actif' => false]), fn () => config(['envoi.reel_actif' => true])],
    'base restaurée' => ['base_restauree', fn () => app(TemoinBase::class)->declarer(new DateTimeImmutable('-1 day'), 'test'), fn () => app(TemoinBase::class)->constater('test')],
    'tout arrêter' => ['tout_arreter', fn ($t) => (new DepotSocleDb)->armerToutArreter($t->ws, 'test'), fn ($t) => (new DepotSocleDb)->leverToutArreter($t->ws, 'test')],
    'témoins' => ['mode_temoins', fn ($t) => DB::table('envoi_drapeaux')->update(['mode_temoins' => true])],
    'feu vert retiré' => ['feu_vert_non_accorde', fn ($t) => AccordFeuVert::poser($t->ws, 'retire')],
    'point du feu vert redevenu rouge' => ['feu_vert_a_revoir', fn ($t) => config(['envoi.sante.actif' => false]), fn () => config(['envoi.sante.actif' => true])],
    'boîte en pause' => ['boite_en_pause', fn () => DB::table('envoi_boites')->update(['etat' => 'en_pause', 'pause_motif' => 'test']), fn () => DB::table('envoi_boites')->update(['etat' => 'active', 'pause_motif' => null])],
    'boîte retirée' => ['boite_retiree', fn ($t) => DB::table('envoi_boites')->update(['adresse' => 'autre@' . EspaceTemoins::domaine($t->ws)]), fn ($t) => DB::table('envoi_boites')->update(['adresse' => E::boite($t->ws)])],
    'DNS du jour non vert' => ['domaine_ferme', fn ($t) => DB::table('envoi_controles_dns')->insert(['workspace_id' => $t->ws, 'domaine' => EspaceTemoins::domaine($t->ws), 'controle_le' => now()->addSecond(), 'pret' => false, 'pause' => false])],
    'domaine sur liste noire' => ['domaine_ferme', fn ($t) => DB::table('envoi_controles_listes')->insert(['workspace_id' => $t->ws, 'type' => 'domaine', 'ressource' => EspaceTemoins::domaine($t->ws), 'statut' => 'liste', 'zone' => 'z.example.test', 'pause' => true, 'controle_le' => now()->addSecond()])],
    'domaine trop récent' => ['domaine_ferme', fn () => DB::table('envoi_domaines')->update(['achete_le' => now()->subDays(3)->toDateString()]), fn () => DB::table('envoi_domaines')->update(['achete_le' => '2026-01-01'])],
    'pause d’un frein' => ['envois_en_pause', fn ($t) => (new DepotChauffe)->ouvrirPause($t->ws, 'rebonds', null, now()->toDateTimeImmutable(), null)],
    'serveur en pause' => ['envois_en_pause', fn ($t) => DB::table('envoi_kumo_etat')->updateOrInsert(['workspace_id' => $t->ws], ['en_pause' => true]), fn ($t) => DB::table('envoi_kumo_etat')->update(['en_pause' => false])],
    'avant 8 h' => ['hors_horaires', function ($t): void {
        $t->avant = Carbon::now('Europe/Paris');
        Carbon::setTestNow($t->avant->copy()->setTime(7, 59));
    }, fn ($t) => Carbon::setTestNow($t->avant)],
    'quota de la boîte' => ['plafond_atteint', fn ($t) => ($d = new DepotChauffe)->incrementer($t->ws, $d->boiteId($t->ws, E::boite($t->ws)), JourEnvoi::de(), 'autre', 'envoyes', 200)],
    'plafond de l’espace' => ['plafond_atteint', fn () => config(['envoi.plafond_jour' => 0]), fn () => config(['envoi.plafond_jour' => 50])],
    'plafond global' => ['plafond_atteint', fn () => config(['envoi.plafond_global_jour' => 0]), fn () => config(['envoi.plafond_global_jour' => 50])],
]);

test('les portes du DÉPART refusent aussi à elles seules, même si la lecture d’avant n’a rien vu', function (Closure $fermer, string $code) {
    // La porte se ferme entre la lecture et l'appel : c'est la passerelle ou l'aiguilleur qui refuse.
    $fait = false;
    DB::listen(function ($q) use (&$fait, $fermer): void {
        if (! $fait && str_contains($q->sql, 'insert into "envoi_departs"')) {
            $fait = true;
            DB::statement('RESET ROLE');
            $fermer($this);
            DB::statement('SET ROLE "' . config('database.connections.pgsql_app.username') . '"');
        }
    });
    renRefuse($this, $code);
    expect($fait)->toBeTrue()->and(DB::table('envoi_departs')->sole()->motif_abandon)->toBe($code)->and(DB::table('business_events')->where('action', 'envoi.reponse.non_partie')->count())->toBe(1);
})->with([
    'envoi réel' => [fn () => config(['envoi.reel_actif' => false]), 'envoi_ferme_palier_0'],
    'tout arrêter' => [fn ($t) => (new DepotSocleDb)->armerToutArreter($t->ws, 'test'), 'tout_arreter'],
    'témoins' => [fn () => DB::table('envoi_drapeaux')->update(['mode_temoins' => true]), 'mode_temoins'],
    'feu vert' => [fn ($t) => AccordFeuVert::poser($t->ws, 'retire'), 'feu_vert_non_accorde'],
    'horaires' => [fn () => Carbon::setTestNow(Carbon::now('Europe/Paris')->setTime(19, 0)), 'hors_horaires'],
    'STOP' => [fn () => ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte(E::PERSONNE), ListeSuppression::MANUEL, 'test'), 'personne_opposee'],
    // Vu du seul dernier regard (`confirmerDepart`) : la passerelle ne juge que l'adresse.
    'organisation exclue' => [fn ($t) => NePasDemarcher::recevoir($t->ws, [['siren' => '949999916', 'siret' => null, 'fin_le' => null]]), 'organisation_ecartee'],
]);

test('portes illisibles : refus, jamais un envoi au doute', function () {
    $this->mock(DepotSocle::class)->shouldReceive('toutArreter')->andThrow(new RuntimeException('base en panne'));
    renRefuse($this, 'portes_illisibles');
});

// ── La personne ──────────────────────────────────────────────────────────────

test('personne qui a dit STOP, opposée, exclue, effacée ou en rebond définitif : refus', function (string $code, Closure $fermer) {
    $fermer($this);
    renRefuse($this, $code);
})->with([
    'STOP' => ['personne_opposee', fn ($t) => DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(E::PERSONNE), 'scope' => 'business', 'reason' => 'unsubscribe', 'source' => 'test'])],
    'STOP classé à l’écran' => ['personne_opposee', fn ($t) => app(ServiceReponses::class)->classer($t->ws, $t->owner->id, $t->id, 'stop')],
    'article 21' => ['personne_opposee', fn ($t) => DB::table('rgpd_requests')->insert(['workspace_id' => $t->ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => E::PERSONNE])],
    'organisation exclue' => ['organisation_ecartee', fn ($t) => WorkspaceContext::run($t->ws, fn () => NePasDemarcher::recevoir($t->ws, [['siren' => '949999916', 'siret' => null, 'fin_le' => null]]))],
    'effacée' => ['personne_opposee', fn ($t) => WorkspaceContext::run($t->ws, fn () => app(GdprErasureService::class)->erase(E::PERSONNE, 'test', 'test'))],
    'rebond définitif' => ['adresse_fermee', fn ($t) => ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte(E::PERSONNE), ListeSuppression::REBOND_DUR, 'test')],
]);

test('elle répond depuis une autre adresse : c’est à CELLE-LÀ qu’on répond', function () {
    $this->id = E::repond($this->ws, $this->ecrit['message_id'], de: 'alex.perso@personne.example.test');
    renEnvoyer($this)->assertOk();
    expect(array_column($this->recus, 'a'))->toBe(['alex.perso@personne.example.test']);
});

/** Elle répond d'une autre adresse, connue par une autre fiche ; on lui répond ; elle écrit encore. `$tours` : échanges de plus. */
function renDeuxiemeEchange(object $t, int $tours = 1, string $texte = 'Encore une question.'): void
{
    $autre = DoublonsFixtures::fiche($t->ws, 'ZZ Autre', ['siren' => '949999924']);
    DoublonsFixtures::contact($t->ws, $autre, 'Alexandra', 'ZZAUTRE', ['email' => REN_AUTRE]);
    $t->id = E::repond($t->ws, $t->ecrit['message_id'], de: REN_AUTRE);
    for ($n = 1; $n <= $tours; $n++) {
        renEnvoyer($t, corps: "Tour {$n}.")->assertOk();
        $t->id = E::repond($t->ws, end($t->recus)['message-id'], $n === $tours ? $texte : 'Encore.', de: REN_AUTRE);
    }
}

test('après un ou plusieurs échanges, un refus de la première adresse ou de son organisation est toujours vu', function (int $tours, Closure $fermer, string $code) {
    renDeuxiemeEchange($this, $tours);
    $fermer($this);
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', $code);
    expect($this->recus)->toHaveCount($tours);
})->with([1, 3])->with([
    'organisation exclue' => [fn ($t) => NePasDemarcher::recevoir($t->ws, [['siren' => E::SIREN, 'siret' => null, 'fin_le' => null]]), 'organisation_ecartee'],
    'première adresse opposée' => [fn () => ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte(E::PERSONNE), ListeSuppression::MANUEL, 'test'), 'personne_opposee'],
]);

test('STOP au deuxième échange, reçu ou classé à l’écran : les deux adresses sont opposées', function (int $tours, bool $ecran) {
    renDeuxiemeEchange($this, $tours, $ecran ? 'Laissez-moi tranquille.' : 'STOP');
    $ecran && app(ServiceReponses::class)->classer($this->ws, $this->owner->id, $this->id, 'stop');
    $opposees = DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->pluck('empreinte_adresse')->map(fn ($e): string => trim((string) $e))->unique()->sort()->values()->all();
    $attendues = [ListeSuppression::empreinte(E::PERSONNE), ListeSuppression::empreinte(REN_AUTRE)];
    sort($attendues);
    expect($opposees)->toBe($attendues)->and(DB::table('envoi_inscriptions')->where('id', $this->ecrit['inscription'])->value('statut'))->toBe('arretee');
})->with([1, 3])->with(['reçu' => [false], 'classé à l’écran' => [true]]);

test('la liste (par lot) et la fiche remontent la même conversation ; une boucle ou une chaîne sans fin est refusée, jamais ignorée', function () {
    renDeuxiemeEchange($this, 2);
    $retour = new InscriptionsDuRetour;
    $injection = (string) DB::table('envoi_evenements')->orderByDesc('id')->value('id_injection');
    expect($retour->pour($this->ws, $injection))->toBe([$this->ecrit['inscription']])->and($retour->pourLot($this->ws, [$injection]))->toBe([$injection => [$this->ecrit['inscription']]]);
    DB::statement("SET LOCAL session_replication_role = 'replica'"); // boucle fabriquée : la réponse N mène à elle-même
    $cle = (string) DB::table('envoi_injections_locales')->where('id_injection', $injection)->value('cle_idempotence');
    DB::table('envoi_evenements')->whereIn('id', DB::table('envoi_reponses')->where('id', (int) explode('-', $cle)[1])->pluck('evenement_id'))->update(['id_injection' => $injection]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    expect(fn () => $retour->pour($this->ws, $injection))->toThrow(RuntimeException::class);
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', 'opposition_illisible');
});

test('la relève seule, sans le classement du texte (menace, STOP noyé dans une phrase), oppose aussi la première adresse', function (ClasseRetour $classe) {
    renDeuxiemeEchange($this);
    $injection = (string) DB::table('envoi_evenements')->orderByDesc('id')->value('id_injection');
    RecepteurRetoursSequence::parDefaut()->recevoir($this->ws, new RetourDetecte($classe, $injection, REN_AUTRE, null, 'stop-zz'));
    expect(DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->where('empreinte_adresse', ListeSuppression::empreinte(E::PERSONNE))->exists())->toBeTrue();
})->with(['STOP' => [ClasseRetour::Desinscription], 'menace' => [ClasseRetour::Hostile]]);

test('notre réponse revient en rebond : l’adresse à qui elle est partie est fermée, pas la première', function () {
    renDeuxiemeEchange($this);
    $injection = (string) DB::table('envoi_evenements')->orderByDesc('id')->value('id_injection');
    RecepteurRetoursSequence::parDefaut()->recevoir($this->ws, new RetourDetecte(ClasseRetour::RebondDur, $injection, REN_AUTRE, null, 'rebond-zz'));
    expect(DB::table('envoi_inscriptions_evenements')->where('evenement', 'rebond_dur')->count())->toBe(0);
});

test('au doute sur l’identité : adresse enregistrée différente de celle qui a écrit, ou message d’origine inconnu, refus', function () {
    DB::statement("SET LOCAL session_replication_role = 'replica'"); // une réponse gardée avant ce correctif
    DB::table('envoi_evenements')->update(['empreinte_expediteur' => ListeSuppression::empreinte('quelquun.dautre@example.test')]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    renRefuse($this, 'expediteur_incertain');
    $this->id = E::repond($this->ws, 'inconnu@example.test');
    renRefuse($this, 'fil_introuvable');
});

// ── Toute la conversation ────────────────────────────────────────────────────

const REN_TROISIEME = 'camille.trois@personne.example.test';

/** Les adresses mises à l'écart, triées. */
function renOpposees(object $t): array
{
    return DB::table('envoi_oppositions')->where('workspace_id', $t->ws)->pluck('empreinte_adresse')->map(fn ($e): string => trim((string) $e))->unique()->sort()->values()->all();
}

function renEmpreintes(string ...$adresses): array
{
    return collect($adresses)->map(ListeSuppression::empreinte(...))->sort()->values()->all();
}

/** Une personne connue du CRM : sans cela, sa réponse à notre message n'est pas rattachée par la relève. */
function renConnue(object $t, string $adresse, string $siren): void
{
    DoublonsFixtures::contact($t->ws, DoublonsFixtures::fiche($t->ws, 'ZZ ' . $siren, ['siren' => $siren]), 'Camille', 'ZZ' . $siren, ['email' => $adresse]);
}

/** Quelqu'un écrit sans citer de message ; on le rattache à la main à l'envoi fait à une AUTRE personne, puis on lui répond. */
function renRattacheeALaMain(object $t): void
{
    renConnue($t, REN_AUTRE, '949999924');
    renConnue($t, REN_TROISIEME, '949999940');
    $t->id = E::repond($t->ws, 'inconnu-' . Str::random(8) . '@example.test', de: REN_AUTRE);
    $injection = (string) DB::table('envoi_injections_locales')->where('cle_idempotence', "seq-{$t->ecrit['inscription']}-1")->value('id_injection');
    expect(app(ServiceReponses::class)->rattacher($t->ws, $t->owner->id, $t->id, $injection)[0])->toBe('ok');
    renEnvoyer($t, corps: 'Tour 1.')->assertOk();
}

/** Trois adresses à la suite : la première à qui on a écrit, une deuxième (`$t->maillon`), une troisième qui écrit encore. */
function renTroisAdresses(object $t, string $texte = 'Encore une question.'): void
{
    renDeuxiemeEchange($t, 0);
    renConnue($t, REN_TROISIEME, '949999940');
    $t->maillon = $t->id;
    foreach (['Encore.', $texte] as $n => $dit) {
        renEnvoyer($t, corps: "Tour {$n}.")->assertOk();
        $t->id = E::repond($t->ws, end($t->recus)['message-id'], $dit, de: REN_TROISIEME);
    }
}

test('rattachée à la main au message d’une autre personne : son STOP n’oppose qu’elle, reçu ou classé', function (bool $ecran, bool $troisieme) {
    renRattacheeALaMain($this);
    if ($troisieme) {
        $this->id = E::repond($this->ws, end($this->recus)['message-id'], 'Je prends la suite.', de: REN_TROISIEME);
        renEnvoyer($this, corps: 'Tour 2.')->assertOk();
    }
    $this->id = E::repond($this->ws, end($this->recus)['message-id'], $ecran ? 'Laissez-moi tranquille.' : 'STOP', de: $troisieme ? REN_TROISIEME : REN_AUTRE);
    $ecran && app(ServiceReponses::class)->classer($this->ws, $this->owner->id, $this->id, 'stop');
    expect(renOpposees($this))->toBe(renEmpreintes(REN_AUTRE, ...$troisieme ? [REN_TROISIEME] : []))
        ->and(DB::table('envoi_inscriptions_evenements')->where('evenement', 'opposition')->count())->toBe(0);
})->with(['reçu' => [false], 'classé à l’écran' => [true]])->with(['deux adresses' => [false], 'trois adresses' => [true]]);

test('la relève seule s’arrête aussi au rattachement à la main', function () {
    renRattacheeALaMain($this);
    E::repond($this->ws, end($this->recus)['message-id'], 'Encore.', de: REN_AUTRE);
    $injection = (string) DB::table('envoi_evenements')->orderByDesc('id')->value('id_injection');
    RecepteurRetoursSequence::parDefaut()->recevoir($this->ws, new RetourDetecte(ClasseRetour::Hostile, $injection, REN_AUTRE, null, 'stop-zz'));
    expect(renOpposees($this))->toBe(renEmpreintes(REN_AUTRE));
});

test('pour refuser d’écrire, la remontée traverse le rattachement à la main', function (Closure $fermer, string $code) {
    renRattacheeALaMain($this);
    $this->id = E::repond($this->ws, end($this->recus)['message-id'], 'Encore.', de: REN_AUTRE);
    $fermer($this);
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', $code);
    expect($this->recus)->toHaveCount(1);
})->with([
    'organisation exclue' => [fn ($t) => NePasDemarcher::recevoir($t->ws, [['siren' => E::SIREN, 'siret' => null, 'fin_le' => null]]), 'organisation_ecartee'],
    'première adresse opposée' => [fn () => ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte(E::PERSONNE), ListeSuppression::MANUEL, 'test'), 'personne_opposee'],
]);

test('un refus de l’adresse du milieu est encore vu au troisième échange', function (Closure $fermer, string $code) {
    renTroisAdresses($this);
    $fermer($this);
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', $code);
    expect($this->recus)->toHaveCount(2);
})->with([
    'rebond définitif' => [fn () => ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte(REN_AUTRE), ListeSuppression::REBOND_DUR, 'test'), 'adresse_fermee'],
    'opposée à la main' => [fn () => ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte(REN_AUTRE), ListeSuppression::MANUEL, 'test'), 'personne_opposee'],
    'article 21' => [fn ($t) => DB::table('rgpd_requests')->insert(['workspace_id' => $t->ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => REN_AUTRE]), 'personne_opposee'],
    'organisation exclue, fiche reliée à la main' => [function ($t) {
        expect(app(ServiceReponses::class)->creerFiche($t->ws, $t->owner->id, $t->maillon, 'Alexandra', 'ZZAUTRE', null, 'réponse')[0])->toBe('ok');
        NePasDemarcher::recevoir($t->ws, [['siren' => '949999924', 'siret' => null, 'fin_le' => null]]);
    }, 'organisation_ecartee'],
    'STOP d’une autre adresse de la fiche reliée à la main' => [function ($t) {
        $fiche = DoublonsFixtures::contact($t->ws, DoublonsFixtures::fiche($t->ws, 'ZZ Reliee', ['siren' => '949999932']), 'Alexandra', 'ZZRELIEE', ['email' => 'reliee@personne.example.test']);
        DB::table('envoi_reponses_classements')->insert(['workspace_id' => $t->ws, 'reponse_id' => $t->maillon, 'geste' => 'fiche', 'classement' => 'question', 'confiance' => 1, 'auteur' => 'humain', 'auteur_id' => $t->owner->id, 'contact_id' => $fiche]);
        ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte('reliee@personne.example.test'), ListeSuppression::MANUEL, 'test');
    }, 'personne_opposee'],
]);

test('sans aucun refus, le troisième échange part', function () {
    renTroisAdresses($this);
    renEnvoyer($this)->assertOk();
    expect(end($this->recus)['a'])->toBe(REN_TROISIEME);
});

test('le doute sur l’adresse d’origine se lève sur le dernier message, pour toute la conversation', function () {
    renTroisAdresses($this);
    DB::table('contacts')->where('id', $this->ecrit['contact'])->update(['email' => null]);
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', 'origine_introuvable');
    expect(app(ServiceReponses::class)->creerFiche($this->ws, $this->owner->id, $this->id, 'Camille', 'ZZTROIS', 'ZZ Autre', 'réponse', true)[0])->toBe('ok');
    renEnvoyer($this)->assertOk();
});

test('STOP au troisième échange : les trois adresses sont opposées, reçu ou classé à l’écran', function (bool $ecran) {
    renTroisAdresses($this, $ecran ? 'Laissez-moi tranquille.' : 'STOP');
    $ecran && app(ServiceReponses::class)->classer($this->ws, $this->owner->id, $this->id, 'stop');
    expect(renOpposees($this))->toBe(renEmpreintes(E::PERSONNE, REN_AUTRE, REN_TROISIEME));
})->with(['reçu' => [false], 'classé à l’écran' => [true]]);

test('la relève seule oppose aussi l’adresse du milieu', function () {
    renTroisAdresses($this);
    $injection = (string) DB::table('envoi_evenements')->orderByDesc('id')->value('id_injection');
    RecepteurRetoursSequence::parDefaut()->recevoir($this->ws, new RetourDetecte(ClasseRetour::Hostile, $injection, REN_TROISIEME, null, 'stop-zz'));
    expect(renOpposees($this))->toBe(renEmpreintes(E::PERSONNE, REN_AUTRE, REN_TROISIEME));
});

// ── Issue inconnue ───────────────────────────────────────────────────────────

/** La réponse du serveur se perd ; le même serveur répond ensuite `$etat` à qui l'interroge. */
function renPerdue(object $t, string $cle, ?string $etat = null): void
{
    $t->serveur = fn () => throw new ConnectionException('coupure');
    renEnvoyer($t, $cle)->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    $t->serveur = fn () => null;
    $etat !== null && $t->etat = fn (string $id): array => [200, ['id_injection' => $id, 'etat' => $etat]];
}

test('issue inconnue, puis le même texte depuis un AUTRE message de la même personne : refusé ; un autre texte, ou une autre personne, passe', function () {
    renPerdue($this, (string) Str::uuid());
    $this->id = E::repond($this->ws, $this->ecrit['message_id'], 'Vous m’avez lu ?', de: strtoupper(E::PERSONNE));
    renEnvoyer($this, corps: REN_TEXTE . "\n")->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    expect($this->recus)->toHaveCount(1);
    renEnvoyer($this, corps: 'Un autre texte.')->assertOk();
    $this->id = E::repond($this->ws, $this->ecrit['message_id'], de: REN_AUTRE);
    renEnvoyer($this)->assertOk();
    expect($this->recus)->toHaveCount(3);
});

test('issue connue : le même texte répond à deux messages différents, comme avant', function () {
    renEnvoyer($this, corps: 'Merci.')->assertOk();
    $this->id = E::repond($this->ws, $this->ecrit['message_id'], 'Autre chose.');
    renEnvoyer($this, corps: 'Merci.')->assertOk();
    expect($this->recus)->toHaveCount(2);
});

test('un départ jamais confirmé ne bloque pas non plus l’autre message plus de dix minutes', function (int $minutes, bool $part) {
    [$etat, $cle] = app(ServiceReponses::class)->reserverDepart($this->ws, $this->owner->id, $this->id, (string) Str::uuid(), REN_TEXTE, uneSeuleALaFois: true);
    expect($etat)->toBe('reserve');
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::table('envoi_departs')->update(['maj_le' => DB::raw("now() - interval '{$minutes} minutes'")]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    $this->id = E::repond($this->ws, $this->ecrit['message_id'], 'Vous m’avez lu ?');
    $r = renEnvoyer($this);
    $part ? $r->assertOk() : $r->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    expect(DB::table('envoi_departs')->where('cle_depart', $cle)->value('issue'))->toBe($part ? 'abandonne' : 'en_cours');
})->with([[9, false], [11, true]]);

test('le serveur dit « en file » : le message est parti, on le note, il ne repart jamais', function (string $voie) {
    $cle = (string) Str::uuid();
    renPerdue($this, $cle, 'en_file');
    if ($voie === 'autre message') {
        $this->id = E::repond($this->ws, $this->ecrit['message_id'], 'Vous m’avez lu ?');
    }
    foreach ([1, 2] as $_) { // la seconde fois, l'issue est connue : toujours pas de second message
        $r = renEnvoyer($this, $voie === 'même clé' ? $cle : null);
        $voie === 'même clé' ? $r->assertOk() : $r->assertStatus(409)->assertJsonPath('error', 'deja_envoye');
    }
    expect($this->recus)->toHaveCount(1)->and($this->demandes)->toBe([$this->recus[0]['cle']])->and(DB::table('envoi_departs')->sole()->issue)->toBe('parti')
        ->and(DB::table('envoi_registre_envois')->count())->toBe(1)->and(DB::table('envoi_contenus_envoyes')->count())->toBe(1);
})->with(['même clé', 'autre clé', 'autre message']);

test('le serveur dit « en file », et on écrit autre chose : le premier est noté parti sans son texte, le second part', function () {
    renPerdue($this, (string) Str::uuid(), 'en_file');
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::table('envoi_departs')->update(['maj_le' => '2026-12-20 10:00:00+00']);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    renEnvoyer($this, corps: 'Un autre texte.')->assertOk();
    expect(DB::table('envoi_registre_envois')->whereRaw("parti_le = '2026-12-20 10:00:00+00'")->count())->toBe(1); // daté de l'essai, pas de la découverte
    expect($this->recus)->toHaveCount(2)->and(DB::table('envoi_departs')->where('issue', 'parti')->count())->toBe(2)
        ->and(DB::table('envoi_registre_envois')->count())->toBe(2)->and(DB::table('envoi_contenus_envoyes')->count())->toBe(1);
});

test('le serveur dit « refusé » : rien n’est parti, le même texte repart, une fois', function (string $voie) {
    $dossier = sys_get_temp_dir() . '/reponse-journal-' . Str::random(12);
    $this->app->instance(JournalHorsBase::class, $journal = new JournalHorsBase($dossier));
    $cle = (string) Str::uuid();
    renPerdue($this, $cle, 'refuse');
    $premier = DB::table('envoi_departs')->sole()->cle_depart;
    if ($voie === 'autre message') {
        $this->id = E::repond($this->ws, $this->ecrit['message_id'], 'Vous m’avez lu ?');
    }
    renEnvoyer($this, $voie === 'même clé' ? $cle : null)->assertOk();
    expect($this->recus)->toHaveCount(2)->and($this->recus[0]['cle'])->not->toBe($this->recus[1]['cle'])
        ->and(DB::table('envoi_departs')->where('cle_depart', $premier)->sole())->issue->toBe('abandonne')->motif_abandon->toBe('refus_du_serveur')
        ->and(DB::table('envoi_departs')->where('issue', 'parti')->count())->toBe(1);
    $refus = [];
    $journal->lire(function (string $type, array $d) use (&$refus): void {
        $type === 'refus' && $refus[] = $d['tentative'];
    });
    expect($refus)->toBe([$premier]); // une restauration ne le croira pas parti
    array_map(unlink(...), glob($dossier . '/*') ?: []);
    rmdir($dossier);
})->with(['même clé', 'autre clé', 'autre message']);

test('tout autre état du serveur ne conclut rien', function (Closure $etat) {
    $cle = (string) Str::uuid();
    renPerdue($this, $cle);
    $this->etat = $etat;
    foreach ([$cle, null] as $essai) {
        renEnvoyer($this, $essai)->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    }
    renEnvoyer($this, corps: 'Un autre texte.')->assertStatus(409)->assertJsonPath('error', 'reponse_en_cours');
    expect($this->recus)->toHaveCount(1)->and($this->demandes)->toHaveCount(3)->and(DB::table('envoi_departs')->sole()->issue)->toBe('en_cours');
})->with([
    'inconnu' => [fn (string $id) => [200, ['id_injection' => $id, 'etat' => 'inconnu']]], 'incertain' => [fn (string $id) => [200, ['id_injection' => $id, 'etat' => 'incertain']]],
    'retiré' => [fn (string $id) => [200, ['id_injection' => $id, 'etat' => 'retire']]], 'sans état' => [fn (string $id) => [200, ['id_injection' => $id]]],
    'état d’un autre envoi' => [fn () => [200, ['id_injection' => '00000000-0000-4000-8000-000000000000', 'etat' => 'refuse']]],
    'panne' => [fn (string $id) => [500, ['id_injection' => $id, 'etat' => 'refuse']]], 'coupure' => [fn () => throw new ConnectionException('coupure')],
]);

test('deux serveurs actifs : on ne sait pas lequel interroger, rien n’est conclu', function () {
    renPerdue($this, $cle = (string) Str::uuid(), 'refuse');
    $s = (array) DB::table('envoi_serveurs')->where('workspace_id', $this->ws)->first();
    DB::table('envoi_serveurs')->insert(['source' => 'zz-second'] + array_diff_key($s, ['id' => 1]));
    renEnvoyer($this, $cle);
    expect($this->demandes)->toBe([])->and(DB::table('envoi_departs')->sole()->issue)->toBe('en_cours');
});

test('aucun départ en suspens : le serveur n’est pas interrogé', function () {
    renEnvoyer($this)->assertOk();
    renEnvoyer($this, corps: 'Un complément.')->assertOk();
    expect($this->demandes)->toBe([]);
});

test('un départ abandonné ne se confirme jamais', function () {
    $service = app(ServiceReponses::class);
    [, $cle] = $service->reserverDepart($this->ws, $this->owner->id, $this->id, (string) Str::uuid(), REN_TEXTE, uneSeuleALaFois: true);
    DB::table('envoi_departs')->where('cle_depart', $cle)->update(['issue' => 'abandonne', 'motif_abandon' => 'jamais_confirme']);
    expect($service->confirmerDepart($this->ws, $this->id, $cle))->toBe(RefusDeRepondre::ILLISIBLE)
        ->and(DB::table('envoi_journal_commandes')->where('commande', 'reponse_confirmee')->count())->toBe(0);
});

// ── Les quatre refus du milieu qui n'avaient pas d'essai ─────────────────────

test('au milieu de la conversation : profil LinkedIn opposé, alias d’entreprise opposé, STOP d’une autre adresse de la même fiche', function (Closure $fermer) {
    renTroisAdresses($this);
    $fermer($this);
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', 'personne_opposee');
    expect($this->recus)->toHaveCount(2);
})->with([
    'profil LinkedIn' => [function ($t) {
        DB::table('contacts')->where('workspace_id', $t->ws)->where('email', REN_AUTRE)->update(['linkedin_url' => 'https://www.linkedin.com/in/zz.milieu']);
        expect((new RegistreOppositionLinkedin)->inscrire($t->ws, 'https://www.linkedin.com/in/zz.milieu', 'fictive', 'test', 'manuel'))->toBeTrue();
    }],
    'alias dans son entreprise' => [function ($t) {
        $entreprise = DB::table('contacts')->where('workspace_id', $t->ws)->where('email', REN_AUTRE)->value('company_id');
        DoublonsFixtures::contact($t->ws, (int) $entreprise, 'Alexandra', 'ZZALIAS', ['email' => 'alexandra.autre+salon@personne.example.test']);
        ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte('alexandra.autre+salon@personne.example.test'), ListeSuppression::MANUEL, 'test');
    }],
    'STOP d’une autre adresse de sa fiche' => [function ($t) {
        $fiche = DB::table('contacts')->where('workspace_id', $t->ws)->where('email', REN_AUTRE)->value('id');
        $autre = E::repond($t->ws, 'inconnu-' . Str::random(8) . '@example.test', 'STOP', de: 'alexandra.maison@personne.example.test');
        foreach ([$t->maillon, $autre] as $reponse) {
            DB::table('envoi_reponses_classements')->insert(['workspace_id' => $t->ws, 'reponse_id' => $reponse, 'geste' => 'fiche', 'classement' => 'question', 'confiance' => 1, 'auteur' => 'humain', 'auteur_id' => $t->owner->id, 'contact_id' => $fiche]);
        }
    }],
]);

test('refus d’une personne qui avait répondu AVANT un rattachement à la main : encore vu', function (bool $fermee) {
    renConnue($this, REN_AUTRE, '949999924');
    renConnue($this, REN_TROISIEME, '949999940');
    $this->id = E::repond($this->ws, $this->ecrit['message_id'], de: REN_TROISIEME);
    renEnvoyer($this, corps: 'Tour 1.')->assertOk();
    $this->id = E::repond($this->ws, 'inconnu-' . Str::random(8) . '@example.test', de: REN_AUTRE);
    expect(app(ServiceReponses::class)->rattacher($this->ws, $this->owner->id, $this->id, end($this->recus)['cle'])[0])->toBe('ok');
    renEnvoyer($this, corps: 'Tour 2.')->assertOk();
    $this->id = E::repond($this->ws, end($this->recus)['message-id'], 'Encore.', de: REN_AUTRE);
    $fermee && ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte(REN_TROISIEME), ListeSuppression::MANUEL, 'test');
    $r = renEnvoyer($this);
    $fermee ? $r->assertStatus(409)->assertJsonPath('error', 'personne_opposee') : $r->assertOk();
})->with(['opposée' => [true], 'sans refus' => [false]]);

// ── Conversation trop longue, ou en boucle ───────────────────────────────────

const REN_QUATRIEME = 'dominique.quatre@personne.example.test';

/** Un geste sous le rôle applicatif (RLS et droits réels). */
function renSousApp(Closure $geste): mixed
{
    DB::statement('SET ROLE "' . config('database.connections.pgsql_app.username') . '"');
    try {
        return $geste();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** La prochaine réponse en aura 202 derrière elle : seules 200 se remontent, jusqu'à la seconde de la quatrième adresse. La première personne reste hors de vue. @return string notre dernier message */
function renTropLongue(object $t): string
{
    renConnue($t, REN_AUTRE, '949999924');
    $id = E::allonger($t->ws, $t->owner->id, $t->id, 2, [REN_QUATRIEME])['reponse'];
    $id = E::allonger($t->ws, $t->owner->id, $id, 1, [REN_TROISIEME])['reponse'];
    ['reponse' => $t->id, 'message_id' => $mid] = E::allonger($t->ws, $t->owner->id, $id, 199, [REN_AUTRE]);

    return $mid;
}

/** Notre dernier message répond à une réponse… qui répond à ce même message. @return string ce message */
function renEnBoucle(object $t): string
{
    renDeuxiemeEchange($t);
    $injection = end($t->recus)['cle'];
    $mid = end($t->recus)['message-id'];
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::table('envoi_evenements')->where('id', DB::table('envoi_reponses')->where('id', $t->id)->value('evenement_id'))->update(['id_injection' => $injection]);
    $n = (int) explode('-', (string) DB::table('envoi_injections_locales')->where('id_injection', $injection)->value('cle_idempotence'))[1];
    DB::table('envoi_evenements')->where('id', DB::table('envoi_reponses')->where('id', $n)->value('evenement_id'))->update(['id_injection' => $injection]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");

    return $mid;
}

function renCoupures(object $t): array
{
    return DB::table('business_events')->where('workspace_id', $t->ws)->where('action', 'envoi.conversation_coupee')->orderBy('id')->pluck('context')->map(fn ($c): array => json_decode((string) $c, true))->all();
}

test('STOP dans une conversation trop longue ou en boucle : relevé, son auteur et les adresses déjà connues sont opposés, c’est journalisé', function (Closure $conversation, array $attendues, string $voie) {
    $mid = $conversation($this);
    $texte = ['reçu' => 'STOP', 'noyé dans une phrase' => 'Arrêtez de m’écrire ou je saisis mon avocat.', 'classé à l’écran' => 'Laissez-moi tranquille.'][$voie];
    $avant = DB::table('envoi_reponses')->max('id');
    $this->id = renSousApp(fn (): int => E::repond($this->ws, $mid, $texte, de: REN_AUTRE));
    expect($this->id)->toBeGreaterThan($avant)->and(DB::table('envoi_echecs_releve')->count())->toBe(0);
    if ($voie === 'classé à l’écran') {
        expect(renOpposees($this))->toBe([]);
        $r = renSousApp(fn (): ?array => app(ServiceReponses::class)->classer($this->ws, $this->owner->id, $this->id, 'stop', touteOrganisation: true));
        expect($r['classement'])->toBe('stop');
    }
    expect(renOpposees($this))->toBe(renEmpreintes(...$attendues));
    $coupures = renCoupures($this);
    expect($coupures)->not->toBe([])->and(end($coupures)['motif'])->toBe($voie === 'classé à l’écran' ? 'stop_ecran' : 'opposition')
        ->and(end($coupures)['adresses_opposees'])->toBe(count($attendues))->and(json_encode($coupures))->not->toContain('example.test');
    // Écrire reste refusé.
    $envoyes = count($this->recus);
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', 'opposition_illisible');
    expect($this->recus)->toHaveCount($envoyes);
})->with([
    'plus de 200 échanges' => [renTropLongue(...), [REN_AUTRE, REN_TROISIEME, REN_QUATRIEME]],
    'en boucle' => [renEnBoucle(...), [REN_AUTRE, E::PERSONNE]],
])->with(['reçu', 'noyé dans une phrase', 'classé à l’écran']);

test('au-delà de la limite, les relances des adresses connues s’arrêtent encore', function (string $texte, string $statut, string $objet = 'Re: Objet ZZ') {
    $mid = renTropLongue($this);
    $i = (array) DB::table('envoi_inscriptions')->where('id', $this->ecrit['inscription'])->sole();
    DB::table('envoi_sequences')->insert(['id' => $s = (string) Str::uuid(), 'workspace_id' => $this->ws, 'nom' => 'Autre sequence ZZ']);
    $contact = DB::table('contacts')->where('workspace_id', $this->ws)->where('email', REN_AUTRE)->sole();
    DB::table('envoi_inscriptions')->insert(['id' => $n = (string) Str::uuid(), 'sequence_id' => $s, 'contact_id' => $contact->id, 'entreprise_id' => $contact->company_id, 'empreinte_adresse' => ListeSuppression::empreinte(REN_AUTRE),
        'statut' => 'active', 'motif_arret' => null, 'arretee_le' => null, 'prochaine_echeance' => $echeance = now()->addDays(3)->startOfSecond()->toIso8601String()] + $i);
    renSousApp(fn (): int => E::repond($this->ws, $mid, $texte, de: REN_AUTRE, objet: $objet));
    $apres = DB::table('envoi_inscriptions')->where('id', $n)->sole();
    expect($apres->statut)->toBe($statut)->and(DB::table('envoi_echecs_releve')->count())->toBe(0)->and(renCoupures($this))->not->toBe([])
        // La trace du STOP vaut pour toute l'entreprise : elle doit exister, l'opposition de l'adresse ne suffit pas.
        ->and(DB::table('envoi_inscriptions_evenements')->where('inscription_id', $n)->pluck('evenement')->all())->toBe(['STOP' => ['opposition'], 'Merci, je regarde.' => ['reponse']][$texte] ?? []);
    $statut === 'active' && expect(Carbon::parse($apres->prochaine_echeance)->greaterThan(Carbon::parse($echeance)))->toBeTrue(); // absence : relance repoussée
})->with(['réponse ordinaire' => ['Merci, je regarde.', 'arretee'], 'STOP' => ['STOP', 'arretee'], 'absence' => ['Je suis absente du bureau jusqu’au 4 janvier.', 'active', 'Absence du bureau']]);

test('200 échanges tout juste : rien n’est coupé, l’origine est retrouvée ; un de plus : refusé', function () {
    $retour = new InscriptionsDuRetour;
    $injection = fn (): string => (string) DB::table('envoi_injections_locales')->where('cle_idempotence', 'like', 'reponse-%')->orderByRaw("substring(cle_idempotence from '^reponse-([0-9]+)')::bigint DESC")->value('id_injection');
    $id = E::allonger($this->ws, $this->owner->id, $this->id, 200)['reponse']; // la dernière injection a 200 réponses derrière elle
    expect($retour->pour($this->ws, $injection()))->toBe([$this->ecrit['inscription']])->and($retour->maillons($this->ws, $injection()))->toHaveCount(200)
        ->and($retour->aOpposer($this->ws, $injection()))->coupee->toBeFalse()->inscriptions->toBe([$this->ecrit['inscription']]);
    E::allonger($this->ws, $this->owner->id, $id, 1);
    expect(fn () => $retour->pour($this->ws, $injection()))->toThrow(RuntimeException::class)->and(fn () => $retour->maillons($this->ws, $injection()))->toThrow(RuntimeException::class)
        ->and(fn () => $retour->pourLot($this->ws, [$injection()]))->toThrow(RuntimeException::class)->and($retour->aOpposer($this->ws, $injection())['coupee'])->toBeTrue();
});

// ── Longue conversation : jugée par lot ──────────────────────────────────────

test('le nombre de requêtes pour juger ne dépend plus de la longueur', function () {
    $compter = function (int $id): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(renSousApp(fn (): ?string => app(ServiceReponses::class)->refusDeRepondre($this->ws, $id)))->toBeNull();

        return count(DB::getQueryLog());
    };
    $courte = E::allonger($this->ws, $this->owner->id, $this->id, 3)['reponse'];
    $n = $compter($courte);
    expect($compter(E::allonger($this->ws, $this->owner->id, $courte, 40)['reponse']))->toBe($n);
});

test('remonter la conversation part toujours d’une clé, sous RLS aussi : jamais toutes les réponses de la base à chaque maillon', function () {
    E::allonger($this->ws, $this->owner->id, $this->id, 150);
    DB::statement('ANALYZE envoi_reponses, envoi_evenements, envoi_injections_locales'); // le plan ne dépend plus de ce que d'autres essais ont laissé
    WorkspaceContext::set($this->ws);
    DB::enableQueryLog();
    (new InscriptionsDuRetour)->maillons($this->ws, (string) DB::table('envoi_injections_locales')->where('cle_idempotence', 'like', 'reponse-%')->value('id_injection'));
    $q = collect(DB::getQueryLog())->sole(fn (array $q): bool => str_contains($q['query'], 'RECURSIVE'));
    DB::statement('SET LOCAL enable_seqscan = off'); // la base d'essai est trop petite : sans cela, tout lire y serait un bon choix
    $plan = implode("\n", array_column(renSousApp(fn (): array => DB::select('EXPLAIN ' . $q['query'], $q['bindings'])), 'QUERY PLAN'));
    expect($plan)->toContain('envoi_reponses_pkey')->toContain('envoi_injections_locales_id_injection_key')->not->toMatch('/Seq Scan on envoi_(reponses|evenements|injections)/');
});

test('jugés ensemble, les maillons ne se mélangent pas : l’alias d’une adresse, dans l’entreprise d’un AUTRE maillon, n’est la preuve de rien', function () {
    renTroisAdresses($this);
    $entreprise = DB::table('contacts')->where('workspace_id', $this->ws)->where('email', REN_AUTRE)->value('company_id');
    DoublonsFixtures::contact($this->ws, (int) $entreprise, 'Camille', 'ZZHOMONYME', ['email' => 'camille.trois+x@personne.example.test']);
    ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte('camille.trois+x@personne.example.test'), ListeSuppression::MANUEL, 'test');
    // La deuxième adresse n'est reliée à son entreprise que par SA réponse ; plus aucun maillon ne porte les deux adresses.
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws, 'reponse_id' => $this->maillon, 'geste' => 'fiche', 'classement' => 'question', 'confiance' => 1, 'auteur' => 'humain', 'auteur_id' => $this->owner->id,
        'contact_id' => DB::table('contacts')->where('workspace_id', $this->ws)->where('email', REN_AUTRE)->value('id')]);
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::table('envoi_evenements')->whereIn('id', DB::table('envoi_reponses')->where('id', '>', $this->maillon)->pluck('evenement_id'))->update(['empreinte_destinataire' => ListeSuppression::empreinte(REN_TROISIEME)]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    renEnvoyer($this)->assertOk();
});

test('le doute sur l’adresse d’un maillon du milieu refuse ; levé sur ce maillon, le message part', function () {
    renTroisAdresses($this);
    DB::table('contacts')->where('workspace_id', $this->ws)->where('email', REN_AUTRE)->update(['email' => null]);
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', 'origine_introuvable');
    $milieu = DB::table('envoi_reponses')->where('id', '<', $this->id)->max('id'); // elle répondait au message écrit à la deuxième adresse
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws, 'reponse_id' => $milieu, 'geste' => 'fiche', 'classement' => 'question', 'confiance' => ServiceReponses::DOUTE_LEVE, 'auteur' => 'humain', 'auteur_id' => $this->owner->id,
        'contact_id' => DB::table('contacts')->where('workspace_id', $this->ws)->where('email', REN_TROISIEME)->value('id')]);
    renEnvoyer($this)->assertOk();
});

// ── Issue inconnue, puis presque le même texte ───────────────────────────────

const REN_PRESQUE = [
    'casse' => ["BONJOUR Alex,\n\nvoici les détails demandés : à TRÈS vite."],
    'espaces doublés' => ["Bonjour  Alex,\n\nVoici les   détails demandés : à très vite."],
    'fins de ligne Windows' => ["Bonjour Alex,\r\n\r\nVoici les détails demandés : à très vite.\r\n"],
    'espaces insécables, ligne en moins' => ["Bonjour\u{a0}Alex,\nVoici les détails demandés\u{202f}: à très vite.\u{a0}"],
];

test('issue inconnue, puis presque le même texte vers la même adresse : refusé, depuis le même message comme depuis un autre', function (string $presque, bool $autreMessage) {
    renPerdue($this, $cle = (string) Str::uuid());
    if ($autreMessage) {
        $this->id = E::repond($this->ws, $this->ecrit['message_id'], 'Vous m’avez lu ?', de: strtoupper(E::PERSONNE));
    }
    renEnvoyer($this, corps: $presque)->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    expect($this->recus)->toHaveCount(1)->and($this->demandes)->toBe([$this->recus[0]['cle']]);
    // Le texte n'est gardé nulle part, même de travers.
    expect(DB::table('envoi_journal_commandes')->where('commande', 'reponse_texte')->pluck('details')->implode(' '))->not->toBe('')->not->toContain('onjour');
})->with(REN_PRESQUE)->with(['même message' => [false], 'autre message' => [true]]);

test('presque le même texte : le serveur dit « en file », il ne part pas et le registre ne lui prête pas ce texte ; « refusé », il part', function (string $etat) {
    renPerdue($this, (string) Str::uuid(), $etat);
    $this->id = E::repond($this->ws, $this->ecrit['message_id'], 'Vous m’avez lu ?');
    foreach ([1, 2] as $_) {
        $r = renEnvoyer($this, corps: REN_PRESQUE['casse'][0]);
        $etat === 'refuse' && $_ === 1 ? $r->assertOk() : $r->assertStatus(409)->assertJsonPath('error', 'deja_envoye');
    }
    expect($this->recus)->toHaveCount($etat === 'refuse' ? 2 : 1)->and(DB::table('envoi_registre_envois')->count())->toBe(1)->and(DB::table('envoi_contenus_envoyes')->count())->toBe($etat === 'refuse' ? 1 : 0);
})->with(['en_file', 'refuse']);

test('issue connue : presque le même texte part, comme avant ; un mot changé après une issue inconnue aussi, depuis un autre message', function () {
    renEnvoyer($this)->assertOk();
    renEnvoyer($this, corps: REN_PRESQUE['casse'][0])->assertOk();
    expect($this->recus)->toHaveCount(2);
    renPerdue2($this);
    $this->id = E::repond($this->ws, $this->ecrit['message_id'], 'Vous m’avez lu ?');
    renEnvoyer($this, corps: 'Voici la grille.')->assertOk();
    expect($this->recus)->toHaveCount(4);
});

/** Un autre texte, dont l'issue reste inconnue. */
function renPerdue2(object $t): void
{
    $t->serveur = fn () => throw new ConnectionException('coupure');
    renEnvoyer($t, corps: 'Voici le devis.')->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    $t->serveur = fn () => null;
}

test('un départ d’avant ce correctif, sans texte normalisé : le même texte reste refusé', function () {
    renPerdue($this, (string) Str::uuid());
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::table('envoi_journal_commandes')->where('commande', 'reponse_texte')->delete();
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    $this->id = E::repond($this->ws, $this->ecrit['message_id'], 'Vous m’avez lu ?');
    renEnvoyer($this)->assertStatus(409)->assertJsonPath('error', 'depart_non_confirme');
    expect($this->recus)->toHaveCount(1);
});

// ── Attente du serveur interrogé ─────────────────────────────────────────────

/** `$n` départs d'issue inconnue, du même texte, vers cette personne. */
function renSuspens(object $t, int $n): void
{
    renPerdue($t, (string) Str::uuid());
    for ($i = 1; $i < $n; $i++) {
        $l = (array) DB::table('envoi_departs')->where('issue', 'en_cours')->first();
        $cle = 'reponse-' . E::repond($t->ws, $t->ecrit['message_id'], "Relance {$i}.") . '-' . Str::uuid();
        DB::table('envoi_departs')->insert(['id' => (string) Str::uuid(), 'cle_depart' => $cle, 'empreinte_message' => EchangesEnvoyes::empreinteTexte($cle, REN_TEXTE)] + $l);
        DB::table('envoi_injections_locales')->insert(['workspace_id' => $t->ws, 'cle_idempotence' => $cle, 'adaptateur' => 'kumo']);
        DB::table('envoi_journal_commandes')->insert(['workspace_id' => $t->ws, 'commande' => 'reponse_confirmee', 'auteur' => 'systeme', 'cle_idempotence' => $cle]);
    }
}

test('interroger le serveur attend trois secondes au plus par départ, quel que soit le réglage ; un réglage plus court est gardé', function (int $reglage, float $attendu, bool $enBase) {
    renPerdue($this, $cle = (string) Str::uuid());
    config(['envoi.serveur.timeout' => $reglage, 'envoi.serveur.connect_timeout' => $reglage]);
    if ($enBase) { // un accès enregistré apporte ses propres délais
        config(['envoi.serveur.acces_cle' => 'base64:' . base64_encode(random_bytes(32))]);
        $acces = new AccesServeur('https://envoi.exemple.test', 'secret-de-test', 'x', 'x', 'x');
        DB::statement("SET LOCAL session_replication_role = 'replica'");
        DB::table('envoi_serveurs_acces')->insert(app(DepotAccesServeur::class)->chiffrer($this->ws, 'srv1', $acces)
            + ['workspace_id' => $this->ws, 'source' => 'srv1', 'geste' => 'pose', 'etat' => 'actif', 'demande_par' => $this->owner->id, 'code_empreinte' => 'x', 'expire_le' => now()->addHour(), 'confirme_le' => now()]);
        DB::statement("SET LOCAL session_replication_role = 'origin'");
    }
    renEnvoyer($this, $cle)->assertStatus(409);
    expect($this->delais)->toHaveCount(1)->and($this->delais[0]['timeout'])->toBeGreaterThan(0.0)->toBeLessThanOrEqual($attendu)->toBeGreaterThan($attendu - 1)
        ->and($this->delais[0]['connect_timeout'])->toBeGreaterThan(0.0)->toBeLessThanOrEqual($attendu);
})->with([[10, 3.0], [30, 3.0], [1, 1.0]])->with(['environnement' => [false], 'accès enregistré' => [true]]);

test('plusieurs départs en suspens, serveur muet : un vrai serveur qui ne répond jamais ne retient le clic que six secondes', function () {
    renSuspens($this, 4);
    $muet = stream_socket_server('tcp://127.0.0.1:0');
    $port = substr((string) strrchr((string) stream_socket_get_name($muet, false), ':'), 1);
    // Le vrai transport cURL, vers une prise locale qui accepte et se tait ; les délais sont ceux du client.
    Http::swap(new Factory);
    Http::globalMiddleware(static fn (callable $suite): Closure => static function ($r, array $o) use ($suite, $port) {
        unset($o['cert'], $o['ssl_key']);
        $o['curl'] = [CURLOPT_CONNECT_TO => ["envoi.exemple.test:443:127.0.0.1:{$port}"]];

        return $suite($r, ['proxy' => '', 'verify' => false] + $o);
    });
    $t = microtime(true);
    app(EnvoiReponse::class)->verifier($this->ws, $this->id, REN_TEXTE);
    $duree = microtime(true) - $t;
    fclose($muet);
    expect($duree)->toBeGreaterThan(5.0)->toBeLessThan(7.5)->and(DB::table('envoi_departs')->where('issue', 'en_cours')->count())->toBe(4);
});

// ── Le contenu ───────────────────────────────────────────────────────────────

test('le contrôle du contenu et des liens s’applique : refus motivé, rien ne part', function (string $corps, string $dit) {
    $r = renEnvoyer($this, corps: $corps)->assertStatus(409)->assertJsonPath('error', 'contenu_refuse');
    expect($r->json('message'))->toContain($dit)->and($this->recus)->toBe([])->and(DB::table('envoi_departs')->sole()->issue)->toBe('abandonne');
})->with(['raccourcisseur' => ['Voyez https://bit.ly/abc', 'traqueur'], 'hors du domaine d’envoi' => ['Voyez https://ailleurs.example/page', 'ailleurs.example']]);

test('un texte refusé neuf fois : la clé est épuisée, l’écran le dit, sans erreur', function () {
    $cle = (string) Str::uuid();
    for ($n = 0; $n < 9; $n++) {
        renEnvoyer($this, $cle, 'Voyez https://bit.ly/abc')->assertJsonPath('error', 'contenu_refuse');
    }
    renEnvoyer($this, $cle, 'Voyez https://bit.ly/abc')->assertStatus(409)->assertJsonPath('error', 'trop_d_essais');
});

// ── Droits, retraits, restauration ───────────────────────────────────────────

test('droits : seul le propriétaire répond ; la réponse d’un autre espace est introuvable, par la route comme sous RLS', function () {
    foreach (['admin', 'operator', 'viewer'] as $role) {
        $this->compte = E::compte($this->ws, $role);
        renEnvoyer($this)->assertForbidden();
    }
    $autre = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $autre, 'name' => 'Autre', 'slug' => 'zz-' . substr($autre, 0, 8), 'is_active' => true, 'settings' => json_encode(['produits' => ['envoi' => 'actif']]), 'created_at' => now(), 'updated_at' => now()]);
    $this->compte = E::compte($autre, 'owner');
    renEnvoyer($this)->assertNotFound();
    expect(app(EnvoiReponse::class)->envoyer($autre, $this->compte->id, $this->id, (string) Str::uuid(), 'Texte')[0])->toBe(RefusDeRepondre::ILLISIBLE)->and($this->recus)->toBe([]);
});

test('un STOP reçu juste après retire aussi notre réponse de la file du serveur', function () {
    renEnvoyer($this)->assertOk();
    expect(app(EnvoiRetraitsDemandes::class)->cibles($this->ws, ListeSuppression::empreinte(E::PERSONNE)))->toContain($this->recus[0]['cle'])->toHaveCount(2)
        ->and(app(EnvoiRetraitsDemandes::class)->cibles($this->ws, ListeSuppression::empreinte('autre@example.test')))->toBe([]);
});

test('le départ est noté hors base avant l’appel ; après une restauration, il ne repart pas', function () {
    // Un journal à lui : celui du processus garde les lignes des autres tests.
    $dossier = sys_get_temp_dir() . '/reponse-journal-' . Str::random(12);
    $this->app->instance(JournalHorsBase::class, new JournalHorsBase($dossier));
    $lire = function (): array {
        $lignes = [];
        app(JournalHorsBase::class)->lire(function (string $type, array $d) use (&$lignes): void {
            $lignes[] = [$type, $d];
        });

        return array_values(array_filter($lignes, fn (array $l): bool => in_array($l[0], ['depart', 'refus'], true)));
    };
    $cle = (string) Str::uuid();
    $this->serveur = function () use ($lire) {
        expect($lire())->toHaveCount(1);

        return null;
    };
    renEnvoyer($this, $cle)->assertOk();
    [$type, $d] = $lire()[0];
    expect($type)->toBe('depart')->and(json_encode($d))->not->toContain(E::PERSONNE)->not->toContain('détails');

    // La base revient en arrière : tout ce que l'envoi a écrit est perdu.
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    foreach (['envoi_registre_envois', 'envoi_contenus_envoyes', 'envoi_departs', 'envoi_injections_locales', 'envoi_journal_commandes'] as $table) {
        DB::table($table)->where('workspace_id', $this->ws)->when($table === 'envoi_injections_locales', fn ($q) => $q->where('cle_idempotence', 'like', 'reponse-%'))
            ->when($table === 'envoi_journal_commandes', fn ($q) => $q->where('cle_idempotence', 'like', 'reponse-%'))->delete();
    }
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    $bilan = app(Rattrapage::class)->executer(now()->subHour()->toDateTimeImmutable(), 'test');
    expect($bilan['compte']['departs_retrouves'])->toBe(1)->and(implode($bilan['trous']))->not->toContain('non repris')->and(DB::table('envoi_departs')->sole()->issue)->toBe('parti')->and(DB::table('envoi_registre_envois')->count())->toBe(1)->and((new DepotSocleDb)->etatInjection($this->ws, $d['cle']))->toBe('acceptee');
    renEnvoyer($this, $cle)->assertOk();
    expect($this->recus)->toHaveCount(1);
    array_map(unlink(...), glob($dossier . '/*') ?: []);
    rmdir($dossier);
});

test('départ impossible à noter hors base : rien ne part', function () {
    $this->app->instance(JournalHorsBase::class, new JournalHorsBase('/dev/null/impossible'));
    renEnvoyer($this, corps: 'Un autre texte.')->assertStatus(409)->assertJsonPath('error', 'portes_illisibles');
    expect($this->recus)->toBe([])->and(DB::table('envoi_departs')->sole()->issue)->toBe('abandonne');
});

test('chaque code de refus a sa phrase, sans mot technique, et dit que rien n’est parti', function () {
    foreach ([...EnvoiReponse::PHRASES, ...RefusDeRepondre::PHRASES, ...PortesReponse::PHRASES] as $code => $phrase) {
        expect(EnvoiReponse::phrase($code))->toBe($phrase)->and($phrase)->not->toMatch('/ENVOI_|palier|exception|SQL/i');
    }
    expect(array_filter(PortesReponse::PHRASES, fn (string $p): bool => ! str_contains($p, 'n’est pas partie')))->toBe([]);
});
