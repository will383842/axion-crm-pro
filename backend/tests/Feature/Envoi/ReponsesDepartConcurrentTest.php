<?php

/**
 * UN STOP PENDANT LA RÉSERVATION D'UN DÉPART : il gagne toujours, sans interblocage. Aucun envoi, rien ne l'appelle encore.
 *
 * La course est JOUÉE : de vrais processus PHP, chacun sa connexion, arrêtés en plein milieu par une troisième. Sans `RefreshDatabase` : les
 * sessions doivent voir des données validées. Espace propre au test, nettoyé à la fin. Fixtures fictives.
 */

use App\Envoi\Reponses\EchangesEnvoyes;
use App\Envoi\Reponses\ServiceReponses;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class)->group('envoi');

const RDC_REPOND = 'alex.course@zz-depart.test';
const RDC_FICHE = 'alex.fiche@zz-depart.test';

beforeEach(function () {
    $this->ws = F::espace('zz-depart-course');
    WorkspaceContext::set($this->ws);
    $this->user = (string) Str::uuid();
    DB::table('users')->insert(['id' => $this->user, 'email' => "zz-{$this->user}@zz-depart.test", 'name' => 'ZZ', 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    $contact = F::contact($this->ws, F::fiche($this->ws, 'ZZ Course'), 'Alex', 'ZZCOURSE', ['email' => RDC_FICHE]);
    $evt = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $this->ws, 'boite' => 'b@zz-depart.test', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000_000), 'empreinte_message' => hash('sha256', Str::random(20)),
        'classe' => 'reponse_humaine', 'statut' => 'a_rattacher', 'empreinte_expediteur' => ListeSuppression::empreinte(RDC_REPOND), 'recu_le' => now()]);
    $this->reponse = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $this->ws, 'evenement_id' => $evt, 'objet_chiffre' => Crypt::encryptString('Objet'), 'extrait_chiffre' => Crypt::encryptString('Texte reçu'),
        'expediteur_chiffre' => Crypt::encryptString(RDC_REPOND), 'empreinte_expediteur' => ListeSuppression::empreinte(RDC_REPOND), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString()]);
    foreach ([['classement', null], ['fiche', $contact]] as [$geste, $fiche]) {
        DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws, 'reponse_id' => $this->reponse, 'geste' => $geste, 'classement' => 'question', 'auteur' => 'classificateur', 'confiance' => 80, 'contact_id' => $fiche]);
    }
    $this->lien = (string) Str::uuid();
    $this->lienId = DB::table('envoi_liens_desinscription')->insertGetId(['workspace_id' => $this->ws, 'reference' => $this->lien, 'empreinte_adresse' => ListeSuppression::empreinte(RDC_FICHE), 'portee' => 'business']);
    $this->cle = (string) Str::uuid();
    $this->ouvriers = [];
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
});

afterEach(function () {
    if ($this->tiers->inTransaction()) {
        $this->tiers->rollBack();
    }
    array_map(rdcFinir(...), $this->ouvriers);
    [$ws, $user] = [$this->ws, $this->user];
    DB::transaction(function () use ($ws, $user): void {
        // Tables en ajout seul : la garde n'est levée que pour les lignes de ce test, dans cette transaction.
        DB::statement("SET LOCAL session_replication_role = 'replica'");
        foreach (DB::select("SELECT table_name AS t FROM information_schema.columns JOIN information_schema.tables USING (table_schema, table_name)
                              WHERE table_schema = 'public' AND column_name = 'workspace_id' AND table_type = 'BASE TABLE'") as $table) {
            DB::table($table->t)->where('workspace_id', $ws)->delete();
        }
        $empreintes = array_map(ListeSuppression::empreinte(...), [RDC_REPOND, RDC_FICHE]);
        DB::table('opt_out')->whereIn('email_hash', $empreintes)->delete();
        DB::table('email_suppressions')->whereIn('email_hash', $empreintes)->delete();
        DB::table('users')->where('id', $user)->delete();
        DB::table('workspaces')->where('id', $ws)->delete();
    });
    WorkspaceContext::clear();
});

/** @return array{0: resource, 1: array<int, resource>} */
function rdcLancer(object $t, float $depart, string ...$args): array
{
    $c = config('database.connections.pgsql');
    $p = proc_open([PHP_BINARY, base_path('tests/Support/reponse-depart-concurrent.php'), $t->ws, sprintf('%.4F', $depart), ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path(), array_merge(getenv(), [
        'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'ENVOI_REEL_ACTIF' => 'false', 'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'],
        'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password'], 'LOG_CHANNEL' => 'null',
        'ENVOI_CLE_EMPREINTE_PERSONNES' => (string) config('envoi.cle_empreinte_personnes'),
    ]));
    expect($p)->not->toBeFalse();

    return $t->ouvriers[] = [$p, $tubes];
}

function rdcFinir(array $ouvrier): string
{
    [$p, $tubes] = $ouvrier;
    if (! is_resource($p)) {
        return '';
    }
    $sortie = trim(stream_get_contents($tubes[1]) . "\n" . stream_get_contents($tubes[2]));
    proc_close($p);

    return $sortie;
}

function rdcAttendreBloques(int $n): void
{
    for ($i = 0; $i < 600; $i++) {
        $bloques = (int) DB::selectOne('SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0')->n;
        if ($bloques >= $n) {
            return;
        }
        usleep(25000);
    }
    expect($bloques)->toBe($n, 'les processus ne se sont pas arrêtés où il faut');
}

/** Après la course : ce qui a été réservé n'est jamais confirmé, et la clé ne repart pas. */
function rdcLeStopGagne(object $t): void
{
    $service = app(ServiceReponses::class);
    foreach (DB::table('envoi_departs')->where('workspace_id', $t->ws)->where('issue', 'en_cours')->pluck('cle_depart') as $cle) {
        expect($service->confirmerDepart($t->ws, $t->reponse, $cle))->toBe('personne_opposee');
    }
    expect(DB::table('envoi_departs')->where('workspace_id', $t->ws)->where('issue', '<>', 'abandonne')->count())->toBe(0)
        ->and($service->reserverDepart($t->ws, $t->user, $t->reponse, $t->cle, 'Texte'))->toBe(['personne_opposee', null]);
}

test('STOP reçu pendant la réservation : il attend, s’écrit, et le départ réservé ne part pas', function (string $geste, string $cible) {
    // La réservation s'arrête sur sa dernière écriture, tous ses verrous pris : la même clé est en train d'être insérée ailleurs.
    $this->tiers->beginTransaction();
    $this->tiers->prepare('INSERT INTO envoi_departs (workspace_id, user_id, cle_depart, empreinte_destinataire, empreinte_message) VALUES (?, ?, ?, ?, ?)')
        ->execute([$this->ws, $this->user, EchangesEnvoyes::cleReponse($this->reponse, $this->cle), str_repeat('a', 64), str_repeat('b', 64)]);
    $reservation = rdcLancer($this, 0, 'reserver', $this->user, (string) $this->reponse, $this->cle);
    rdcAttendreBloques(1);
    $stop = rdcLancer($this, 0, $geste, $cible === 'lien' ? $this->lien : $cible);
    rdcAttendreBloques(2);
    expect(DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->count())->toBe(0);
    $this->tiers->rollBack();

    expect(rdcFinir($reservation))->toBe('reserve')->and(rdcFinir($stop))->toBe('stop écrit')
        ->and(DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->count())->toBe(1);
    rdcLeStopGagne($this);
})->with(['adresse qui a répondu' => ['stop', RDC_REPOND], 'adresse de la fiche' => ['stop', RDC_FICHE], 'par le lien' => ['lien', 'lien']]);

test('STOP en train de s’écrire : la réservation est refusée tout de suite, sans l’attendre ni le gêner', function (string $geste) {
    // Le STOP s'arrête sur son opposition, son verrou pris : la même ligne est en train d'être insérée ailleurs.
    $this->tiers->beginTransaction();
    $this->tiers->prepare('INSERT INTO envoi_oppositions (workspace_id, lien_id, empreinte_adresse, canal) VALUES (?, ?, ?, ?)')
        ->execute([$this->ws, $this->lienId, ListeSuppression::empreinte(RDC_FICHE), 'page']);
    $stop = rdcLancer($this, 0, $geste, $geste === 'lien' ? $this->lien : RDC_FICHE);
    rdcAttendreBloques(1);
    expect(rdcFinir(rdcLancer($this, 0, 'reserver', $this->user, (string) $this->reponse, $this->cle)))->toBe('opposition_illisible')
        ->and(DB::table('envoi_departs')->where('workspace_id', $this->ws)->count())->toBe(0);
    $this->tiers->rollBack();
    expect(rdcFinir($stop))->toBe('stop écrit');
    rdcLeStopGagne($this);
})->with(['stop', 'lien']);

test('la même clé deux fois en même temps : un seul départ, l’autre apprend qu’il est en cours', function () {
    $this->tiers->beginTransaction();
    $this->tiers->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute(['envoi_reponse|' . $this->ws . '|' . $this->reponse]);
    $deux = array_map(fn (): array => rdcLancer($this, 0, 'reserver', $this->user, (string) $this->reponse, $this->cle), range(1, 2));
    rdcAttendreBloques(2);
    $this->tiers->commit();
    expect(collect(array_map(rdcFinir(...), $deux))->sort()->values()->all())->toBe(['en_cours', 'reserve'])
        ->and(DB::table('envoi_departs')->where('workspace_id', $this->ws)->count())->toBe(1);
});

test('tous en même temps : aucun interblocage, chaque STOP est écrit, aucun départ ne survit', function () {
    $a = microtime(true) + 1.5;
    $stops = [rdcLancer($this, $a, 'stop', RDC_FICHE, RDC_REPOND), rdcLancer($this, $a, 'lien', $this->lien)];
    $departs = array_map(fn (int $n): array => rdcLancer($this, $a + $n / 100, 'reserver', $this->user, (string) $this->reponse, $n === 0 ? $this->cle : (string) Str::uuid()), range(0, 3));
    expect(array_map(rdcFinir(...), $stops))->toBe(['stop écrit', 'stop écrit']);
    foreach (array_map(rdcFinir(...), $departs) as $rendu) {
        expect($rendu)->toBeIn(['reserve', 'opposition_illisible', 'personne_opposee']);
    }
    expect(DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->count())->toBe(2);
    rdcLeStopGagne($this);
});
