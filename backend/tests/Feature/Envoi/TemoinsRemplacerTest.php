<?php

use App\Envoi\Depot\DepotSocle;
use App\Envoi\EmpreinteTemoin;
use App\Envoi\FeuVert\ListeFeuVert;
use App\Envoi\Sante\VueSante;
use App\Envoi\Temoins\DepotAccesTemoins;
use App\Envoi\Temoins\RemplacementTemoin;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccordFeuVert;
use Tests\Support\DoublonsFixtures;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    // Midi à Paris : les journées ne changent pas de date pendant le test.
    $this->travelTo(now('Europe/Paris')->setTime(12, 0));
    config(['envoi.cle_empreinte' => 'cle-de-test-seulement']);
    $this->ws = rmptEspace();
    AccordFeuVert::temoinsVerts($this->ws);
    // Le témoin Gmail posé par `temoinsVerts` a une empreinte factice : on le rend réel.
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_temoins')->where('fournisseur', 'gmail')->update(['empreinte' => EmpreinteTemoin::pourDecision('ancienne@example.test')]));
});

function rmptEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Test', 'slug' => 'rt-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @return array{0: int, 1: string} */
function rmptLancer(string $ws, ?string $adresse, string $fournisseur = 'gmail'): array
{
    $code = appelerSansAdresseEnArgument('envoi:temoins-remplacer', ['workspace' => $ws, 'fournisseur' => $fournisseur, '--auteur' => 'testeur'], $adresse);

    return [$code, Artisan::output()];
}

function rmptCompter(string $ws, string $table): int
{
    return WorkspaceContext::run($ws, fn () => DB::table($table)->where('workspace_id', $ws)->count());
}

function rmptTroisJours(string $ws): bool
{
    return collect(app(ListeFeuVert::class)->points($ws))->firstWhere('code', 'auto.temoins_3_jours')->fait;
}

test('le nouveau témoin est inscrit, l’ancien ne l’est plus, sans toucher aux cinq autres ni au mode, à l’accord et aux pauses', function () {
    $avant = [rmptCompter($this->ws, 'envoi_feu_vert_decisions'), rmptCompter($this->ws, 'envoi_pauses'), app(DepotSocle::class)->modeTemoins($this->ws)];
    [$code] = rmptLancer($this->ws, ' Nouvelle@Example.test ');
    $depot = app(DepotSocle::class);

    expect($code)->toBe(0)
        ->and($depot->estTemoin($this->ws, 'nouvelle@example.test'))->toBeTrue()
        ->and($depot->estTemoin($this->ws, 'ancienne@example.test'))->toBeFalse()
        ->and($depot->listerTemoins($this->ws))->toHaveCount(6)
        ->and([rmptCompter($this->ws, 'envoi_feu_vert_decisions'), rmptCompter($this->ws, 'envoi_pauses'), $depot->modeTemoins($this->ws)])->toBe($avant);
});

test('rien n’est effacé, et le geste est journalisé sans adresse en clair', function () {
    $avant = [rmptCompter($this->ws, 'envoi_temoins_journees'), rmptCompter($this->ws, 'envoi_temoins_acces')];
    [, $sortie] = rmptLancer($this->ws, 'nouvelle@example.test');

    $journal = WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $this->ws)->where('commande', 'temoin_remplace')->get());
    expect($journal)->toHaveCount(1)
        ->and($journal[0]->auteur)->toBe('testeur')
        ->and(rmptCompter($this->ws, 'envoi_temoins_journees'))->toBeGreaterThan($avant[0])
        ->and(rmptCompter($this->ws, 'envoi_temoins_acces'))->toBe($avant[1]);
    foreach ([$sortie, (string) json_encode($journal)] as $texte) {
        expect($texte)->not->toContain('nouvelle')->not->toContain('ancienne')->not->toContain('example.test');
    }
});

test('les constats de l’ancienne boîte ne servent pas à la nouvelle : il faut trois nouveaux jours', function () {
    expect(rmptTroisJours($this->ws))->toBeTrue();
    rmptLancer($this->ws, 'nouvelle@example.test');
    expect(rmptTroisJours($this->ws))->toBeFalse();

    // Un constat de la nouvelle boîte le jour même ne ressuscite pas la veille ni l'avant-veille.
    AccordFeuVert::journee($this->ws, 'gmail');
    expect(rmptTroisJours($this->ws))->toBeFalse();

    foreach ([1, 2] as $jour) {
        $this->travel(1)->days();
        foreach (['gmail', 'google_workspace', 'outlook_com', 'microsoft_365', 'yahoo', 'orange'] as $f) {
            AccordFeuVert::journee($this->ws, $f);
        }
        expect(rmptTroisJours($this->ws))->toBe($jour === 2);
    }
});

function rmptNeutralisations(string $ws): int
{
    return WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins_journees')->where('auteur', RemplacementTemoin::AUTEUR_NEUTRALISATION)->count());
}

test('indésirables du jour, puis remplacement : Santé reste rouge et ce jour ne reçoit pas de ligne', function () {
    AccordFeuVert::journee($this->ws, 'gmail', 0, ['reception' => 'indesirables']);
    $sante = fn (): string => app(VueSante::class)->pour($this->ws, now()->toDateTimeImmutable())['test_du_matin']['etat'];
    expect($sante())->toBe('rouge');
    [$code] = rmptLancer($this->ws, 'nouvelle@example.test');

    // Les deux jours d'avant finissaient sur « inbox » : eux seuls sont neutralisés.
    expect($code)->toBe(0)->and($sante())->toBe('rouge')->and(rmptNeutralisations($this->ws))->toBe(2);
});

test('remplacer deux fois n’ajoute pas de ligne en double', function () {
    rmptLancer($this->ws, 'nouvelle@example.test');
    $avant = rmptNeutralisations($this->ws);
    [$code] = rmptLancer($this->ws, 'autre-nouvelle@example.test');

    expect($code)->toBe(0)->and($avant)->toBe(3)->and(rmptNeutralisations($this->ws))->toBe($avant);
});

test('le libellé de l’ancien témoin est vidé, les autres sont gardés', function () {
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_temoins')->whereIn('fournisseur', ['gmail', 'yahoo'])->update(['libelle' => 'Ancienne boîte']));
    rmptLancer($this->ws, 'nouvelle@example.test');

    expect(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_temoins')->whereIn('fournisseur', ['gmail', 'yahoo'])->orderBy('fournisseur')->pluck('libelle')->all()))->toBe(['', 'Ancienne boîte']);
});

test('un autre geste tient le verrou des témoins : la commande renonce vite et ne change rien', function () {
    $avant = app(DepotSocle::class)->listerTemoins($this->ws);
    $autre = DB::connection('pgsql_owner');
    $autre->select('SELECT pg_advisory_lock(hashtext(?))', ['envoi_temoins:' . $this->ws]);
    // Borne du test lui-même : sans `lock_timeout`, la commande attendrait sans fin.
    DB::statement("SET LOCAL statement_timeout = '30s'");
    try {
        $debut = microtime(true);
        [$code, $sortie] = rmptLancer($this->ws, 'nouvelle@example.test');
        $duree = microtime(true) - $debut;
    } finally {
        $autre->select('SELECT pg_advisory_unlock(hashtext(?))', ['envoi_temoins:' . $this->ws]);
    }

    expect($code)->toBe(1)->and($sortie)->toContain('autre geste')->and($duree)->toBeLessThan(15.0)
        ->and(app(DepotSocle::class)->listerTemoins($this->ws))->toBe($avant);
});

test('l’accès de l’ancienne boîte ne sert plus à l’essai du nouveau témoin', function () {
    rmptLancer($this->ws, 'nouvelle@example.test');
    $acces = app(DepotAccesTemoins::class)->lister($this->ws);

    expect(array_column($acces, 'empreinteTemoin'))->not->toContain(EmpreinteTemoin::pourDecision('nouvelle@example.test'));
});

test('refus sans rien changer', function (Closure $preparer, ?string $adresse, string $fournisseur, string $dit) {
    $preparer($this->ws);
    $avant = [app(DepotSocle::class)->listerTemoins($this->ws), rmptCompter($this->ws, 'envoi_temoins_journees')];
    [$code, $sortie] = rmptLancer($this->ws, $adresse, $fournisseur);

    expect($code)->toBe(1)->and($sortie)->toContain($dit)->not->toContain('example.test')
        ->and([app(DepotSocle::class)->listerTemoins($this->ws), rmptCompter($this->ws, 'envoi_temoins_journees')])->toBe($avant)
        ->and(WorkspaceContext::run($this->ws, fn () => DB::table('envoi_journal_commandes')->where('commande', 'temoin_remplace')->count()))->toBe(0);
})->with([
    'fournisseur inconnu' => [fn () => null, 'nouvelle@example.test', 'inconnu', 'Fournisseur refusé'],
    'adresse absente' => [fn () => null, null, 'gmail', 'Adresse absente'],
    'format' => [fn () => null, 'pas-une-adresse', 'gmail', 'format invalide'],
    'non ASCII' => [fn () => null, 'zoé@example.test', 'gmail', 'ASCII'],
    'même adresse' => [fn () => null, 'ANCIENNE@example.test', 'gmail', 'déjà témoin'],
    'témoin d’un autre fournisseur' => [fn (string $ws) => WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins')->where('fournisseur', 'yahoo')->update(['empreinte' => EmpreinteTemoin::pourDecision('autre@example.test')])), 'autre@example.test', 'gmail', 'déjà témoin'],
    'alias du témoin remplacé' => [fn () => null, 'ancienne+bis@example.test', 'gmail', 'alias'],
    'alias d’un autre témoin' => [fn (string $ws) => WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins')->where('fournisseur', 'yahoo')->update(['empreinte' => EmpreinteTemoin::pourDecision('autre@example.test')])), 'Autre+x@example.test', 'gmail', 'alias'],
    'aucun témoin à remplacer' => [fn (string $ws) => WorkspaceContext::run($ws, fn () => DB::table('envoi_temoins')->where('fournisseur', 'gmail')->update(['fournisseur' => null])), 'nouvelle@example.test', 'gmail', 'Aucun témoin'],
    'opposition' => [fn () => ListeSuppression::inscrireEmpreinte(ListeSuppression::empreinte('nouvelle@example.test'), ListeSuppression::MANUEL, 'test'), 'nouvelle@example.test', 'gmail', 'opposition'],
    'fiche du CRM' => [fn (string $ws) => DoublonsFixtures::fiche($ws, 'ZZ Entreprise', ['email_generic' => 'nouvelle@example.test']), 'nouvelle@example.test', 'gmail', 'fiche du CRM'],
    'fiche du CRM d’un autre espace' => [fn () => DoublonsFixtures::fiche(rmptEspace(), 'ZZ Entreprise', ['email_generic' => 'nouvelle@example.test']), 'nouvelle@example.test', 'gmail', 'fiche du CRM'],
]);

test('un espace inconnu est refusé', function (string $ws) {
    [$code, $sortie] = rmptLancer($ws, 'nouvelle@example.test');

    expect($code)->toBe(1)->and($sortie)->toContain('Workspace');
})->with(['mal formé' => ['abc'], 'absent de la base' => ['00000000-0000-0000-0000-000000000000']]);
