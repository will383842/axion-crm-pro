<?php

/**
 * Pause de liste noire : le contrôle la reporte tant qu'un humain ne l'a pas levée ; `envoi:domaine-lever-pause` la lève une fois le retrait
 * constaté. Contrôles écrits par la VRAIE surveillance (résolveur simulé), commande sous le rôle applicatif. Aucun réseau.
 */

use App\Envoi\Chauffe\DecisionFrein;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\LeveePauses;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\JourEnvoi;
use App\Envoi\ListesNoires\Alerteur;
use App\Envoi\ListesNoires\DepotControlesDb;
use App\Envoi\ListesNoires\ResolveurDns;
use App\Envoi\ListesNoires\Ressource;
use App\Envoi\ListesNoires\StatutListe;
use App\Envoi\ListesNoires\SurveillanceListes;
use App\Envoi\Serveur\JournalCommandes;
use App\Envoi\Serveur\Kumo\RegistreInjectionsDb;
use App\Envoi\Serveur\TirageEvenements;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const LLN_MOTIF = 'Retrait obtenu auprès de la liste, réf. exemple-01.';

const LLN_IP = '192.0.2.10';

beforeEach(function () {
    Http::preventStrayRequests();
    config(['envoi.listes_noires.ips' => []]);
    $this->ws = llnEspace();
    $this->d = 'd-' . Str::lower(Str::random(8)) . '.example.test';
    DB::table('envoi_domaines')->insert(['workspace_id' => $this->ws, 'nom' => $this->d, 'achete_le' => '2026-01-01']);
    DB::table('envoi_controles_dns')->insert(['workspace_id' => $this->ws, 'domaine' => $this->d, 'controle_le' => now()->format('c'), 'pret' => true, 'pause' => false]);
    $this->r = new Ressource($this->ws, Ressource::DOMAINE, $this->d);
});

function llnEspace(): string
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Lln', 'slug' => 'lln-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $ws;
}

/** UN passage de la vraie surveillance il y a $minutes. $reponse : codes rendus par la liste, null = erreur DNS. Deux zones : la seconde répond toujours « non listé ». */
function llnControle(Ressource $r, int $minutes, ?array $reponse = [], bool $sonde = true): StatutListe
{
    $resolveur = new class($reponse, $sonde) implements ResolveurDns
    {
        public function __construct(private readonly ?array $reponse, private readonly bool $sonde) {}

        public function adresses(): array
        {
            return ['127.0.0.1'];
        }

        public function interroger(string $nom): array
        {
            if ($nom === SurveillanceListes::NOM_SONDE) {
                return $this->sonde ? ['127.0.0.2'] : [];
            }

            return str_ends_with($nom, '.a.example.test') ? ($this->reponse ?? throw new RuntimeException('DNS')) : [];
        }
    };
    $alerteur = Mockery::mock(Alerteur::class)->shouldIgnoreMissing();
    $zones = ['a.example.test', 'b.example.test'];

    return (new SurveillanceListes($resolveur, new DepotControlesDb, $alerteur, $zones, $zones, fn () => now()->subMinutes($minutes)->toDateTimeImmutable()))->controlerUne($r);
}

/** Listé il y a trois heures, puis retrait vu par deux contrôles complets à une heure d'écart, le dernier il y a dix minutes. */
function llnRetrait(Ressource $r): void
{
    llnControle($r, 180, [$r->type === Ressource::IP ? '127.0.0.4' : '127.0.1.2']);
    llnControle($r, 75);
    llnControle($r, 10);
}

/** @return array{0: int, 1: string} */
function llnLever(string $ws, string $domaine, array $options = []): array
{
    WorkspaceContext::clear();
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    try {
        $code = Artisan::call('envoi:domaine-lever-pause', $options + ['workspace' => $ws, 'domaine' => $domaine, '--auteur' => 'testeur', '--motif' => LLN_MOTIF]);
    } finally {
        DB::statement('RESET ROLE');
    }

    return [$code, Artisan::output()];
}

function llnEnPause(Ressource $r): bool
{
    return (new DepotControlesDb)->enPause($r);
}

function llnJournal(string $ws): array
{
    return DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'pause_liste_noire_levee')->orderBy('id')->get()
        ->map(fn ($l) => ['auteur' => $l->auteur] + json_decode($l->details, true))->all();
}

function llnLignes(Ressource $r): int
{
    return DB::table('envoi_controles_listes')->where('workspace_id', $r->workspaceId)->where('ressource', $r->valeur)->count();
}

test('retrait constaté ⇒ rien ne se lève seul, puis la commande lève : auteur et motif au journal, feu vert des listes de nouveau vert', function () {
    llnRetrait($this->r);
    $vert = fn (): bool => collect(app(ListeFeuVert::class)->points($this->ws))->firstWhere('code', 'auto.listes_noires')->fait;
    expect(llnEnPause($this->r))->toBeTrue()->and($vert())->toBeFalse();

    [$code, $sortie] = llnLever($this->ws, Str::upper($this->d));

    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('domaine:' . $this->d)->not->toContain('RESTE BLOQUÉ')
        ->and(llnEnPause($this->r))->toBeFalse()->and($vert())->toBeTrue()
        ->and(llnJournal($this->ws))->toBe([['auteur' => 'testeur', 'ressource' => 'domaine:' . $this->d, 'motif' => LLN_MOTIF]]);
    // Relancée : plus rien à lever.
    expect(llnLever($this->ws, $this->d)[0])->toBe(1)->and(llnJournal($this->ws))->toHaveCount(1);
});

test('la levée n’est pas un contrôle : la date du dernier vrai contrôle est gardée, l’historique aussi', function () {
    llnRetrait($this->r);
    $derniere = fn () => DB::table('envoi_controles_listes')->where('workspace_id', $this->ws)->orderByDesc('id')->first();
    [$avant, $n] = [$derniere(), llnLignes($this->r)];
    llnLever($this->ws, $this->d);
    $apres = $derniere();
    expect($apres->controle_le)->toBe($avant->controle_le)->and($apres->statut)->toBe('non_liste')->and($apres->reponse)->toBe('pause_levee')
        ->and($apres->pause_le)->toBeNull()->and(llnLignes($this->r))->toBe($n + 1);
});

test('après la levée, le contrôle continue : « non listé » ne remet pas la pause, un nouveau listage la remet aussitôt', function () {
    llnRetrait($this->r);
    llnLever($this->ws, $this->d);
    $n = llnLignes($this->r);
    llnControle($this->r, 5);
    expect(llnLignes($this->r))->toBe($n)->and(llnEnPause($this->r))->toBeFalse(); // état inchangé : pas réécrit avant une heure
    llnControle($this->r, -51); // une heure après le dernier contrôle : réécrit, toujours sans pause
    expect(llnLignes($this->r))->toBe($n + 1)->and(llnEnPause($this->r))->toBeFalse();
    llnControle($this->r, -52, ['127.0.1.2']);
    expect(llnEnPause($this->r))->toBeTrue()->and(llnLever($this->ws, $this->d)[0])->toBe(1)->and(llnEnPause($this->r))->toBeTrue();
});

test('retrait PAS constaté ⇒ refus, pause intacte, rien au journal', function (Closure $controles) {
    llnControle($this->r, 300, ['127.0.1.2']);
    $controles($this->r);
    $n = llnLignes($this->r);
    [$code, $sortie] = llnLever($this->ws, $this->d);
    expect($code)->toBe(1)->and($sortie)->toContain('domaine:' . $this->d)->and(llnEnPause($this->r))->toBeTrue()
        ->and(llnJournal($this->ws))->toBe([])->and(llnLignes($this->r))->toBe($n);
})->with([
    'toujours listé' => [fn ($r) => llnControle($r, 5, ['127.0.1.2'])],
    'un seul contrôle complet' => [fn ($r) => llnControle($r, 5)],
    'deux contrôles trop rapprochés' => [function ($r): void {
        llnControle($r, 40);
        DB::table('envoi_controles_listes')->insert(['workspace_id' => $r->workspaceId, 'type' => $r->type, 'ressource' => $r->valeur, 'statut' => 'non_liste', 'zone' => '*', 'pause' => true, 'controle_le' => now()->subMinutes(5)->format('c')]);
    }],
    'dernier contrôle partiel (une zone en erreur)' => [fn ($r) => [llnControle($r, 90), llnControle($r, 25), llnControle($r, 5, null)]],
    'réponse illisible au milieu' => [fn ($r) => [llnControle($r, 90), llnControle($r, 40, ['127.255.255.254']), llnControle($r, 5)]],
    'contrôle en échec au milieu (sonde muette)' => [fn ($r) => [llnControle($r, 90), llnControle($r, 40, [], false), llnControle($r, 5)]],
    'relisté au milieu' => [fn ($r) => [llnControle($r, 90), llnControle($r, 40, ['127.0.1.2']), llnControle($r, 5)]],
    'contrôles trop vieux' => [fn ($r) => [llnControle($r, 200), llnControle($r, 80)]],
    'contrôle daté du futur' => [fn ($r) => [llnControle($r, 90), llnControle($r, -30)]],
    'première date trop ancienne (horloge en retard, puis corrigée)' => [fn ($r) => [llnControle($r, 200), llnControle($r, 5)]],
    'dates qui reculent' => [function ($r): void {
        foreach ([5, 70, 4] as $m) {
            DB::table('envoi_controles_listes')->insert(['workspace_id' => $r->workspaceId, 'type' => $r->type, 'ressource' => $r->valeur, 'statut' => 'non_liste', 'zone' => '*', 'pause' => true, 'controle_le' => now()->subMinutes($m)->format('c')]);
        }
    }],
    'daté d’avant le dernier listage' => [function ($r): void {
        llnControle($r, 40, ['127.0.1.2']);
        foreach ([70, 5] as $m) {
            DB::table('envoi_controles_listes')->insert(['workspace_id' => $r->workspaceId, 'type' => $r->type, 'ressource' => $r->valeur, 'statut' => 'non_liste', 'zone' => '*', 'pause' => true, 'controle_le' => now()->subMinutes($m)->format('c')]);
        }
    }],
    'contrôle « non fiable » toutes zones au milieu' => [function ($r): void {
        foreach ([['non_liste', 90], ['non_fiable', 40], ['non_liste', 5]] as [$statut, $m]) {
            DB::table('envoi_controles_listes')->insert(['workspace_id' => $r->workspaceId, 'type' => $r->type, 'ressource' => $r->valeur, 'statut' => $statut, 'zone' => '*', 'pause' => true, 'controle_le' => now()->subMinutes($m)->format('c')]);
        }
    }],
    'seul un AUTRE domaine a une heure de contrôles' => [function ($r): void {
        $autre = new Ressource($r->workspaceId, Ressource::DOMAINE, 'autre-' . $r->valeur);
        llnControle($autre, 75);
        llnControle($autre, 10);
        llnControle($r, 5);
    }],
    'ligne « non listé » d’une seule zone' => [function ($r): void {
        foreach ([70, 5] as $m) {
            DB::table('envoi_controles_listes')->insert(['workspace_id' => $r->workspaceId, 'type' => $r->type, 'ressource' => $r->valeur, 'statut' => 'non_liste', 'zone' => 'a.example.test', 'pause' => true, 'controle_le' => now()->subMinutes($m)->format('c')]);
        }
    }],
]);

test('IP déclarée de l’espace : levée par la même commande, avec le domaine ; une autre cause la refuse', function () {
    config(['envoi.listes_noires.ips' => [LLN_IP . '@' . Str::upper($this->ws)]]);
    $ip = new Ressource($this->ws, Ressource::IP, LLN_IP);
    llnRetrait($this->r);
    llnRetrait($ip);
    DB::table('envoi_controles_dns')->insert(['workspace_id' => $this->ws, 'domaine' => $this->d, 'controle_le' => now()->format('c'), 'pret' => false, 'pause' => false]);
    [$code, $sortie] = llnLever($this->ws, $this->d);
    expect($code)->toBe(1)->and($sortie)->toContain('DNS')->and(llnEnPause($ip))->toBeTrue()->and(llnEnPause($this->r))->toBeTrue();
    DB::table('envoi_controles_dns')->insert(['workspace_id' => $this->ws, 'domaine' => $this->d, 'controle_le' => now()->format('c'), 'pret' => true, 'pause' => false]);
    [$code, $sortie] = llnLever($this->ws, $this->d);
    expect($code)->toBe(0, $sortie)->and(llnEnPause($ip))->toBeFalse()->and(llnEnPause($this->r))->toBeFalse()
        ->and(array_column(llnJournal($this->ws), 'ressource'))->toBe(['domaine:' . $this->d, 'ip:' . LLN_IP]);
});

test('pause de domaine ET de liste noire : la première se lève, la seconde seulement si son retrait est constaté, sinon la raison est dite', function (bool $constate) {
    llnControle($this->r, 180, ['127.0.1.2']);
    $constate ? llnControle($this->r, 75) : null;
    llnControle($this->r, 10);
    app(DepotChauffe::class)->pauseDomaine($this->ws, $this->d, DecisionFrein::DOMAINE_REBONDS, 'freins', JourEnvoi::de());
    [$code, $sortie] = llnLever($this->ws, $this->d);
    expect($code)->toBe(0, $sortie)->and(app(DepotChauffe::class)->domaineEnPause($this->ws, $this->d))->toBeNull()->and(llnEnPause($this->r))->toBe(! $constate);
    $constate ? expect($sortie)->not->toContain('RESTE BLOQUÉ') : expect($sortie)->toContain('RESTE BLOQUÉ')->toContain('une heure');
})->with([true, false]);

test('cloisonnement et saisie : ni un autre espace, ni un motif absent ne lèvent la pause', function () {
    llnRetrait($this->r);
    expect(llnLever(llnEspace(), $this->d)[0])->toBe(1)->and(llnLever($this->ws, $this->d, ['--motif' => null])[0])->toBe(1)->and(llnLever($this->ws, $this->d, ['--auteur' => ' '])[0])->toBe(1)
        ->and(llnEnPause($this->r))->toBeTrue()->and(llnJournal($this->ws))->toBe([]);
    // Seconde barrière : le filtre d'espace tient aussi sans RLS (propriétaire).
    expect(app(LeveePauses::class)->domaine(llnEspace(), $this->d, 'testeur', LLN_MOTIF))->toBeNull()->and(llnEnPause($this->r))->toBeTrue();
});

test('la levée et sa trace sont UNE transaction : journal en échec ⇒ pause intacte', function () {
    llnRetrait($this->r);
    DB::unprepared("CREATE FUNCTION pg_temp.lln_refus() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''journal indisponible''; END'; CREATE TRIGGER lln_refus BEFORE INSERT ON envoi_journal_commandes FOR EACH ROW EXECUTE FUNCTION pg_temp.lln_refus();");
    expect(fn () => app(LeveePauses::class)->domaine($this->ws, $this->d, 'testeur', LLN_MOTIF))->toThrow(QueryException::class, 'journal indisponible')->and(llnEnPause($this->r))->toBeTrue();
});

test('course (deux connexions) : levée et contrôle d’une même ressource se suivent, dans les deux sens', function () {
    // Écrits sans la surveillance, qui garderait ici le verrou jusqu'à la fin du test.
    foreach ([['liste', 'a.example.test', 180], ['non_liste', '*', 75], ['non_liste', '*', 10]] as [$statut, $zone, $m]) {
        DB::table('envoi_controles_listes')->insert(['workspace_id' => $this->ws, 'type' => 'domaine', 'ressource' => $this->d, 'statut' => $statut, 'zone' => $zone, 'pause' => true, 'controle_le' => now()->subMinutes($m)->format('c')]);
    }
    $n = llnLignes($this->r);
    $autre = DB::connection('pgsql_owner');
    $autre->beginTransaction();
    $autre->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['envoi_controles_listes|' . $this->ws . '|domaine:' . $this->d]);
    try {
        DB::statement("SET LOCAL lock_timeout = '300ms'");
        expect(fn () => DB::transaction(fn () => app(LeveePauses::class)->domaine($this->ws, $this->d, 'testeur', LLN_MOTIF)))->toThrow(QueryException::class, 'lock timeout')
            // Un « listé » arrivé pendant une levée ne peut pas être recouvert par elle : il attend, puis s'écrit après.
            ->and(fn () => (new DepotControlesDb)->enregistrer($this->r, StatutListe::Liste, 'a.example.test', '127.0.1.2', true, new DateTimeImmutable))->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $autre->rollBack();
        $autre->disconnect();
    }
    expect(llnLignes($this->r))->toBe($n)->and(llnEnPause($this->r))->toBeTrue()->and(WorkspaceContext::current())->toBeNull();
});

test('surveillance interrompue pendant le retrait : la suite repart après le trou, la pause redevient levable', function () {
    llnControle($this->r, 400, ['127.0.1.2']);
    foreach ([300, 75, 10] as $m) { // trou de 225 minutes, puis une heure de contrôles suivis
        llnControle($this->r, $m);
    }
    expect(llnLever($this->ws, $this->d)[0])->toBe(0)->and(llnEnPause($this->r))->toBeFalse();
});

test('événements du serveur pas lus ⇒ refus, même retrait constaté ; lus ⇒ levée, sans toucher à la pause du registre ni à ses traces', function () {
    llnRetrait($this->r);
    DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv1', 'url_base' => 'https://srv1.example.test']);
    (new RegistreInjectionsDb)->fixerPause($this->ws, true);
    $traces = fn (): array => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', JournalCommandes::PAUSE_REGISTRE)->pluck('id')->all();
    $avant = $traces();
    [$code, $sortie] = llnLever($this->ws, $this->d);
    expect($code)->toBe(1)->and($sortie)->toContain('mesure :')->and(llnEnPause($this->r))->toBeTrue()->and($avant)->toHaveCount(1);
    DB::table('envoi_journal_commandes')->insert(['workspace_id' => $this->ws, 'commande' => TirageEvenements::A_JOUR, 'auteur' => 'tirage', 'details' => '{"source": "srv1"}']);
    [$code, $sortie] = llnLever($this->ws, $this->d);
    expect($code)->toBe(0, $sortie)->and(llnEnPause($this->r))->toBeFalse()->and((new RegistreInjectionsDb)->enPause($this->ws))->toBeTrue()->and($traces())->toBe($avant);
});
