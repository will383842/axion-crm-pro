<?php

use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Depot\PreuveLecture;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Serveur\TirageEvenements;
use App\Envoi\Smtp\ResolveurHote;
use App\Jobs\RecalculerJoignabiliteJob;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const TIRAGE_ADRESSE = 'personne.fictive@domaine.test';

beforeEach(function () {
    $f = (string) tempnam(sys_get_temp_dir(), 'envoi-evt');
    file_put_contents($f, "-----BEGIN FAKE-----\n-----END FAKE-----\n");
    $this->pki = $f;
    config([
        'crm.ingest.replay_store' => 'array',
        'envoi.reel_actif' => true,
        'envoi.k1_actif' => true,
        'envoi.serveur.secrets' => ['srv1' => 'secret-de-test'],
        'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test'],
        'envoi.serveur.ca_path' => $f,
        'envoi.serveur.client_cert_path' => $f,
        'envoi.serveur.client_key_path' => $f,
        'envoi.serveur.tolere_transaction_englobante' => true,
    ]);
    app()->instance(ResolveurHote::class, new class implements ResolveurHote
    {
        public function resoudre(string $hote): array
        {
            return ['93.184.216.34'];
        }
    });
    app()->instance(ResolveurFournisseur::class, new ResolveurEnMemoire);

    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'T', 'slug' => 'evt-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $this->injection = WorkspaceContext::run($this->ws, function (): string {
        DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']);
        $societe = DB::table('companies')->insertGetId(['workspace_id' => $this->ws, 'siren' => '999999999', 'denomination' => 'ZZ Fictive']);
        DB::table('contacts')->insert(['workspace_id' => $this->ws, 'company_id' => $societe, 'last_name' => 'ZZ', 'email' => TIRAGE_ADRESSE]);
        DB::table('envoi_injections_locales')->insert(['workspace_id' => $this->ws, 'cle_idempotence' => 'evt-1', 'adaptateur' => 'kumo']);
        $id = (string) DB::table('envoi_injections_locales')->where('workspace_id', $this->ws)->value('id_injection');
        DB::table('envoi_messages_envoyes')->insert([
            'workspace_id' => $this->ws, 'message_id_empreinte' => hash('sha256', 'mid:evt-1@domaine.test'),
            'id_injection' => $id, 'empreinte_destinataire' => ListeSuppression::empreinte(TIRAGE_ADRESSE),
        ]);

        return $id;
    });
});

afterEach(function () {
    @unlink($this->pki);
});

/** @param array<string, mixed> $donnees */
function tirageReponse(array $donnees, int $statut = 200): Closure
{
    return function (Request $r) use ($donnees, $statut) {
        $ws = $r->header('X-Envoi-Workspace')[0];
        $corps = json_encode($donnees + ['workspace_id' => $ws], JSON_THROW_ON_ERROR);
        $sig = SignatureEnvoi::signer('secret-de-test', SignatureEnvoi::chargeReponse($r->header('X-Envoi-Nonce')[0], $ws, $statut, $corps));

        return Http::response($corps, $statut, ['X-Envoi-Signature' => SignatureEnvoi::entete('1', $sig)]);
    };
}

/** @return array<string, mixed> */
function tirageEvt(int $seq, string $type, string $injection = '', bool $observation = false): array
{
    return ['event_id' => 'e:' . $seq, 'seq' => $seq, 'type' => $type, 'id_injection' => $injection] + ($observation ? ['observation' => true] : []);
}

/** @param list<array<string, mixed>> $evenements */
function tirageLot(array $evenements, string $epoque = '0123456789abcdef'): Closure
{
    return tirageReponse(['epoque' => $epoque, 'evenements' => $evenements, 'curseur_suivant' => (string) max(array_column($evenements, 'seq'))]);
}

function tirageLignes(string $ws): array
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_evenements_serveur')->where('workspace_id', $ws)->orderBy('sequence')->get()->all());
}

function tirageSource(string $ws): object
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs')->where('workspace_id', $ws)->first());
}

function tirageArretGeneral(string $ws): bool
{
    return (bool) WorkspaceContext::run($ws, fn () => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->value('tout_arreter'));
}

test('tous les types émis par la passerelle sont rangés, sans adresse en clair ; le curseur suit max(sequence)', function () {
    $types = ['reception', 'livre', 'rebond_mou', 'report', 'inconnu', 'alerte_config', 'type_futur'];
    $lot = array_map(fn (string $t, int $i) => tirageEvt($i + 1, $t, $this->injection), $types, array_keys($types));
    Http::fake(['*' => tirageLot($lot)]);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();

    $lignes = tirageLignes($this->ws);
    expect(array_column($lignes, 'type'))->toBe(['reception', 'livre', 'rebond_mou', 'report', 'inconnu', 'alerte_config', 'inconnu'])
        ->and($lignes[0]->empreinte_destinataire)->toBe(EmpreinteRegistre::calculer($this->ws, TIRAGE_ADRESSE))
        ->and(json_encode($lignes))->not->toContain('@')
        ->and(ListeSuppression::estSupprimee(TIRAGE_ADRESSE))->toBeFalse();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'curseur=7'));
});

test('rebond dur : mise à l’écart et frein, une seule fois ; en observation : frein dès le premier, écart en attente', function () {
    Http::fake(['*' => tirageLot([tirageEvt(1, 'rebond_dur', $this->injection, true)])]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();
    expect(ListeSuppression::estSupprimee(TIRAGE_ADRESSE))->toBeFalse();

    Http::swap(new Factory);
    Http::fake(['*' => tirageLot([tirageEvt(2, 'rebond_dur', $this->injection)])]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();

    $suppression = DB::table('email_suppressions')->where('email_hash', ListeSuppression::empreinte(TIRAGE_ADRESSE))->first();
    expect($suppression->reason)->toBe(ListeSuppression::REBOND_DUR)
        ->and($suppression->email)->toBeNull()
        ->and((int) $suppression->occurrences)->toBe(1)
        ->and(DB::table('companies')->where('workspace_id', $this->ws)->whereNull('deleted_at')->value('joignabilite'))->toBe('email_interdit'); // l'état enregistré suit le rebond
    $retours = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'retour_applique')->count());
    expect($retours)->toBe(2); // l'observé ET le suivant : les freins comptent dès le premier
});

test('410 rejeu_hors_fenetre et 500 sequence_incoherente : envois arrêtés et tirage bloqué', function (int $statut, string $erreur) {
    Http::fake(['*' => tirageReponse(['erreur' => $erreur], $statut)]);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed();

    expect(tirageArretGeneral($this->ws))->toBeTrue()
        ->and(tirageSource($this->ws)->tirage_bloque_motif)->toBe($erreur);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed(); // bloqué = jamais un succès muet
    Http::assertSentCount(1);
})->with([[410, 'rejeu_hors_fenetre'], [500, 'sequence_incoherente']]);

test('500 ordinaire : échec passager, ni arrêt ni blocage', function () {
    Http::fake(['*' => tirageReponse(['erreur' => 'erreur_interne'], 500)]);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed();

    expect(tirageArretGeneral($this->ws))->toBeFalse()->and(tirageSource($this->ws)->tirage_bloque_le)->toBeNull();
});

test('changement d’époque : tirage bloqué ; --reprendre repart du début de la nouvelle époque', function () {
    Http::fake(['*' => tirageLot([tirageEvt(1, 'livre')])]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();

    Http::swap(new Factory);
    Http::fake(['*' => tirageLot([tirageEvt(1, 'report')], 'fedcba9876543210')]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed();
    expect(tirageSource($this->ws)->tirage_bloque_le)->not->toBeNull()->and(tirageLignes($this->ws))->toHaveCount(1);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->assertSuccessful();
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();

    expect(tirageLignes($this->ws))->toHaveCount(2)->and(tirageSource($this->ws)->epoque_passerelle)->toBe('fedcba9876543210');
});

test('fermé : interrupteur éteint = aucun appel ; clé d’empreinte absente = échec sans appel', function () {
    Http::fake();
    config(['envoi.k1_actif' => false]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();

    config(['envoi.k1_actif' => true, 'envoi.cle_empreinte_personnes' => '']);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed();

    Http::assertNothingSent();
    expect(tirageLignes($this->ws))->toBe([]);
});

test('la table est en ajout seul et cloisonnée par espace', function () {
    Http::fake(['*' => tirageLot([tirageEvt(1, 'livre')])]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();

    expect(fn () => WorkspaceContext::run($this->ws, fn () => DB::transaction(fn () => DB::table('envoi_evenements_serveur')->delete())))
        ->toThrow(QueryException::class);
    expect(tirageLignes((string) Str::uuid()))->toBe([]);
});

/**
 * Passerelle simulée, mêmes règles que `Passerelle::evenements()` : les $anciens premiers numéros ont plus de 72 h, les
 * $purges premiers sont purgés. Sans `reprise=1`, un curseur explicite sous la borne des 72 h reçoit 410 ; sans curseur,
 * `depuis` saute les $anciens (ici tenus aussi pour plus vieux que cette date).
 */
function tiragePasserelle(int $total, int $anciens, int $purges = 0, string $epoque = '0123456789abcdef', string $injection = ''): Closure
{
    return function (Request $r) use ($total, $anciens, $purges, $epoque, $injection) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        if (isset($q['epoque']) && $q['epoque'] !== $epoque) {
            return tirageReponse(['erreur' => 'curseur_desynchronise', 'epoque' => $epoque, 'dernier' => $total], 409)($r);
        }
        $min = ($q['reprise'] ?? '') === '1' ? $purges : max($purges, $anciens);
        if ($q['curseur'] !== '' && (int) $q['curseur'] < $min) {
            return tirageReponse(['erreur' => 'rejeu_hors_fenetre', 'curseur_minimal' => $min], 410)($r);
        }
        $depart = $q['curseur'] === '' ? (($q['depuis'] ?? '') === '' ? $purges : max($purges, $anciens)) : (int) $q['curseur'];
        $fin = min($total, $depart + (int) $q['limite']);
        $lot = $depart >= $fin ? [] : array_map(fn (int $i) => tirageEvt($i, $i === $total && $injection !== '' ? 'rebond_dur' : 'livre', $i === $total ? $injection : ''), range($depart + 1, $fin));

        return tirageReponse(['epoque' => $epoque, 'evenements' => $lot, 'curseur_suivant' => (string) $fin])($r);
    };
}

/** Évènements 1..$n déjà rangés, tirage bloqué par un 410 passé et « Tout arrêter » non levé. */
function tirageBloque(string $ws, int $n, string $motif = 'rejeu_hors_fenetre'): void
{
    WorkspaceContext::run($ws, function () use ($ws, $n, $motif): void {
        DB::statement("INSERT INTO envoi_evenements_serveur (workspace_id, source, epoque, sequence, event_id, type, id_injection)
            SELECT ?, 'srv1', '0123456789abcdef', g, 'e:' || g, 'livre', '' FROM generate_series(1, ?) g", [$ws, $n]);
        DB::table('envoi_serveurs')->where('workspace_id', $ws)
            ->update(['epoque_passerelle' => '0123456789abcdef', 'tirage_bloque_le' => now(), 'tirage_bloque_motif' => $motif]);
    });
}

function tirageNombre(string $ws): int
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_evenements_serveur')->where('workspace_id', $ws)->count());
}

/** Titres des alertes journalisées pendant $f. */
function tirageAlertes(Closure $f): array
{
    $titres = [];
    Log::listen(function ($m) use (&$titres): void {
        if (str_starts_with($m->message, '[ALERTE] ')) {
            $titres[] = substr($m->message, strlen('[ALERTE] '));
        }
    });
    $f();

    return $titres;
}

test('--reprendre après 410 : plus de 500 connus ET plus de 500 manquants au-delà de 72 h, une seule commande suffit', function () {
    tirageBloque($this->ws, 600);
    Http::fake(['*' => tiragePasserelle(1300, 1299, 0, '0123456789abcdef', $this->injection)]);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->assertSuccessful();

    expect(tirageNombre($this->ws))->toBe(1300)
        ->and(tirageSource($this->ws)->tirage_bloque_le)->toBeNull()
        ->and(tirageSource($this->ws)->epoque_passerelle)->toBe('0123456789abcdef')
        ->and(ListeSuppression::estSupprimee(TIRAGE_ADRESSE))->toBeTrue(); // le dernier des manquants
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful(); // pas de nouveau 410
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'curseur=1300') && ! str_contains($r->url(), 'reprise'));
});

test('--reprendre coupé au milieu : tirage toujours bloqué, puis la relance finit le retard', function () {
    tirageBloque($this->ws, 600);
    $appels = 0;
    $passerelle = tiragePasserelle(1700, 1700);
    Http::fake(['*' => function (Request $r) use (&$appels, $passerelle) {
        return ++$appels === 2 ? tirageReponse(['erreur' => 'erreur_interne'], 500)($r) : $passerelle($r);
    }]);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->assertFailed();
    expect(tirageNombre($this->ws))->toBe(1100)->and(tirageSource($this->ws)->tirage_bloque_le)->not->toBeNull();

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->assertSuccessful();
    expect(tirageNombre($this->ws))->toBe(1700)->and(tirageSource($this->ws)->tirage_bloque_le)->toBeNull();
});

test('--reprendre avec des événements déjà purgés : perte tracée et alertée, reste rattrapé, pas de nouveau 410', function (int $total) {
    tirageBloque($this->ws, 10);
    Http::fake(['*' => tiragePasserelle($total, $total, 30)]);

    $alertes = tirageAlertes(fn () => $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->assertSuccessful());
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();

    $trace = array_values(array_filter(tirageLignes($this->ws), fn ($l) => $l->event_id === 'perte:11-30'));
    expect($trace)->toHaveCount(1)->and((int) $trace[0]->sequence)->toBe(30)->and($trace[0]->type)->toBe('inconnu')
        ->and(tirageNombre($this->ws))->toBe(11 + $total - 30)
        ->and(implode('|', $alertes))->toContain('définitivement perdus');
})->with(['il en reste' => [40], 'tout est purgé' => [30]]);

test('--reprendre sur une même époque dont le compteur a reculé : refusé, tirage toujours bloqué', function () {
    tirageBloque($this->ws, 5);
    Http::fake(['*' => tirageReponse(['erreur' => 'curseur_desynchronise', 'epoque' => '0123456789abcdef', 'dernier' => 3], 409)]);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->expectsOutputToContain('compteur revenu en arrière')->assertFailed();

    expect(tirageSource($this->ws)->tirage_bloque_le)->not->toBeNull()->and(tirageSource($this->ws)->epoque_passerelle)->toBe('0123456789abcdef');
});

test('--reprendre face à une époque qui change à chaque appel : s’arrête, tirage toujours bloqué', function () {
    tirageBloque($this->ws, 1);
    $n = 0;
    Http::fake(['*' => function (Request $r) use (&$n) {
        return tirageLot([tirageEvt(1, 'livre')], str_repeat((string) (++$n % 2 + 1), 16))($r);
    }]);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->assertFailed();

    expect($n)->toBe(2)->and(tirageSource($this->ws)->tirage_bloque_le)->not->toBeNull();
});

test('changement d’époque : envois arrêtés aussi, réarmés tant que le tirage est bloqué, alerte rappelée', function () {
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_serveurs')->update(['epoque_passerelle' => '0123456789abcdef']));
    Http::fake(['*' => tiragePasserelle(1, 0, 0, 'fedcba9876543210')]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed();
    expect(tirageArretGeneral($this->ws))->toBeTrue();

    $this->artisan('envoi:reprendre', ['workspace' => $this->ws, '--auteur' => 'test'])->assertSuccessful();
    $alertes = tirageAlertes(function (): void {
        $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed(); // même heure : pas de second rappel
        $this->travel(61)->minutes();
        $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed();
    });

    expect(tirageArretGeneral($this->ws))->toBeTrue()
        ->and(array_filter($alertes, fn ($t) => str_contains($t, 'Tirage des événements arrêté')))->toHaveCount(1);
    Http::assertSentCount(1);
});

test('panne durable : alerte après une heure d’échecs, pas au premier ; un succès remet à zéro', function () {
    $panne = true;
    $ok = tirageLot([tirageEvt(1, 'livre')]);
    Http::fake(['*' => function (Request $r) use (&$panne, $ok) {
        return $panne ? tirageReponse(['erreur' => 'erreur_interne'], 500)($r) : $ok($r);
    }]);
    $tirer = fn () => $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->run();

    expect(tirageAlertes($tirer))->toBe([]);
    $this->travel(61)->minutes();
    expect(implode('|', tirageAlertes($tirer)))->toContain('en panne');

    $panne = false;
    $tirer();
    $panne = true;
    $this->travel(61)->minutes();
    expect(tirageAlertes($tirer))->toBe([])->and(tirageArretGeneral($this->ws))->toBeFalse();
});

test('deux sources actives vers la même passerelle : refusées, aucun événement en double', function (string $url, int $appels) {
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv2', 'url_base' => 'https://zz.invalid']));
    config(['envoi.serveur.secrets' => ['srv1' => 'secret-de-test', 'srv2' => 'secret-de-test'], 'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test', 'srv2' => $url]]);
    Http::fake(['*' => tirageLot([tirageEvt(1, 'rebond_dur', $this->injection)])]);

    $alertes = tirageAlertes(fn () => $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed());

    expect(tirageNombre($this->ws))->toBeLessThanOrEqual(1)->and(implode('|', $alertes))->toContain('mal configuré');
    Http::assertSentCount($appels);
})->with(['même adresse' => ['https://ENVOI.exemple.test:443/', 0], 'autre nom, même époque' => ['https://alias.exemple.test', 2]]);

test('rebond dur sans destinataire retrouvé : compté dans les freins et signalé « à rattacher »', function () {
    Http::fake(['*' => tirageLot([tirageEvt(1, 'rebond_dur', (string) Str::uuid())])]);

    $alertes = tirageAlertes(fn () => $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful());

    expect(implode('|', $alertes))->toContain('à rattacher');
    $this->artisan('envoi:rebonds-observes', ['workspace' => $this->ws])->expectsOutputToContain('1 à rattacher')->assertSuccessful();
});

test('envoi:rebonds-observes : compte sans rien écrire, puis --appliquer met à l’écart une seule fois', function () {
    Http::fake(['*' => tirageLot([tirageEvt(1, 'rebond_dur', $this->injection, true), tirageEvt(2, 'rebond_dur', $this->injection, true)])]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();

    $this->artisan('envoi:rebonds-observes', ['workspace' => $this->ws])->expectsOutputToContain('1 adresse(s) à mettre à l’écart')->assertSuccessful();
    expect(ListeSuppression::estSupprimee(TIRAGE_ADRESSE))->toBeFalse();
    $this->artisan('envoi:rebonds-observes', ['workspace' => $this->ws, '--appliquer' => true])->assertFailed(); // auteur obligatoire
    expect(ListeSuppression::estSupprimee(TIRAGE_ADRESSE))->toBeFalse();

    foreach ([1, 2] as $_) {
        $this->artisan('envoi:rebonds-observes', ['workspace' => $this->ws, '--appliquer' => true, '--auteur' => 'test'])->assertSuccessful();
    }

    expect(DB::table('email_suppressions')->where('email_hash', ListeSuppression::empreinte(TIRAGE_ADRESSE))->pluck('occurrences')->map(fn ($n) => (int) $n)->all())->toBe([1])
        ->and(tirageNombre($this->ws))->toBe(2)
        ->and(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->where('commande', 'rebonds_observes_appliques')->value('auteur')))->toBe('test');
});

test('envoi:rebonds-observes --appliquer : une seule demande de recalcul pour toutes les empreintes', function () {
    $second = WorkspaceContext::run($this->ws, function (): string {
        DB::table('envoi_injections_locales')->insert(['workspace_id' => $this->ws, 'cle_idempotence' => 'evt-2', 'adaptateur' => 'kumo']);
        $id = (string) DB::table('envoi_injections_locales')->where('workspace_id', $this->ws)->where('cle_idempotence', 'evt-2')->value('id_injection');
        DB::table('envoi_messages_envoyes')->insert(['workspace_id' => $this->ws, 'message_id_empreinte' => hash('sha256', 'mid:evt-2@domaine.test'),
            'id_injection' => $id, 'empreinte_destinataire' => ListeSuppression::empreinte('autre.fictive@domaine.test')]);

        return $id;
    });
    Http::fake(['*' => tirageLot([tirageEvt(1, 'rebond_dur', $this->injection, true), tirageEvt(2, 'rebond_dur', $second, true)])]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();

    Queue::fake();
    $this->artisan('envoi:rebonds-observes', ['workspace' => $this->ws, '--appliquer' => true, '--auteur' => 'test'])->assertSuccessful();

    $taches = Queue::pushed(RecalculerJoignabiliteJob::class);
    expect($taches)->toHaveCount(1)->and($taches[0]->valeurs)->toHaveCount(2);
});

/** Une AUTRE session PostgreSQL (un verrou de session est réentrant dans la sienne) : ce qu'obtiendrait une seconde commande. */
function tirageAutreSession(): Connection
{
    config(['database.connections.autre_session' => config('database.connections.' . DB::getDefaultConnection())]);

    return DB::connection('autre_session');
}

function tirageVerrouLibre(string $ws, string $source = 'srv1'): bool
{
    $cle = [TirageEvenements::cleVerrou($ws, $source)];
    $libre = (bool) tirageAutreSession()->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', $cle)->ok;
    if ($libre) {
        tirageAutreSession()->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', $cle);
    }

    return $libre;
}

test('--reprendre pendant une autre reprise de la même source : refusé clairement, aucun appel, tirage toujours bloqué', function () {
    tirageBloque($this->ws, 5);
    Http::fake(['*' => tiragePasserelle(10, 10)]);
    $prendre = 'SELECT pg_advisory_lock(hashtextextended(?, 0))';
    tirageAutreSession()->select($prendre, [TirageEvenements::cleVerrou($this->ws, 'srv1')]);

    try {
        $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->expectsOutputToContain('déjà en cours')->assertFailed();
        Http::assertNothingSent();
        expect(tirageNombre($this->ws))->toBe(5)->and(tirageSource($this->ws)->tirage_bloque_le)->not->toBeNull();
    } finally {
        tirageAutreSession()->select('SELECT pg_advisory_unlock_all()');
    }

    // Un autre espace ou une autre source ne gêne pas.
    tirageAutreSession()->select($prendre, [TirageEvenements::cleVerrou($this->ws, 'srv2')]);
    tirageAutreSession()->select($prendre, [TirageEvenements::cleVerrou((string) Str::uuid(), 'srv1')]);
    try {
        $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->assertSuccessful();
    } finally {
        tirageAutreSession()->select('SELECT pg_advisory_unlock_all()');
    }
    expect(tirageNombre($this->ws))->toBe(10)->and(tirageSource($this->ws)->tirage_bloque_le)->toBeNull();
});

test('--reprendre tient le verrou pendant tout le rattrapage et le rend toujours, succès ou échec', function () {
    tirageBloque($this->ws, 600);
    $libre = [];
    $panne = true;
    $passerelle = tiragePasserelle(1300, 1300);
    Http::fake(['*' => function (Request $r) use (&$libre, &$panne, $passerelle) {
        $libre[] = tirageVerrouLibre($this->ws);

        return $panne ? tirageReponse(['erreur' => 'erreur_interne'], 500)($r) : $passerelle($r);
    }]);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->assertFailed();
    expect($libre)->toBe([false])->and(tirageVerrouLibre($this->ws))->toBeTrue();

    $panne = false;
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->assertSuccessful();
    expect($libre)->toBe([false, false, false])->and(tirageVerrouLibre($this->ws))->toBeTrue()->and(tirageNombre($this->ws))->toBe(1300);
});

test('nouvelle époque dont le début est déjà purgé : perte annoncée, rangée et alertée, jamais « 0 perdu(s) »', function (int $total) {
    tirageBloque($this->ws, 5);
    Http::fake(['*' => tiragePasserelle($total, $total, 40, 'fedcba9876543210')]);

    $alertes = tirageAlertes(fn () => $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])
        ->expectsOutputToContain(' 40 perdu(s)')->assertSuccessful());
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful(); // ni nouvelle perte, ni 410

    $traces = array_values(array_filter(tirageLignes($this->ws), fn ($l) => str_starts_with($l->event_id, 'perte:')));
    expect($traces)->toHaveCount(1)->and($traces[0]->event_id)->toBe('perte:1-40')->and($traces[0]->epoque)->toBe('fedcba9876543210')
        ->and(tirageNombre($this->ws))->toBe(5 + 1 + $total - 40)
        ->and(array_filter($alertes, fn ($t) => str_contains($t, 'définitivement perdus')))->toHaveCount(1);
})->with(['il en reste' => [45], 'tout est purgé' => [40]]);

test('tirage ordinaire : un premier numéro qui ne suit pas le curseur est alerté et rangé, le reste est lu', function () {
    Http::fake(['*' => tirageLot([tirageEvt(1, 'livre'), tirageEvt(2, 'livre')])]);
    $tirer = fn () => $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();
    expect(tirageAlertes($tirer))->toBe([]);

    Http::swap(new Factory);
    Http::fake(['*' => tirageLot([tirageEvt(6, 'livre'), tirageEvt(5, 'livre')])]);

    expect(implode('|', tirageAlertes($tirer)))->toContain('définitivement perdus')
        ->and(array_column(tirageLignes($this->ws), 'event_id'))->toBe(['e:1', 'e:2', 'perte:3-4', 'e:5', 'e:6']);
});

test('--reprendre sur une nouvelle époque : les événements de plus de 30 jours sont lus aussi', function () {
    tirageBloque($this->ws, 5);
    Http::fake(['*' => tiragePasserelle(10, 8, 0, 'fedcba9876543210')]);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws, '--reprendre' => 'srv1'])->expectsOutputToContain('10 événement(s) rattrapé(s), 0 perdu(s)')->assertSuccessful();

    expect(tirageNombre($this->ws))->toBe(15);
});

function tirageEtatLecture(string $ws): string
{
    return PreuveLecture::etat($ws, PreuveLecture::EVENEMENTS, 'srv1', 45);
}

test('preuve de lecture : aucune en panne ; à jour après une lecture complète, même sans événement', function () {
    $panne = true;
    Http::fake(['*' => function (Request $r) use (&$panne) {
        return $panne ? Http::response('boom', 500) : tiragePasserelle(0, 0)($r);
    }]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed();
    expect(tirageEtatLecture($this->ws))->toBe('inconnue');
    $panne = false;
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();
    expect(tirageEtatLecture($this->ws))->toBe('a_jour');
});

test('preuve de lecture : retard de plus d’un lot, en retard tant que le dernier lot n’est pas lu, même si la suite échoue', function () {
    $etats = [];
    $total = 0;
    $panne = false;
    Http::fake(['*' => function (Request $r) use (&$etats, &$total, &$panne) {
        $etats[] = tirageEtatLecture($this->ws);

        return $panne && count($etats) > 1 ? Http::response('boom', 500) : tiragePasserelle($total, 0)($r);
    }]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful(); // à jour : boîte vide
    [$etats, $total, $panne] = [[], 503, true];
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed();
    expect($etats)->toBe(['a_jour', 'en_retard'])->and(tirageEtatLecture($this->ws))->toBe('en_retard');
    $panne = false;
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();
    expect(tirageEtatLecture($this->ws))->toBe('a_jour');
});

test('preuve de lecture : lot plein déjà rangé par un autre tirage ⇒ aucun événement nouveau, mais PAS à jour', function () {
    Http::fake(['*' => function (Request $r) {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
        $reponse = tiragePasserelle(1000, 0)($r);
        if ($q['curseur'] === '') { // pendant cet appel, l'autre tirage range ce même lot
            DB::table('envoi_serveurs')->where('workspace_id', $this->ws)->update(['epoque_passerelle' => '0123456789abcdef']);
            DB::table('envoi_evenements_serveur')->insert(array_map(fn (int $i): array => ['workspace_id' => $this->ws, 'source' => 'srv1', 'epoque' => '0123456789abcdef', 'sequence' => $i, 'event_id' => tirageEvt($i, 'livre')['event_id'], 'type' => 'livre', 'id_injection' => ''], range(1, 500)));
        }

        return $reponse;
    }]);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->expectsOutputToContain('0 événement(s) nouveau')->assertSuccessful();
    expect(tirageEtatLecture($this->ws))->toBe('en_retard');
});

test('preuve de lecture : un lot plein annule la preuve précédente AVANT d’être rangé ; un lot partiel n’écrit rien d’avance', function (int $total, string $attendu) {
    PreuveLecture::noter($this->ws, PreuveLecture::EVENEMENTS, 'srv1', true);
    Http::fake(['*' => tiragePasserelle($total, 0)]);
    $pendant = null;
    DB::listen(function ($q) use (&$pendant): void {
        if ($pendant === null && str_contains($q->sql, 'insert into "envoi_evenements_serveur"')) {
            $pendant = '';
            $pendant = tirageEtatLecture($this->ws);
        }
    });
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();
    expect($pendant)->toBe($attendu)->and(tirageEtatLecture($this->ws))->toBe('a_jour');
})->with(['lot plein' => [503, 'en_retard'], 'lot partiel' => [3, 'a_jour']]);
