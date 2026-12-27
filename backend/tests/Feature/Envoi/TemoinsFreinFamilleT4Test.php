<?php

/**
 * T4 : après l'ouverture (mode témoins éteint), la seule FAMILLE de messagerie dont la mesure est trop vieille s'arrête. L'essai aux témoins et
 * les réponses écrites à la main passent. Serveur simulé, données fictives, aucun envoi réel.
 */

use App\Envoi\Chauffe\Fournisseur;
use App\Envoi\Chauffe\GardeChauffe;
use App\Envoi\Chauffe\ResolveurEnMemoire;
use App\Envoi\Chauffe\ResolveurFournisseur;
use App\Envoi\Contrat\MessageAEnvoyer;
use App\Envoi\Depot\DepotSocleDb;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\JourEnvoi;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\MesureFamilles;
use App\Envoi\Temoins\ReleveTemoins;
use App\Envoi\Temoins\RemplacementTemoin;
use App\Socle\Alertes\AlerteMail;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\Support\AccordFeuVert;
use Tests\Support\EspaceTemoins;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->group('envoi');

const T4_GMAIL = 'prospect@gmail.example.test';
const T4_MICROSOFT = 'prospect@microsoft.example.test';
const T4_AUTRE = 'prospect@autre.example.test';
const T4_INCONNU = 'prospect@inconnu.example.test';
const T4_MOTIF = 'pause:temoins_trop_anciens';

beforeEach(function () {
    $this->pki = (string) tempnam(sys_get_temp_dir(), 'frein-famille');
    EspaceTemoins::reglages($this->pki);
    app()->bind(ResolveurFournisseur::class, fn () => new ResolveurEnMemoire([
        'gmail.example.test' => Fournisseur::GMAIL, 'microsoft.example.test' => Fournisseur::MICROSOFT, 'inconnu.example.test' => Fournisseur::INCONNU,
    ]));
    config(['envoi.serveur.tolere_transaction_englobante' => true, 'envoi.smtp_tolere_transaction_englobante' => true]);
    $this->evenements = [];
    $this->recus = [];
    EspaceTemoins::serveur(function ($r, string $a): ?array {
        $this->recus[] = $a;

        return null;
    }, fn ($r): ?array => str_contains($r->url(), 'evenements')
        ? [200, ['epoque' => '0123456789abcdef', 'evenements' => $this->evenements, 'curseur_suivant' => (string) max([0, ...array_column($this->evenements, 'seq')])]]
        : null);
    $this->ws = EspaceTemoins::creer();
    Artisan::call('envoi:sante');
});

afterEach(function () {
    Carbon::setTestNow();
    WorkspaceContext::clear();
    @unlink($this->pki);
});

/** Espace sorti des témoins, sous un feu vert. */
function t4Ouvrir(string $ws): void
{
    foreach (EspaceTemoins::NON_PROUVES as $code) {
        EspaceTemoins::prouver($ws, $code);
    }
    AccordFeuVert::sortirDesTemoins($ws);
    Artisan::call('envoi:sante');
}

function t4Jour(int $recul): string
{
    return JourEnvoi::de()->modify("-{$recul} days")->format('Y-m-d');
}

/** Retire tout ce qui mesure un témoin (journal et journées sont en ajout seul : déclencheurs suspendus le temps du geste). */
function t4Oublier(string $ws): void
{
    DB::statement("SET LOCAL session_replication_role = 'replica'");
    DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->whereIn('commande', ['temoins_lecture', 'temoins_essai_livre'])->delete();
    DB::table('envoi_temoins_journees')->where('workspace_id', $ws)->delete();
    DB::statement("SET LOCAL session_replication_role = 'origin'");
}

/** Mesure d'un fournisseur, `$recul` jours plus tôt : essai livré, et la preuve de lecture (automatique) ou le constat (Microsoft). */
function t4Mesurer(string $ws, string $fournisseur, int $recul = 0, ?int $lecture = null): void
{
    AccordFeuVert::essaiLivre($ws, $fournisseur, $recul);
    if (in_array($fournisseur, ['outlook_com', 'microsoft_365'], true)) {
        AccordFeuVert::journee($ws, $fournisseur, $recul);

        return;
    }
    $a = collect(app(DepotAccesTemoins::class)->listerAvecPannes($ws)['acces'])->firstOrFail(fn ($a) => $a->fournisseur === $fournisseur);
    (new DepotSocleDb)->journaliser($ws, ReleveTemoins::PREUVE, ReleveTemoins::AUTEUR, ['acces' => $a->numero, 'fournisseur' => $fournisseur], JourEnvoi::de()->modify('-' . ($lecture ?? 0) . ' days'));
}

/** @param list<string> $sauf */
function t4ToutMesurer(string $ws, array $sauf = []): void
{
    t4Oublier($ws);
    foreach (array_diff(DepotSocleDb::FOURNISSEURS_TEMOINS, $sauf) as $f) {
        t4Mesurer($ws, $f);
    }
}

function t4Message(string $ws, string $a, bool $essai = false, bool $reponse = false): MessageAEnvoyer
{
    return new MessageAEnvoyer($ws, $a, 'contact@' . EspaceTemoins::domaine($ws), 'S', 'C', 'k', essaiTemoin: $essai, reponseManuelle: $reponse);
}

/** Motif de la porte pour un message vers `$a`, ou null. */
function t4Porte(string $ws, string $a, bool $essai = false, bool $reponse = false): ?string
{
    return app(GardeChauffe::class)->portes(t4Message($ws, $a, $essai, $reponse), now()->toDateTimeImmutable());
}

/** @return array{gmail: ?string, microsoft: ?string, autre: ?string} */
function t4Familles(string $ws): array
{
    return ['gmail' => t4Porte($ws, T4_GMAIL), 'microsoft' => t4Porte($ws, T4_MICROSOFT), 'autre' => t4Porte($ws, T4_AUTRE)];
}

const T4_TOUT_PASSE = ['gmail' => null, 'microsoft' => null, 'autre' => null];

test('le conteneur branche la garde : sans aucune mesure, les trois familles s’arrêtent', function () {
    t4Ouvrir($this->ws);
    t4Oublier($this->ws);
    expect(t4Familles($this->ws))->toBe(['gmail' => T4_MOTIF, 'microsoft' => T4_MOTIF, 'autre' => T4_MOTIF]);
});

test('Microsoft trop vieux : Microsoft s’arrête, Gmail part, l’essai et la réponse à la main passent à la porte de chauffe', function () {
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws, ['outlook_com']);
    t4Mesurer($this->ws, 'outlook_com', 4);
    expect(t4Familles($this->ws))->toBe(['gmail' => null, 'microsoft' => T4_MOTIF, 'autre' => null])
        ->and(t4Porte($this->ws, EspaceTemoins::adresse('outlook_com'), essai: true))->toBeNull()
        ->and(t4Porte($this->ws, T4_MICROSOFT, reponse: true))->toBeNull()
        ->and(t4Porte($this->ws, T4_GMAIL, reponse: true))->toBeNull();
});

test('tout est mesuré, le témoin outlook_com est remplacé : Microsoft s’arrête, Gmail et les autres partent', function () {
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws);
    expect(t4Familles($this->ws))->toBe(T4_TOUT_PASSE);
    app(RemplacementTemoin::class)->remplacer($this->ws, 'outlook_com', 'neuve@boites.example.test', 't');
    expect(t4Familles($this->ws))->toBe(['gmail' => null, 'microsoft' => T4_MOTIF, 'autre' => null]);
});

test('constat Microsoft : J-3 vaut encore, J-4 non', function (int $recul, ?string $attendu) {
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws, ['microsoft_365']);
    t4Mesurer($this->ws, 'microsoft_365', $recul);
    expect(t4Porte($this->ws, T4_MICROSOFT))->toBe($attendu);
})->with([[3, null], [4, T4_MOTIF]]);

test('le dernier constat humain fait foi : absent, indésirables ou non aligné arrêtent ; la relève ne compte pas', function (array $valeurs, ?string $attendu) {
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws);
    AccordFeuVert::journee($this->ws, 'outlook_com', 0, $valeurs);
    expect(t4Porte($this->ws, T4_MICROSOFT))->toBe($attendu);
})->with([
    'absent' => [['reception' => 'absent'], T4_MOTIF],
    'indésirables' => [['reception' => 'indesirables'], T4_MOTIF],
    'authentification non alignée' => [['auth_alignee' => false], T4_MOTIF],
    'ligne de la relève' => [['reception' => 'indesirables', 'auteur' => 'releve_auto'], null],
]);

test('un constat ancien saisi après un plus récent ne l’emporte pas', function () {
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws);
    AccordFeuVert::journee($this->ws, 'outlook_com', 2, ['reception' => 'absent']);
    expect(t4Porte($this->ws, T4_MICROSOFT))->toBeNull();
});

test('automatiques : preuve d’aujourd’hui ou d’hier ET essai livré depuis J-3 ; Yahoo bon et Orange trop vieux arrêtent « autre »', function (int $livre, int $lecture, ?string $attendu) {
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws, ['orange']);
    t4Mesurer($this->ws, 'orange', $livre, $lecture);
    expect(t4Familles($this->ws))->toBe(['gmail' => null, 'microsoft' => null, 'autre' => $attendu]);
})->with([
    'livré J-3, lu hier' => [3, 1, null],
    'livré J-4' => [4, 0, T4_MOTIF],
    'lu avant-hier' => [0, 2, T4_MOTIF],
]);

test('un accès ou une preuve qui n’est pas à l’empreinte du témoin inscrit ne compte pas', function () {
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws);
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_temoins')->where('workspace_id', $this->ws)->where('fournisseur', 'gmail')
        ->update(['empreinte' => EmpreinteTemoin::pourDecision('neuve@boites.example.test')]));
    expect(t4Porte($this->ws, T4_GMAIL))->toBe(T4_MOTIF)->and(t4Porte($this->ws, T4_AUTRE))->toBeNull();
});

test('l’accès doit porter l’empreinte du témoin inscrit, même quand l’essai est livré à la nouvelle empreinte', function () {
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws);
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_temoins')->where('workspace_id', $this->ws)->where('fournisseur', 'gmail')
        ->update(['empreinte' => EmpreinteTemoin::pourDecision('neuve@boites.example.test')]));
    AccordFeuVert::essaiLivre($this->ws, 'gmail'); // livré à la NOUVELLE empreinte : seul l'accès reste à l'ancienne
    expect(t4Porte($this->ws, T4_GMAIL))->toBe(T4_MOTIF)->and(t4Porte($this->ws, T4_AUTRE))->toBeNull();
});

test('fournisseur du destinataire inconnu : refusé dès qu’une famille est trop vieille', function () {
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws);
    expect(t4Porte($this->ws, T4_INCONNU))->toBeNull();
    AccordFeuVert::journee($this->ws, 'microsoft_365', 0, ['reception' => 'absent']);
    expect(t4Porte($this->ws, T4_INCONNU))->toBe(T4_MOTIF);
});

test('mode témoins allumé : la règle ne joue pas ; le feu vert exige la lecture prouvée seulement dans ce mode', function () {
    t4Oublier($this->ws);
    $point = fn (): bool => collect(app(ListeFeuVert::class)->points($this->ws))->firstOrFail(fn ($p) => $p->code === 'auto.frein_temoins_branche')->fait;
    expect(t4Familles($this->ws))->toBe(T4_TOUT_PASSE)->and($point())->toBeFalse();
    t4Ouvrir($this->ws);
    expect($point())->toBeTrue()->and(t4Porte($this->ws, T4_GMAIL))->toBe(T4_MOTIF);
});

test('jours de Paris : passage de minuit et nuits de changement d’heure', function (string $constat, string $dernier, string $apres) {
    Carbon::setTestNow(CarbonImmutable::parse($constat . ' 12:00', 'Europe/Paris'));
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws);
    $mesure = fn (string $le) => app(MesureFamilles::class)->dernierJourValable($this->ws, CarbonImmutable::parse($le, 'Europe/Paris'));
    expect($mesure($dernier . ' 23:59')['microsoft'])->toBe($dernier)->and($mesure($apres . ' 00:00')['microsoft'])->toBeNull();
})->with([
    'heure d’hiver' => ['2026-10-23', '2026-10-26', '2026-10-27'],
    'heure d’été' => ['2027-03-26', '2027-03-29', '2027-03-30'],
]);

test('constat « inbox » sans essai livré ce jour-là à l’empreinte du témoin inscrit : refusé, rien n’est écrit', function (Closure $preparer) {
    t4Oublier($this->ws);
    $preparer($this->ws);
    $code = Artisan::call('envoi:temoins-journee', ['workspace' => $this->ws, 'fournisseur' => 'outlook_com', '--reception' => 'inbox', '--auth-alignee' => true, '--auteur' => 't']);
    expect($code)->toBe(1)->and(Artisan::output())->toContain('une à deux minutes')->not->toContain('@')
        ->and(DB::table('envoi_temoins_journees')->where('workspace_id', $this->ws)->count())->toBe(0);
})->with([
    'aucun essai' => [fn (string $ws) => null],
    'essai livré la veille' => [fn (string $ws) => AccordFeuVert::essaiLivre($ws, 'outlook_com', 1)],
    'essai livré à l’autre Microsoft' => [fn (string $ws) => AccordFeuVert::essaiLivre($ws, 'microsoft_365')],
    'témoin remplacé depuis l’essai' => [function (string $ws) {
        AccordFeuVert::essaiLivre($ws, 'outlook_com');
        WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins')->where('workspace_id', $ws)->where('fournisseur', 'outlook_com')
            ->update(['empreinte' => EmpreinteTemoin::pourDecision('neuve@boites.example.test')]));
    }],
]);

test('« absent » s’enregistre sans essai ; « inbox » du jour saisi s’enregistre avec l’essai livré ce jour-là', function () {
    t4Oublier($this->ws);
    $saisir = fn (string $reception, int $recul) => Artisan::call('envoi:temoins-journee', ['workspace' => $this->ws, 'fournisseur' => 'outlook_com', '--reception' => $reception, '--jour' => t4Jour($recul), '--auteur' => 't']);
    expect($saisir('absent', 0))->toBe(0);
    AccordFeuVert::essaiLivre($this->ws, 'outlook_com', 2);
    expect($saisir('inbox', 2))->toBe(0)->and($saisir('inbox', 1))->toBe(1);
});

test('« Tout arrêter » cinq jours, reprise, essai, constat : on repart sans refaire l’ouverture', function () {
    $midi = now()->toImmutable();
    Carbon::setTestNow($midi->subDays(5));
    EspaceTemoins::routine($this->ws);
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws);
    expect(Artisan::call('envoi:tout-arreter', ['workspace' => $this->ws, '--auteur' => 't']))->toBe(0, Artisan::output());

    Carbon::setTestNow($midi);
    EspaceTemoins::routine($this->ws);
    Artisan::call('envoi:sante');
    expect(Artisan::call('envoi:reprendre', ['workspace' => $this->ws, '--auteur' => 't']))->toBe(0, Artisan::output());
    Artisan::call('envoi:sante');
    expect(t4Familles($this->ws))->toBe(['gmail' => T4_MOTIF, 'microsoft' => T4_MOTIF, 'autre' => T4_MOTIF]);

    WorkspaceContext::clear();
    expect(Artisan::call('envoi:temoins-envoyer', ['workspace' => $this->ws, '--auteur' => 't']))->toBe(0, Artisan::output())
        ->and($this->recus)->toHaveCount(6);
    // Les six essais sont livrés (vrai tirage), les quatre boîtes sont relues, les deux Microsoft constatées à la main.
    $ids = DB::table('envoi_injections_locales')->where('workspace_id', $this->ws)->where('cle_idempotence', 'like', 'temoin-' . t4Jour(0) . '-%')->pluck('id_injection')->all();
    $this->evenements = array_map(fn (string $id, int $i) => ['event_id' => "e:{$i}", 'seq' => $i + 1, 'type' => 'livre', 'id_injection' => $id], $ids, array_keys($ids));
    WorkspaceContext::clear();
    expect(Artisan::call('envoi:tirer-evenements', ['workspace' => $this->ws]))->toBe(0, Artisan::output());
    AccordFeuVert::prouverLectures($this->ws);
    foreach (['outlook_com', 'microsoft_365'] as $f) {
        expect(Artisan::call('envoi:temoins-journee', ['workspace' => $this->ws, 'fournisseur' => $f, '--reception' => 'inbox', '--auth-alignee' => true, '--auteur' => 't']))->toBe(0, Artisan::output());
    }
    expect(t4Familles($this->ws))->toBe(T4_TOUT_PASSE)->and((new DepotSocleDb)->modeTemoins($this->ws))->toBeFalse();
});

test('alerte le dernier jour valable puis à l’arrêt, une seule par jour et par famille', function () {
    Log::spy();
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws, ['outlook_com']);
    t4Mesurer($this->ws, 'outlook_com', 3);
    $garde = app(GardeChauffe::class);
    $evaluer = fn () => $garde->evaluer($this->ws, now()->toDateTimeImmutable());
    $alertes = fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'like', 'temoins_alerte_%')->orderBy('id')->pluck('commande')->all();
    $evaluer();
    $evaluer();
    expect($alertes())->toBe(['temoins_alerte_dernier_jour_microsoft']);
    Carbon::setTestNow(now()->addDay());
    AccordFeuVert::prouverLectures($this->ws);
    $evaluer();
    $evaluer();
    expect($alertes())->toBe(['temoins_alerte_dernier_jour_microsoft', 'temoins_alerte_arret_microsoft']);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'Microsoft'))->twice(); // une par alerte, jamais rejouée
});

test('aucune alerte de mesure avant 8 h (Paris), l’alerte part à 8 h', function () {
    $jour = CarbonImmutable::now('Europe/Paris');
    t4Ouvrir($this->ws);
    t4Oublier($this->ws);
    $alertes = function (int $heure, int $minute) use ($jour): int {
        Carbon::setTestNow($jour->setTime($heure, $minute));
        app(GardeChauffe::class)->evaluer($this->ws, now()->toDateTimeImmutable());

        return DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'like', 'temoins_alerte_%')->count();
    };
    expect($alertes(0, 5))->toBe(0)->and($alertes(7, 59))->toBe(0)->and($alertes(8, 0))->toBe(3);
});

test('deux espaces : le titre porte l’identifiant court de chacun, l’alerte du second n’est pas absorbée', function () {
    config(['alertes.actif' => true, 'alertes.email.destinataire' => 'alerte@example.test']);
    Mail::fake();
    $second = EspaceTemoins::creer();
    foreach ([$this->ws, $second] as $ws) {
        t4Ouvrir($ws);
        t4Oublier($ws);
        app(GardeChauffe::class)->evaluer($ws, now()->toDateTimeImmutable());
    }
    foreach ([$this->ws, $second] as $ws) {
        Mail::assertSent(AlerteMail::class, fn (AlerteMail $m) => $m->titre === 'Témoins : envois arrêtés vers Microsoft (espace ' . substr($ws, 0, 8) . ')');
    }
    expect(Mail::sent(AlerteMail::class, fn (AlerteMail $m) => str_starts_with($m->titre, 'Témoins : ')))->toHaveCount(6);
});

test('deux espaces au dernier jour valable : chaque titre porte son identifiant court', function () {
    config(['alertes.actif' => true, 'alertes.email.destinataire' => 'alerte@example.test']);
    Mail::fake();
    $second = EspaceTemoins::creer();
    foreach ([$this->ws, $second] as $ws) {
        t4Ouvrir($ws);
        t4ToutMesurer($ws, ['outlook_com']);
        t4Mesurer($ws, 'outlook_com', 3);
        app(GardeChauffe::class)->evaluer($ws, now()->toDateTimeImmutable());
    }
    foreach ([$this->ws, $second] as $ws) {
        Mail::assertSent(AlerteMail::class, fn (AlerteMail $m) => $m->titre === 'Témoins : dernier jour valable pour Microsoft (espace ' . substr($ws, 0, 8) . ')');
    }
});

test('mode témoins allumé : aucune alerte de mesure', function () {
    t4Oublier($this->ws);
    app(GardeChauffe::class)->evaluer($this->ws, now()->toDateTimeImmutable());
    expect(DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'like', 'temoins_alerte_%')->count())->toBe(0);
});

test('au plus quatre lectures de plus par message, aucune de plus par destinataire ni avec 100 000 lignes au journal', function () {
    t4Ouvrir($this->ws);
    t4ToutMesurer($this->ws);
    DB::statement("INSERT INTO envoi_journal_commandes (workspace_id, commande, auteur, details, jour) SELECT ?, 'injection', 'test', '{}', DATE '2026-01-01' FROM generate_series(1, 100000)", [$this->ws]);
    $lectures = function (bool $essai, string $a): int {
        $garde = app(GardeChauffe::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect($garde->portes(t4Message($this->ws, $a, $essai), now()->toDateTimeImmutable()))->toBeNull();
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), fn (array $q) => preg_match('/^\s*select\b.*\bfrom\b/is', $q['query']) === 1));
    };
    $sans = $lectures(true, T4_GMAIL);
    $avec = $lectures(false, T4_GMAIL);
    expect($avec - $sans)->toBe(4)->and($lectures(false, T4_AUTRE))->toBe($avec)->and($lectures(false, T4_MICROSOFT))->toBe($avec);
});
