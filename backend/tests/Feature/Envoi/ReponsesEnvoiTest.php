<?php

/**
 * U5 — « Envoyer la réponse » part vraiment, par la chaîne existante (contrôleur, départ réservé, passerelle, aiguilleur, client signé) ; seule la
 * passerelle distante est simulée. Requêtes jouées sous `axion_app` (RLS et droits réels). Aucun réseau, aucun envoi réel, données fictives.
 */

use App\Crm\NePasDemarcher\NePasDemarcher;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Desinscription\EnvoiRetraitsDemandes;
use App\Envoi\JourEnvoi;
use App\Envoi\Reponses\DepartReponse;
use App\Envoi\Reponses\EnvoiReponse;
use App\Envoi\Reponses\PortesReponse;
use App\Envoi\Reponses\RefusDeRepondre;
use App\Envoi\Reponses\ServiceReponses;
use App\Envoi\Restauration\JournalHorsBase;
use App\Envoi\Restauration\Rattrapage;
use App\Envoi\Restauration\TemoinBase;
use App\Services\Rgpd\GdprErasureService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Passerelle\Injection\Validateur;
use Tests\Support\AccordFeuVert;
use Tests\Support\ContratOpenApiEnvoi;
use Tests\Support\EspaceReponse as E;
use Tests\Support\EspaceTemoins;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const REN_TEXTE = "Bonjour Alex,\n\nVoici les détails demandés : à très vite.";

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->pki = (string) tempnam(sys_get_temp_dir(), 'reponse-envoi');
    EspaceTemoins::reglages($this->pki);
    config(['envoi.serveur.tolere_transaction_englobante' => true, 'envoi.smtp_tolere_transaction_englobante' => true, 'envoi.plafond_jour' => 50, 'envoi.plafond_global_jour' => 50]);
    $this->recus = [];
    $this->serveur = fn () => null;
    EspaceTemoins::serveur(function ($r, string $a): ?array {
        $this->recus[] = ['a' => $a, 'cle' => json_decode($r->body(), true)['id_injection']] + E::lire((string) base64_decode(json_decode($r->body(), true)['message']));

        return ($this->serveur)($a);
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
})->with(['lien refusé par le serveur' => [[422, ['erreur' => 'lien_interdit']], 'contenu_refuse'], 'domaine refusé par le serveur' => [[422, ['erreur' => 'from_interdit']], 'serveur_attend'], 'espace en pause' => [[503, ['erreur' => 'espace_en_pause']], 'serveur_attend']]);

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
    'avant 8 h' => ['hors_horaires', fn () => Carbon::setTestNow(Carbon::now('Europe/Paris')->setTime(7, 59)), fn () => Carbon::setTestNow(Carbon::now('Europe/Paris')->setTime(12, 0))],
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

test('au doute sur l’identité : adresse enregistrée différente de celle qui a écrit, ou message d’origine inconnu, refus', function () {
    DB::statement("SET LOCAL session_replication_role = 'replica'"); // une réponse gardée avant ce correctif
    DB::table('envoi_evenements')->update(['empreinte_expediteur' => ListeSuppression::empreinte('quelquun.dautre@example.test')]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    renRefuse($this, 'expediteur_incertain');
    $this->id = E::repond($this->ws, 'inconnu@example.test');
    renRefuse($this, 'fil_introuvable');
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
