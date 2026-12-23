<?php

use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Registre\EmpreinteRegistre;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Smtp\ResolveurHote;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

test('rebond dur : mise à l’écart et frein, une seule fois ; en observation : rangé seulement', function () {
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
        ->and((int) $suppression->occurrences)->toBe(1);
    $retours = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'retour_applique')->count());
    expect($retours)->toBe(1);
});

test('410 rejeu_hors_fenetre et 500 sequence_incoherente : envois arrêtés et tirage bloqué', function (int $statut, string $erreur) {
    Http::fake(['*' => tirageReponse(['erreur' => $erreur], $statut)]);

    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertFailed();

    expect(tirageArretGeneral($this->ws))->toBeTrue()
        ->and(tirageSource($this->ws)->tirage_bloque_motif)->toBe($erreur);
    $this->artisan('envoi:tirer-evenements', ['workspace' => $this->ws])->assertSuccessful();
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
