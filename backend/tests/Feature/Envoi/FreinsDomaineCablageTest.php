<?php

use App\Envoi\Chauffe\BudgetChauffe;
use App\Envoi\Chauffe\CompteurRetours;
use App\Envoi\Chauffe\DecisionFrein;
use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\Imap\ClasseRetour;
use App\Envoi\Imap\RecepteurRetoursFreins;
use App\Envoi\Imap\RetourDetecte;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\LecteurIndesirablesMemoire;
use App\Envoi\Temoins\ReleveTemoins;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * ENV-FREINS — le CÂBLAGE de bout en bout, en base réelle : retour reçu -> compteur du domaine -> évaluation -> domaine en pause.
 * Chaque test échoue si un maillon (domaine de l'injection, producteur du signal, mesure, évaluation) est cassé. Aucun envoi.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-10 11:00:00', 'UTC'));
    $this->ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $this->ws, 'name' => 'FreinsCab', 'slug' => 'fc-' . substr($this->ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    AccordFeuVert::sortirDesTemoins($this->ws);
    $this->depot = new DepotChauffe;
    $resolveur = new ResolveurEnMemoire(['example.test' => 'gmail']);
    $this->garde = new GardeChauffe($this->depot, new DepotSocleDb, $resolveur);
    $this->compteur = new CompteurRetours($this->depot, $resolveur, fn () => new DateTimeImmutable('2026-11-10 12:00:00', new DateTimeZone('Europe/Paris')));
    $this->jour = new DateTimeImmutable('2026-11-10 12:00:00', new DateTimeZone('Europe/Paris'));
    $this->garde->battre($this->jour);
    $this->boite = (string) Str::uuid();
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_boites')->insert([
        'id' => $this->boite, 'workspace_id' => $this->ws, 'adresse' => 'contact@a.example.test', 'hote' => 'smtp.example.test',
        'port' => 587, 'chiffrement' => 'starttls', 'identifiants_chiffres' => 'chiffre-de-test',
    ]));
    // `n` envois du domaine a.example.test (chauffe) puis UNE injection réservée avec ce domaine, conclue acceptée.
    $this->semer = function (int $envoyes): string {
        $this->depot->incrementer($this->ws, $this->boite, $this->jour, 'gmail', 'envoyes', $envoyes, BudgetChauffe::RESSOURCE_DOMAINE);
        $id = (string) Str::uuid();
        $socle = new DepotSocleDb;
        $socle->reserverInjection($this->ws, $this->jour, 'cle-' . $id, $this->jour, ['domaine' => 'a.example.test']);
        $socle->concluireInjection($this->ws, $this->jour, 'cle-' . $id, 'acceptee', $id);

        return $id;
    };
    $this->retour = fn (ClasseRetour $classe, string $injection, string $cle, ?string $dsn = null) => (new RecepteurRetoursFreins($this->compteur))
        ->recevoir($this->ws, new RetourDetecte($classe, $injection, 'dest@example.test', null, $cle, null, null, $dsn));
});

afterEach(fn () => Carbon::setTestNow());

test('3 plaintes sur 600 envois : retour compté pour le DOMAINE de l\'injection, évaluation, domaine en pause', function () {
    $id = ($this->semer)(600);
    expect($this->depot->domaineDeLInjection($this->ws, $id))->toBe('a.example.test');
    foreach (['p1', 'p2', 'p3'] as $cle) {
        ($this->retour)(ClasseRetour::Hostile, $id, $cle);
    }
    expect($this->depot->mesuresDomaine($this->ws, 'a.example.test', $this->jour)['plaintes7j'])->toBe(3)
        ->and($this->garde->evaluerDomaines($this->ws, $this->jour))->toBe(['a.example.test'])
        ->and($this->depot->domaineEnPause($this->ws, 'a.example.test'))->toBe(DecisionFrein::DOMAINE_PLAINTES);
});

test('refus 5.7.x : 3 rapports de remise 5.7.1 en 24 h (classés « auto_reponse ») => domaine en pause', function () {
    $id = ($this->semer)(50);
    foreach (['r1', 'r2', 'r3'] as $cle) {
        ($this->retour)(ClasseRetour::AutoReponse, $id, $cle, '5.7.1');
    }
    ($this->retour)(ClasseRetour::AutoReponse, $id, 'ar', null); // une auto-réponse ordinaire ne compte pas
    ($this->retour)(ClasseRetour::AutoReponse, $id, 'r4', '2.0.0'); // un accusé de remise non plus
    expect($this->depot->mesuresDomaine($this->ws, 'a.example.test', $this->jour)['refus57x24h'])->toBe(3)
        ->and($this->garde->evaluerDomaines($this->ws, $this->jour))->toBe(['a.example.test'])
        ->and($this->depot->domaineEnPause($this->ws, 'a.example.test'))->toBe(DecisionFrein::DOMAINE_REFUS_57X);
});

test('STOP : 2 désinscriptions sur 100 envois (> 1 %) => domaine en pause ; un seul comptage par retour rejoué', function () {
    $id = ($this->semer)(100);
    ($this->retour)(ClasseRetour::Desinscription, $id, 's1');
    ($this->retour)(ClasseRetour::Desinscription, $id, 's1'); // rejeu : même clé, compté une fois
    expect($this->depot->mesuresDomaine($this->ws, 'a.example.test', $this->jour)['stop7j'])->toBe(1)
        ->and($this->garde->evaluerDomaines($this->ws, $this->jour))->toBe([]);
    ($this->retour)(ClasseRetour::Desinscription, $id, 's2');
    expect($this->depot->mesuresDomaine($this->ws, 'a.example.test', $this->jour)['stop7j'])->toBe(2)
        ->and($this->garde->evaluerDomaines($this->ws, $this->jour))->toBe(['a.example.test'])
        ->and($this->depot->domaineEnPause($this->ws, 'a.example.test'))->toBe(DecisionFrein::DOMAINE_STOP);
});

test('un retour hors liste n\'est pas compté : domaine sain, aucune pause', function () {
    $id = ($this->semer)(600);
    ($this->retour)(ClasseRetour::ReponseHumaine, $id, 'h1');
    ($this->retour)(ClasseRetour::RebondMou, $id, 'm1');
    expect($this->garde->evaluerDomaines($this->ws, $this->jour))->toBe([]);
});

test('témoin en indésirables : la relève met en pause le DOMAINE d\'envoi du message retrouvé', function () {
    $id = ($this->semer)(10);
    expect($this->garde->indesirableTemoinParInjection($this->ws, $id))->toBeTrue()
        ->and($this->depot->domaineEnPause($this->ws, 'a.example.test'))->toBe(DecisionFrein::DOMAINE_TEMOIN)
        ->and($this->garde->indesirableTemoinParInjection($this->ws, (string) Str::uuid()))->toBeFalse(); // injection sans domaine connu : rien
});

test('relève des témoins de bout en bout : notre message en indésirables => domaine d\'envoi en pause (appelant réel)', function () {
    config(['envoi.cle_empreinte' => 'cle-de-test-seulement']);
    $id = ($this->semer)(10);
    app(DepotAccesTemoins::class)->poser($this->ws, 'gmail', 'temoin@example.test', 'mdp-de-test');
    // La relève ne lit que les accès d'un témoin INSCRIT.
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_temoins')->insert(['workspace_id' => $this->ws, 'fournisseur' => 'gmail', 'empreinte' => (string) EmpreinteTemoin::pourDecision('temoin@example.test')]));
    WorkspaceContext::run($this->ws, function () use ($id) {
        DB::table('envoi_injections_smtp')->insert(['workspace_id' => $this->ws, 'boite_id' => $this->boite, 'id_injection' => $id, 'cle_idempotence' => 'zz-' . $id]);
        DB::table('envoi_messages_envoyes')->insert([
            'workspace_id' => $this->ws, 'message_id_empreinte' => hash('sha256', 'mid:m1@envoi.example.invalid'),
            'id_injection' => $id, 'empreinte_destinataire' => ListeSuppression::empreinte('temoin@example.test'),
        ]);
    });
    $bilan = (new ReleveTemoins(app(DepotAccesTemoins::class), new LecteurIndesirablesMemoire(['gmail' => ['<m1@envoi.example.invalid>']]), $this->garde))
        ->relever($this->ws, now()->toDateTimeImmutable());
    expect($bilan['indesirables'])->toBe(1)->and($bilan['pannes'])->toBe(0)
        ->and($this->depot->domaineEnPause($this->ws, 'a.example.test'))->toBe(DecisionFrein::DOMAINE_TEMOIN);
});
