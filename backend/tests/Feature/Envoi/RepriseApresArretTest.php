<?php

/**
 * Reprise après « Tout arrêter » : l'état annoncé par `envoi:reprendre` est l'état VRAI du serveur et du registre de l'espace.
 * Vraie chaîne (commande, passerelle locale, aiguilleur, fabrique Kumo, client signé, registre en base) sous le rôle applicatif ;
 * seule la passerelle distante est simulée (`Http::fake`). Aucun réseau, aucun envoi. Données fictives.
 */

use App\Envoi\Chauffe\ToutArreter;
use App\Envoi\Depot\DepotSocle;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Sante\DepotSante;
use App\Envoi\Serveur\JournalCommandes;
use App\Envoi\Serveur\Kumo\RegistreInjections;
use App\Envoi\Serveur\RejoueurCommandes;
use App\Envoi\Serveur\SignatureEnvoi;
use App\Envoi\Smtp\ResolveurHote;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

/** Passerelle distante simulée : ce que le serveur fait VRAIMENT, et ce qu'il répond. */
final class PasserelleRepriseSimulee
{
    /** @var array<string, bool> espace => suspendu */
    public array $suspendu = [];

    /** @var list<string> « espace commande » reçus */
    public array $recus = [];

    /** ok | perdue | signature | sans_statut | sans_commande | autre_commande | echec */
    public string $reponse = 'ok';

    /** Le serveur ne confirme plus aucune pause (il ne l'applique pas non plus). */
    public bool $pauseEnEchec = false;

    public ?Closure $pendantReprise = null;

    public ?Closure $pendantPause = null;

    public ?Closure $pendantRetrait = null;

    public function __invoke(Request $r): mixed
    {
        $ws = $r->header('X-Envoi-Workspace')[0];
        $commande = basename($r->url());
        $this->recus[] = $ws . ' ' . $commande;
        $crochet = 'pendant' . ucfirst($commande);
        if ($this->{$crochet} !== null) {
            $f = $this->{$crochet};
            $this->{$crochet} = null;
            $f();
        }
        if ($this->reponse === 'echec' || ($commande === 'pause' && $this->pauseEnEchec)) {
            return $this->signer($r, ['statut' => 'echec'], 502);
        }
        $commande === 'retrait' || $this->suspendu[$ws] = $commande === 'pause';
        if ($this->reponse === 'perdue') {
            throw new ConnectionException('délai dépassé');
        }

        $donnees = match ($this->reponse) {
            'sans_statut' => [], 'sans_commande' => ['statut' => 'ok', 'commande_id' => null], 'autre_commande' => ['statut' => 'ok', 'commande_id' => (string) Str::uuid()],
            default => ['statut' => 'ok', 'resultat' => []],
        };

        return $this->signer($r, $donnees, 200, $this->reponse === 'signature' ? 'autre-secret' : 'secret-de-test');
    }

    private function signer(Request $r, array $donnees, int $statut, string $secret = 'secret-de-test'): mixed
    {
        $ws = $r->header('X-Envoi-Workspace')[0];
        $corps = json_encode($donnees + ['workspace_id' => $ws, 'commande_id' => json_decode($r->body(), true)['commande_id'] ?? null], JSON_THROW_ON_ERROR);
        $sig = SignatureEnvoi::signer($secret, SignatureEnvoi::chargeReponse($r->header('X-Envoi-Nonce')[0], $ws, $statut, $corps));

        return Http::response($corps, $statut, ['X-Envoi-Signature' => SignatureEnvoi::entete('1', $sig)]);
    }
}

beforeEach(function () {
    $this->pki = (string) tempnam(sys_get_temp_dir(), 'envoi-reprise');
    file_put_contents($this->pki, "-----BEGIN FAKE-----\n-----END FAKE-----\n");
    config([
        'crm.ingest.replay_store' => 'array', 'envoi.reel_actif' => true, 'envoi.k1_actif' => true,
        'envoi.cle_empreinte' => str_repeat('A', 40),
        'envoi.serveur.secrets' => ['srv1' => 'secret-de-test', 'srv2' => 'secret-de-test'],
        'envoi.serveur.urls' => ['srv1' => 'https://envoi.exemple.test', 'srv2' => 'https://envoi2.exemple.test'],
        'envoi.serveur.ca_path' => $this->pki, 'envoi.serveur.client_cert_path' => $this->pki, 'envoi.serveur.client_key_path' => $this->pki,
        'envoi.serveur.tolere_transaction_englobante' => true, // RefreshDatabase ouvre une transaction englobante
    ]);
    app()->instance(ResolveurHote::class, new class implements ResolveurHote
    {
        public function resoudre(string $hote): array
        {
            return ['93.184.216.34'];
        }
    });
    // La règle « continuer » est prouvée dans FeuVertContinuerTest ; ici ses motifs sont donnés par le test.
    $this->motifs = new ArrayObject;
    app()->bind(ListeFeuVert::class, fn () => new class(app(DepotPreuves::class), app(DepotSante::class), $this->motifs) extends ListeFeuVert
    {
        public function __construct(DepotPreuves $p, DepotSante $s, private readonly ArrayObject $motifs)
        {
            parent::__construct($p, $s);
        }

        public function motifsDeNePasContinuer(string $ws): array
        {
            return [...array_values($this->motifs->getArrayCopy()), ...(app(DepotSocle::class)->toutArreter($ws) ? ['arret_general'] : [])];
        }
    });
    Http::preventStrayRequests();
    $this->serveur = new PasserelleRepriseSimulee;
    Http::fake(['*' => fn (Request $r) => ($this->serveur)($r)]);
    $this->ws = rprEspace();
});

afterEach(function () {
    @unlink($this->pki);
});

function rprEspace(string $adaptateur = 'kumo', bool $dns = true, ?string $id = null): string
{
    $ws = $id ?? (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Rpr', 'slug' => 'rpr-' . substr($ws, -8), 'created_at' => now(), 'updated_at' => now()]);
    $domaine = 'd-' . substr($ws, -8) . '.example.test';
    WorkspaceContext::run($ws, function () use ($ws, $domaine, $adaptateur, $dns): void {
        DB::table('envoi_serveurs')->insert(['workspace_id' => $ws, 'source' => 'srv1', 'url_base' => 'https://zz.invalid']);
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $domaine, 'achete_le' => '2026-01-01']);
        if ($adaptateur !== 'faux') {
            DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, $domaine, $adaptateur, 'test']);
        }
        if ($dns) {
            rprDns($ws, $domaine, true);
        }
    });

    return $ws;
}

function rprDns(string $ws, string $domaine, bool $pret): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => $domaine, 'controle_le' => now()->format('c'), 'pret' => $pret, 'pause' => false]));
}

/** Lance la commande SOUS LE RÔLE APPLICATIF (RLS réelle), sans aucun contexte d'espace, comme en service. */
function rprLancer(string $commande, string $ws): array
{
    WorkspaceContext::clear();
    DB::statement('SET LOCAL ROLE "' . config('database.connections.pgsql_app.username') . '"');
    try {
        $code = Artisan::call($commande, ['workspace' => $ws, '--auteur' => 'testeur']);
    } finally {
        DB::statement('RESET ROLE');
    }

    return [$code, Artisan::output()];
}

function rprRegistreEnPause(string $ws): bool
{
    return app(RegistreInjections::class)->enPause($ws);
}

function rprArret(string $ws): bool
{
    return app(DepotSocle::class)->toutArreter($ws);
}

/** L'intention la plus ancienne vieillit : le journal est en ajout seul, on écrit donc une pause déjà ancienne. */
function rprPauseAncienneSansReponse(string $ws, string $age): void
{
    WorkspaceContext::run($ws, fn () => DB::statement(
        "INSERT INTO envoi_journal_commandes (workspace_id, commande_id, commande, source, auteur, cree_le) VALUES (?, ?, 'pause', 'srv1', 'serveur-k1', now() - ?::interval)",
        [$ws, (string) Str::uuid(), $age],
    ));
    app(RegistreInjections::class)->fixerPause($ws, true);
}

test('reprise complète : serveur ET registre repris, annoncés un par un, code 0', function () {
    expect(rprLancer('envoi:tout-arreter', $this->ws)[0])->toBe(0)
        ->and($this->serveur->suspendu[$this->ws])->toBeTrue()->and(rprRegistreEnPause($this->ws))->toBeTrue();

    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);

    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('REPRIS — serveur « srv1 »')->toContain('REPRIS — registre local')
        ->not->toContain('RESTE EN PAUSE')->not->toContain('INCONNU')
        ->and($this->serveur->suspendu[$this->ws])->toBeFalse()->and(rprRegistreEnPause($this->ws))->toBeFalse()->and(rprArret($this->ws))->toBeFalse();
    // Rejouable : plus rien en pause, donc rien à reprendre, et aucun nouvel appel.
    $recus = count($this->serveur->recus);
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('rien à reprendre')->and($this->serveur->recus)->toHaveCount($recus);
});

test('porte fermée après l’arrêt (procédure « Coupure ») : la pause restante est annoncée, code 1, aucun appel ; rouverte, la même commande reprend', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    config(['envoi.reel_actif' => false]);
    $recus = count($this->serveur->recus);

    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('RESTE EN PAUSE — serveur « srv1 »')->toContain('RESTE EN PAUSE — registre local')->toContain('aucune commande n’a été envoyée')->toContain('ENVOI_REEL_ACTIF')
        ->not->toContain('REPRIS —')
        ->and($this->serveur->recus)->toHaveCount($recus)->and(rprRegistreEnPause($this->ws))->toBeTrue()->and(rprArret($this->ws))->toBeFalse();

    config(['envoi.reel_actif' => true]);
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws); // le drapeau n'est plus armé : la commande reste rejouable
    expect($code)->toBe(0, $sortie)->and($this->serveur->suspendu[$this->ws])->toBeFalse()->and(rprRegistreEnPause($this->ws))->toBeFalse();
});

test('un verrou empêche la reprise : ce qui reste en pause, la raison et le geste sont dits, code 1 ; cause levée, la commande reprend', function (string $cas, string $attendu) {
    $ws = $this->ws;
    $domaine = (string) DB::table('envoi_domaines')->where('workspace_id', $ws)->value('nom');
    rprLancer('envoi:tout-arreter', $ws);
    $changer = fn (string $a) => WorkspaceContext::run($ws, fn () => DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, $domaine, $a, 'test']));
    $serveur = fn (string $s, bool $actif) => WorkspaceContext::run($ws, fn () => DB::table('envoi_serveurs')->updateOrInsert(['workspace_id' => $ws, 'source' => $s], ['url_base' => 'https://zz.invalid', 'actif' => $actif]));
    match ($cas) {
        'feu_vert' => $this->motifs[] = 'controles_dns_anciens',
        'dns' => rprDns($ws, $domaine, false),
        'sans_domaine' => $changer('faux'),
        'deux_serveurs' => $serveur('srv2', true),
        'aucun_serveur' => $serveur('srv1', false),
        'k1' => config(['envoi.k1_actif' => false]),
    };
    $recus = count($this->serveur->recus);

    [$code, $sortie] = rprLancer('envoi:reprendre', $ws);
    expect($code)->toBe(1)->and($sortie)->toContain('RESTE EN PAUSE')->toContain($attendu)->toContain('registre local')->not->toContain('REPRIS —')
        ->and($this->serveur->recus)->toHaveCount($recus)->and($this->serveur->suspendu[$ws])->toBeTrue()->and(rprRegistreEnPause($ws))->toBeTrue();

    match ($cas) {
        'feu_vert' => $this->motifs->exchangeArray([]),
        'dns' => rprDns($ws, $domaine, true),
        'sans_domaine' => $changer('kumo'),
        'deux_serveurs' => $serveur('srv2', false),
        'aucun_serveur' => $serveur('srv1', true),
        'k1' => config(['envoi.k1_actif' => true]),
    };
    expect(rprLancer('envoi:reprendre', $ws)[0])->toBe(0)->and(rprRegistreEnPause($ws))->toBeFalse()->and($this->serveur->suspendu[$ws])->toBeFalse();
})->with([
    'feu vert' => ['feu_vert', 'controles_dns_anciens'], 'DNS' => ['dns', 'envoi:controle-dns'], 'aucun domaine kumo' => ['sans_domaine', 'envoi:domaine-adaptateur'],
    'deux serveurs actifs' => ['deux_serveurs', 'source_ambigue'], 'aucun serveur actif' => ['aucun_serveur', 'source_ambigue'], 'K1 éteint' => ['k1', 'ENVOI_K1_ACTIF'],
]);

test('réponse perdue, illisible ou en échec : état INCONNU, jamais « repris », code 1 ; le rejoueur termine ensuite serveur ET registre', function (string $reponse) {
    rprLancer('envoi:tout-arreter', $this->ws);
    $this->serveur->reponse = $reponse;

    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('ÉTAT INCONNU — serveur « srv1 »')->toContain('RESTE EN PAUSE — registre local')->not->toContain('REPRIS —')
        ->and(rprRegistreEnPause($this->ws))->toBeTrue();

    $this->serveur->reponse = 'ok';
    expect(app(RejoueurCommandes::class)->rejouer())->toBe(['rejouees' => 1, 'echecs' => 0])
        ->and($this->serveur->suspendu[$this->ws])->toBeFalse()->and(rprRegistreEnPause($this->ws))->toBeFalse();
})->with(['perdue', 'signature', 'sans_statut', 'sans_commande', 'autre_commande', 'echec']);

test('le rejoueur ne renvoie jamais une reprise vers un espace dont « Tout arrêter » est de nouveau armé', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    $this->serveur->reponse = 'echec';
    rprLancer('envoi:reprendre', $this->ws);
    $this->serveur->reponse = 'ok';
    app(DepotSocle::class)->armerToutArreter($this->ws, 'test'); // réarmé par l'écran : aucune pause n'est envoyée au serveur

    app(RejoueurCommandes::class)->rejouer();
    expect(end($this->serveur->recus))->toBe($this->ws . ' reprise')->and(array_count_values($this->serveur->recus)[$this->ws . ' reprise'])->toBe(1)
        ->and(rprRegistreEnPause($this->ws))->toBeTrue()->and($this->serveur->suspendu[$this->ws])->toBeTrue();
});

test('un autre espace n’est JAMAIS touché par la reprise ; mis en pause par l’arrêt du premier, il se reprend par SA commande', function () {
    $b = rprEspace();
    rprLancer('envoi:tout-arreter', $this->ws); // l'arrêt met en pause le serveur de TOUS les espaces (décision M1)
    expect($this->serveur->suspendu[$b])->toBeTrue()->and(rprRegistreEnPause($b))->toBeTrue()->and(rprArret($b))->toBeFalse();

    expect(rprLancer('envoi:reprendre', $this->ws)[0])->toBe(0)
        ->and($this->serveur->recus)->not->toContain($b . ' reprise')
        ->and($this->serveur->suspendu[$b])->toBeTrue()->and(rprRegistreEnPause($b))->toBeTrue()
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $b)->whereIn('commande', ['reprise', 'reprise_serveur'])->count())->toBe(0);

    [$code, $sortie] = rprLancer('envoi:reprendre', $b); // « Tout arrêter » n'y était pas armé, le serveur et le registre l'étaient
    expect($code)->toBe(0, $sortie)->and($this->serveur->suspendu[$b])->toBeFalse()->and(rprRegistreEnPause($b))->toBeFalse()
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $b)->where('commande', 'reprise_serveur')->where('auteur', 'testeur')->count())->toBe(1);
});

test('course : un arrêt armé PENDANT la reprise gagne ; le registre reste en pause et la reprise n’est pas annoncée', function (string $cas) {
    $qui = $cas === 'autre' ? rprEspace() : $this->ws;
    rprLancer('envoi:tout-arreter', $this->ws);
    // « écran » : le drapeau seul, sans aucune commande au serveur (EnvoiSocleController::arretGeneral).
    $this->serveur->pendantReprise = fn () => $cas === 'écran' ? app(DepotSocle::class)->armerToutArreter($qui, 'autre') : app(ToutArreter::class)->armer($qui, 'autre');

    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('RESTE EN PAUSE — registre local')->not->toContain('REPRIS — registre')->not->toContain('Reprise complète')
        ->and(rprRegistreEnPause($this->ws))->toBeTrue()->and(rprArret($this->ws))->toBe($cas !== 'autre');
    if ($cas !== 'autre') {
        expect($sortie)->toContain('de nouveau armé');
    }
})->with(['même espace, par la commande' => 'commande', 'même espace, par l’écran' => 'écran', 'autre espace (pause globale)' => 'autre']);

test('serveur en pause alors que le registre ne l’est pas : la commande le voit et le reprend', function () {
    $j = app(JournalCommandes::class);
    $id = (string) Str::uuid();
    $j->enregistrer($this->ws, $id, 'pause', 'srv1');
    $j->acquitter($this->ws, $id);
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('REPRIS — serveur « srv1 »')->and($this->serveur->recus)->toBe([$this->ws . ' reprise']);
});

test('pause restée sans réponse : trop récente, elle peut encore arriver au serveur après la reprise (rien n’est annoncé repris) ; ancienne, la reprise passe', function () {
    rprPauseAncienneSansReponse($this->ws, '30 seconds');
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('ÉTAT INCONNU — serveur « srv1 »')->toContain('deux minutes')->and(rprRegistreEnPause($this->ws))->toBeTrue();

    $c = rprEspace();
    rprPauseAncienneSansReponse($c, '5 minutes');
    expect(rprLancer('envoi:reprendre', $c)[0])->toBe(0)->and(rprRegistreEnPause($c))->toBeFalse();
});

test('pause dont la réponse arrive APRÈS la demande de reprise : l’ordre au serveur est inconnu, le registre reste en pause', function () {
    $j = app(JournalCommandes::class);
    [$pause, $reprise] = [(string) Str::uuid(), (string) Str::uuid()];
    app(RegistreInjections::class)->fixerPause($this->ws, true);
    $j->enregistrer($this->ws, $pause, 'pause', 'srv1');
    $j->enregistrer($this->ws, $reprise, 'reprise', 'srv1');
    $j->acquitter($this->ws, $pause);
    $j->acquitter($this->ws, $reprise);
    expect(app(RegistreInjections::class)->leverPause($this->ws, 'srv1', PHP_INT_MAX))->toBeFalse()->and(rprRegistreEnPause($this->ws))->toBeTrue()
        ->and($j->etatServeurs($this->ws))->toBe([['source' => 'srv1', 'actif' => true, 'etat' => 'inconnu']]);
});

test('serveur désactivé pendant sa pause : signalé, sans bloquer la reprise du serveur en service', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    WorkspaceContext::run($this->ws, function (): void {
        DB::table('envoi_serveurs')->where('workspace_id', $this->ws)->update(['actif' => false]);
        DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv2', 'url_base' => 'https://zz.invalid']);
    });
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('REPRIS — serveur « srv2 »')->toContain('HORS SERVICE — serveur « srv1 »')->and(rprRegistreEnPause($this->ws))->toBeFalse();
});

test('boîte mise en pause par « Tout arrêter » : annoncée, jamais reprise en silence, code 1', function () {
    $boite = (string) Str::uuid();
    DB::table('envoi_boites')->insert(['id' => $boite, 'workspace_id' => $this->ws, 'adresse' => 'b@boite.example.test', 'hote' => 'smtp.example.test', 'port' => 587, 'chiffrement' => 'starttls',
        'identifiants_chiffres' => 'fictif', 'etat' => 'en_pause', 'pause_motif' => 'manuelle']);
    rprLancer('envoi:tout-arreter', $this->ws);
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('RESTE EN PAUSE — boîte ' . $boite)->toContain('envoi:boite-lever-pause')->not->toContain('b@boite')
        ->and(DB::table('envoi_boites')->where('id', $boite)->value('etat'))->toBe('en_pause');
});

test('l’alerte dit la vérité : reprise incomplète = nombre d’éléments non repris, sans promettre un envoi', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    $this->serveur->reponse = 'echec';
    Log::spy();
    rprLancer('envoi:reprendre', $this->ws);
    Log::shouldHaveReceived('critical')->withArgs(fn ($t, $c = []) => $t === '[ALERTE] Tout arrêter levé' && str_contains(json_encode($c, JSON_UNESCAPED_UNICODE), 'REPRISE INCOMPLÈTE'))->once();
});

test('identifiant invalide : refus propre', function () {
    expect(Artisan::call('envoi:reprendre', ['workspace' => 'pas-un-uuid', '--auteur' => 'x']))->toBe(1);
});

test('verrou réel (deux connexions) : la levée du registre et la pose d’une pause s’attendent', function (string $geste) {
    $proprio = DB::connection('pgsql_owner');
    $proprio->beginTransaction();
    $proprio->select("SELECT pg_advisory_xact_lock(hashtextextended('envoi_kumo_pause|' || ?, 0))", [$this->ws]);
    try {
        DB::statement("SET LOCAL lock_timeout = '300ms'");
        $r = app(RegistreInjections::class);
        expect(fn () => DB::transaction(fn () => match ($geste) {
            'lever' => $r->leverPause($this->ws, 'srv1', PHP_INT_MAX),
            'poser' => $r->fixerPause($this->ws, true),
            'repère' => $r->repere($this->ws),
            'confirmer' => $r->confirmerArret($this->ws, 'srv1', 0, (string) Str::uuid()),
            'inscrire' => app(JournalCommandes::class)->enregistrerReprise($this->ws, (string) Str::uuid(), 'srv1', PHP_INT_MAX),
        }))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $proprio->rollBack();
        $proprio->disconnect();
    }
})->with(['lever', 'poser', 'repère', 'inscrire', 'confirmer']);

test('pause posée au registre SEUL pendant la reprise (connexion refusée, 401) : elle n’est pas effacée, et le serveur est remis en pause', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    $this->serveur->pendantReprise = fn () => app(RegistreInjections::class)->fixerPause($this->ws, true);
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->not->toContain('REPRIS —')->and(rprRegistreEnPause($this->ws))->toBeTrue()
        ->and(end($this->serveur->recus))->toBe($this->ws . ' pause')->and($this->serveur->suspendu[$this->ws])->toBeTrue();
});

test('réponse de reprise perdue ALORS qu’un arrêt est arrivé : la pause est renvoyée au serveur, et le rejoueur ne relance rien', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    $this->serveur->reponse = 'perdue';
    $this->serveur->pendantReprise = fn () => app(DepotSocle::class)->armerToutArreter($this->ws, 'écran');
    expect(rprLancer('envoi:reprendre', $this->ws)[0])->toBe(1)->and($this->serveur->suspendu[$this->ws])->toBeTrue();
    $this->serveur->reponse = 'ok';
    app(RejoueurCommandes::class)->rejouer();
    expect(array_count_values($this->serveur->recus)[$this->ws . ' reprise'])->toBe(1)->and($this->serveur->suspendu[$this->ws])->toBeTrue();
});

test('« Tout arrêter » armé juste APRÈS la levée : le serveur est remis en pause avant de répondre', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    $autre = rprEspace(id: '00000000-0000-4000-8000-0000000000a1'); // premier dans l'ordre des couples : ne doit rien recevoir
    // Dernière écriture de la reprise : la remise à zéro des 5xx. L'arrêt vient de l'écran, qui n'envoie rien au serveur.
    $arme = false;
    DB::listen(function ($q) use (&$arme): void {
        if (! $arme && str_contains($q->sql, 'remise_5xx_le') && str_starts_with(ltrim($q->sql), 'INSERT')) {
            $arme = true;
            app(DepotSocle::class)->armerToutArreter($this->ws, 'écran');
        }
    });
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($arme)->toBeTrue()->and($code)->toBe(1)->and($sortie)->toContain('de nouveau armé')->not->toContain('rien ne part')->not->toContain('REPRIS —')
        ->and($this->serveur->suspendu[$this->ws])->toBeTrue()->and(rprRegistreEnPause($this->ws))->toBeTrue()
        ->and($this->serveur->recus)->not->toContain($autre . ' pause')->and(rprRegistreEnPause($autre))->toBeFalse();
});

test('la pause est datée AUSSI après sa commande : une reprise dont le repère tombe entre les deux est refusée', function () {
    $registre = app(RegistreInjections::class);
    $repere = null;
    $this->serveur->pendantPause = function () use ($registre, &$repere): void {
        $repere = $registre->repere($this->ws);
    };
    rprLancer('envoi:tout-arreter', $this->ws);
    app(DepotSocle::class)->leverToutArreter($this->ws, 'test'); // seule la date de la pause doit suffire
    expect($repere)->toBeInt()->and($registre->arretDepuis($this->ws, $repere))->toBeTrue()->and($registre->arretDepuis($this->ws, $registre->repere($this->ws)))->toBeFalse();
});

test('rejoueur : une pause périmée pendant le lot n’est plus envoyée (relecture juste avant l’envoi)', function () {
    $b = rprEspace();
    $j = app(JournalCommandes::class);
    $cible = (string) Str::uuid();
    $j->enregistrer($b, (string) Str::uuid(), 'retrait', 'srv1', [$cible]);
    $j->enregistrer($b, (string) Str::uuid(), 'pause', 'srv1');
    $this->serveur->pendantRetrait = function () use ($j, $b): void {
        $id = (string) Str::uuid();
        $j->enregistrerReprise($b, $id, 'srv1', $j->repere($b)); // reprise plus récente, arrivée pendant le lot
        $j->acquitter($b, $id);
    };
    app(RejoueurCommandes::class)->rejouer();
    expect($this->serveur->recus)->toBe([$b . ' retrait']);
});

test('rejoueur : une reprise sans repère (écrite avant cette règle) n’est jamais renvoyée', function () {
    app(JournalCommandes::class)->enregistrer($this->ws, (string) Str::uuid(), 'reprise', 'srv1');
    expect(app(RejoueurCommandes::class)->rejouer())->toBe(['rejouees' => 0, 'echecs' => 0])->and($this->serveur->recus)->toBe([]);
});

test('le drapeau d’un AUTRE espace ne retient pas la reprise, même sans RLS (filtre explicite, rôle propriétaire)', function () {
    $b = rprEspace();
    app(DepotSocle::class)->armerToutArreter($b, 'test');
    $r = app(RegistreInjections::class);
    expect($r->arretDepuis($this->ws, $r->repere($this->ws)))->toBeFalse()->and($r->arretDepuis($b, $r->repere($b)))->toBeTrue();
});

test('« Tout arrêter » avec un serveur ambigu : la pause est au moins posée et datée au registre', function () {
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv2', 'url_base' => 'https://zz.invalid']));
    $repere = app(RegistreInjections::class)->repere($this->ws);
    expect(fn () => app(ToutArreter::class)->armer($this->ws, 'test'))->toThrow(EnvoiRefuse::class)
        ->and(rprRegistreEnPause($this->ws))->toBeTrue()->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('id', '>', $repere)->where('commande', JournalCommandes::PAUSE_REGISTRE)->count())->toBe(1);
});

test('une pause acquittée reste « en pause », même si une pause plus ancienne est sans réponse', function () {
    $j = app(JournalCommandes::class);
    $id = (string) Str::uuid();
    $j->enregistrer($this->ws, (string) Str::uuid(), 'pause', 'srv1');
    $j->enregistrer($this->ws, $id, 'pause', 'srv1');
    $j->acquitter($this->ws, $id);
    expect($j->etatServeurs($this->ws)[0]['etat'])->toBe('pause');
});

test('pause renvoyée mais NON confirmée : la commande ne dit pas qu’elle l’a été, et le rejoueur la renvoie', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    $this->serveur->pauseEnEchec = true;
    $this->serveur->pendantReprise = fn () => app(RegistreInjections::class)->fixerPause($this->ws, true);
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('ÉTAT INCONNU — serveur « srv1 »')->toContain('n’a pas confirmé la pause')->not->toContain('une pause a été renvoyée au serveur')
        ->and($this->serveur->suspendu[$this->ws])->toBeFalse(); // le serveur est bien reparti : c'est ce qui est annoncé
    $this->serveur->pauseEnEchec = false;
    app(RejoueurCommandes::class)->rejouer();
    expect($this->serveur->suspendu[$this->ws])->toBeTrue()->and(rprRegistreEnPause($this->ws))->toBeTrue();
});

test('pause renvoyée et confirmée : la commande le dit', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    $this->serveur->pendantReprise = fn () => app(RegistreInjections::class)->fixerPause($this->ws, true);
    expect(rprLancer('envoi:reprendre', $this->ws)[1])->toContain('une pause a été renvoyée au serveur')->toContain('RESTE EN PAUSE — serveur');
});

test('une AUTRE reprise attend sa réponse : le message parle d’une autre commande, pas d’une pause', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    $j = app(JournalCommandes::class);
    $this->serveur->pendantReprise = fn () => $j->enregistrerReprise($this->ws, (string) Str::uuid(), 'srv1', $j->repere($this->ws));
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('une autre commande (pause ou reprise)')->not->toContain('une pause reste sans réponse')->and(end($this->serveur->recus))->toBe($this->ws . ' reprise');
});

test('rejoueur : une reprise sans réponse depuis plus d’une heure n’est plus renvoyée, l’opérateur est invité UNE fois à la relancer', function (string $age, bool $renvoyee, bool $arret) {
    app(RegistreInjections::class)->fixerPause($this->ws, true);
    $repere = app(RegistreInjections::class)->repere($this->ws);
    WorkspaceContext::run($this->ws, fn () => DB::insert(
        "INSERT INTO envoi_journal_commandes (workspace_id, commande_id, commande, source, auteur, details, cree_le) VALUES (?, ?, 'reprise', 'srv1', 'serveur-k1', ?, clock_timestamp() - ?::interval)",
        [$this->ws, (string) Str::uuid(), json_encode(['repere' => $repere]), $age],
    ));
    $arret && app(RegistreInjections::class)->fixerPause($this->ws, true);
    Log::spy();
    app(RejoueurCommandes::class)->rejouer();
    app(RejoueurCommandes::class)->rejouer();
    expect($this->serveur->recus)->toBe($renvoyee ? [$this->ws . ' reprise'] : [])->and(rprRegistreEnPause($this->ws))->toBe(! $renvoyee);
    $invitation = fn ($t, $c = []): bool => str_contains((string) $t, 'restée sans réponse') && str_contains((string) ($c['corps'] ?? ''), 'envoi:reprendre ' . $this->ws);
    $renvoyee || $arret ? Log::shouldNotHaveReceived('critical', $invitation) : Log::shouldHaveReceived('critical')->withArgs($invitation)->once();
})->with(['59 minutes' => ['59 minutes', true, false], '61 minutes' => ['61 minutes', false, false], 'datée du futur' => ['-5 minutes', false, false], '61 minutes, puis un arrêt' => ['61 minutes', false, true]]);

test('pause à renvoyer alors que le serveur ne peut même plus être appelé : elle est au journal, et partira dès que possible', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    $this->serveur->pendantReprise = function (): void {
        app(RegistreInjections::class)->fixerPause($this->ws, true);
        config(['envoi.k1_actif' => false]); // le client refuse avant toute trace de sa part
    };
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('n’a pas confirmé la pause')->and($this->serveur->suspendu[$this->ws])->toBeFalse();
    config(['envoi.k1_actif' => true]);
    app(RejoueurCommandes::class)->rejouer();
    expect($this->serveur->suspendu[$this->ws])->toBeTrue();
});

test('verrou réel (deux connexions) : la reprise attend un « Tout arrêter » en train de s’armer AVANT de prendre le verrou des pauses (ordre constant)', function () {
    app(DepotSocle::class)->journaliser($this->ws, 'test', 'test');
    $proprio = DB::connection('pgsql_owner');
    $proprio->beginTransaction();
    $proprio->select("SELECT pg_advisory_xact_lock(hashtextextended('envoi_arret_general|' || ?, 0))", [$this->ws]);
    $pris = false;
    DB::listen(function ($q) use (&$pris): void {
        $pris = $pris || str_contains($q->sql, 'envoi_kumo_pause|');
    });
    try {
        DB::statement("SET LOCAL lock_timeout = '300ms'");
        expect(fn () => DB::transaction(fn () => app(ToutArreter::class)->reprendre($this->ws, 'test')))->toThrow(QueryException::class, 'lock timeout')->and($pris)->toBeFalse();
    } finally {
        $proprio->rollBack();
        $proprio->disconnect();
    }
});

test('rejoueur : reprise expirée d’un serveur désactivé ⇒ silence si l’espace a été repris par un autre, invitation s’il est resté en pause', function (bool $enPause, bool $actif, bool $alerte) {
    WorkspaceContext::run($this->ws, function () use ($actif): void {
        DB::table('envoi_serveurs')->where('workspace_id', $this->ws)->update(['actif' => $actif]);
        DB::table('envoi_serveurs')->insert(['workspace_id' => $this->ws, 'source' => 'srv2', 'url_base' => 'https://zz.invalid']);
        DB::insert(
            "INSERT INTO envoi_journal_commandes (workspace_id, commande_id, commande, source, auteur, details, cree_le) VALUES (?, ?, 'reprise', 'srv1', 'serveur-k1', ?, clock_timestamp() - interval '61 minutes')",
            [$this->ws, (string) Str::uuid(), json_encode(['repere' => PHP_INT_MAX])],
        );
    });
    app(RegistreInjections::class)->fixerPause($this->ws, $enPause);
    Log::spy();
    app(RejoueurCommandes::class)->rejouer();
    $invitation = fn ($t, $c = []): bool => str_contains((string) $t, 'restée sans réponse');
    $alerte ? Log::shouldHaveReceived('critical')->withArgs($invitation)->once() : Log::shouldNotHaveReceived('critical', $invitation);
    expect($this->serveur->recus)->toBe([]);
})->with([
    'désactivé, espace repris' => [false, false, false],
    'désactivé, espace en pause' => [true, false, true],
    'en service, espace repris' => [false, true, true], // l'état de CE serveur reste inconnu
]);

test('première reprise « remplacée » : le message dit de vérifier l’état affiché, la seconde ayant pu échouer', function () {
    rprLancer('envoi:tout-arreter', $this->ws);
    $j = app(JournalCommandes::class);
    $this->serveur->pendantReprise = function () use ($j): void {
        app(RegistreInjections::class)->fixerPause($this->ws, true);
        $j->enregistrerReprise($this->ws, (string) Str::uuid(), 'srv1', $j->repere($this->ws));
    };
    [$code, $sortie] = rprLancer('envoi:reprendre', $this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('la plus récente fait foi')->toContain('Si elle a échoué, le serveur a pu repartir')->and(rprRegistreEnPause($this->ws))->toBeTrue();
});

test('une reprise plus récente vers un AUTRE serveur ne prend pas le relais : l’arrêt est renvoyé à celui-ci', function (string $autre, string $attendu) {
    $j = app(JournalCommandes::class);
    $repere = $j->repere($this->ws);
    app(RegistreInjections::class)->fixerPause($this->ws, true);
    $j->enregistrerReprise($this->ws, (string) Str::uuid(), $autre, $j->repere($this->ws));
    expect($j->confirmerArret($this->ws, 'srv1', $repere, (string) Str::uuid()))->toBe($attendu);
})->with(['autre serveur' => ['srv2', 'a_envoyer'], 'même serveur' => ['srv1', 'remplacee']]);
