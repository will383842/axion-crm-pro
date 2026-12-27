<?php

/**
 * Audit du jour J, points 1, 4 et 5 : essai à blanc jouable envoi allumé, espace neuf en mode témoins, pause du serveur toujours dite.
 * Aucun réseau, aucun envoi réel : passerelle distante simulée, données fictives (`*.example.test`).
 */

use App\Envoi\Chauffe\DepotChauffe;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\FeuVert\CatalogueManuels;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Liens\GardeLiens;
use App\Envoi\Liens\RefusContenu;
use App\Envoi\Orchestration\EssaiABlanc;
use App\Envoi\Sante\Constat;
use App\Envoi\Sante\EmetteurAlerteSante;
use App\Envoi\Sante\SuperviseurSante;
use App\Envoi\Sante\VueSante;
use App\Envoi\Serveur\Contrat\CommandeurServeur;
use App\Envoi\Serveur\PauseServeur;
use App\Envoi\Simulateur\FauxServeurEnvoi;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\EspaceTemoins;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

beforeEach(function () {
    $this->pki = (string) tempnam(sys_get_temp_dir(), 'jour-j');
    EspaceTemoins::reglages($this->pki);
    config(['envoi.serveur.tolere_transaction_englobante' => true, 'envoi.smtp_tolere_transaction_englobante' => true]); // transaction de RefreshDatabase
    $this->reponse = null;
    EspaceTemoins::serveur(fn () => $this->reponse);
    $this->alertes = new class implements EmetteurAlerteSante
    {
        /** @var list<Constat> */
        public array $recues = [];

        public function alerter(string $workspaceId, string $source, Constat $constat): bool
        {
            $this->recues[] = $constat;

            return true;
        }
    };
    app()->instance(EmetteurAlerteSante::class, $this->alertes);
    $this->ws = EspaceTemoins::creer();
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
    @unlink($this->pki);
});

/** @return array{0: int, 1: string} */
function jjLancer(string $commande, array $options = []): array
{
    WorkspaceContext::clear();
    $code = Artisan::call($commande, $options);

    return [$code, Artisan::output()];
}

/** @return list<Constat> alertes reçues dont le code commence ainsi */
function jjAlertes(object $t, string $debut): array
{
    return array_values(array_filter($t->alertes->recues, fn (Constat $c) => str_starts_with($c->code, $debut)));
}

function jjSuperviser(object $t): void
{
    app(SuperviseurSante::class)->superviser($t->ws, 'srv1', now()->toDateTimeImmutable());
}

/** La supervision a mis l'espace ET son serveur en pause (audit, point 5) ; rend l'identifiant de la pause locale. */
function jjPauseDeSupervision(string $ws): int
{
    $chauffe = app(DepotChauffe::class);
    $chauffe->ouvrirPause($ws, 'sante:serveur_muet:srv1', null, now()->toDateTimeImmutable());
    WorkspaceContext::run($ws, fn () => app(CommandeurServeur::class)->commander($ws, 'srv1', (string) Str::uuid(), 'pause'));

    return (int) $chauffe->pausesActives($ws, now()->toDateTimeImmutable())[0]->id;
}

// ── Point 1 : l'essai à blanc, envoi et liens allumés ────────────────────────

test('l’essai à blanc est vert avec l’envoi, la surveillance et la sonde des liens allumés', function (array $reglages) {
    config($reglages);
    $avant = config('envoi');
    $rapport = app(EssaiABlanc::class)->executer($this->ws, 'test');
    expect($rapport->etapes())->toBe(array_fill_keys(EssaiABlanc::ETAPES, true))->and(config('envoi'))->toBe($avant);
})->with([
    'envoi réel allumé' => [['envoi.reel_actif' => true, 'envoi.liens.surveillance_active' => true, 'envoi.liens.sonde_active' => true]],
    'envoi éteint, contrôle bloquant' => [['envoi.reel_actif' => false, 'envoi.liens.mode' => 'bloquer', 'envoi.liens.surveillance_active' => true, 'envoi.liens.sonde_active' => true]],
    'tout allumé' => [['envoi.reel_actif' => true, 'envoi.liens.mode' => 'bloquer', 'envoi.liens.surveillance_active' => true, 'envoi.liens.sonde_active' => true]],
]);

test('pendant et après l’essai, même interrompu, un vrai espace attend toujours le contrôle de ses liens', function () {
    config(['envoi.liens.surveillance_active' => true, 'envoi.liens.sonde_active' => true]);
    $brut = "From: contact@envoi.example.test\r\nList-Unsubscribe: <https://app.example.test/u/abc>\r\n\r\nCorps";
    $refuse = function () use ($brut): bool {
        try {
            WorkspaceContext::run($this->ws, fn () => (new GardeLiens)->exiger($this->ws, (object) ['id' => 'x', 'empreinte_adresse' => 'x', 'entreprise_id' => 1, 'sequence_id' => (string) Str::uuid()], 2, $brut, 'envoi.example.test', []));

            return false;
        } catch (RefusContenu) {
            return true;
        }
    };
    $pendant = null;
    $essai = new EssaiABlanc(function () use (&$pendant, $refuse): FauxServeurEnvoi {
        $pendant = [$refuse(), config('envoi.liens.surveillance_active'), config('envoi.liens.sonde_active')];

        throw new RuntimeException('essai interrompu');
    });
    expect($refuse())->toBeTrue()->and(fn () => $essai->executer($this->ws, 'test'))->toThrow(RuntimeException::class, 'essai interrompu')
        ->and($pendant)->toBe([true, true, true])->and($refuse())->toBeTrue();
});

test('la dispense de contrôle ne vaut que pour l’espace nommé, et seul l’essai à blanc la demande', function () {
    config(['envoi.liens.surveillance_active' => true, 'envoi.liens.sonde_active' => true]);
    $brut = "From: contact@envoi.example.test\r\nList-Unsubscribe: <https://app.example.test/u/abc>\r\n\r\nCorps";
    $ins = (object) ['id' => 'x', 'empreinte_adresse' => 'x', 'entreprise_id' => 1, 'sequence_id' => (string) Str::uuid()];
    $garde = new GardeLiens(espaceDEssai: (string) Str::uuid());
    expect(fn () => WorkspaceContext::run($this->ws, fn () => $garde->exiger($this->ws, $ins, 2, $brut, 'envoi.example.test', [])))->toThrow(RefusContenu::class);
    // Le contenu reste contrôlé, même dans l'essai : seul l'état des hôtes est ignoré.
    $fictif = (string) Str::uuid();
    expect(fn () => (new GardeLiens(espaceDEssai: $fictif))->exiger($fictif, $ins, 2, $brut . ' https://bit.ly/abc', 'envoi.example.test', []))->toThrow(RefusContenu::class);

    $demandent = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path())) as $f) {
        if ($f->isFile() && preg_match('/new GardeLiens\(\s*[^)\s]/', (string) file_get_contents($f->getPathname())) === 1) {
            $demandent[] = $f->getFilename();
        }
    }
    expect($demandent)->toBe(['EssaiABlanc.php']);
});

test('l’expiration de l’essai à blanc : une alerte la veille, une autre une fois périmé, plus rien après un nouvel essai', function () {
    $poser = fn (Carbon $fin, bool $reussi = true) => DB::table('envoi_essais_blanc')->insert(['workspace_id' => $this->ws, 'auteur' => 'test', 'debut' => $fin->copy()->subMinute(), 'fin' => $fin, 'reussi' => $reussi, 'etapes' => '[]']);
    $codes = fn (): array => array_map(fn (Constat $c) => $c->palier, jjAlertes($this, 'essai_a_blanc'));
    $debut = Carbon::now();
    DB::statement("SET LOCAL session_replication_role = 'replica'"); // table en ajout seul : on ne garde que l'essai daté ici
    DB::table('envoi_essais_blanc')->where('workspace_id', $this->ws)->delete();
    DB::statement("SET LOCAL session_replication_role = 'origin'");
    jjSuperviser($this);
    expect($codes())->toBe([]); // jamais d'essai : rien n'expire, le feu vert le dit déjà

    $poser($debut->copy());
    foreach ([['5 days', []], ['6 days 1 hour', [1]], ['6 days 2 hours', [1]], ['7 days 1 hour', [1, 2]], ['7 days 2 hours', [1, 2]]] as [$delai, $attendu]) {
        Carbon::setTestNow($debut->copy()->add($delai));
        jjSuperviser($this);
        expect($codes())->toBe($attendu, $delai);
    }
    [$veille, $perime] = jjAlertes($this, 'essai_a_blanc');
    expect($veille->detail)->toContain('expire')->toContain('envoi:essai-a-blanc')->and($perime->detail)->toContain('périmé')->toContain('envoi:essai-a-blanc')
        ->and([$veille->gravite, $perime->gravite])->toBe([Constat::ATTENTION, Constat::ATTENTION]);
    expect(array_filter(app(DepotChauffe::class)->pausesActives($this->ws, now()->toDateTimeImmutable()), fn ($p) => str_contains($p->motif, 'essai')))->toBe([]);

    $poser(Carbon::now(), false); // un essai rouge ne renouvelle rien
    jjSuperviser($this);
    expect($codes())->toBe([1, 2]);
    $poser(Carbon::now());
    jjSuperviser($this);
    Carbon::setTestNow(Carbon::now()->addDays(6)->addHours(2));
    jjSuperviser($this);
    expect($codes())->toBe([1, 2, 1]);
});

// ── Point 4 : espace neuf, aucune ligne `envoi_drapeaux` ─────────────────────

test('espace neuf : mode témoins par défaut partout, jamais l’envoi ouvert ; les commandes disent les vrais points rouges', function () {
    DB::table('envoi_drapeaux')->where('workspace_id', $this->ws)->delete();
    $liste = app(ListeFeuVert::class);
    expect((new DepotSocleDb)->modeTemoins($this->ws))->toBeTrue()->and($liste->verrous($this->ws)['mode_temoins'])->toBeTrue()
        ->and($liste->motifsDeNePasContinuer($this->ws))->not->toBe([])->and($liste->motifsDeNePasEcrireAuxTemoins($this->ws))->toContain('auto.mode_temoins_vrai');

    [$code, $sortie] = jjLancer('envoi:sante');
    expect($code)->toBe(1)->and($sortie)->toContain('auto.mode_temoins_vrai')->toContain('envoi:temoins-on');

    [$code, $sortie] = jjLancer('envoi:temoins-envoyer', ['workspace' => $this->ws, '--auteur' => 'testeur']); // aucun battement : la passerelle reporte
    expect($code)->toBe(1)->and($sortie)->toContain('reporté')->toContain('auto.mode_temoins_vrai')->toContain('envoi:temoins-on')->not->toContain('8 h à 19 h');

    // Le geste indiqué suffit : l'essai part, aux témoins seulement.
    expect(jjLancer('envoi:temoins-on', ['workspace' => $this->ws, '--auteur' => 'testeur', '--motif' => 'Première mise en route', '--attente' => 0])[0])->toBe(0)
        ->and(jjLancer('envoi:sante')[0])->toBe(0);
    [$code, $sortie] = jjLancer('envoi:temoins-envoyer', ['workspace' => $this->ws, '--auteur' => 'testeur']);
    expect($code)->toBe(0, $sortie)->and((new DepotSocleDb)->modeTemoins($this->ws))->toBeTrue();
});

test('un essai reporté donne sa vraie raison', function (string $dit, Closure $casser) {
    jjLancer('envoi:sante');
    $casser($this->ws);
    [$code, $sortie] = jjLancer('envoi:temoins-envoyer', ['workspace' => $this->ws, '--auteur' => 'testeur']);
    expect($code)->toBe(1)->and($sortie)->toContain('reporté')->toContain($dit);
    if ($dit !== '8 h à 19 h') {
        expect($sortie)->not->toContain('8 h à 19 h');
    }
})->with([
    'plage horaire' => ['8 h à 19 h', fn () => Carbon::setTestNow(now()->setTime(20, 0))],
    'pause de l’espace' => ['plaintes_arret', fn (string $ws) => app(DepotChauffe::class)->ouvrirPause($ws, 'plaintes_arret', null, now()->toDateTimeImmutable(), 48)],
    'pause du serveur' => ['envoi:reprendre', fn (string $ws) => WorkspaceContext::run($ws, fn () => app(CommandeurServeur::class)->commander($ws, 'srv1', (string) Str::uuid(), 'pause')) && test()->reponse = [503, ['erreur' => 'espace_en_pause']]],
    'santé silencieuse' => ['envoi:sante', fn () => Carbon::setTestNow(now()->addMinutes(16))],
    'plafond' => ['plafond du jour', fn () => config(['envoi.plafond_jour' => 0])],
]);

test('homme mort, essai de la notice : plus de contrôle depuis 15 minutes, le CRM refuse ; le contrôle réussi suivant suffit, sans envoi:reprendre', function () {
    jjLancer('envoi:sante');
    Carbon::setTestNow(now()->addMinutes(16));
    EspaceTemoins::routine($this->ws); // contrôles DNS et listes relancés à la main, comme le dit la notice
    $essai = fn (): array => jjLancer('envoi:temoins-envoyer', ['workspace' => $this->ws, '--auteur' => 'testeur']);

    [$code, $sortie] = $essai();
    expect($code)->toBe(1)->and(substr_count($sortie, 'serveur sans contrôle récent (envoi:sante)'))->toBe(6)
        ->and($sortie)->toContain('reporté')->toContain('0 témoin(s) servi(s) sur 6')->not->toContain('À corriger : ')->not->toContain('en pause')
        ->and((new PauseServeur)->etat($this->ws))->toBe(PauseServeur::NON); // le serveur, lui, n'est pas en pause

    [$code, $sortie] = jjLancer('envoi:sante');
    expect($code)->toBe(0)->and($sortie)->toStartWith('OK')->not->toContain('en pause');
    [$code, $sortie] = $essai();
    expect($code)->toBe(0, $sortie)->and(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'reprise')->count())->toBe(0)
        ->and(CatalogueManuels::POINTS['manuel.homme_mort']['libelle'])->toContain('le CRM refuse')->toContain('n’est pas retenue');
});

// ── Point 5 : la pause du serveur n'est jamais tue, ni levée toute seule ─────

test('après envoi:lever-pause, la commande, envoi:sante et l’écran disent que le serveur est encore en pause ; envoi:reprendre le règle', function () {
    $pause = jjPauseDeSupervision($this->ws);
    [$code, $sortie] = jjLancer('envoi:lever-pause', ['workspace' => $this->ws, 'pause' => $pause, '--auteur' => 'testeur']);
    expect($code)->toBe(0)->and($sortie)->toContain('Pause levée')->toContain('ENCORE en pause')->toContain('envoi:reprendre ' . $this->ws);

    [, $sortie] = jjLancer('envoi:sante');
    expect($sortie)->toContain('serveur d’envoi en pause')->toContain('envoi:reprendre ' . $this->ws);
    $ecran = app(VueSante::class)->pour($this->ws, now()->toDateTimeImmutable());
    expect($ecran['serveur_en_pause'])->toBe('oui')->and($ecran['feu'])->toBe('rouge')->and($ecran['pauses'])->toBe([]);

    // Rien n'a repris le serveur tout seul.
    expect(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'reprise')->whereNotNull('commande_id')->count())->toBe(0);
    [$code, $sortie] = jjLancer('envoi:reprendre', ['workspace' => $this->ws, '--auteur' => 'testeur']);
    expect($code)->toBe(0, $sortie)->and(app(VueSante::class)->pour($this->ws, now()->toDateTimeImmutable())['serveur_en_pause'])->toBe('non')
        ->and(jjLancer('envoi:sante')[1])->not->toContain('en pause');
});

test('envoi:lever-pause nomme les pauses qui restent ; sans pause du serveur, il ne parle pas de lui', function () {
    $chauffe = app(DepotChauffe::class);
    $chauffe->ouvrirPause($this->ws, 'plaintes_arret', null, now()->toDateTimeImmutable());
    $chauffe->ouvrirPause($this->ws, 'reponses_non_traitees', null, now()->toDateTimeImmutable());
    $ids = array_map(fn ($p) => (int) $p->id, $chauffe->pausesActives($this->ws, now()->toDateTimeImmutable()));
    $lever = fn (int $id): string => jjLancer('envoi:lever-pause', ['workspace' => $this->ws, 'pause' => $id, '--auteur' => 'testeur'])[1];
    expect($lever($ids[0]))->toContain('reponses_non_traitees')->not->toContain('ENCORE en pause')
        ->and($lever($ids[1]))->toContain('Pause levée')->not->toContain('encore active')->not->toContain('envoi:reprendre');
});

test('serveur « en pause » sans pause locale : une seule alerte pour six témoins, la raison est dite, rien n’est repris', function () {
    jjLancer('envoi:sante');
    $this->reponse = [503, ['erreur' => 'espace_en_pause']];
    [$code, $sortie] = jjLancer('envoi:temoins-envoyer', ['workspace' => $this->ws, '--auteur' => 'testeur']);
    $recues = jjAlertes($this, 'injection_en_attente_espace_en_pause');
    expect($code)->toBe(1)->and($recues)->toHaveCount(1)->and($recues[0]->detail)->toContain('envoi:reprendre')->not->toContain('@')
        ->and($sortie)->toContain('serveur d’envoi')->toContain('envoi:reprendre');
    // L'alerte n'a rien repris.
    expect(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'reprise')->count())->toBe(0);
});

// ── envoi:reprendre lève aussi « Tout arrêter » : la consigne le dit, ou ne la donne pas ──

test('« Tout arrêter » armé : envoi:lever-pause le dit, et dit qu’envoi:reprendre le lèverait aussi', function () {
    $pause = jjPauseDeSupervision($this->ws);
    (new DepotSocleDb)->armerToutArreter($this->ws, 'testeur');
    [$code, $sortie] = jjLancer('envoi:lever-pause', ['workspace' => $this->ws, 'pause' => $pause, '--auteur' => 'testeur']);
    expect($code)->toBe(0)->and($sortie)->toContain('ENCORE en pause')->toContain('« Tout arrêter » est armé')->toContain('le lèverait aussi')
        ->toContain('seulement si l’arrêt n’est plus voulu')->toContain('envoi:reprendre ' . $this->ws)
        ->and((new DepotSocleDb)->toutArreter($this->ws))->toBeTrue();
});

test('pause locale globale restante : envoi:sante la nomme et ne donne pas envoi:reprendre', function (bool $arret) {
    jjPauseDeSupervision($this->ws);
    $arret && (new DepotSocleDb)->armerToutArreter($this->ws, 'testeur');
    [, $sortie] = jjLancer('envoi:sante');
    expect($sortie)->toContain('serveur d’envoi en pause')->toContain('sante:serveur_muet:srv1')->not->toContain('envoi:reprendre ' . $this->ws);
    $arret && expect($sortie)->toContain('« Tout arrêter » est armé');
})->with(['sans arrêt général' => [false], 'arrêt général en plus' => [true]]);

// ── Une lecture en panne n'empêche ni la pause critique ni la sonde des autres espaces ──

test('essai à blanc illisible : la supervision pose quand même sa pause critique', function () {
    Log::spy();
    app()->instance(ListeFeuVert::class, Mockery::mock(ListeFeuVert::class, fn ($m) => $m->shouldReceive('expirationEssaiABlanc')->andThrow(new RuntimeException('lecture en panne'))));
    app()->forgetInstance(SuperviseurSante::class);
    $this->reponse = [503, ['erreur' => 'indisponible']];
    jjSuperviser($this); // premier relevé : début du silence
    Carbon::setTestNow(now()->addMinutes(5));
    jjSuperviser($this);
    Carbon::setTestNow(now()->addMinutes(5));
    jjSuperviser($this);
    Carbon::setTestNow(now()->addMinutes(5));
    jjSuperviser($this);
    expect(array_column(app(DepotChauffe::class)->pausesActives($this->ws, now()->toDateTimeImmutable()), 'motif'))->toContain('sante:serveur_muet:srv1');
    Log::shouldHaveReceived('error')->withArgs(fn (string $m) => $m === 'envoi.essai_a_blanc_illisible');
});

test('consigne de pause illisible : envoi:sante le dit, le journalise et continue', function () {
    Log::spy();
    DB::listen(function (): void { // la lecture tombe pour la seule consigne de pause
        in_array(PauseServeur::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true) && throw new RuntimeException('lecture en panne');
    });
    [$code, $sortie] = jjLancer('envoi:sante');
    expect($code)->toBe(0, $sortie)->and($sortie)->toContain('état de la pause du serveur illisible');
    Log::shouldHaveReceived('error')->withArgs(fn (string $m) => $m === 'envoi.consigne_pause_illisible');
});
