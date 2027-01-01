<?php

/**
 * Accorder n'est pas continuer. Parcours simulé avec la VRAIE liste de feu vert, la vraie décision, le vrai chef d'orchestre et le
 * vrai aiguilleur ; seul l'adaptateur « kumo » est un double local. Aucun réseau, aucun envoi réel, données fictives (`*.example.test`).
 */

use App\Console\Commands\EnvoiTemoinsReleve;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Contrat\ServeurEnvoi;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\Desinscription\ArretParEntreprise;
use App\Envoi\Desinscription\ArretParEntrepriseAbsent;
use App\Envoi\Desinscription\RetraitEnvoisEnFile;
use App\Envoi\Dns\ControleDnsCommande;
use App\Envoi\Exceptions\EnvoiRefuse;
use App\Envoi\FeuVert\CatalogueManuels;
use App\Envoi\FeuVert\DecisionFeuVert;
use App\Envoi\FeuVert\DepotAttestationServeurReel;
use App\Envoi\FeuVert\DepotPreuves;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\JourEnvoi;
use App\Envoi\ListesNoires\DepotControlesDb;
use App\Envoi\Orchestration\ChefOrchestre;
use App\Envoi\Orchestration\PorteEnvoiReelle;
use App\Envoi\PasserelleLocale;
use App\Envoi\Sante\DepotSante;
use App\Envoi\Sante\SuperviseurSante;
use App\Envoi\Sante\VueSante;
use App\Envoi\Sequence\ComposeurSequence;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Envoi\Sequence\ParametresExpedition;
use App\Envoi\Sequence\Sequenceur;
use App\Envoi\Sequence\SourceExpeditionDb;
use App\Envoi\Serveur\AiguilleurServeurEnvoi;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\HotesTemoins;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const FVC_DOMAINE = 'fvc.example.test';

beforeEach(function () {
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'Fvc', 'slug' => 'fvc-' . substr($this->ws, 0, 8), 'settings' => json_encode(['produits' => ['envoi' => 'actif']]), 'created_at' => now(), 'updated_at' => now()]);
    $this->kumo = new FauxServeurEnvoi;
    // Jour J fixé au lendemain de l'accord (10 h, Paris) : l'accord lit l'horloge de la base, la suite celle du test.
    $this->j = CarbonImmutable::now('Europe/Paris')->addDay()->setTime(10, 0);
});

afterEach(function () {
    Carbon::setTestNow();
    Cache::lock(ChefOrchestre::VERROU)->forceRelease();
    WorkspaceContext::clear();
});

function fvcDns(string $ws, DateTimeInterface $le, bool $pret = true, bool $pause = false, string $domaine = FVC_DOMAINE): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_controles_dns')->insert(['workspace_id' => $ws, 'domaine' => $domaine, 'controle_le' => $le->format('c'), 'pret' => $pret, 'pause' => $pause]));
}

function fvcListe(string $ws, DateTimeInterface $le, string $statut = 'non_liste', bool $pause = false, string $domaine = FVC_DOMAINE): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_controles_listes')->insert(['workspace_id' => $ws, 'type' => 'domaine', 'ressource' => $domaine, 'statut' => $statut, 'zone' => 'z.example.test', 'pause' => $pause, 'controle_le' => $le->format('c')]));
}

function fvcBattement(string $ws, DateTimeInterface $le): void
{
    WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->insert(['workspace_id' => $ws, 'commande' => 'evaluation_freins', 'auteur' => 'freins', 'details' => '{}', 'jour' => $le->format('Y-m-d')]));
}

/** Tout est vraiment vert (aucune liste simulée) : réglages de test, preuves déposées après l'attestation, contrôles à l'instant. */
function fvcToutVert(string $ws): void
{
    config([
        'envoi.cle_desinscription' => str_repeat('a', 40), 'envoi.desinscription_hote' => 'app',
        'envoi.desinscription_hotes' => ['app' => 'https://app.example.test', 'api' => 'https://api.example.test'],
        'envoi.releve_actif' => true, 'envoi.sante.actif' => true, 'envoi.temoins_releve_actif' => true, 'envoi.cle_empreinte' => 'cle-de-test-seulement',
    ]);
    $s = new Schedule;
    $s->command('envoi:evaluer-freins')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
    $s->command(EnvoiTemoinsReleve::SIGNATURE_PLANIFIEE)->everyFifteenMinutes();
    app()->instance(Schedule::class, $s);
    app()->instance(RetraitEnvoisEnFile::class, Mockery::mock(RetraitEnvoisEnFile::class));
    app()->instance(ArretParEntreprise::class, Mockery::mock(ArretParEntreprise::class));
    foreach (array_keys(HotesTemoins::LISTE) as $i => $f) {
        app(DepotAccesTemoins::class)->poser($ws, $f, 'temoin' . $i . '@example.test', 'mot-de-passe-de-test-' . $i);
    }
    WorkspaceContext::run($ws, function () use ($ws): void {
        DB::table('envoi_drapeaux')->insert(['workspace_id' => $ws]);
        DB::table('envoi_essais_blanc')->insert(['workspace_id' => $ws, 'auteur' => 'test', 'debut' => now()->subHour(), 'fin' => now()->subMinutes(30), 'reussi' => true, 'etapes' => '[]']);
        $ip = (string) Str::uuid();
        DB::table('envoi_ips')->insert(['id' => $ip, 'workspace_id' => $ws, 'ref' => '192.0.2.10', 'flux' => 'prospection', 'auteur' => 'test']);
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => FVC_DOMAINE, 'achete_le' => '2026-01-01', 'flux' => 'prospection', 'ip_id' => $ip]);
        DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, FVC_DOMAINE, 'kumo', 'test']);
        foreach (DepotSocleDb::FOURNISSEURS_TEMOINS as $i => $f) {
            DB::table('envoi_temoins')->insert(['workspace_id' => $ws, 'empreinte' => str_repeat(dechex($i + 1), 64), 'fournisseur' => $f]);
            foreach ([0, 1, 2] as $recul) {
                DB::table('envoi_temoins_journees')->insert(['workspace_id' => $ws, 'jour' => JourEnvoi::de()->modify("-{$recul} days")->format('Y-m-d'), 'fournisseur' => $f, 'reception' => 'inbox', 'auth_alignee' => true, 'bouton_vu' => true, 'post_effectif' => true, 'auteur' => 'test']);
            }
        }
        DB::statement("INSERT INTO envoi_attestations_serveur_reel (workspace_id, geste, auteur, motif, le) VALUES (?, 'atteste', 'test', 'Serveur fictif de test', now() - interval '1 hour')", [$ws]);
    });
    AccordFeuVert::lierEtProuver($ws);
    foreach (CatalogueManuels::codesManuels() as $code) {
        app(DepotPreuves::class)->ajouter($ws, $code, 'Preuve de test, réf. exemple-01', 'test');
    }
    fvcDns($ws, now());
    fvcListe($ws, now());
    fvcBattement($ws, JourEnvoi::de());
}

function fvcAccorder(string $ws, string $decision = 'accorde'): int
{
    $liste = app(ListeFeuVert::class);

    return app(DecisionFeuVert::class)->decider($ws, $decision, 'Décision de test après relecture, réf. exemple-01.', 'test', $liste->empreinte($ws, $liste->points($ws)))['statut'];
}

/** Contrôles tels que le planificateur les écrit ce jour-là : DNS à 5 h 45, listes réécrites depuis moins d'une heure, freins évalués. */
function fvcRoutine(string $ws, CarbonImmutable $instant): void
{
    fvcDns($ws, $instant->setTime(5, 45));
    fvcListe($ws, $instant->subMinutes(55));
    fvcBattement($ws, $instant);
    AccordFeuVert::prouverLectures($ws, le: $instant); // la relève du jour
}

/**
 * Un cycle à $instant, porte ouverte : le chef choisit l'espace, puis la passerelle et l'aiguilleur injectent vers un vrai destinataire (fictif).
 *
 * @return array{bilan: array<string, int|string|bool>, injecte: ?string}
 */
function fvcCycle(object $t, CarbonImmutable $instant): array
{
    Carbon::setTestNow($instant);
    config(['envoi.reel_actif' => true]);
    $ws = $t->ws;
    $porte = app(PorteEnvoiReelle::class);
    $aig = new AiguilleurServeurEnvoi(new FauxServeurEnvoi, ['kumo' => fn (): ServeurEnvoi => $t->kumo], fn (): bool => $porte->ouverte(), fn (): ListeFeuVert => app(ListeFeuVert::class));
    $passerelle = new PasserelleLocale($aig, new DepotSocleDb, true, 300, null, $ws, 300, fn () => WorkspaceContext::current());
    $corps = 'From: from@' . FVC_DOMAINE . "\r\nList-Unsubscribe: <https://d." . FVC_DOMAINE . '/u/abc>, <mailto:u@' . FVC_DOMAINE . ">\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\nSubject: Sujet\r\n\r\nCorps";
    $injecter = function () use ($passerelle, $ws, $corps): string {
        try {
            $r = $passerelle->injecter(new MessageAEnvoyer($ws, 'dest@client.example.test', 'from@' . FVC_DOMAINE, 'Sujet', $corps, (string) Str::uuid()));

            return $r->accepte ? 'accepte' : 'reporte';
        } catch (EnvoiRefuse $e) {
            return ($e->estAttente() ? 'attente : ' : 'refus : ') . $e->getMessage();
        }
    };
    $bilan = (new ChefOrchestre($porte, new DepotSocleDb, app(ListeFeuVert::class), fn (): Sequenceur => new Sequenceur($passerelle, new LecteurFicheDb, Mockery::mock(ComposeurSequence::class), new ParametresExpedition(FVC_DOMAINE, 'from@' . FVC_DOMAINE, 'ZZ'))))->cycle();
    // L'aiguilleur est interrogé même si le chef a sauté l'espace : les deux verrous sont prouvés séparément.
    $issue = WorkspaceContext::run($ws, $injecter);

    return ['bilan' => $bilan, 'injecte' => $issue];
}

/** Accord réel, puis sortie du mode témoins par la commande locale. */
function fvcOuvrir(string $ws): void
{
    fvcToutVert($ws);
    expect(fvcAccorder($ws))->toBe(200)->and(Artisan::call('envoi:temoins-off', ['workspace' => $ws, '--auteur' => 'test']))->toBe(0);
}

test('parcours complet : accorder, sortir des témoins, puis cycles 16 minutes après le contrôle DNS, à J et à J+1', function () {
    fvcOuvrir($this->ws);

    $matin = $this->j->setTime(6, 1); // 16 minutes après le contrôle de 5 h 45
    AccordFeuVert::domaineProuve($this->ws, FVC_DOMAINE, $this->j); // l'essai du domaine, arrivé chez les six témoins : vaut jusqu'à J+3
    foreach ([$matin, $this->j, $this->j->addDay()] as $n => $instant) {
        if ($instant !== $this->j) {
            fvcRoutine($this->ws, $instant);
        } else {
            fvcListe($this->ws, $instant->subMinutes(55));
        }
        $r = fvcCycle($this, $instant);
        expect($r['bilan']['traites'])->toBe(1)->and($r['bilan']['erreurs'])->toBe(0)->and($r['injecte'])->toBe('accepte')->and($this->kumo->appels)->toBe($n + 1);
    }
    // Témoin : à J+1 les conditions pour ACCORDER, elles, sont bien rouges, et l'accord reste refusé.
    $rouges = array_map(fn ($p) => $p->code, array_filter(app(ListeFeuVert::class)->points($this->ws), fn ($p) => $p->bloquant));
    expect($rouges)->toContain('auto.mode_temoins_vrai', 'auto.temoins_3_jours')->and(fvcAccorder($this->ws))->toBe(409);
});

test('avant la sortie des témoins, un vrai destinataire reste refusé même feu vert accordé', function () {
    fvcToutVert($this->ws);
    expect(fvcAccorder($this->ws))->toBe(200);
    fvcRoutine($this->ws, $this->j);

    $r = fvcCycle($this, $this->j);

    expect($r['bilan']['traites'])->toBe(1)->and($r['injecte'])->not->toBe('accepte')->and($this->kumo->appels)->toBe(0);
});

test('clé DKIM restée sans suite, puis mise en service et essai refaits : l’ancien accord arrête seul le chef et l’aiguilleur', function () {
    fvcOuvrir($this->ws);
    fvcRoutine($this->ws, $this->j);
    // Demandée après l'accord, jamais reçue : le CRM est tombé. Tout est ensuite refait, sauf l'accord.
    WorkspaceContext::run($this->ws, function (): void {
        $le = fn (int $minutes): string => $this->j->subMinutes($minutes)->format('c');
        DB::table('envoi_journal_commandes')->insert(['workspace_id' => $this->ws, 'commande' => ListeFeuVert::DKIM_DEMANDEE, 'auteur' => 'test', 'details' => '{"tentative":"essai"}', 'jour' => $this->j->format('Y-m-d'), 'cree_le' => $le(50)]);
        DB::table('envoi_feu_vert_preuves')->insert(['workspace_id' => $this->ws, 'code' => ListeFeuVert::POINT_DKIM_POSEE, 'preuve' => 'Clé en service, preuve fictive', 'auteur' => 'test', 'fait' => true, 'cree_le' => $le(40)]);
        DB::table('envoi_essais_blanc')->insert(['workspace_id' => $this->ws, 'auteur' => 'test', 'debut' => $le(30), 'fin' => $le(20), 'reussi' => true, 'etapes' => '[]']);
    });
    Carbon::setTestNow($this->j);
    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toBe(['feu_vert_anterieur_a_la_cle_dkim']);
    $r = fvcCycle($this, $this->j);
    expect($r['bilan']['traites'])->toBe(0)->and($r['injecte'])->toStartWith('attente')->and($this->kumo->appels)->toBe(0);
});

test('chaque frein arrête le chef ET l’aiguilleur, seul', function (string|array $motif, Closure $casser) {
    fvcOuvrir($this->ws);
    fvcRoutine($this->ws, $this->j);
    Carbon::setTestNow($this->j);
    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toBe([]); // témoin : tout continue avant la casse
    $retour = $casser($this->ws, $this->j);
    $instant = $retour instanceof CarbonImmutable ? $retour : $this->j;
    Carbon::setTestNow($instant);
    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toBe((array) $motif);

    $r = fvcCycle($this, $instant);

    expect($r['bilan']['traites'])->toBe(0)->and($r['injecte'])->not->toBe('accepte')->and($this->kumo->appels)->toBe(0);
})->with([
    'feu vert retiré' => ['feu_vert_non_accorde', fn ($ws) => fvcAccorder($ws, 'retire')],
    'arrêt général' => ['arret_general', function ($ws): void {
        (new DepotSocleDb)->armerToutArreter($ws, 'test');
    }],
    'DNS pas prêt' => ['auto.domaines_prets', function ($ws, $j): void {
        fvcAutreDomaine($ws, $j);
        fvcDns($ws, $j, false, false, 'autre.example.test');
    }],
    'DNS en pause' => ['auto.domaines_prets', function ($ws, $j): void {
        fvcAutreDomaine($ws, $j);
        fvcDns($ws, $j, true, true, 'autre.example.test');
    }],
    'DNS du domaine réel daté de la veille' => ['auto.adaptateurs_domaines', function ($ws, $j): CarbonImmutable {
        fvcListe($ws, $j->addDay()->setTime(0, 10));

        return $j->addDay()->setTime(0, 20); // 18 h 35 après le contrôle : la règle « du jour » joue seule
    }],
    'DNS de plus de 26 heures' => ['controles_dns_anciens', fn ($ws, $j) => fvcAutreDomaine($ws, $j, $j->subHours(26)->subMinute())],
    'DNS daté du futur' => ['controles_dns_anciens', fn ($ws, $j) => fvcAutreDomaine($ws, $j, $j->addMinutes(6))],
    'domaine jamais contrôlé (DNS)' => [['controles_dns_anciens', 'auto.domaines_prets'], fn ($ws, $j) => fvcAutreDomaine($ws, $j, null)],
    'domaine listé' => ['auto.listes_noires', fn ($ws, $j) => fvcListe($ws, $j, 'liste')],
    'liste non fiable' => ['auto.listes_noires', fn ($ws, $j) => fvcListe($ws, $j, 'non_fiable')],
    'liste en pause' => ['auto.listes_noires', fn ($ws, $j) => fvcListe($ws, $j, 'non_liste', true)],
    'listes de plus de 75 minutes' => ['controles_listes_anciens', fn ($ws, $j) => $j->addMinutes(21)],
    'IP déclarée jamais contrôlée (listes)' => ['controles_listes_anciens', function ($ws): void {
        config(['envoi.listes_noires.ips' => ['192.0.2.10@' . strtoupper($ws)]]);
    }],
    'supervision éteinte' => ['auto.supervision_k15', fn () => config(['envoi.sante.actif' => false])],
    'relève éteinte' => ['auto.releve_imap', fn () => config(['envoi.releve_actif' => false])],
    'désinscription sans clé' => ['auto.cle_desinscription', fn () => config(['envoi.cle_desinscription' => ''])],
    'désinscription sans hôte' => ['auto.hotes_desinscription', fn () => config(['envoi.desinscription_hotes' => ['app' => '', 'api' => '']])],
    'arrêt par entreprise absent' => ['auto.arret_entreprise', fn () => app()->instance(ArretParEntreprise::class, new ArretParEntrepriseAbsent)],
    'frein témoins débranché' => ['auto.frein_temoins_branche', fn () => config(['envoi.temoins_releve_actif' => false])],
    'freins plus évalués' => ['auto.frein_reponses_baisse', function ($ws, $j): CarbonImmutable {
        fvcDns($ws, $j->addDays(2)->setTime(5, 45));
        fvcListe($ws, $j->addDays(2)->setTime(9, 30));
        AccordFeuVert::prouverLectures($ws, le: $j->addDays(2));

        return $j->addDays(2);
    }],
    'flux non séparés' => ['auto.separation_lettre_prospection', fn ($ws) => WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $ws)->update(['ip_id' => null]))],
    'essai à blanc de plus de 7 jours' => ['auto.essai_a_blanc_recent', function ($ws, $j): CarbonImmutable {
        fvcRoutine($ws, $j->addDays(8));

        return $j->addDays(8);
    }],
    'preuve humaine annulée' => ['manuel.port25', function ($ws): void {
        WorkspaceContext::run($ws, fn () => DB::table('envoi_feu_vert_preuves')->insert(['workspace_id' => $ws, 'code' => 'manuel.port25', 'preuve' => 'annulée', 'auteur' => 'test', 'fait' => false]));
    }],
]);

/** Autre domaine (adaptateur « faux »), SEUL en service (le premier est mis à l'écart), sain sauf ce que le cas change : isole chaque contrôle de la règle « du jour ». */
function fvcAutreDomaine(string $ws, CarbonImmutable $j, CarbonImmutable|false|null $dns = false): void
{
    WorkspaceContext::run($ws, function () use ($ws): void {
        $ip = DB::table('envoi_ips')->where('workspace_id', $ws)->value('id');
        DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'autre.example.test', 'achete_le' => '2026-01-01', 'flux' => 'prospection', 'ip_id' => $ip]);
    });
    fvcEcart($ws, FVC_DOMAINE);
    fvcListe($ws, $j->subMinutes(5), 'non_liste', false, 'autre.example.test');
    if ($dns instanceof CarbonImmutable) {
        fvcDns($ws, $dns, true, false, 'autre.example.test');
    }
}

test('attestation du serveur retirée : arrêt', function () {
    fvcOuvrir($this->ws);
    fvcRoutine($this->ws, $this->j);
    app(DepotAttestationServeurReel::class)->inscrire($this->ws, DepotAttestationServeurReel::RETIRE, 'test', 'Serveur fictif retiré');

    $r = fvcCycle($this, $this->j);

    expect($r['bilan']['traites'])->toBe(0)->and($r['injecte'])->toContain('feu_vert_non_accorde')->and($this->kumo->appels)->toBe(0);
});

test('lecture impossible : espace en erreur pour le chef, attente (jamais « issue incertaine ») pour l’aiguilleur', function () {
    fvcOuvrir($this->ws);
    fvcRoutine($this->ws, $this->j);
    app()->instance(DepotSante::class, Mockery::mock(DepotSante::class)->shouldReceive('controlesDns')->andThrow(new RuntimeException('panne simulée'))->getMock());

    $r = fvcCycle($this, $this->j);

    expect($r['bilan']['traites'])->toBe(0)->and($r['bilan']['erreurs'])->toBe(1)->and($r['injecte'])->toStartWith('attente : ')->and($this->kumo->appels)->toBe(0);
});

test('drapeaux absents, ou témoins éteints sans lien avec le feu vert en vigueur : arrêt', function () {
    fvcToutVert($this->ws);
    expect(fvcAccorder($this->ws))->toBe(200);
    fvcRoutine($this->ws, $this->j);
    Carbon::setTestNow($this->j);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test'); // sans décision : ni la commande ni un feu vert
    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toBe(['temoins_eteints_sans_feu_vert']);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test', 999999999); // autre décision
    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toBe(['temoins_eteints_sans_feu_vert']);
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_drapeaux')->where('workspace_id', $this->ws)->delete());
    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toBe(['drapeaux_absents']);
});

test('la DERNIÈRE sortie des témoins fait foi, jamais une plus ancienne', function () {
    fvcToutVert($this->ws);
    expect(fvcAccorder($this->ws))->toBe(200);
    $decision = app(ListeFeuVert::class)->derniereDecision($this->ws)['id'];
    fvcRoutine($this->ws, $this->j);
    Carbon::setTestNow($this->j);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test', $decision - 1);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test', $decision);
    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toBe([]);
    (new DepotSocleDb)->eteindreTemoins($this->ws, 'test', $decision - 1);
    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toBe(['temoins_eteints_sans_feu_vert']);
});

test('envoi:temoins-off est refusée sans feu vert accordé (aucune décision, retiré, espace invalide) et n’écrit rien', function (string $cas) {
    if ($cas === 'retire') {
        AccordFeuVert::poser($this->ws);
        AccordFeuVert::poser($this->ws, 'retire');
    }

    expect(Artisan::call('envoi:temoins-off', ['workspace' => $cas === 'invalide' ? 'pas-un-uuid' : $this->ws, '--auteur' => 'test']))->not->toBe(0)
        ->and((new DepotSocleDb)->modeTemoins($this->ws))->toBeTrue()
        ->and(DB::table('envoi_journal_commandes')->where('commande', 'temoins_off')->count())->toBe(0);
})->with(['aucune', 'retire', 'invalide']);

test('envoi:temoins-off journalise la décision qui l’autorise', function () {
    $id = AccordFeuVert::poser($this->ws);
    AccordFeuVert::temoinsVerts($this->ws);

    expect(Artisan::call('envoi:temoins-off', ['workspace' => $this->ws, '--auteur' => 'test']))->toBe(0);

    $l = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'temoins_off')->sole());
    expect(json_decode($l->details, true))->toBe(['decision' => $id])->and($l->auteur)->toBe('test')->and((new DepotSocleDb)->modeTemoins($this->ws))->toBeFalse();
});

test('les âges maximaux suivent la planification réelle : un passage manqué au plus, jamais deux', function () {
    $dns = array_values(array_filter(app(Schedule::class)->events(), fn ($e) => str_contains((string) $e->command, ControleDnsCommande::SIGNATURE_PLANIFIEE)));
    expect($dns)->toHaveCount(1);
    $cron = new CronExpression($dns[0]->expression);
    $un = $cron->getNextRunDate('2026-11-10 12:00:00');
    $deux = $cron->getNextRunDate($un);
    $ecart = $deux->getTimestamp() - $un->getTimestamp();
    $reecriture = (new ReflectionClassConstant(DepotControlesDb::class, 'RAFRAICHISSEMENT_S'))->getValue();
    expect(ListeFeuVert::CONTINUER_DNS_SECONDES)->toBeGreaterThan($ecart + 3600)->toBeLessThan(2 * $ecart) // + 1 h : passage à l'heure d'hiver
        ->and(ListeFeuVert::CONTINUER_LISTES_SECONDES)->toBeGreaterThan($reecriture + 60)->toBeLessThan(2 * $reecriture)
        ->and(ListeFeuVert::BATTERIE_FRAICHEUR_SECONDES)->toBe(900); // accorder : inchangé
});

test('aucun domaine d’envoi : rien n’est contrôlé, donc rien ne continue', function () {
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_drapeaux')->insert(['workspace_id' => $this->ws]));
    AccordFeuVert::poser($this->ws);

    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toContain('controles_dns_anciens', 'controles_listes_anciens');
});

// ── Un domaine en défaut n'arrête que lui ────────────────────────────────────

function fvcNom(int $n): string
{
    return "d{$n}.example.test";
}

/** Domaines 2 à $total, chacun sur sa propre IP et relié au serveur, contrôlés à $j et essayés aux témoins comme le premier. */
function fvcDixDomaines(string $ws, CarbonImmutable $j, int $total = 10): void
{
    AccordFeuVert::domaineProuve($ws, FVC_DOMAINE, $j);
    foreach (range(2, $total) as $n) {
        WorkspaceContext::run($ws, function () use ($ws, $n): void {
            $ip = (string) Str::uuid();
            DB::table('envoi_ips')->insert(['id' => $ip, 'workspace_id' => $ws, 'ref' => '192.0.2.' . (10 + $n), 'flux' => 'prospection', 'auteur' => 'test']);
            DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => fvcNom($n), 'achete_le' => '2026-01-01', 'flux' => 'prospection', 'ip_id' => $ip]);
            DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, fvcNom($n), 'kumo', 'test']);
        });
        fvcDns($ws, $j->setTime(5, 45), domaine: fvcNom($n));
        fvcListe($ws, $j->subMinutes(55), domaine: fvcNom($n));
        AccordFeuVert::domaineProuve($ws, fvcNom($n), $j);
    }
}

/** Demande réelle à l'aiguilleur, un message par domaine : les domaines dont le message part vraiment. @return list<string> */
function fvcPartent(object $t, int $total = 10, bool $essai = false): array
{
    config(['envoi.reel_actif' => true]);
    $aig = new AiguilleurServeurEnvoi(new FauxServeurEnvoi, ['kumo' => fn (): ServeurEnvoi => $t->kumo], fn (): bool => true, fn (): ListeFeuVert => app(ListeFeuVert::class));
    $partis = [];
    foreach ([FVC_DOMAINE, ...array_map(fvcNom(...), range(2, $total))] as $d) {
        $corps = "From: from@{$d}\r\nList-Unsubscribe: <https://d.{$d}/u/abc>, <mailto:u@{$d}>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\nSubject: Sujet\r\n\r\nCorps";
        try {
            WorkspaceContext::run($t->ws, fn () => $aig->injecter(new MessageAEnvoyer($t->ws, 'dest@client.example.test', "from@{$d}", 'Sujet', $corps, (string) Str::uuid(), essaiTemoin: $essai)));
            $partis[] = $d;
        } catch (EnvoiRefuse $e) {
            expect($e->estAttente())->toBeTrue(); // report sans compteur : personne n'est perdu
        }
    }

    return $partis;
}

function fvcEcart(string $ws, string $domaine, bool $remettre = false): int
{
    return Artisan::call('envoi:domaine-ecart', ['workspace' => $ws, 'domaine' => $domaine, '--remettre' => $remettre, '--auteur' => 'test', '--motif' => 'essai']);
}

function fvcTous(int $sauf = 0): array
{
    return array_values(array_diff([FVC_DOMAINE, ...array_map(fvcNom(...), range(2, 10))], [$sauf === 1 ? FVC_DOMAINE : fvcNom($sauf)]));
}

test('dix domaines, un en défaut : neuf partent, lui seul attend', function (Closure $casser) {
    fvcOuvrir($this->ws);
    fvcRoutine($this->ws, $this->j);
    fvcDixDomaines($this->ws, $this->j);
    Carbon::setTestNow($this->j);
    expect(fvcPartent($this))->toBe(fvcTous()); // témoin : les dix partent

    $casser($this->ws, $this->j);

    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toBe([])->and(fvcPartent($this))->toBe(fvcTous(7));
    expect(fvcCycle($this, $this->j)['bilan']['traites'])->toBe(1); // le chef d'orchestre sert encore l'espace
})->with([
    'DNS pas prêt' => [fn ($ws, $j) => fvcDns($ws, $j, false, domaine: fvcNom(7))],
    'DNS en pause' => [fn ($ws, $j) => fvcDns($ws, $j, true, true, fvcNom(7))],
    'DNS daté du futur' => [fn ($ws, $j) => fvcDns($ws, $j->addMinutes(6), domaine: fvcNom(7))],
    'jamais contrôlé' => [fn ($ws) => WorkspaceContext::run($ws, fn () => DB::statement("SET LOCAL session_replication_role = 'replica'") && DB::table('envoi_controles_dns')->where('domaine', fvcNom(7))->delete())],
    'sur liste noire' => [fn ($ws, $j) => fvcListe($ws, $j, 'liste', true, fvcNom(7))],
    'liste non fiable' => [fn ($ws, $j) => fvcListe($ws, $j, 'non_fiable', false, fvcNom(7))],
    'listes contrôlées il y a trop longtemps' => [fn ($ws, $j) => fvcListe($ws, $j->subMinutes(76), domaine: fvcNom(7))],
    'sans adresse d’envoi' => [fn ($ws) => WorkspaceContext::run($ws, fn () => DB::table('envoi_domaines')->where('nom', fvcNom(7))->update(['ip_id' => null]))],
    'adresse d’envoi retirée' => [fn ($ws) => WorkspaceContext::run($ws, fn () => DB::table('envoi_ips')->where('ref', '192.0.2.17')->update(['retiree_le' => now()]))],
    'mis à l’écart' => [fn ($ws) => fvcEcart($ws, fvcNom(7))],
    'secours, resté sur le faux serveur et pas prêt' => [function ($ws, $j): void {
        WorkspaceContext::run($ws, fn () => DB::selectOne('SELECT envoi_domaine_adaptateur_changer(?, ?, ?, ?)', [$ws, fvcNom(7), 'faux', 'test']));
        fvcDns($ws, $j, false, domaine: fvcNom(7));
    }],
]);

test('zéro domaine bon : rien ne part, même si chaque contrôle est bon quelque part', function () {
    fvcOuvrir($this->ws);
    fvcRoutine($this->ws, $this->j);
    fvcDixDomaines($this->ws, $this->j);
    Carbon::setTestNow($this->j);
    foreach ([FVC_DOMAINE, ...array_map(fvcNom(...), range(2, 10))] as $n => $d) {
        $n % 2 === 0 ? fvcDns($this->ws, $this->j, false, domaine: $d) : fvcListe($this->ws, $this->j, 'liste', true, $d);
    }

    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toContain('auto.domaines_prets', 'auto.listes_noires')
        ->and(fvcPartent($this))->toBe([])->and(fvcCycle($this, $this->j)['bilan']['traites'])->toBe(0);
});

test('un défaut de tout l’espace arrête les dix domaines', function (Closure $casser) {
    fvcOuvrir($this->ws);
    fvcRoutine($this->ws, $this->j);
    fvcDixDomaines($this->ws, $this->j);
    Carbon::setTestNow($this->j);
    $casser($this->ws, $this->j);

    expect(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->not->toBe([])->and(fvcPartent($this))->toBe([]);
})->with([
    'arrêt général' => [fn ($ws) => (new DepotSocleDb)->armerToutArreter($ws, 'test')],
    'feu vert retiré' => [fn ($ws) => fvcAccorder($ws, 'retire')],
    'désinscription sans clé' => [fn () => config(['envoi.cle_desinscription' => ''])],
    'adresse d’envoi déclarée sur liste noire' => [function ($ws, $j): void {
        config(['envoi.listes_noires.ips' => ['192.0.2.10@' . $ws]]);
        WorkspaceContext::run($ws, fn () => DB::table('envoi_controles_listes')->insert(['workspace_id' => $ws, 'type' => 'ip', 'ressource' => '192.0.2.10', 'statut' => 'liste', 'zone' => 'z.example.test', 'pause' => true, 'controle_le' => $j->format('c')]));
    }],
]);

test('accorder : un domaine en défaut ne bloque pas les autres ; aucun bon, l’accord est refusé', function () {
    fvcToutVert($this->ws);
    fvcDixDomaines($this->ws, CarbonImmutable::now('Europe/Paris'), 3);
    foreach ([2, 3] as $n) { // contrôles à l'instant, comme le premier domaine
        fvcDns($this->ws, now(), $n !== 3, domaine: fvcNom($n));
        fvcListe($this->ws, now(), domaine: fvcNom($n));
    }
    expect(fvcAccorder($this->ws))->toBe(200);
    fvcDns($this->ws, now(), false);
    fvcDns($this->ws, now(), false, domaine: fvcNom(2));
    expect(fvcAccorder($this->ws))->toBe(409);
});

test('mise à l’écart : notée, réversible, rien n’est supprimé ; tous à l’écart, rien ne part', function () {
    fvcOuvrir($this->ws);
    fvcRoutine($this->ws, $this->j);
    fvcDixDomaines($this->ws, $this->j);
    Carbon::setTestNow($this->j);
    $lire = fn () => WorkspaceContext::run($this->ws, fn () => DB::table('envoi_domaines')->where('workspace_id', $this->ws)->orderBy('id')->get()->toArray());
    $avant = $lire();
    $lignes = fn (): int => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'domaine_ecart')->count();

    expect(fvcEcart($this->ws, 'inconnu.example.test'))->toBe(1)->and($lignes())->toBe(0);
    expect(fvcEcart($this->ws, strtoupper(fvcNom(4))))->toBe(0)->and(fvcEcart($this->ws, fvcNom(4)))->toBe(0)->and($lignes())->toBe(1);
    expect(fvcPartent($this))->toBe(fvcTous(4));
    // Revenu en défaut pendant sa mise à l'écart : le remettre ne le fait pas partir tant qu'il n'est pas bon.
    fvcDns($this->ws, $this->j, false, domaine: fvcNom(4));
    expect(fvcEcart($this->ws, fvcNom(4), true))->toBe(0)->and(fvcPartent($this))->toBe(fvcTous(4));
    fvcDns($this->ws, $this->j, domaine: fvcNom(4));
    expect(fvcPartent($this))->toBe(fvcTous())->and($lignes())->toBe(2);

    foreach (fvcTous() as $d) {
        fvcEcart($this->ws, $d);
    }
    expect(fvcPartent($this))->toBe([])->and(app(ListeFeuVert::class)->motifsDeNePasContinuer($this->ws))->toContain('auto.domaines_prets')
        ->and($lire())->toEqual($avant);
});

test('écran Santé : un domaine arrêté ne dit pas « envois arrêtés », chaque arrêt est dit en mots simples', function () {
    fvcOuvrir($this->ws);
    fvcRoutine($this->ws, $this->j);
    fvcDixDomaines($this->ws, $this->j);
    Carbon::setTestNow($this->j);
    $vue = fn (): array => app(VueSante::class)->pour($this->ws, $this->j->toDateTimeImmutable());
    $lignes = fn (): array => array_column($vue()['departs_domaines'], null, 'nom');
    fvcEcart($this->ws, fvcNom(3));
    fvcDns($this->ws, $this->j, false, domaine: fvcNom(3)); // à l'écart ET pas prêt : ne pèse plus sur l'état d'ensemble
    $sain = $vue()['feu'];
    fvcDns($this->ws, $this->j, false, domaine: fvcNom(7));
    app(DepotSante::class)->ouvrir($this->ws, SuperviseurSante::ESPACE, 'liste_noire:domaine:' . fvcNom(7), 'critique', 'essai', $this->j->toDateTimeImmutable());

    expect($sain)->not->toBeIn(['rouge', 'ambre'])->and($vue()['feu'])->toBe('ambre')
        ->and($lignes()[FVC_DOMAINE])->toBe(['nom' => FVC_DOMAINE, 'situation' => 'envoie', 'raisons' => []])
        ->and($lignes()[fvcNom(3)])->toBe(['nom' => fvcNom(3), 'situation' => 'a_l_ecart', 'raisons' => ['vous l’avez mis à l’écart', 'ses réglages DNS ne sont pas prêts']])
        ->and($lignes()[fvcNom(7)])->toBe(['nom' => fvcNom(7), 'situation' => 'en_defaut', 'raisons' => ['ses réglages DNS ne sont pas prêts']]);
    foreach (fvcTous() as $d) {
        fvcDns($this->ws, $this->j, false, domaine: $d);
    }
    expect($vue()['feu'])->toBe('rouge');
});

test('sans boîte choisie, l’expédition prend le premier domaine bon ; une campagne liée à un domaine arrêté l’attend', function () {
    fvcOuvrir($this->ws);
    fvcRoutine($this->ws, $this->j);
    fvcDixDomaines($this->ws, $this->j, 3);
    Carbon::setTestNow($this->j);
    WorkspaceContext::run($this->ws, function (): void {
        foreach ([FVC_DOMAINE, fvcNom(2), fvcNom(3)] as $d) {
            DB::table('envoi_boites')->insert(['workspace_id' => $this->ws, 'adresse' => "a@{$d}", 'hote' => 'imap.example.test', 'port' => 587, 'identifiants_chiffres' => 'x', 'etat' => 'active']);
        }
    });
    $prets = fn (): array => app(SourceExpeditionDb::class)->domainesPrets($this->ws, 'prospection');
    expect($prets())->toBe([FVC_DOMAINE, fvcNom(2), fvcNom(3)]);
    fvcEcart($this->ws, FVC_DOMAINE);
    fvcDns($this->ws, $this->j, false, domaine: fvcNom(2));
    expect($prets())->toBe([fvcNom(3), fvcNom(2), FVC_DOMAINE]);

    $ins = (object) ['id' => (string) Str::uuid(), 'sequence_id' => (string) Str::uuid(), 'boite_id' => WorkspaceContext::run($this->ws, fn () => DB::table('envoi_boites')->where('adresse', 'a@' . FVC_DOMAINE)->value('id'))];
    expect(app(SourceExpeditionDb::class)->domainePourInscription($this->ws, $ins, fvcNom(3)))->toBe(['domaine' => FVC_DOMAINE, 'choisi' => true]);
});
