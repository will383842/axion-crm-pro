<?php

/**
 * GARDE : une tâche planifiée qui lit une table sous RLS SANS espace posé ne voit rien sous `axion_app` et finit en
 * succès. Chaque ligne du planificateur est jouée ici sous ce rôle (réseau et file simulés, transaction annulée) et
 * ses requêtes sont écoutées. Rouge si une NOUVELLE tâche a ce défaut, ou si une tâche en attente se met à agir.
 *
 * Tâche nouvelle signalée : posez l'espace (`ParcourtLesEspaces`), ne l'ajoutez pas à la liste.
 * Tâche en attente à réactiver : il faut une décision écrite du responsable du projet, citée dans la PR ; alors
 * seulement, retirez sa ligne et ajoutez un test sous `axion_app` (modèle : `TachesEspaceCourantTest`).
 *
 * Limite : une lecture placée derrière un interrupteur fermé n'est pas jouée ; le second test lit donc aussi le code
 * de la commande elle-même (pas celui des services qu'elle appelle).
 */

use App\Contracts\LLMClient;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Laissées sans espace EXPRÈS : les réactiver est une décision, pas une correction. */
const TPSE_EN_ATTENTE = [
    'media:clean-emails' => 'efface des adresses de médias ; seuil et plafond calculés sur la base entière',
    'retention:purge' => 'supprime des notifications et vide la charge utile des collectes',
    'retention:prune-scraper-runs' => 'supprime des lignes de collecte',
    'media:enrich' => 'lit des sites extérieurs, plusieurs heures en boucle',
    'journalists:scrape-ours' => 'appels payants et données personnelles',
    'companies:rescrape-archives' => 'relance des enrichissements, donc des appels extérieurs',
    'companies:retry-google-places' => 'relance des enrichissements sur un quota extérieur',
    'media:backfill-periodicity' => 'sans effet aujourd\'hui : aucune périodicité n\'est dérivable',
];

/** Défaut déjà constaté ailleurs, lecture seule. */
const TPSE_DEJA_CONSTATEES = [
    'crm:sonde-non-diffusibles' => 'sonde aveugle, constatée par NR-08, à corriger par S7',
    'crm:sonde-cle-personne' => 'sonde aveugle une fois sa clé posée ; le défaut est annoncé dans son propre code',
];

/** @return list<string> */
function tpseTablesSousRls(): array
{
    return array_column(DB::select("SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relrowsecurity"), 'relname');
}

function tpseNom(Event $e): string
{
    return $e instanceof CallbackEvent ? (string) $e->description : explode(' ', Str::after((string) $e->command, "'artisan' "))[0];
}

/**
 * Joue une tâche sous `axion_app`, sans espace, puis annule tout.
 *
 * @param  list<string>  $sousRls
 * @return list<string> les tables sous RLS touchées sans espace posé
 */
function tpseSonder(Closure $tache, array $sousRls): array
{
    $vues = [];
    $actif = true;
    DB::listen(static function (QueryExecuted $q) use (&$vues, &$actif, $sousRls): void {
        if ($actif && $q->connectionName === 'pgsql_app' && WorkspaceContext::current() === null) {
            preg_match_all('/\b(?:from|join|update|into)\s+(?:only\s+)?(?:"?public"?\.)?"?(\w+)"?/i', $q->sql, $m);
            $vues = [...$vues, ...array_intersect($m[1], $sousRls)];
        }
    });
    $precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_app');
    try {
        WorkspaceContext::clear();
        DB::beginTransaction();
        $tache();
    } catch (Throwable) {
        // Une tâche peut refuser de partir (source simulée vide, clé absente) : seules ses lectures comptent ici.
    } finally {
        $actif = false;
        DB::purge('pgsql_app'); // la connexion fermée annule la transaction
        WorkspaceContext::clear();
        DB::setDefaultConnection($precedente);
    }

    return array_values(array_unique($vues));
}

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
    Queue::fake();
    $this->mock(LLMClient::class)->shouldNotReceive('complete');
    config(['services.media.journalists_enabled' => true, 'crm.enrichissement.payant_actif' => true, 'crm.person_key.secret' => 'secret-de-test']);
});

test('aucune NOUVELLE tâche planifiée ne lit une table sous RLS sans espace, et les tâches en attente le restent', function () {
    Artisan::call('list');
    $sousRls = tpseTablesSousRls();
    expect($sousRls)->toContain('media', 'companies', 'contacts', 'scraper_runs', 'scraping_campaigns');

    $aveugles = [];
    foreach (app(Schedule::class)->events() as $e) {
        $tables = tpseSonder(static fn () => $e instanceof CallbackEvent ? $e->run(app()) : Artisan::call(Str::after((string) $e->command, "'artisan' ")), $sousRls);
        if ($tables !== []) {
            $aveugles[tpseNom($e)] = true;
        }
    }

    expect(array_keys($aveugles))->toEqualCanonicalizing(array_keys(TPSE_EN_ATTENTE + TPSE_DEJA_CONSTATEES));
    Queue::assertNothingPushed();
});

test('aucune commande planifiée ne nomme une table sous RLS sans poser d\'espace dans son code', function () {
    $commandes = Artisan::all();
    $fautives = [];
    foreach (app(Schedule::class)->events() as $e) {
        if ($e instanceof CallbackEvent) {
            continue;
        }
        $code = (string) file_get_contents((string) (new ReflectionClass($commandes[tpseNom($e)]))->getFileName());
        preg_match_all('/(?:table\(\s*[\'"]|\b(?:FROM|JOIN|UPDATE|INTO)\s+)(\w+)/', (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $code), $m);
        if (array_intersect($m[1], tpseTablesSousRls()) !== [] && preg_match('/dansChaqueEspace(?:Actif)?\(|WorkspaceContext::run\(/', $code) !== 1) {
            $fautives[tpseNom($e)] = true;
        }
    }

    expect(array_diff(array_keys($fautives), array_keys(TPSE_EN_ATTENTE + TPSE_DEJA_CONSTATEES)))->toBe([]);
});

test('témoin : la sonde voit une lecture sans espace, et se tait quand l\'espace est posé', function () {
    $lire = static fn () => DB::table('media')->whereNull('deleted_at')->count();

    expect(tpseSonder($lire, ['media']))->toBe(['media'])
        ->and(tpseSonder(static fn () => WorkspaceContext::run((string) Str::uuid(), $lire), ['media']))->toBe([]);
});

test('les tâches en attente n\'agissent pas : lignes intactes, rien en file, aucun appel', function () {
    $o = DB::connection('pgsql_owner');
    $ws = (string) Str::uuid();
    $vieux = now()->subDays(200);
    $commun = ['workspace_id' => $ws, 'created_at' => $vieux, 'updated_at' => $vieux];
    $o->table('workspaces')->insert(['id' => $ws, 'slug' => 'tpse-' . Str::lower(Str::random(8)), 'name' => 'Tpse', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => $vieux, 'updated_at' => $vieux]);
    $photo = static fn (): string => (string) json_encode(array_map(static fn (string $t) => $o->table($t)->where('workspace_id', $ws)->orderBy('id')->get(), ['media', 'companies', 'scraper_runs', 'journalists']));
    try {
        foreach (range(1, 12) as $i) { // au-delà du seuil de 10 de `media:clean-emails`
            $o->table('media')->insert($commun + ['name' => "Titre Exemple {$i}", 'media_type' => 'presse_journal', 'media_family' => 'editorial', 'source' => 'cppap', 'email' => 'partage@gmail.com', 'website' => 'https://titre.example']);
        }
        $o->table('companies')->insert($commun + ['siren' => '900000441', 'denomination' => 'Editions Exemple', 'prospection_status' => 'archived_no_email', 'archive_reason' => 'no_email', 'signals' => '{"google_places_pending": true}']);
        $o->table('scraper_runs')->insert($commun + ['source' => 'insee', 'status' => 'success', 'response_payload' => '{"exemple": 1}']);
        $avant = $photo();

        foreach (app(Schedule::class)->events() as $e) {
            if (isset(TPSE_EN_ATTENTE[tpseNom($e)])) {
                // Hors transaction : ce que la tâche écrirait resterait visible par le propriétaire.
                $precedente = DB::getDefaultConnection();
                DB::setDefaultConnection('pgsql_app');
                try {
                    WorkspaceContext::clear();
                    Artisan::call(Str::after((string) $e->command, "'artisan' "));
                } finally {
                    DB::setDefaultConnection($precedente);
                }
                expect($photo())->toBe($avant, tpseNom($e) . ' : ' . TPSE_EN_ATTENTE[tpseNom($e)]);
                Queue::assertNothingPushed();
                Http::assertNothingSent();
            }
        }
    } finally {
        // `media:enrich` journalise son passage (ajout seul) : déclencheurs suspendus pour retirer CES lignes de test.
        $o->statement("SET session_replication_role = 'replica'");
        foreach (['journalists', 'media', 'companies', 'scraper_runs', 'collecte_passages'] as $t) {
            $o->table($t)->where('workspace_id', $ws)->delete();
        }
        $o->table('workspaces')->where('id', $ws)->delete();
        $o->statement("SET session_replication_role = 'origin'");
        DB::connection('pgsql_app')->disconnect();
        $o->disconnect();
    }
});
