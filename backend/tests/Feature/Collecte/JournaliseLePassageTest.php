<?php

use App\Crm\Collecte\JournaliseLePassage;
use App\Crm\Collecte\RegistreCollectes;
use App\Support\WorkspaceContext;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V1-21 — une ligne par passage dans collecte_passages, via une commande FACTICE. Données inventées.
 */
uses(TestCase::class, RefreshDatabase::class);

// Ne pas laisser un espace de travail posé aux tests suivants (ordre aléatoire).
afterEach(fn () => WorkspaceContext::clear());

/** Commande factice : ne collecte rien, remplit des compteurs choisis par le test. */
class CommandeCollecteFactice extends Command
{
    use JournaliseLePassage;

    protected $signature = 'test:collecte-factice {espace} {systeme} {--casse} {--dedup=} {--panne-journal}';

    protected $description = 'Commande factice (tests V1-21)';

    public static string $dernierId = '';

    public function handle(): int
    {
        self::$dernierId = $this->journaliserLePassage(
            (string) $this->argument('espace'),
            (string) $this->argument('systeme'),
            'essai',
            'commande',
            function (array &$compteurs): void {
                $compteurs['pages_lues'] = 12;
                $compteurs['taux'] = 0.5;
                $compteurs['contact'] = 'jean@exemple.test';   // texte : écarté
                $compteurs['Mauvaise Clé'] = 3;                 // clé non technique : écartée
                $compteurs['liste'] = [1, 2];                   // non scalaire : écarté
                if ($this->option('panne-journal')) {
                    DB::statement('ALTER TABLE collecte_passages RENAME TO collecte_passages_hs');
                }
                if ($this->option('casse')) {
                    throw new RuntimeException('échec pour jean@exemple.test');
                }
            },
            $this->option('dedup') ?: null,
            '9.9.9',
        );

        return self::SUCCESS;
    }
}

function jlpEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Jlp', 'slug' => 'jlp-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

beforeEach(function () {
    Artisan::registerCommand(new CommandeCollecteFactice);
});

// Le contexte d'espace est statique : sans remise à zéro, le fichier de test suivant hérite d'un espace étranger.
afterEach(fn () => WorkspaceContext::clear());

test('un passage réussi : une ligne, compteurs sans donnée personnelle', function () {
    $ws = jlpEspace();
    expect(Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse']))->toBe(0);

    WorkspaceContext::set($ws);
    $lignes = DB::table('collecte_passages')->where('workspace_id', $ws)->get();
    expect($lignes)->toHaveCount(1);
    $l = $lignes[0];
    expect($l->id)->toBe(CommandeCollecteFactice::$dernierId)
        ->and($l->systeme)->toBe('presse')->and($l->mode)->toBe('essai')->and($l->declencheur)->toBe('commande')
        ->and($l->issue)->toBe('reussi')->and($l->fin_le)->not->toBeNull()->and($l->motif_arret)->toBeNull();
    expect(json_decode($l->compteurs, true))->toEqual(['pages_lues' => 12, 'taux' => 0.5]);
    expect($l->compteurs)->not->toContain('@');
});

test('un échec : issue echec, motif = classe de l exception seulement, l exception repart', function () {
    $ws = jlpEspace();
    expect(fn () => Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'federations', '--casse' => true]))->toThrow(RuntimeException::class);

    WorkspaceContext::set($ws);
    $l = DB::table('collecte_passages')->where('workspace_id', $ws)->first();
    expect($l->issue)->toBe('echec')->and($l->motif_arret)->toBe('exception RuntimeException')->and($l->motif_arret)->not->toContain('@');
    expect($l->fin_le)->not->toBeNull();
});

test('système hors registre : refusé, aucune ligne écrite', function () {
    $ws = jlpEspace();
    expect(fn () => Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'inconnu']))->toThrow(InvalidArgumentException::class);
    WorkspaceContext::set($ws);
    expect(DB::table('collecte_passages')->where('workspace_id', $ws)->count())->toBe(0);
});

test('chaque passage note le contact et la version de l exécuteur au registre', function () {
    $ws = jlpEspace();
    Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'fichiers']);
    $e = (new RegistreCollectes)->etat('fichiers');
    expect($e['etat'])->toBe('en_marche')->and($e['version'])->toBe('9.9.9');
});

test('l espace de travail précédent est restauré après le passage, réussi ou en échec', function () {
    $ws = jlpEspace();
    $avant = jlpEspace();
    WorkspaceContext::set($avant);
    Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse']);
    expect(WorkspaceContext::current())->toBe($avant);
    expect(fn () => Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse', '--casse' => true]))->toThrow(RuntimeException::class);
    expect(WorkspaceContext::current())->toBe($avant);
});

test('une panne du cache ne bloque pas la collecte et ne masque pas son exception', function () {
    $ws = jlpEspace();
    Cache::shouldReceive('forever')->andThrow(new LogicException('cache en panne'));
    expect(Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse']))->toBe(0);
    expect(fn () => Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse', '--casse' => true]))->toThrow(RuntimeException::class);
});

test('un double clic (même clé) ne crée pas un second passage', function () {
    $ws = jlpEspace();
    Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse', '--dedup' => 'double-clic-001']);
    // SAVEPOINT : sans lui, l'erreur d'unicité avorte la transaction PostgreSQL du test (25P02).
    expect(fn () => DB::transaction(fn () => Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse', '--dedup' => 'double-clic-001'])))->toThrow(QueryException::class);
    WorkspaceContext::set($ws);
    expect(DB::table('collecte_passages')->where('workspace_id', $ws)->count())->toBe(1);
});

test('le journal ne se purge pas : le passage reste après sa clôture', function () {
    $ws = jlpEspace();
    Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse']);
    WorkspaceContext::set($ws);
    // SAVEPOINT (comme le double clic) : sinon l'erreur avorte la transaction du test (25P02) et le nettoyage échoue.
    expect(fn () => DB::transaction(fn () => DB::table('collecte_passages')->where('workspace_id', $ws)->delete()))->toThrow(QueryException::class);
});

test('une panne du journal à l ouverture ne bloque pas la collecte (transaction englobante comprise)', function () {
    $ws = jlpEspace();
    DB::statement('ALTER TABLE collecte_passages RENAME TO collecte_passages_hs');
    $code = DB::transaction(fn () => Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse']));
    expect($code)->toBe(0)->and(CommandeCollecteFactice::$dernierId)->not->toBe('');
});

test('une panne du journal à la clôture ne fait pas échouer une collecte réussie', function () {
    $ws = jlpEspace();
    expect(DB::transaction(fn () => Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse', '--panne-journal' => true])))->toBe(0);
});

test('une panne du journal à la clôture ne masque pas l exception d origine', function () {
    $ws = jlpEspace();
    expect(fn () => DB::transaction(fn () => Artisan::call('test:collecte-factice', ['espace' => $ws, 'systeme' => 'presse', '--panne-journal' => true, '--casse' => true])))->toThrow(RuntimeException::class, 'échec pour');
});
