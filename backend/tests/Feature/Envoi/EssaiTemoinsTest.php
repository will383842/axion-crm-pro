<?php

/**
 * Écrire aux témoins AVANT le feu vert (`envoi:temoins-envoyer`), et à eux seuls. Vraie chaîne jusqu'au client signé ; la passerelle distante est
 * simulée. Aucun réseau, aucun envoi réel, données fictives. Les courses entre processus sont dans `EssaiTemoinsCourseTest`.
 */

use App\Console\Commands\EnvoiTemoinsEnvoyer;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Conformite\ExporteurOppositions;
use App\Envoi\Conformite\LecteurOppositions;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ResultatInjection;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Envoi\Desinscription\JetonDesinscription;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\FeuVert\CatalogueManuels;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\FeuVert\PointFeuVert;
use App\Envoi\JourEnvoi;
use App\Envoi\Orchestration\ChefOrchestre;
use App\Envoi\PasserelleLocale;
use App\Envoi\Serveur\Kumo\RegistreInjections;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\LecteurIndesirablesMemoire;
use App\Envoi\Temoins\LienEssai;
use App\Envoi\Temoins\PorteTemoins;
use App\Envoi\Temoins\ReleveTemoins;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\DoublonsFixtures;
use Tests\Support\EspaceTemoins;
use Tests\Support\ServeurEspion;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

beforeEach(function () {
    $this->pki = (string) tempnam(sys_get_temp_dir(), 'essai-temoins');
    EspaceTemoins::reglages($this->pki);
    config(['envoi.serveur.tolere_transaction_englobante' => true, 'envoi.smtp_tolere_transaction_englobante' => true]); // transaction de RefreshDatabase
    $this->recus = [];
    $this->reponse = fn () => null;
    EspaceTemoins::serveur(function ($r, string $a): ?array {
        $this->recus[] = ['a' => $a, 'message' => base64_decode(json_decode($r->body(), true)['message'])];

        return ($this->reponse)($a);
    });
    $this->ws = EspaceTemoins::creer();
    Artisan::call('envoi:sante');
});

afterEach(function () {
    Carbon::setTestNow();
    Cache::lock(ChefOrchestre::VERROU)->forceRelease();
    WorkspaceContext::clear();
    @unlink($this->pki);
});

/** @return array{0: int, 1: string} */
function etLancer(string $ws, array $options = []): array
{
    WorkspaceContext::clear();
    $code = Artisan::call('envoi:temoins-envoyer', $options + ['workspace' => $ws, '--auteur' => 'testeur']);

    return [$code, Artisan::output()];
}

/** Un message remis à la vraie passerelle, marqué « essai » ou non. */
function etInjecter(string $ws, string $a, bool $essai): string
{
    $d = EspaceTemoins::domaine($ws);
    $corps = "From: contact@{$d}\r\nList-Unsubscribe: <https://app.example.test/u/abc>, <mailto:contact@{$d}>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\nSubject: S\r\n\r\nCorps";
    $id = (string) Str::uuid();

    return WorkspaceContext::run($ws, function () use ($ws, $a, $d, $corps, $id, $essai): string {
        try {
            $m = new MessageAEnvoyer($ws, $a, "contact@{$d}", 'S', $corps, 'k-' . $id, $id, 'rb-' . str_replace('-', '', $id) . '0123456789@bounce.' . $d, ...($essai ? ['essaiTemoin' => true] : []));

            return app(ServeurEnvoi::class)->injecter($m)->accepte ? 'accepte' : 'reporte';
        } catch (EnvoiRefuse $e) {
            return $e->getMessage();
        }
    });
}

function etAccorder(string $ws): int
{
    $liste = app(ListeFeuVert::class);

    return app(DecisionFeuVert::class)->decider($ws, 'accorde', 'Décision de test après relecture, réf. exemple-01.', 'test', $liste->empreinte($ws, $liste->points($ws)))['statut'];
}

/** Contrôles de listes plus vieux de $minutes : table en ajout seul, déclencheurs suspendus le temps du geste. */
function etVieillirListes(string $ws, int $minutes): void
{
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::update('UPDATE envoi_controles_listes SET controle_le = now() - make_interval(mins => ?) WHERE workspace_id = ?', [$minutes, $ws]);
    DB::statement("SET LOCAL session_replication_role = 'origin'");
}

/** Places encore prises par une réservation (libérées exclues). */
function etPlaces(string $ws): int
{
    return (new DepotSocleDb)->injectesLe($ws, JourEnvoi::de());
}

// ── Le blocage, puis sa levée ────────────────────────────────────────────────

test('le blocage : tout est vert sauf les journées ⇒ ni le feu vert, ni le cycle, ni un message ordinaire à un témoin', function () {
    app(GardeChauffe::class)->battre(now()->toDateTimeImmutable()); // posé à la main : le feu vert est seul en cause ici
    $rouges = array_values(array_map(fn ($p) => $p->code, array_filter(app(ListeFeuVert::class)->points($this->ws), fn ($p) => $p->bloquant)));
    sort($rouges);
    $bilan = app(ChefOrchestre::class)->cycle();
    expect($rouges)->toBe(['auto.reel_actif_faux', 'auto.temoins_3_jours', ...EspaceTemoins::NON_PROUVES])
        ->and(etAccorder($this->ws))->toBe(409)->and($bilan['traites'])->toBe(0)->and($bilan['porte_ouverte'])->toBeTrue()
        ->and(etInjecter($this->ws, EspaceTemoins::adresse('gmail'), false))->toContain('feu_vert_non_accorde')->and($this->recus)->toBe([]);
});

test('avant le feu vert, chaque témoin reçoit UN message, eux seuls ; relancée, la commande n’en renvoie aucun', function () {
    [$code, $sortie] = etLancer($this->ws);
    expect($code)->toBe(0, $sortie)->and(substr_count($sortie, 'envoyé'))->toBe(6)->and($sortie)->not->toContain('@');
    $attendus = array_map(EspaceTemoins::adresse(...), DepotSocleDb::FOURNISSEURS_TEMOINS);
    expect(array_column($this->recus, 'a'))->toBe($attendus);
    foreach ($this->recus as $r) {
        expect($r['message'])->toContain('To: ' . $r['a'])->toContain('List-Unsubscribe-Post: List-Unsubscribe=One-Click')->toContain('From: ZZ Expediteur <contact@' . EspaceTemoins::domaine($this->ws));
    }
    [$code, $sortie] = etLancer(Str::upper($this->ws));
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('déjà envoyé')->toContain('pas encore reçue')->and($this->recus)->toHaveCount(6);
    $journal = DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'temoins_envoi')->orderBy('id')->get();
    expect($journal)->toHaveCount(2)->and($journal[0]->auteur)->toBe('testeur')->and(json_decode($journal[0]->details, true))->toBe(['envoyé' => 6]);
});

test('un essai n’est ni prospection, ni information donnée, ni montée en charge ; il compte dans le plafond du jour', function () {
    etLancer($this->ws);
    foreach (['envoi_inscriptions', 'envoi_messages', 'envoi_departs', 'envoi_registre_envois', 'envoi_tentatives', 'envoi_chauffe_jours'] as $t) {
        expect(DB::table($t)->where('workspace_id', $this->ws)->count())->toBe(0, $t);
    }
    $depot = new DepotChauffe;
    $boite = $depot->boiteId($this->ws, 'contact@' . EspaceTemoins::domaine($this->ws));
    expect($depot->envoyesBoite($this->ws, $boite, JourEnvoi::de()))->toBe(0)->and($depot->envoyesDomaine($this->ws, EspaceTemoins::domaine($this->ws), JourEnvoi::de()))->toBe(0)
        ->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'like', 'information_%')->count())->toBe(0)
        ->and(etPlaces($this->ws))->toBe(6)->and((new DepotSocleDb)->essaisTemoinsLe($this->ws, JourEnvoi::de()))->toBe(6);
});

test('trois jours réels : envoi, POST de désinscription, journée ; le feu vert reste refusé jusqu’au troisième', function () {
    $midi = now()->toImmutable();
    foreach (EspaceTemoins::NON_PROUVES as $code) {
        EspaceTemoins::prouver($this->ws, $code);
    }
    foreach ([0, 1, 2] as $n) {
        Carbon::setTestNow($midi->addDays($n));
        EspaceTemoins::routine($this->ws);
        AccordFeuVert::prouverLectures($this->ws); // la relève du jour
        Artisan::call('envoi:sante');
        $this->recus = [];
        [$code, $sortie] = etLancer($this->ws);
        expect($code)->toBe(0, "jour {$n} : {$sortie}")->and($this->recus)->toHaveCount(6)->and(etAccorder($this->ws))->toBe(409); // des messages partis ne sont pas une journée
        foreach ($this->recus as $r) { // le bouton de la messagerie : un vrai POST sur le lien du message
            $this->post(etLien($r['message']), ['List-Unsubscribe' => 'One-Click'])->assertOk();
        }
        expect(substr_count(etLancer($this->ws)[1], 'désinscription reçue à'))->toBe(6);
        foreach (DepotSocleDb::FOURNISSEURS_TEMOINS as $f) {
            AccordFeuVert::essaiLivre($this->ws, $f); // le serveur d'envoi a confirmé l'arrivée de l'essai du jour
            Artisan::call('envoi:temoins-journee', ['workspace' => $this->ws, 'fournisseur' => $f, '--reception' => 'inbox', '--auth-alignee' => true, '--bouton-vu' => true, '--post-effectif' => true, '--auteur' => 'testeur']);
        }
        expect(etAccorder($this->ws))->toBe($n === 2 ? 200 : 409, "jour {$n}");
    }
});

/** Chemin du lien de désinscription d'un message. */
function etLien(string $message): string
{
    preg_match('~<https://app\.example\.test(/desinscription/[^>\s]+)>~', (string) preg_replace("/\r\n[ \t]+/", ' ', $message), $lien);

    return $lien[1];
}

/** @return array<string, int> lignes qu'un refus écrit d'ordinaire, tous espaces confondus, et ce qu'en disent l'écran et l'export */
function etTracesDeRefus(string $ws): array
{
    $n = [];
    foreach (['envoi_oppositions', 'opt_out', 'email_suppressions', 'envoi_retraits_demandes', 'crm_outbound_events', 'envoi_oppositions_registre'] as $t) {
        $n[$t] = DB::table($t)->count();
    }
    $flux = fopen('php://memory', 'w+');

    return $n + WorkspaceContext::run($ws, fn () => ['export' => (new ExporteurOppositions)->ecrire($ws, $flux, true), 'page' => (new LecteurOppositions)->page($ws, null, 1, 50, true)['total'],
        'page_liens' => (new LecteurOppositions)->page($ws, null, 1, 50, true, true)['total']] + (new LecteurOppositions)->resume($ws));
}

test('le vrai POST d’un essai est noté, et rien d’autre : ni opposition, ni suppression, ni retrait, ni événement, ni compte, ni export', function () {
    etLancer($this->ws);
    $avant = etTracesDeRefus($this->ws);
    foreach ($this->recus as $n => $r) {
        $this->get(etLien($r['message']))->assertOk(); // un GET seul ne note rien
        $this->post(etLien($r['message']), $n % 2 === 0 ? ['List-Unsubscribe' => 'One-Click'] : [])->assertOk();
        $this->post(etLien($r['message']), ['List-Unsubscribe' => 'One-Click'])->assertOk(); // rejeu
        expect(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'temoins_desinscription')->count())->toBe($n + 1);
    }
    Artisan::call('envoi:relancer-effets-opposition');
    expect($this->recus)->toHaveCount(6)->and(array_sum($avant))->toBe(0)->and(etTracesDeRefus($this->ws))->toBe($avant)->and(substr_count(etLancer($this->ws)[1], 'désinscription reçue à'))->toBe(6);
});

test('un vrai lien n’est jamais pris pour un essai, même si le journal le désigne ; le refus est enregistré', function (string $cas) {
    etLancer($this->ws);
    $adresse = 'dest@client.example.test';
    $reference = InscriptionsEnvoi::creer($this->ws, $adresse);
    $cle = 'temoin-2026-12-25-' . str_repeat('a', 32);
    $marque = fn (string $ref, string $c) => DB::table('envoi_journal_commandes')->insert(['workspace_id' => $this->ws, 'commande' => 'temoins_lien', 'auteur' => 'systeme', 'details' => json_encode(['cle' => $c, 'reference' => $ref])]);
    match ($cas) {
        'lien ordinaire' => null,
        'marque posée à tort' => $marque($reference, $cle),
        'marque sans clé d’essai' => $marque($reference, $adresse),
        'marque d’un autre lien' => $marque((string) Str::uuid(), $cle),
        'journal illisible' => DB::connection()->beforeExecuting(fn (string $sql, array $b) => in_array('temoins_lien', $b, true) ? throw new RuntimeException('base en panne') : null),
    };
    $this->post(parse_url(JetonDesinscription::url($this->ws, $reference), PHP_URL_PATH), ['List-Unsubscribe' => 'One-Click'])->assertOk();
    expect(DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->count())->toBe(1)->and(ListeSuppression::estSupprimee($adresse))->toBeTrue()
        ->and(DB::table('envoi_journal_commandes')->where('commande', 'temoins_desinscription')->count())->toBe(0);
})->with(['lien ordinaire', 'marque posée à tort', 'marque sans clé d’essai', 'marque d’un autre lien', 'journal illisible']);

test('un lien d’essai sans sa marque au journal redevient un vrai refus ; la marque d’un autre espace ne compte pas', function () {
    $cle = 'temoin-2026-12-25-' . str_repeat('a', 32);
    $reference = InscriptionsEnvoi::creer($this->ws, $cle . '@temoins.invalid');
    $autre = EspaceTemoins::creer();
    DB::table('envoi_journal_commandes')->insert(['workspace_id' => $autre, 'commande' => 'temoins_lien', 'auteur' => 'systeme', 'details' => json_encode(['cle' => $cle, 'reference' => $reference])]);
    $this->post(parse_url(JetonDesinscription::url($this->ws, $reference), PHP_URL_PATH))->assertOk();
    expect(DB::table('envoi_oppositions')->where('workspace_id', $this->ws)->count())->toBe(1);
});

test('un message ordinaire garde un vrai lien : seul l’essai en demande un autre', function () {
    $marquent = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $f) {
        if ($f->isFile() && preg_match('/cleEssai\s*:/', (string) file_get_contents($f->getPathname())) === 1) {
            $marquent[] = $f->getFilename();
        }
    }
    expect($marquent)->toBe(['EssaiTemoins.php'])->and(fn () => LienEssai::creer($this->ws, 'dest@client.example.test'))->toThrow(InvalidArgumentException::class);
});

// ── Chaque condition, seule rouge, suffit à tout retenir ─────────────────────

test('une seule condition manque ⇒ aucun message, aucune place prise', function (string $dit, Closure $casser) {
    $casser($this->ws);
    [$code, $sortie] = etLancer($this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain($dit)->and($this->recus)->toBe([])->and(etPlaces($this->ws))->toBe(0);
})->with([
    'envoi réel éteint' => ['ENVOI_REEL_ACTIF', fn () => config(['envoi.reel_actif' => false])],
    'tout arrêter' => ['Tout arrêter', fn ($ws) => (new DepotSocleDb)->armerToutArreter($ws, 'test')],
    'sorti des témoins sans feu vert en vigueur' => ['mode témoins éteint', fn ($ws) => [AccordFeuVert::sortirDesTemoins($ws), AccordFeuVert::poser($ws, 'retire')]],
    'pause de l’espace' => ['reporté', fn ($ws) => app(DepotChauffe::class)->ouvrirPause($ws, 'plaintes_arret', null, now()->toDateTimeImmutable(), 48)],
    'pause du domaine' => ['reporté', fn ($ws) => app(DepotChauffe::class)->pauseDomaine($ws, EspaceTemoins::domaine($ws), 'domaine_plaintes', 'test', JourEnvoi::de())],
    'serveur en pause' => ['reporté', fn ($ws) => app(RegistreInjections::class)->fixerPause($ws, true)],
    'hors de la fenêtre' => ['reporté', fn () => Carbon::setTestNow(now()->setTime(20, 0))],
    'santé silencieuse' => ['reporté', fn () => Carbon::setTestNow(now()->addMinutes(16))],
    'plafond du jour nul' => ['reporté', fn () => config(['envoi.plafond_jour' => 0])],
]);

test('six essais au plus par jour et par espace, même si la liste des témoins change ; un message ordinaire n’entre pas dans ce compte', function () {
    $depot = new DepotSocleDb;
    foreach (range(1, 5) as $i) {
        $depot->reserverInjection($this->ws, JourEnvoi::de(), "essai-{$i}", now()->toDateTimeImmutable(), ['essai' => 'temoin']);
        $depot->reserverInjection($this->ws, JourEnvoi::de(), "ordinaire-{$i}", now()->toDateTimeImmutable());
    }
    [$code, $sortie] = etLancer($this->ws);
    expect($code)->toBe(1)->and($this->recus)->toHaveCount(1)->and(substr_count($sortie, 'reporté'))->toBe(5);
});

test('chaque point du feu vert non prouvé par les témoins retient l’essai, et le nomme', function () {
    $exemptes = ['auto.reel_actif_faux', 'auto.temoins_3_jours', ...EspaceTemoins::NON_PROUVES];
    foreach (array_diff(CatalogueManuels::codes(), $exemptes) as $code) {
        $liste = new class($code) extends ListeFeuVert
        {
            public function __construct(private readonly string $rouge) {}

            public function points(string $ws): array
            {
                return array_map(fn (string $c) => new PointFeuVert($c, '', true, $c !== $this->rouge, '', '', '', ''), CatalogueManuels::codes());
            }
        };
        expect($liste->motifsDeNePasEcrireAuxTemoins($this->ws))->toBe([$code]);
    }
    expect(count(CatalogueManuels::codes()) - count($exemptes))->toBeGreaterThan(40);
});

test('arrêt général nommé par la liste ; points illisibles ⇒ aucun message', function () {
    (new DepotSocleDb)->armerToutArreter($this->ws, 'test');
    expect(app(ListeFeuVert::class)->motifsDeNePasEcrireAuxTemoins($this->ws))->toBe(['arret_general']);
    (new DepotSocleDb)->leverToutArreter($this->ws, 'test');
    app()->bind(ListeFeuVert::class, fn () => Mockery::mock(ListeFeuVert::class)->shouldReceive('motifsDeNePasEssayer')->andThrow(new RuntimeException('base en panne'))->getMock());
    [$code, $sortie] = etLancer($this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('points_illisibles')->and($this->recus)->toBe([])->and(etPlaces($this->ws))->toBe(0);
});

test('l’exemption ne vaut que pour l’essai : ces points, rouges après l’accord, arrêtent les campagnes', function (string $rouge) {
    $liste = new class($rouge) extends ListeFeuVert
    {
        public function __construct(private readonly string $rouge) {}

        public function derniereDecision(string $ws): ?array
        {
            return ['id' => 1, 'decision' => 'accorde', 'motif' => 'test', 'le' => '2100-01-01T00:00:00Z'];
        }

        protected function conditionsPropresAContinuer(string $ws, int $decision): array
        {
            return [];
        }

        public function points(string $ws): array
        {
            return array_map(fn (string $c) => new PointFeuVert($c, '', true, $c !== $this->rouge, '', '', CatalogueManuels::POINTS[$c]['groupe'], ''), CatalogueManuels::codes());
        }
    };
    expect($liste->motifsDeNePasEcrireAuxTemoins($this->ws))->toBe([])->and($liste->motifsDeNePasContinuer($this->ws))->toBe([$rouge]);
})->with(EspaceTemoins::NON_PROUVES);

test('un point automatique ou manuel redevenu rouge retient l’essai, par la vraie chaîne', function (string $code, Closure $casser) {
    $casser($this->ws);
    [$sortieCode, $sortie] = etLancer($this->ws);
    expect($sortieCode)->toBe(1)->and($sortie)->toContain($code)->and($this->recus)->toBe([])->and(etPlaces($this->ws))->toBe(0);
})->with([
    'drapeaux absents' => ['auto.mode_temoins_vrai', fn ($ws) => DB::table('envoi_drapeaux')->where('workspace_id', $ws)->delete()],
    'batterie ancienne' => ['auto.batterie_fraiche', fn ($ws) => etVieillirListes($ws, 16)],
    'preuve annulée' => ['manuel.port25', fn ($ws) => DB::table('envoi_feu_vert_preuves')->insert(['workspace_id' => $ws, 'code' => 'manuel.port25', 'preuve' => 'annulée', 'auteur' => 'test', 'fait' => false])],
    'relève débranchée' => ['auto.frein_temoins_branche', fn () => config(['envoi.temoins_releve_actif' => false])],
    'DNS rouge' => ['auto.domaines_prets', fn ($ws) => DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => EspaceTemoins::domaine($ws), 'controle_le' => now()->addDay()->format('c'), 'pret' => false, 'pause' => false])],
]);

// ── Jamais un autre destinataire ─────────────────────────────────────────────

test('un message marqué « essai » vers une adresse qui n’est pas témoin est refusé, tout étant vert par ailleurs', function () {
    expect(etInjecter($this->ws, 'dest@client.example.test', true))->toContain('hors de la liste des témoins')
        ->and(etInjecter($this->ws, EspaceTemoins::adresse('gmail'), true))->toBe('accepte')->and($this->recus)->toHaveCount(1);
    $autre = EspaceTemoins::creer();
    DB::table('envoi_temoins')->where('workspace_id', $this->ws)->delete(); // témoin de l'autre espace seulement
    expect(etInjecter($this->ws, EspaceTemoins::adresse('gmail'), true))->toContain('hors de la liste')->and(etInjecter($autre, EspaceTemoins::adresse('gmail'), true))->toBe('accepte');
});

test('l’adresse d’une fiche du CRM inscrite témoin par erreur ne reçoit rien, corbeille comprise, dans CET espace ou un autre ; les autres témoins, si', function (string $table, array $valeurs, bool $ailleurs) {
    $a = EspaceTemoins::adresse('orange');
    $ws = $ailleurs ? etAutreEspace() : $this->ws;
    $commun = ['workspace_id' => $ws];
    DB::statement("SET LOCAL session_replication_role = 'replica'"); // la fiche seule importe : ni parents, ni déclencheurs
    $entreprise = DoublonsFixtures::fiche($ws, 'ZZ Entreprise', $table === 'companies' ? ['email_generic' => ' ' . Str::upper($a)] : []);
    if ($table !== 'companies') {
        $valeurs = array_map(fn ($v) => match ($v) {
            '#adresse' => Str::ucfirst($a), '#espaces' => " {$a}\t", '#insecable' => $a . "\u{00A0}", '#alias' => str_replace('@', '+essai@', $a), '#empreinte' => ListeSuppression::empreinte($a), '#entreprise' => $entreprise, '#uuid' => (string) Str::uuid(), default => $v
        }, $valeurs);
        DB::table($table)->insert($valeurs + $commun);
    }
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    [$code, $sortie] = etLancer($this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('fiche du CRM')->and($this->recus)->toHaveCount(5)->and(array_column($this->recus, 'a'))->not->toContain($a);
})->with([
    'contact' => ['contacts', ['company_id' => '#entreprise', 'last_name' => 'Dupont-test', 'email' => '#adresse']],
    'contact à la corbeille' => ['contacts', ['company_id' => '#entreprise', 'last_name' => 'Dupont-test', 'email' => '#adresse', 'deleted_at' => '2026-01-01']],
    'entreprise' => ['companies', []],
    'personne' => ['personnes', ['email' => '#adresse', 'person_key' => '#empreinte', 'premiere_source' => 'newsletter', 'premiere_source_at' => '2026-01-01', 'legal_basis' => 'consent']],
    'journaliste' => ['journalists', ['email' => '#adresse', 'last_name' => 'Dupont-test']],
    'média' => ['media', ['email' => '#adresse', 'name' => 'ZZ Media', 'media_type' => 'blog']],
    'praticien' => ['health_practitioners', ['email' => '#adresse', 'nom' => 'Dupont-test', 'rpps' => '90000000001']],
    'candidat' => ['candidates', ['email' => '#adresse', 'last_name' => 'Dupont-test', 'relation_type' => 'candidat_autre']],
    'prospect collecté' => ['commerciaux_collectes', ['id' => '#uuid', 'site_id' => '#uuid', 'url' => 'https://zz.exemple.test/agent', 'moteur' => 'http', 'email_empreinte' => '#empreinte']],
    'personne réduite à son empreinte' => ['personnes', ['email' => null, 'email_hash' => '#empreinte', 'person_key' => '#empreinte', 'premiere_source' => 'newsletter', 'premiere_source_at' => '2026-01-01', 'legal_basis' => 'consent']],
    'contact, espaces autour' => ['contacts', ['company_id' => '#entreprise', 'last_name' => 'Dupont-test', 'email' => '#espaces']],
    'journaliste, espace insécable' => ['journalists', ['email' => '#insecable', 'last_name' => 'Dupont-test']],
    'contact, sous-adresse' => ['contacts', ['company_id' => '#entreprise', 'last_name' => 'Dupont-test', 'email' => '#alias']],
    'inscription' => ['envoi_inscriptions', ['sequence_id' => '#uuid', 'contact_id' => 1, 'entreprise_id' => '#entreprise', 'empreinte_adresse' => '#empreinte', 'version_figee' => '{}', 'prochaine_echeance' => '2100-01-01']],
])->with(['cet espace' => false, 'un autre espace' => true]);

/** Un second espace, sans rien de l'envoi ; `$supprime` : à la corbeille. */
function etAutreEspace(bool $supprime = false): string
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Autre', 'slug' => 'zz-autre-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => $supprime ? now() : null]);

    return $ws;
}

test('une adresse opposée, dans cet espace ou un autre, ne reçoit rien', function (Closure $opposer, string $ou) {
    $a = EspaceTemoins::adresse('orange');
    $opposer($ou === 'cet espace' ? $this->ws : etAutreEspace($ou === 'espace à la corbeille'), $a);
    [$code, $sortie] = etLancer($this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('Opposition constatée')->and($this->recus)->toHaveCount(5)->and(array_column($this->recus, 'a'))->not->toContain($a);
})->with([
    'article 21 en attente' => [fn (string $ws, string $a) => DB::table('rgpd_requests')->insert(['workspace_id' => $ws, 'type' => 'opposition', 'status' => 'pending', 'subject_email' => Str::upper($a)])],
    'registre manuel' => [fn (string $ws, string $a) => WorkspaceContext::run($ws, fn () => (new RegistreOppositionManuel)->inscrire($ws, 'adresse', $a, 'Opposition de test', 'systeme'))],
    'STOP noté sur une inscription' => [function (string $ws, string $a) {
        DB::statement("SET LOCAL session_replication_role = 'replica'"); // l'événement seul importe : pas de séquence ni d'inscription derrière
        DB::table('envoi_inscriptions_evenements')->insert(['workspace_id' => $ws, 'inscription_id' => (string) Str::uuid(), 'entreprise_id' => 1, 'empreinte_adresse' => ListeSuppression::empreinte($a), 'evenement' => 'opposition']);
        DB::statement("SET LOCAL session_replication_role = 'origin'");
    }],
    'STOP par un vrai lien' => [fn (string $ws, string $a) => app(EnregistrerOpposition::class)->executer($ws, InscriptionsEnvoi::creer($ws, $a), EnregistrerOpposition::CANAL_PAGE)],
])->with(['cet espace', 'un autre espace', 'espace à la corbeille']);

test('seul un témoin inscrit est servi : ni un accès resté après un remplacement, ni un accès sans témoin', function () {
    DB::table('envoi_temoins')->where('workspace_id', $this->ws)->where('fournisseur', 'yahoo')->update(['empreinte' => EmpreinteTemoin::pourDecision('nouveau@boites.example.test')]);
    app(DepotAccesTemoins::class)->poser($this->ws, 'gmail', 'autre@boites.example.test', 'mot-de-passe-de-test');
    // T2 : tant que la boîte inscrite chez yahoo n'a pas d'accès, le point témoins est rouge : plus PERSONNE n'est servi.
    expect(etLancer($this->ws)[0])->toBe(1)->and($this->recus)->toBe([]);
    app(DepotAccesTemoins::class)->poser($this->ws, 'yahoo', 'nouveau@boites.example.test', 'mot-de-passe-de-test');
    AccordFeuVert::prouverLectures($this->ws);
    etLancer($this->ws);
    expect(array_column($this->recus, 'a'))->toEqualCanonicalizing([
        ...array_values(array_diff(array_map(EspaceTemoins::adresse(...), DepotSocleDb::FOURNISSEURS_TEMOINS), [EspaceTemoins::adresse('yahoo')])),
        'nouveau@boites.example.test',
    ]); // ni l'ancienne boîte yahoo, ni la boîte gmail sans témoin
});

test('sans contrôle des témoins branché, un message d’essai est refusé ; un message ordinaire garde ses portes', function () {
    $espion = new ServeurEspion(fn () => ResultatInjection::accepte('id'));
    $p = new PasserelleLocale($espion, new DepotSocleDb, true, 300, null, $this->ws, 300, fn () => WorkspaceContext::current());
    $m = fn (bool $essai) => new MessageAEnvoyer($this->ws, EspaceTemoins::adresse('gmail'), 'from@example.test', 'S', 'C', 'k' . (int) $essai, essaiTemoin: $essai);
    WorkspaceContext::run($this->ws, function () use ($p, $m, $espion): void {
        expect(fn () => $p->injecter($m(true)))->toThrow(EnvoiRefuse::class, 'essai_temoin_indisponible')->and($espion->appels)->toBe(0)
            ->and($p->injecter($m(false))->accepte)->toBeTrue();
    });
});

test('un seul endroit du code marque un message « essai » ; la commande n’est ni planifiée ni une route', function () {
    $marquent = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $f) {
        if ($f->isFile() && preg_match('/essaiTemoin\s*:/', (string) file_get_contents($f->getPathname())) === 1) {
            $marquent[] = $f->getFilename();
        }
    }
    $nom = explode(' ', (new ReflectionProperty(EnvoiTemoinsEnvoyer::class, 'signature'))->getDefaultValue())[0];
    $planifiees = implode(' ', array_map(fn ($e) => (string) $e->command, app(Schedule::class)->events()));
    expect($marquent)->toBe(['EssaiTemoins.php'])->and($planifiees)->toContain('envoi:cycle')->not->toContain($nom);
});

test('le dernier contrôle refuse à lui seul, sans appeler le serveur, même si tout le reste laissait passer', function (string $dit, Closure $casser) {
    $a = EspaceTemoins::adresse('gmail');
    $serveur = new ServeurEspion(fn () => ResultatInjection::accepte('id'));
    $m = new MessageAEnvoyer($this->ws, $a, 'from@example.test', 'S', 'C', 'k', essaiTemoin: true);
    $remettre = fn () => WorkspaceContext::run($this->ws, fn () => app(PorteTemoins::class)->remettre($m, fn () => $serveur->injecter($m)));
    expect($remettre()->accepte)->toBeTrue()->and($serveur->appels)->toBe(1); // témoin : la porte s'ouvre
    $casser($this->ws, $a);
    expect($remettre)->toThrow(EnvoiRefuse::class, $dit)->and($serveur->appels)->toBe(1);
})->with([
    'tout arrêter' => ['Tout arrêter', fn ($ws) => (new DepotSocleDb)->armerToutArreter($ws, 'test')],
    'sorti des témoins sans feu vert en vigueur' => ['mode témoins éteint', fn ($ws) => [AccordFeuVert::sortirDesTemoins($ws), AccordFeuVert::poser($ws, 'retire')]],
    'témoin retiré' => ['hors de la liste', fn ($ws) => DB::table('envoi_temoins')->where('workspace_id', $ws)->where('fournisseur', 'gmail')->delete()],
    'opposition' => ['Opposition', fn ($ws, $a) => ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte($a), ListeSuppression::MANUEL, 'test')],
    'fiche du CRM' => ['fiche du CRM', fn ($ws, $a) => DoublonsFixtures::fiche($ws, 'ZZ Entreprise', ['email_generic' => $a])],
    'contrôle illisible' => ['Lecture impossible', fn () => DB::connection()->beforeExecuting(fn (string $sql) => str_contains($sql, 'commerciaux_collectes') ? throw new RuntimeException('base en panne') : null)],
]);

test('un quota de chauffe épuisé par des envois ordinaires ne prive pas les témoins de leur essai', function () {
    $depot = new DepotChauffe;
    $depot->incrementer($this->ws, $depot->boiteId($this->ws, 'contact@' . EspaceTemoins::domaine($this->ws)), JourEnvoi::de(), 'autre', 'envoyes', 200);
    [$code, $sortie] = etLancer($this->ws);
    expect($code)->toBe(0, $sortie)->and($this->recus)->toHaveCount(6);
});

// ── Refus et pannes du serveur ───────────────────────────────────────────────

test('un garde-fou de la passerelle est rendu tel quel : rien n’est contourné, la place est rendue, on peut relancer', function () {
    $this->reponse = fn () => [422, ['erreur' => 'lien_interdit']];
    [$code, $sortie] = etLancer($this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('garde-fou')->and(etPlaces($this->ws))->toBe(0);
    $this->reponse = fn () => null;
    expect(etLancer($this->ws)[0])->toBe(0);
});

test('issue incertaine : jamais renvoyé, place gardée, et le message reste reconnu par la relève', function () {
    $this->reponse = fn (string $a) => $a === EspaceTemoins::adresse('gmail') ? [504, ['erreur' => 'issue_inconnue']] : null;
    [$code, $sortie] = etLancer($this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain('issue incertaine')->and($this->recus)->toHaveCount(6);
    expect(etLancer($this->ws)[1])->toContain('issue incertaine')->and($this->recus)->toHaveCount(6)->and(etPlaces($this->ws))->toBe(6)
        ->and(DB::table('envoi_messages_envoyes')->where('workspace_id', $this->ws)->count())->toBe(6);
});

test('un essai trouvé en indésirables rougit la journée et met en pause, comme tout message', function () {
    etLancer($this->ws);
    $gmail = collect($this->recus)->firstWhere('a', EspaceTemoins::adresse('gmail'));
    preg_match('/^Message-ID: (<[^>]+>)/mi', $gmail['message'], $id);
    $lecteur = new LecteurIndesirablesMemoire(['gmail' => [$id[1]]]);
    $releve = new ReleveTemoins(app(DepotAccesTemoins::class), $lecteur, app(GardeChauffe::class));
    expect($releve->relever($this->ws, now()->toDateTimeImmutable())['indesirables'])->toBe(1)
        ->and(DB::table('envoi_temoins_journees')->where('workspace_id', $this->ws)->sole()->reception)->toBe('indesirables')
        ->and((new DepotChauffe)->domaineEnPause($this->ws, EspaceTemoins::domaine($this->ws)))->not->toBeNull();
});

test('le début de l’appel est noté avant l’injection d’un essai : pendant l’appel, la place ne peut pas être rendue', function () {
    $vus = [];
    $this->reponse = function () use (&$vus) {
        $cle = (string) DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'injection')->orderByDesc('id')->value('cle_idempotence');
        $vus[] = [DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'injection_appel')->where('cle_idempotence', $cle)->count(), (new DepotSocleDb)->libererSansAppel($this->ws, $cle)];

        return null;
    };
    expect(etLancer($this->ws)[0])->toBe(0)->and($vus)->toBe(array_fill(0, 6, [1, false]))->and(etPlaces($this->ws))->toBe(6);
});

test('repère d’appel impossible à écrire, ou place déjà rendue ⇒ l’essai ne part pas', function (string $cas) {
    DB::connection()->beforeExecuting(function (string $sql, array $b) use ($cas): void {
        if ($cas === 'base en panne' && in_array('injection_appel', $b, true)) {
            throw new RuntimeException('base en panne');
        }
        if ($cas === 'place rendue' && str_contains($sql, 'pg_try_advisory_lock(') && ($cle = DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'injection')->orderByDesc('id')->value('cle_idempotence')) !== null) {
            (new DepotSocleDb)->libererSansAppel($this->ws, (string) $cle);
        }
    });
    [$code, $sortie] = etLancer($this->ws);
    expect($code)->toBe(1)->and($sortie)->toContain($cas === 'place rendue' ? 'Réservation reprise' : 'Lecture impossible')->and($this->recus)->toBe([])->and(etPlaces($this->ws))->toBe(0);
})->with(['base en panne', 'place rendue']);

// ── Santé et reprise avant le feu vert ───────────────────────────────────────

test('le battement de santé existe avant le feu vert, sauf si un point est rouge ; des contrôles anciens ne l’arrêtent pas', function () {
    etVieillirListes($this->ws, 60);
    expect(Artisan::call('envoi:sante'))->toBe(0);
    config(['envoi.temoins_releve_actif' => false]);
    expect(Artisan::call('envoi:sante'))->toBe(1);
});

test('« Tout arrêter » se lève avant le feu vert tant que l’espace n’est jamais sorti des témoins ; ensuite, il faut un feu vert', function () {
    Artisan::call('envoi:tout-arreter', ['workspace' => $this->ws, '--auteur' => 'testeur']);
    expect(etLancer($this->ws)[0])->toBe(1)->and($this->recus)->toBe([]);
    expect(Artisan::call('envoi:reprendre', ['workspace' => $this->ws, '--auteur' => 'testeur']))->toBe(0, Artisan::output())->and(etLancer($this->ws)[0])->toBe(0);

    AccordFeuVert::sortirDesTemoins($this->ws);
    AccordFeuVert::poser($this->ws, 'retire');
    (new DepotSocleDb)->rallumerTemoins($this->ws, 'test', 'Retour de test, réf. exemple.', null);
    Artisan::call('envoi:tout-arreter', ['workspace' => $this->ws, '--auteur' => 'testeur']);
    expect(Artisan::call('envoi:reprendre', ['workspace' => $this->ws, '--auteur' => 'testeur']))->toBe(1)->and(Artisan::output())->toContain('feu vert');
});

test('après une restauration, la base peut avoir oublié une sortie des témoins : la reprise exige un feu vert', function () {
    Artisan::call('envoi:tout-arreter', ['workspace' => $this->ws, '--auteur' => 'testeur']);
    $reprendre = fn (): int => Artisan::call('envoi:reprendre', ['workspace' => $this->ws, '--auteur' => 'testeur']);
    (new DepotSocleDb)->journaliser(EspaceTemoins::creer(), 'restauration_rattrapage', 'test'); // un autre espace : sans effet ici
    expect($reprendre())->toBe(0, Artisan::output());
    Artisan::call('envoi:tout-arreter', ['workspace' => $this->ws, '--auteur' => 'testeur']);
    (new DepotSocleDb)->journaliser($this->ws, 'restauration_rattrapage', 'test');
    expect($reprendre())->toBe(1)->and(Artisan::output())->toContain('le feu vert ne permet pas')->and(app(RegistreInjections::class)->enPause($this->ws))->toBeTrue();
});

test('reprise avant le feu vert : refusée si un point est rouge ; le geste `reprise()` seul ne lève rien', function () {
    app(RegistreInjections::class)->fixerPause($this->ws, true);
    WorkspaceContext::run($this->ws, fn () => app('envoi.serveur_interne')->reprise());
    expect(app(RegistreInjections::class)->enPause($this->ws))->toBeTrue();
    config(['envoi.temoins_releve_actif' => false]);
    expect(Artisan::call('envoi:reprendre', ['workspace' => $this->ws, '--auteur' => 'testeur']))->toBe(1)->and(app(RegistreInjections::class)->enPause($this->ws))->toBeTrue();
});

test('auteur obligatoire, jamais une adresse ; espace connu', function (array $options) {
    [$code, $sortie] = etLancer($this->ws, $options);
    expect($code)->toBe(1)->and($sortie)->toContain('Rien n’est envoyé')->and($this->recus)->toBe([]);
})->with([[['--auteur' => ' ']], [['--auteur' => 'a@client.example.test']], [['workspace' => 'x']], [['workspace' => '00000000-0000-4000-8000-000000000001']]]);
