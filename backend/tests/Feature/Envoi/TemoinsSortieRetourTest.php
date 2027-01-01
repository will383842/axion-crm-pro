<?php

/**
 * Sortir du mode témoins (`envoi:temoins-off`) et y revenir (`envoi:temoins-on`). Commandes jouées sous le rôle applicatif (RLS réelle),
 * courses éprouvées avec une seconde connexion. Serveur d'envoi : double local. Aucun réseau, données fictives.
 */

use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\JourEnvoi;
use App\Envoi\PasserelleLocale;
use App\Envoi\Serveur\AiguilleurServeurEnvoi;
use App\Envoi\Serveur\JournalCommandes;
use App\Envoi\Serveur\Kumo\RegistreInjectionsDb;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Envoi\Temoins\ReleveTemoins;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\ServeurEspion;
use Tests\Support\ServeurEspionDedoublonneur;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const TSR_MOTIF = 'Doute sur un message, réf. exemple-01.';

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
    $this->ws = tsrEspace();
    $this->depot = new DepotSocleDb;
});

afterEach(function () {
    Sleep::fake(false);
    WorkspaceContext::clear();
});

function tsrEspace(): string
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Tsr', 'slug' => 'tsr-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $ws;
}

/** @return array{0: int, 1: string} */
function tsrLancer(string $commande, string $ws, array $options = []): array
{
    WorkspaceContext::clear();
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    try {
        $code = Artisan::call($commande, ['workspace' => $ws] + $options + ['--auteur' => 'testeur'] + ($commande === 'envoi:temoins-on' ? ['--motif' => TSR_MOTIF] : []));
    } finally {
        DB::statement('RESET ROLE');
    }

    return [$code, Artisan::output()];
}

/** @return list<array{auteur: string, details: array<string, mixed>}> */
function tsrJournal(string $ws, string $commande): array
{
    return DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', $commande)->orderBy('id')->get()
        ->map(fn ($l) => ['auteur' => $l->auteur, 'details' => json_decode($l->details, true)])->all();
}

function tsrReserver(string $ws, string $cle, ?DateTimeImmutable $jour = null): void
{
    (new DepotSocleDb)->reserverInjection($ws, $jour ?? JourEnvoi::de(), $cle, new DateTimeImmutable);
}

function tsrInjecter(PasserelleLocale $p, string $ws, string $cle, string $a = 'dest@client.example.test'): string
{
    return WorkspaceContext::run($ws, function () use ($p, $ws, $cle, $a): string {
        try {
            return $p->injecter(new MessageAEnvoyer($ws, $a, 'from@example.test', 'S', 'C', $cle))->accepte ? 'accepte' : 'reporte';
        } catch (EnvoiRefuse $e) {
            return $e->estAttente() ? 'attente' : 'refus';
        }
    });
}

function tsrPasserelle(string $ws, object $serveur): PasserelleLocale
{
    return new PasserelleLocale($serveur, new DepotSocleDb, true, 300, null, $ws, 300, fn () => WorkspaceContext::current());
}

// ── Sortie ───────────────────────────────────────────────────────────────────

test('temoins-off : feu vert accordé et témoins verts ⇒ sortie, journalisée avec la décision', function () {
    $id = AccordFeuVert::poser($this->ws);
    AccordFeuVert::temoinsVerts($this->ws);
    [$code, $sortie] = tsrLancer('envoi:temoins-off', $this->ws);
    expect($code)->toBe(0, $sortie)->and($this->depot->modeTemoins($this->ws))->toBeFalse()
        ->and(tsrJournal($this->ws, 'temoins_off'))->toBe([['auteur' => 'testeur', 'details' => ['decision' => $id]]]);
});

test('temoins-off : un point des témoins redevenu rouge depuis l’accord ⇒ refus qui le nomme, rien n’est écrit', function (string $code, Closure $casser) {
    AccordFeuVert::poser($this->ws);
    AccordFeuVert::temoinsVerts($this->ws);
    $casser($this->ws);
    [$sortieCode, $sortie] = tsrLancer('envoi:temoins-off', $this->ws);
    expect($sortieCode)->toBe(1)->and($sortie)->toContain($code)->and(substr_count($sortie, '- '))->toBe(1) // ce point, et lui seul
        ->and($this->depot->modeTemoins($this->ws))->toBeTrue()->and(tsrJournal($this->ws, 'temoins_off'))->toBe([]);
})->with([
    'témoin absent' => ['auto.temoins_3_jours', fn ($ws) => AccordFeuVert::journee($ws, 'gmail', 0, ['reception' => 'absent'])],
    'authentification non alignée' => ['auto.temoins_3_jours', fn ($ws) => AccordFeuVert::journee($ws, 'orange', 0, ['auth_alignee' => false])],
    'indésirables relevés' => ['auto.temoins_3_jours', fn ($ws) => AccordFeuVert::journee($ws, 'yahoo', 0, ['reception' => 'indesirables', 'auteur' => ReleveTemoins::AUTEUR])],
    'relève des témoins débranchée' => ['auto.frein_temoins_branche', fn () => config(['envoi.temoins_releve_actif' => false])],
    'preuve d’arrivée annulée' => ['manuel.arrivee_boite', fn ($ws) => WorkspaceContext::run($ws, fn () => DB::table('envoi_feu_vert_preuves')->insert(['workspace_id' => $ws, 'code' => 'manuel.arrivee_boite', 'preuve' => 'annulée', 'auteur' => 'test', 'fait' => false]))],
]);

test('temoins-off : les témoins verts d’un AUTRE espace ne servent à rien', function () {
    AccordFeuVert::temoinsVerts(tsrEspace());
    AccordFeuVert::poser($this->ws);
    [$code, $sortie] = tsrLancer('envoi:temoins-off', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('auto.temoins_fournisseurs')->toContain('auto.temoins_3_jours')->and($this->depot->modeTemoins($this->ws))->toBeTrue();
});

test('course (deux connexions) : temoins-off attend la décision de feu vert en cours, AVANT de lire quoi que ce soit', function () {
    // Ni accord ni témoin vert : sans verrou préalable, la commande répondrait « refusé » sans attendre.
    tsrVerrou('envoi_feu_vert_decision|' . $this->ws, function (): void {
        DB::statement("SET LOCAL lock_timeout = '300ms'");
        expect(fn () => DB::transaction(fn () => Artisan::call('envoi:temoins-off', ['workspace' => $this->ws, '--auteur' => 'testeur'])))->toThrow(QueryException::class, 'lock timeout');
    });
    expect($this->depot->modeTemoins($this->ws))->toBeTrue()->and(tsrJournal($this->ws, 'temoins_off'))->toBe([]);
});

/** Une autre session tient ce verrou consultatif pendant $f. */
function tsrVerrou(string $cle, Closure $f): void
{
    $autre = DB::connection('pgsql_owner');
    $autre->beginTransaction();
    try {
        $autre->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$cle]);
        $f();
    } finally {
        $autre->rollBack();
        $autre->disconnect();
    }
}

// ── Retour ───────────────────────────────────────────────────────────────────

test('temoins-on : retour aux témoins, auteur, motif et décision au journal ; un vrai destinataire attend, un témoin passe', function () {
    config(['envoi.cle_empreinte' => 'cle-de-test-seulement']);
    $id = AccordFeuVert::sortirDesTemoins($this->ws);
    $serveur = new ServeurEspion(fn (MessageAEnvoyer $m) => ResultatInjection::accepte('id-' . $m->cleIdempotence));
    $p = tsrPasserelle($this->ws, $serveur);
    expect(tsrInjecter($p, $this->ws, 'k1'))->toBe('accepte'); // témoin de l'essai : la porte était ouverte

    [$code, $sortie] = tsrLancer('envoi:temoins-on', $this->ws);

    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('envoi:tout-arreter')->and($this->depot->modeTemoins($this->ws))->toBeTrue()
        ->and(tsrJournal($this->ws, 'temoins_on'))->toBe([['auteur' => 'testeur', 'details' => ['motif' => TSR_MOTIF, 'decision' => $id, 'deja_actif' => false]]])
        ->and(tsrInjecter($p, $this->ws, 'k2'))->toBe('attente')->and($serveur->appels)->toBe(1);
    $this->depot->ajouterTemoin($this->ws, 'temoin@example.test', 'gmail', '', 'test');
    expect(tsrInjecter($p, $this->ws, 'k3', 'temoin@example.test'))->toBe('accepte');
});

test('temoins-on : toujours permis (sans drapeau, déjà actif, feu vert absent ou retiré, « Tout arrêter » armé, UUID en majuscules)', function (string $cas) {
    match ($cas) {
        'sans drapeau' => null,
        'déjà actif' => tsrLancer('envoi:temoins-on', $this->ws),
        'retiré' => [AccordFeuVert::sortirDesTemoins($this->ws), AccordFeuVert::poser($this->ws, 'retire')],
        'tout arrêter' => [AccordFeuVert::sortirDesTemoins($this->ws), $this->depot->armerToutArreter($this->ws, 'test')],
        'majuscules' => AccordFeuVert::sortirDesTemoins($this->ws),
    };
    $avant = $this->depot->toutArreter($this->ws);
    $n = count(tsrJournal($this->ws, 'temoins_on'));
    [$code, $sortie] = tsrLancer('envoi:temoins-on', $cas === 'majuscules' ? Str::upper($this->ws) : $this->ws);
    expect($code)->toBe(0, $sortie)->and((bool) DB::table('envoi_drapeaux')->where('workspace_id', $this->ws)->value('mode_temoins'))->toBeTrue()
        ->and($this->depot->toutArreter($this->ws))->toBe($avant)->and(tsrJournal($this->ws, 'temoins_on'))->toHaveCount($n + 1);
    expect(tsrJournal($this->ws, 'temoins_on')[$n]['details']['deja_actif'])->toBe(in_array($cas, ['sans drapeau', 'déjà actif'], true));
})->with(['sans drapeau', 'déjà actif', 'retiré', 'tout arrêter', 'majuscules']);

test('temoins-on : auteur et motif obligatoires, espace connu ; sinon rien n’est écrit', function (array $options, bool $inconnu = false) {
    AccordFeuVert::sortirDesTemoins($this->ws);
    [$code, $sortie] = tsrLancer('envoi:temoins-on', $inconnu ? $options['ws'] : $this->ws, $inconnu ? [] : $options);
    expect($code)->toBe(1)->and(str_contains($sortie, 'Workspace inconnu'))->toBe($inconnu)->and($sortie)->toContain('Rien n’est changé')->and($this->depot->modeTemoins($this->ws))->toBeFalse()->and(DB::table('envoi_journal_commandes')->where('commande', 'temoins_on')->count())->toBe(0);
})->with([
    'sans auteur' => [['--auteur' => ' ']], 'sans motif' => [['--motif' => null]], 'motif court' => [['--motif' => 'ok']],
    'adresse dans le motif' => [['--motif' => 'vu avec personne@client.example.test']],
    'espace invalide' => [['ws' => 'x'], true], 'espace inconnu' => [['ws' => '00000000-0000-4000-8000-000000000001'], true],
]);

test('temoins-on : cloisonnement, l’autre espace reste sorti', function () {
    $autre = tsrEspace();
    AccordFeuVert::sortirDesTemoins($this->ws);
    AccordFeuVert::sortirDesTemoins($autre);
    tsrReserver($autre, 'en-vol-ailleurs'); // ni attendu, ni compté ici
    expect(tsrLancer('envoi:temoins-on', $this->ws)[0])->toBe(0)->and($this->depot->modeTemoins($this->ws))->toBeTrue()
        ->and($this->depot->modeTemoins($autre))->toBeFalse()->and(tsrJournal($autre, 'temoins_on'))->toBe([]);
    Sleep::assertNeverSlept();
    // Seconde barrière : le filtre d'espace tient aussi sans RLS (propriétaire).
    expect($this->depot->injectionsSansIssue($this->ws))->toBe(0)->and($this->depot->injectionsSansIssue($autre))->toBe(1);
});

test('après un retour, une nouvelle sortie exige un NOUVEAU feu vert, puis des témoins verts ; le dernier retour fait foi', function () {
    AccordFeuVert::temoinsVerts($this->ws);
    foreach ([1, 2] as $tour) { // deux tours : le second retour doit compter, pas seulement le premier
        AccordFeuVert::poser($this->ws);
        expect(tsrLancer('envoi:temoins-off', $this->ws)[0])->toBe(0, "tour {$tour}")->and($this->depot->modeTemoins($this->ws))->toBeFalse();
        tsrLancer('envoi:temoins-on', $this->ws);
        [$code, $sortie] = tsrLancer('envoi:temoins-off', $this->ws);
        expect($code)->toBe(1)->and($sortie)->toContain('feu vert')->toContain('retour')->and($this->depot->modeTemoins($this->ws))->toBeTrue();
    }
    AccordFeuVert::poser($this->ws);
    AccordFeuVert::journee($this->ws, 'gmail', 0, ['reception' => 'absent']);
    expect(tsrLancer('envoi:temoins-off', $this->ws)[1])->toContain('auto.temoins_3_jours')->and($this->depot->modeTemoins($this->ws))->toBeTrue();
});

test('course : retour posé entre le contrôle de la passerelle et l’appel au serveur ⇒ rien ne part, la place est rendue', function (string $classe) {
    config(['envoi.cle_empreinte' => 'cle-de-test-seulement']);
    AccordFeuVert::sortirDesTemoins($this->ws);
    $serveur = new $classe(fn () => ResultatInjection::accepte('id'));
    $fait = false;
    DB::listen(function ($q) use (&$fait): void { // la réservation vient d'être écrite : le contrôle « témoins » de la passerelle est déjà passé
        if (! $fait && str_contains($q->sql, 'envoi_journal_commandes') && str_starts_with(ltrim(strtolower($q->sql)), 'insert') && in_array('k1', $q->bindings, true)) {
            $fait = true;
            $this->depot->rallumerTemoins($this->ws, 'test', TSR_MOTIF, null);
        }
    });
    expect(tsrInjecter(tsrPasserelle($this->ws, $serveur), $this->ws, 'k1'))->toBe('attente')->and($fait)->toBeTrue()->and($serveur->appels)->toBe(0)
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'injection_issue')->sole()->statut)->toBe('liberee');
})->with([ServeurEspion::class, ServeurEspionDedoublonneur::class]);

test('temoins-on attend l’issue des envois déjà commencés avant de conclure', function (string $jour) {
    AccordFeuVert::sortirDesTemoins($this->ws);
    $le = JourEnvoi::de()->modify($jour);
    tsrReserver($this->ws, 'en-vol', $le);
    $tours = 0;
    Sleep::whenFakingSleep(function () use (&$tours, $le): void {
        if (++$tours === 3) {
            expect((new DepotSocleDb)->modeTemoins($this->ws))->toBeTrue(); // la porte est fermée AVANT l'attente
            (new DepotSocleDb)->concluireInjection($this->ws, $le, 'en-vol', 'acceptee', 'id');
        }
    });
    [$code, $sortie] = tsrLancer('envoi:temoins-on', $this->ws);
    expect($code)->toBe(0, $sortie)->and($tours)->toBe(3);
})->with(['now', '-1 day']);

test('temoins-on : envoi commencé et toujours sans issue ⇒ mode actif, mais code 1 et le nombre ; relancée, elle recompte', function () {
    AccordFeuVert::sortirDesTemoins($this->ws);
    tsrReserver($this->ws, 'en-vol');
    [$code, $sortie] = tsrLancer('envoi:temoins-on', $this->ws, ['--attente' => 5]);
    expect($code)->toBe(1)->and($sortie)->toContain('1 envoi')->toContain('Relancer')->and($this->depot->modeTemoins($this->ws))->toBeTrue();
    Sleep::assertSleptTimes(5);
    $this->depot->concluireInjection($this->ws, JourEnvoi::de(), 'en-vol', 'liberee');
    expect(tsrLancer('envoi:temoins-on', $this->ws, ['--attente' => 0])[0])->toBe(0);
});

test('course (deux connexions) : une injection en train de réserver est attendue ; si elle ne finit pas, l’issue est dite inconnue', function (string $jour) {
    AccordFeuVert::sortirDesTemoins($this->ws);
    tsrVerrou('envoi:injection:' . JourEnvoi::de()->modify($jour)->format('Y-m-d'), function (): void {
        [$code, $sortie] = tsrLancer('envoi:temoins-on', $this->ws, ['--attente' => 0]);
        expect($code)->toBe(1)->and($sortie)->toContain('ACTIF')->toContain('Relancer')->and($this->depot->modeTemoins($this->ws))->toBeTrue();
    });
})->with(['now', '-1 day']);

test('course (deux connexions) : temoins-on passe après une décision ou une sortie en cours, jamais au milieu', function () {
    AccordFeuVert::sortirDesTemoins($this->ws);
    tsrVerrou('envoi_feu_vert_decision|' . $this->ws, function (): void {
        [$code, $sortie] = tsrLancer('envoi:temoins-on', $this->ws, ['--attente' => 0]);
        expect($code)->toBe(1)->and($sortie)->toContain('NON FAIT')->toContain('envoi:tout-arreter')->not->toContain('SQLSTATE');
    });
    expect($this->depot->modeTemoins($this->ws))->toBeFalse()->and(tsrJournal($this->ws, 'temoins_on'))->toBe([]);
});

test('le retour et sa trace sont UNE transaction : journal en échec ⇒ rien n’est annoncé fait', function () {
    AccordFeuVert::sortirDesTemoins($this->ws);
    DB::unprepared("CREATE FUNCTION pg_temp.tsr_refus() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''refus''; END'; CREATE TRIGGER tsr_refus BEFORE UPDATE ON envoi_drapeaux FOR EACH ROW EXECUTE FUNCTION pg_temp.tsr_refus();");
    [$code, $sortie] = tsrLancer('envoi:temoins-on', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('NON FAIT')->and(tsrJournal($this->ws, 'temoins_on'))->toBe([])
        ->and(fn () => $this->depot->rallumerTemoins($this->ws, 'test', TSR_MOTIF, null))->toThrow(QueryException::class)
        ->and(tsrJournal($this->ws, 'temoins_on'))->toBe([]); // le dépôt seul tient aussi la règle
});

// ── Suites de la relecture ───────────────────────────────────────────────────

/** Prochaine lecture du mode témoins, une fois la réservation (ou le rejeu) écrite : $f s'exécute juste avant elle. */
function tsrAvantRelecture(string $marque, Closure $f): void
{
    $ecrite = false;
    $fait = false;
    DB::connection()->beforeExecuting(function (string $sql, array $b) use ($marque, $f, &$ecrite, &$fait): void {
        if ($ecrite && ! $fait && str_contains($sql, 'envoi_drapeaux')) {
            $fait = true;
            $f();
        }
        $ecrite = $ecrite || (str_contains($sql, 'envoi_journal_commandes') && str_starts_with(ltrim(strtolower($sql)), 'insert') && in_array($marque, $b, true));
    });
}

test('rejeu d’une clé incertaine : retour posé juste avant l’appel ⇒ le serveur n’est pas rappelé, la clé reste incertaine', function () {
    config(['envoi.cle_empreinte' => 'cle-de-test-seulement']);
    AccordFeuVert::sortirDesTemoins($this->ws);
    tsrReserver($this->ws, 'k1');
    $this->depot->concluireInjection($this->ws, JourEnvoi::de(), 'k1', 'a_verifier');
    $serveur = new ServeurEspionDedoublonneur(fn () => ResultatInjection::accepte('id'));
    tsrAvantRelecture('injection_rejeu', fn () => $this->depot->rallumerTemoins($this->ws, 'test', TSR_MOTIF, null));
    expect(tsrInjecter(tsrPasserelle($this->ws, $serveur), $this->ws, 'k1'))->toBe('attente')->and($serveur->appels)->toBe(0)
        ->and($this->depot->etatInjection($this->ws, 'k1'))->toBe('a_verifier')->and($this->depot->injectionsSansIssue($this->ws))->toBe(0);
});

test('temoins-on compte un rejeu en cours, quelle que soit l’issue de sa clé, puis plus une fois fini (succès ou échec)', function (string $issue, bool $echec) {
    AccordFeuVert::sortirDesTemoins($this->ws);
    tsrReserver($this->ws, 'k1');
    $this->depot->concluireInjection($this->ws, JourEnvoi::de(), 'k1', $issue); // « acceptee » sans identifiant : le serveur est rappelé aussi
    $vu = null;
    $serveur = new ServeurEspionDedoublonneur(function () use (&$vu, $echec): ResultatInjection {
        $vu = [$this->depot->injectionsSansIssue($this->ws), $this->depot->injectionsSansIssue(tsrEspace())];

        return $echec ? throw new RuntimeException('coupure') : ResultatInjection::accepte('id');
    });
    try {
        tsrInjecter(tsrPasserelle($this->ws, $serveur), $this->ws, 'k1');
    } catch (RuntimeException) {
    }
    expect($vu)->toBe([1, 0])->and($this->depot->injectionsSansIssue($this->ws))->toBe(0);
})->with(['a_verifier', 'acceptee'])->with([false, true]);

test('rejeu tué en route : attendu et dit pendant une heure, puis plus tenu pour vivant ; un serveur sans dédoublonnage n’en écrit aucun', function () {
    AccordFeuVert::sortirDesTemoins($this->ws);
    $rejeu = fn (string $age) => DB::insert("INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, cree_le) VALUES (?, 'injection_rejeu', 'passerelle', ?, now() - ?::interval)", [$this->ws, json_encode(['jeton' => Str::random()]), $age]);
    $rejeu('61 minutes');
    expect(tsrLancer('envoi:temoins-on', $this->ws, ['--attente' => 0])[0])->toBe(0);
    $rejeu('50 minutes');
    [$code, $sortie] = tsrLancer('envoi:temoins-on', $this->ws, ['--attente' => 0]);
    expect($code)->toBe(1)->and($sortie)->toContain('1 envoi');

    $autre = tsrEspace();
    AccordFeuVert::sortirDesTemoins($autre);
    tsrReserver($autre, 'k1');
    $this->depot->concluireInjection($autre, JourEnvoi::de(), 'k1', 'a_verifier');
    tsrInjecter(tsrPasserelle($autre, new ServeurEspion(fn () => ResultatInjection::accepte('id'))), $autre, 'k1');
    expect(tsrJournal($autre, 'injection_rejeu'))->toBe([]);
});

test('base en échec pendant la relecture : attente, place rendue, jamais « à vérifier », aucune alerte d’issue incertaine', function () {
    AccordFeuVert::sortirDesTemoins($this->ws);
    $serveur = new ServeurEspion(fn () => ResultatInjection::accepte('id'));
    $log = Log::spy();
    tsrAvantRelecture('k1', fn () => throw new RuntimeException('base en panne, dest@client.example.test'));
    expect(tsrInjecter(tsrPasserelle($this->ws, $serveur), $this->ws, 'k1'))->toBe('attente')->and($serveur->appels)->toBe(0)
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'injection_issue')->sole()->statut)->toBe('liberee');
    $log->shouldNotHaveReceived('critical');
    $log->shouldHaveReceived('error')->once()->withArgs(fn (string $m, array $c): bool => ! str_contains($m . json_encode($c), '@'));
    expect(tsrInjecter(tsrPasserelle($this->ws, $serveur), $this->ws, 'k1'))->toBe('accepte'); // rien de perdu
});

test('base en échec pendant les lectures de l’aiguilleur : attente, place rendue, aucun adaptateur construit', function (string $lecture) {
    AccordFeuVert::sortirDesTemoins($this->ws);
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => 'example.test', 'achete_le' => '2026-01-01']);
    WorkspaceContext::run($this->ws, fn () => DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$this->ws, 'example.test', 'kumo', 'test']));
    $liste = Mockery::mock(ListeFeuVert::class)->shouldReceive('motifsDeNePasContinuer', 'motifsDuDomaine')->andReturn([])->getMock();
    $aiguilleur = new AiguilleurServeurEnvoi(new FauxServeurEnvoi, ['kumo' => fn () => throw new LogicException('jamais construit')], fn (): bool => true, fn (): ListeFeuVert => $liste);
    DB::connection()->beforeExecuting(fn (string $sql) => str_contains($sql, $lecture) ? throw new RuntimeException('base en panne') : null);
    expect(tsrInjecter(tsrPasserelle($this->ws, $aiguilleur), $this->ws, 'k1'))->toBe('attente')
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'injection_issue')->sole()->statut)->toBe('liberee');
})->with(['SELECT adaptateur FROM envoi_domaines', 'SELECT pret, pause FROM envoi_controles_dns']);

test('course (deux connexions) : l’écriture d’une journée de témoin attend une sortie en cours', function (string $par) {
    tsrVerrou('envoi_feu_vert_decision|' . $this->ws, function () use ($par): void {
        DB::statement("SET LOCAL lock_timeout = '300ms'");
        $ecrire = $par === 'saisie'
            ? fn () => Artisan::call('envoi:temoins-journee', ['workspace' => Str::upper($this->ws), 'fournisseur' => 'gmail', '--reception' => 'absent', '--auteur' => 'testeur'])
            : fn () => (new ReflectionMethod(ReleveTemoins::class, 'ecrireJournee'))->invoke(app(ReleveTemoins::class), $this->ws, JourEnvoi::de()->format('Y-m-d'), 'gmail');
        expect(fn () => DB::transaction($ecrire))->toThrow(QueryException::class, 'lock timeout');
    });
    expect(DB::table('envoi_temoins_journees')->where('workspace_id', $this->ws)->count())->toBe(0);
})->with(['saisie', 'relève']);

test('temoins-on et temoins-off ne touchent ni à la pause du registre, ni à ses traces, ni au repère d’une reprise', function () {
    AccordFeuVert::sortirDesTemoins($this->ws);
    (new RegistreInjectionsDb)->fixerPause($this->ws, true);
    $journal = new JournalCommandes;
    $repere = $journal->repere($this->ws);
    expect(tsrLancer('envoi:temoins-on', $this->ws)[0])->toBe(0);
    AccordFeuVert::poser($this->ws);
    AccordFeuVert::temoinsVerts($this->ws);
    expect(tsrLancer('envoi:temoins-off', $this->ws)[0])->toBe(0)->and((new RegistreInjectionsDb)->enPause($this->ws))->toBeTrue()
        ->and(tsrJournal($this->ws, JournalCommandes::PAUSE_REGISTRE))->toHaveCount(1)->and($journal->arretDepuis($this->ws, $repere))->toBeFalse();
});

test('un rejeu fini et un autre en cours : seul celui qui court est compté', function () {
    $jour = JourEnvoi::de();
    $fini = $this->depot->debuterRejeu($this->ws, $jour, 'k1');
    $this->depot->debuterRejeu($this->ws, $jour, 'k2');
    expect($this->depot->injectionsSansIssue($this->ws))->toBe(2);
    $this->depot->finirRejeu($this->ws, $jour, $fini);
    expect($this->depot->injectionsSansIssue($this->ws))->toBe(1);
});

test('fin d’un rejeu impossible à écrire : l’envoi accepté le reste, le rejeu demeure compté', function () {
    AccordFeuVert::sortirDesTemoins($this->ws);
    tsrReserver($this->ws, 'k1');
    $this->depot->concluireInjection($this->ws, JourEnvoi::de(), 'k1', 'a_verifier');
    DB::connection()->beforeExecuting(fn (string $sql, array $b) => in_array('injection_rejeu_fini', $b, true) ? throw new RuntimeException('base en panne') : null);
    expect(tsrInjecter(tsrPasserelle($this->ws, new ServeurEspionDedoublonneur(fn () => ResultatInjection::accepte('id'))), $this->ws, 'k1'))->toBe('accepte')
        ->and($this->depot->etatInjection($this->ws, 'k1'))->toBe('acceptee')->and($this->depot->injectionsSansIssue($this->ws))->toBe(1);
});
