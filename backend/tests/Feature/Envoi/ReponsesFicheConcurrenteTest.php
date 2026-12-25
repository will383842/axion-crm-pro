<?php

/**
 * DEUX GESTES « RELIER À UNE FICHE » EN MÊME TEMPS sur la même réponse : la fiche et le doute se lisent SOUS le verrou.
 *
 * La course est JOUÉE : de vrais processus PHP, chacun sa connexion, retenus par une troisième qui tient le verrou de la réponse. Sans
 * `RefreshDatabase` : les sessions doivent voir des données validées. Espace propre au test, nettoyé à la fin. Aucun envoi. Fixtures fictives.
 */

use App\Envoi\Reponses\ServiceReponses;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class)->group('envoi');

const RFC_REPOND = 'alex.course@zz-course.test';

beforeEach(function () {
    $this->ws = F::espace('zz-reponses-course');
    WorkspaceContext::set($this->ws);
    $this->entreprise = F::fiche($this->ws, 'ZZ Course');
    $this->ouvriers = [];
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // Une réponse dont l'adresse d'origine est introuvable : le doute existe.
    $evt = DB::table('envoi_evenements')->insertGetId(['workspace_id' => $this->ws, 'boite' => 'b@zz-course.test', 'uid_validity' => 1, 'uid' => random_int(1, 1_000_000_000),
        'empreinte_message' => hash('sha256', Str::random(20)), 'classe' => 'reponse_humaine', 'statut' => 'a_rattacher', 'empreinte_expediteur' => ListeSuppression::empreinte(RFC_REPOND),
        'empreinte_destinataire' => ListeSuppression::empreinte('partie@zz-course.test'), 'recu_le' => now()]);
    $this->reponse = (int) DB::table('envoi_reponses')->insertGetId(['workspace_id' => $this->ws, 'evenement_id' => $evt, 'objet_chiffre' => Crypt::encryptString('Objet'),
        'extrait_chiffre' => Crypt::encryptString('Texte reçu'), 'expediteur_chiffre' => Crypt::encryptString(RFC_REPOND),
        'empreinte_expediteur' => ListeSuppression::empreinte(RFC_REPOND), 'recue_le' => now(), 'conserver_jusqu_au' => now()->addYear()->toDateString()]);
    DB::table('envoi_reponses_classements')->insert(['workspace_id' => $this->ws, 'reponse_id' => $this->reponse, 'geste' => 'classement', 'classement' => 'question', 'auteur' => 'classificateur', 'confiance' => 80]);
});

afterEach(function () {
    if ($this->tiers->inTransaction()) {
        $this->tiers->rollBack();
    }
    array_map(rfcFinir(...), $this->ouvriers);
    $ws = $this->ws;
    DB::transaction(function () use ($ws): void {
        // Tables en ajout seul : le garde n'est levé que pour les lignes de cet espace de test, dans cette transaction.
        foreach (['envoi_reponses_classements', 'envoi_reponses', 'envoi_evenements', 'business_events'] as $table) {
            DB::statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
            DB::table($table)->where('workspace_id', $ws)->delete();
            DB::statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
        }
        foreach (['contacts', 'companies'] as $table) {
            DB::table($table)->where('workspace_id', $ws)->delete();
        }
        DB::table('workspaces')->where('id', $ws)->delete();
    });
    WorkspaceContext::clear();
});

/** @return array{0: resource, 1: array<int, resource>} */
function rfcRelier(string $ws, string $utilisateur, int $reponse, bool $lever): array
{
    $c = config('database.connections.pgsql');
    $p = proc_open([PHP_BINARY, base_path('tests/Support/reponse-fiche-concurrente.php'), $ws, $utilisateur, (string) $reponse, $lever ? '1' : '0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path(), array_merge(getenv(), [
        'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'ENVOI_REEL_ACTIF' => 'false', 'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'],
        'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password'], 'LOG_CHANNEL' => 'null',
    ]));
    expect($p)->not->toBeFalse();

    return [$p, $tubes];
}

function rfcFinir(array $ouvrier): string
{
    [$p, $tubes] = $ouvrier;
    if (! is_resource($p)) {
        return '';
    }
    $sortie = trim(stream_get_contents($tubes[1]) . "\n" . stream_get_contents($tubes[2]));
    proc_close($p);

    return $sortie;
}

/** La troisième connexion prend le verrou de la réponse : tout geste s'arrête dessus. */
function rfcRetenir(PDO $tiers, string $ws, int $reponse): void
{
    $tiers->beginTransaction();
    $tiers->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute(['envoi_reponse|' . $ws . '|' . $reponse]);
}

function rfcAttendreBloques(int $n): void
{
    for ($i = 0; $i < 600; $i++) {
        $bloques = (int) DB::selectOne('SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0')->n;
        if ($bloques >= $n) {
            return;
        }
        usleep(25000);
    }
    expect($bloques)->toBe($n, 'les gestes ne se sont pas arrêtés sur le verrou');
}

/** @return list<array{int, bool}> les gestes « fiche » : contact, doute levé */
function rfcGestes(int $reponse): array
{
    return array_values(DB::table('envoi_reponses_classements')->where('reponse_id', $reponse)->where('geste', 'fiche')->orderBy('id')->get()
        ->map(static fn (object $g): array => [(int) $g->contact_id, $g->auteur_id !== null && (int) $g->confiance === ServiceReponses::DOUTE_LEVE])->all());
}

test('un collègue relie ailleurs pendant qu’on lève le doute : son choix est gardé, et le doute n’est pas levé sur une fiche jamais vue', function (bool $dejaReliee) {
    [$vue, $choisie] = [F::contact($this->ws, $this->entreprise, 'Alex', 'ZZVUE'), F::contact($this->ws, $this->entreprise, 'Alex', 'ZZCHOISIE')];
    $ligne = fn (int $contact): array => ['workspace_id' => $this->ws, 'reponse_id' => $this->reponse, 'geste' => 'fiche', 'classement' => 'question', 'auteur' => 'humain', 'auteur_id' => (string) Str::uuid(), 'contact_id' => $contact, 'confiance' => 100];
    $dejaReliee && DB::table('envoi_reponses_classements')->insert($ligne($vue));
    rfcRetenir($this->tiers, $this->ws, $this->reponse);
    $this->ouvriers[] = $geste = rfcRelier($this->ws, (string) Str::uuid(), $this->reponse, true);
    rfcAttendreBloques(1);
    $l = $ligne($choisie);
    $this->tiers->prepare('INSERT INTO envoi_reponses_classements (' . implode(', ', array_keys($l)) . ') VALUES (' . implode(', ', array_fill(0, count($l), '?')) . ')')->execute(array_values($l));
    $this->tiers->commit();

    expect(rfcFinir($geste))->toBe("ok {$choisie} non levé")
        ->and(rfcGestes($this->reponse))->toBe([...($dejaReliee ? [[$vue, false]] : []), [$choisie, false]])
        ->and(app(ServiceReponses::class)->refusDeRepondre($this->ws, $this->reponse))->toBe('origine_introuvable')
        ->and(DB::table('contacts')->where('workspace_id', $this->ws)->count())->toBe(2);
})->with(['déjà reliée à une autre fiche' => [true], 'pas encore reliée' => [false]]);

test('deux personnes lèvent le même doute en même temps : une seule fiche, un seul doute levé noté', function () {
    rfcRetenir($this->tiers, $this->ws, $this->reponse);
    $gestes = [rfcRelier($this->ws, (string) Str::uuid(), $this->reponse, true), rfcRelier($this->ws, (string) Str::uuid(), $this->reponse, true)];
    $this->ouvriers = $gestes;
    rfcAttendreBloques(2);
    $this->tiers->commit();
    $rendus = array_map(rfcFinir(...), $gestes);

    $contact = (int) DB::table('contacts')->where('workspace_id', $this->ws)->sole()->id;
    sort($rendus); // le verrou choisit qui passe d'abord ; seul le nom noté est annoncé
    expect($rendus)->toBe(["ok {$contact} levé", "ok {$contact} non levé"])
        ->and(rfcGestes($this->reponse))->toBe([[$contact, true]])
        ->and(app(ServiceReponses::class)->refusDeRepondre($this->ws, $this->reponse))->toBeNull();
});
