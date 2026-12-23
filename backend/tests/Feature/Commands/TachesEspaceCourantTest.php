<?php

/**
 * Trois tâches planifiées jouées SOUS LE RÔLE DE PRODUCTION (`axion_app`, RLS forcée), sans espace posé au départ et
 * avec la ligne exacte du planificateur : avant correction, elles ne voyaient aucune ligne et finissaient en succès.
 * Données inventées, semées et retirées par le propriétaire ; aucune file réelle, aucun réseau.
 */

use App\Jobs\LaunchCampaignJob;
use App\Models\ScrapingCampaign;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function tecProprio(): Connection
{
    return DB::connection('pgsql_owner');
}

/** @param array<string, mixed> $colonnes */
function tecEspace(array $colonnes = []): string
{
    $id = (string) Str::uuid();
    tecProprio()->table('workspaces')->insert($colonnes + ['id' => $id, 'slug' => 'tec-' . Str::lower(Str::random(8)), 'name' => 'Tec',
        'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @param array<string, mixed> $colonnes */
function tecLigne(string $table, string $espace, array $colonnes): int
{
    $defauts = ['companies' => ['siren' => (string) random_int(100000000, 999999999), 'denomination' => 'Editions Exemple'],
        'contacts' => ['last_name' => 'Exemple ' . Str::random(8)], 'media' => ['name' => 'Titre Exemple', 'media_type' => 'presse_journal', 'media_family' => 'editorial', 'source' => 'test'],
        'scraping_campaigns' => ['name' => 'Collecte Exemple', 'status' => 'scheduled', 'sources' => '["insee"]', 'zones' => '[{"type":"department","code":"38"}]']];

    return (int) tecProprio()->table($table)->insertGetId($colonnes + $defauts[$table] + ['workspace_id' => $espace, 'created_at' => now(), 'updated_at' => now()]);
}

function tecValeur(string $table, int $id, string $colonne): mixed
{
    return tecProprio()->table($table)->where('id', $id)->value($colonne);
}

/** Joue la ligne EXACTE du planificateur (ou `$ligne`) sous `axion_app`, sans espace au départ ni à l'arrivée. */
function tecJouer(string $commande, ?string $ligne = null): int
{
    $ligne ??= collect(app(Schedule::class)->events())->map(static fn ($e): string => Str::after((string) $e->command, "'artisan' "))
        ->sole(static fn (string $c): bool => explode(' ', $c)[0] === $commande);
    $precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_app');
    try {
        WorkspaceContext::clear();
        expect(DB::selectOne('SELECT current_user AS u')->u)->toBe('axion_app');
        $code = Artisan::call($ligne);
        expect(WorkspaceContext::current())->toBeNull();

        return $code;
    } finally {
        WorkspaceContext::clear();
        DB::setDefaultConnection($precedente);
    }
}

/**
 * La mise en file de `$enPanne` échoue (`$avant` joué juste avant) ; les autres collectes partent. Rend les lignes d'erreur du journal.
 *
 * @return array{0: int, 1: list<MessageLogged>, 2: list<int>} code de sortie, erreurs journalisées, collectes mises en file
 */
function tecFileEnPanne(int $enPanne, ?Closure $avant = null): array
{
    $erreurs = $parties = [];
    Log::listen(static function (MessageLogged $m) use (&$erreurs): void {
        if ($m->level === 'error') {
            $erreurs[] = $m;
        }
    });
    $file = Mockery::mock(Dispatcher::class);
    $file->shouldReceive('dispatch')->andReturnUsing(static function (LaunchCampaignJob $job) use ($enPanne, $avant, &$parties): void {
        if ($job->campaignId === $enPanne) {
            $avant?->__invoke();
            throw new RuntimeException('file injoignable pour quelqu-un@crm.example');
        }
        $parties[] = $job->campaignId;
    });
    app()->instance(Dispatcher::class, $file);

    return [tecJouer('campaigns:start-scheduled'), $erreurs, $parties];
}

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    $this->espaces = ['a' => tecEspace(), 'b' => tecEspace(), 'corbeille' => tecEspace(['deleted_at' => now()]), 'inactif' => tecEspace(['is_active' => false])];
    $this->auteur = (string) Str::uuid();
    tecProprio()->table('users')->insert(['id' => $this->auteur, 'email' => 'tec-' . Str::lower(Str::random(6)) . '@crm.example', 'name' => 'Compte Exemple', 'password_hash' => 'x', 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function () {
    $o = tecProprio();
    foreach (['duplicate_flags', 'scraping_campaigns', 'media', 'contacts', 'companies'] as $table) {
        $o->table($table)->whereIn('workspace_id', $this->espaces)->delete();
    }
    // `business_events` est en ajout seul : déclencheur suspendu le temps du nettoyage (transaction).
    $o->transaction(function () use ($o): void {
        $o->statement('ALTER TABLE business_events DISABLE TRIGGER USER');
        $o->table('business_events')->whereIn('workspace_id', $this->espaces)->delete();
        $o->statement('ALTER TABLE business_events ENABLE TRIGGER USER');
    });
    $o->table('users')->where('id', $this->auteur)->delete();
    $o->table('workspaces')->whereIn('id', $this->espaces)->delete();
    DB::connection('pgsql_app')->disconnect();
    $o->disconnect();
});

test('prospection:score-email-confidence : contacts et sociétés de chaque espace actif sont notés, les autres espaces non', function () {
    $contacts = $societes = [];
    foreach ($this->espaces as $cle => $e) {
        $societes[$cle] = tecLigne('companies', $e, ['website' => 'https://editions.example', 'website_method' => 'manual']);
        $contacts[$cle] = tecLigne('contacts', $e, ['company_id' => $societes[$cle], 'email' => 'accueil@editions.example']);
    }

    expect(tecJouer('prospection:score-email-confidence'))->toBe(0);
    foreach (['a' => 'A', 'b' => 'A', 'corbeille' => null, 'inactif' => null] as $cle => $note) {
        expect(tecValeur('contacts', $contacts[$cle], 'email_confidence'))->toBe($note)
            ->and(tecValeur('companies', $societes[$cle], 'best_email_confidence'))->toBe($note);
    }
});

test('prospection:score-email-confidence --limit : borne par espace, note de société juste même si ses contacts attendent, et une adresse inexploitable ne bloque pas la suite', function () {
    $a = $this->espaces['a'];
    $s = tecLigne('companies', $a, ['website' => 'https://editions.example', 'website_method' => 'manual']);
    $inexploitable = tecLigne('contacts', $a, ['company_id' => $s, 'email' => 'sans-domaine']);
    $public = tecLigne('contacts', $a, ['company_id' => $s, 'email' => 'exemple@gmail.com']);
    $pro = tecLigne('contacts', $a, ['company_id' => $s, 'email' => 'accueil@editions.example']);

    expect(tecJouer('prospection:score-email-confidence', 'prospection:score-email-confidence --limit=1'))->toBe(0)
        ->and(tecValeur('contacts', $inexploitable, 'email_confidence'))->toBeNull()
        ->and(tecValeur('contacts', $public, 'email_confidence'))->toBe('C')
        ->and(tecValeur('contacts', $pro, 'email_confidence'))->toBeNull()
        ->and(tecValeur('companies', $s, 'best_email_confidence'))->toBe('A');
    tecJouer('prospection:score-email-confidence', 'prospection:score-email-confidence --limit=1');
    expect(tecValeur('contacts', $pro, 'email_confidence'))->toBe('A');
});

test('media:link-to-companies : SIREN, nom unique et paires à vérifier sont servis dans chaque espace actif, sans mélange', function () {
    $ids = [];
    foreach ($this->espaces as $cle => $e) {
        $editeur = tecLigne('companies', $e, ['siren' => '900000441', 'denomination' => 'Editeur Exemple']);
        $nom = tecLigne('companies', $e, ['denomination' => 'Nom Unique Exemple']);
        $provisoire = tecLigne('companies', $e, ['siren' => null, 'denomination' => 'Fiche Provisoire', 'foreign_id' => 'media:' . random_int(1, 999999999), 'country_code' => 'FR']);
        tecLigne('media', $e, ['siren' => '900000441', 'company_id' => $provisoire]);
        $ids[$cle] = [$editeur, $nom, tecLigne('media', $e, ['siren' => '900000441']), tecLigne('media', $e, ['publisher' => 'Nom Unique Exemple'])];
    }

    expect(tecJouer('media:link-to-companies'))->toBe(0);
    foreach ($ids as $cle => [$editeur, $nom, $parSiren, $parNom]) {
        $servi = in_array($cle, ['a', 'b'], true);
        expect(tecValeur('media', $parSiren, 'company_id'))->toBe($servi ? $editeur : null)
            ->and(tecValeur('media', $parNom, 'company_id'))->toBe($servi ? $nom : null)
            ->and(tecProprio()->table('duplicate_flags')->where('workspace_id', $this->espaces[$cle])->where('entity_a_id', $editeur)->count())->toBe($servi ? 1 : 0);
    }
});

test('media:link-to-companies --limit : borne chaque étape, et un média que son SIREN désigne n\'est jamais rattaché par son nom', function () {
    $a = $this->espaces['a'];
    $editeur = tecLigne('companies', $a, ['siren' => '900000441', 'denomination' => 'Editeur Exemple']);
    tecLigne('companies', $a, ['denomination' => 'Nom Unique Exemple']);
    $m1 = tecLigne('media', $a, ['siren' => '900000441']);
    $m2 = tecLigne('media', $a, ['siren' => '900000441', 'publisher' => 'Nom Unique Exemple']);

    tecJouer('media:link-to-companies', 'media:link-to-companies --limit=1');
    expect(tecValeur('media', $m1, 'company_id'))->toBe($editeur)->and(tecValeur('media', $m2, 'company_id'))->toBeNull();
    tecJouer('media:link-to-companies', 'media:link-to-companies --limit=1');
    expect(tecValeur('media', $m2, 'company_id'))->toBe($editeur);
});

test('campaigns:start-scheduled : démarre l\'échéance récente, jamais une date dépassée de plus de 24 h', function () {
    $c = fn (string $cle, $date): int => tecLigne('scraping_campaigns', $this->espaces[$cle], ['created_by' => $this->auteur, 'scheduled_at' => $date, 'max_companies' => 40, 'max_duration_minutes' => 30]);
    $recentes = [$c('a', now()->subHours(23)), $c('b', now()->subMinute())];
    $depassee = $c('a', now()->subHours(25));
    $intactes = [$c('a', now()->addHour()), $c('corbeille', now()->subMinute()), $c('inactif', now()->subMinute())];

    expect(tecJouer('campaigns:start-scheduled'))->toBe(0);
    foreach ($recentes as $id) {
        expect(tecValeur('scraping_campaigns', $id, 'status'))->toBe('running')
            ->and(tecValeur('scraping_campaigns', $id, 'max_companies'))->toBe(40);
    }
    foreach ($intactes as $id) {
        expect(tecValeur('scraping_campaigns', $id, 'status'))->toBe('scheduled');
    }
    expect(tecValeur('scraping_campaigns', $depassee, 'status'))->toBe('paused')
        ->and(tecValeur('scraping_campaigns', $depassee, 'paused_reason'))->toBe(ScrapingCampaign::PAUSE_DEPART_DEPASSE)
        ->and(tecValeur('scraping_campaigns', $depassee, 'started_at'))->toBeNull();
    Queue::assertPushed(LaunchCampaignJob::class, 2);
    Queue::assertPushed(LaunchCampaignJob::class, fn (LaunchCampaignJob $j): bool => $j->campaignId === $recentes[1] && $j->espaceCible === $this->espaces['b']);
    // Chaque tâche porte le jeton de son départ.
    Queue::assertPushed(LaunchCampaignJob::class, static fn (LaunchCampaignJob $j): bool => $j->depart !== null && $j->depart === substr((string) tecValeur('scraping_campaigns', $j->campaignId, 'started_at'), 0, 19));
});

test('l\'erreur d\'un espace n\'arrête pas les autres : les suivants sont servis et la tâche sort en échec', function () {
    [$premier, $second] = collect([$this->espaces['a'], $this->espaces['b']])->sort()->values()->all();
    $ids = array_map(fn (string $e): int => tecLigne('scraping_campaigns', $e, ['created_by' => $this->auteur, 'scheduled_at' => now()->subMinute()]), [$premier, $second]);
    ScrapingCampaign::retrieved(static fn (ScrapingCampaign $c) => $c->workspace_id === $premier ? throw new RuntimeException('panne simulée') : null);
    try {
        expect(tecJouer('campaigns:start-scheduled'))->toBe(1)
            ->and(tecValeur('scraping_campaigns', $ids[0], 'status'))->toBe('scheduled')
            ->and(tecValeur('scraping_campaigns', $ids[1], 'status'))->toBe('running');
    } finally {
        ScrapingCampaign::flushEventListeners();
    }
});

test('campaigns:start-scheduled : une date reçue en UTC part à l\'heure dite, ni avant ni après', function () {
    $c = new ScrapingCampaign(['workspace_id' => $this->espaces['a'], 'created_by' => $this->auteur, 'name' => 'Collecte Exemple', 'status' => 'draft', 'sources' => ['insee'], 'zones' => [['type' => 'department', 'code' => '38']]]);
    $c->setConnection('pgsql_owner')->save();
    foreach (['2027-01-15T09:00:00.000Z' => '2027-01-15 10:00:00', '2027-07-15T08:00:00.000Z' => '2027-07-15 10:00:00'] as $recu => $paris) {
        // Création (affectation) puis modification (`update`) : le même chemin d'écriture.
        $c->update(['status' => 'scheduled', 'scheduled_at' => $recu, 'expires_at' => $recu]);
        expect(tecProprio()->selectOne("SELECT to_char(scheduled_at AT TIME ZONE 'Europe/Paris', 'YYYY-MM-DD HH24:MI:SS') AS h FROM scraping_campaigns WHERE id = ?", [$c->id])->h)->toBe($paris)
            ->and($c->fresh()->scheduled_at->equalTo($recu))->toBeTrue()->and($c->fresh()->expires_at->equalTo($recu))->toBeTrue();
    }
    try {
        foreach (['2027-01-15T09:00' => ['2027-01-15T08:59', '2027-01-15T09:01'], '2027-07-15T08:00' => ['2027-07-15T07:59', '2027-07-15T08:01']] as $depart => [$avant, $apres]) {
            $c->update(['status' => 'scheduled', 'scheduled_at' => $depart . ':00.000Z', 'expires_at' => null]);
            foreach ([$avant => 'scheduled', $apres => 'running'] as $heure => $etat) {
                $this->travelTo(Carbon::parse($heure . ':00Z')->setTimezone('Europe/Paris'));
                tecJouer('campaigns:start-scheduled');
                expect(tecValeur('scraping_campaigns', $c->id, 'status'))->toBe($etat);
            }
            $c->refresh();
        }
    } finally {
        $this->travelBack();
    }
});

test('campaigns:start-scheduled : la planification est éteinte par défaut, seul COLLECTE_PROGRAMMEES_DEMARRAGE l\'ouvre', function () {
    $tache = collect(app(Schedule::class)->events())->sole(static fn ($e): bool => str_ends_with((string) $e->command, 'campaigns:start-scheduled'));
    expect($tache->filtersPass(app()))->toBeFalse();
    config(['collecte.programmees_demarrage' => true]);
    expect($tache->filtersPass(app()))->toBeTrue();
});

test('campaigns:start-scheduled : ni une collecte expirée, ni une collecte annulée entre la lecture et l\'écriture ne part', function () {
    $c = fn (array $plus): int => tecLigne('scraping_campaigns', $this->espaces['a'], $plus + ['created_by' => $this->auteur, 'scheduled_at' => now()->subHour()]);
    $expiree = $c(['expires_at' => now()->subMinute()]);
    $annulee = $c([]);
    ScrapingCampaign::retrieved(static fn (ScrapingCampaign $m) => tecProprio()->table('scraping_campaigns')->where('id', $m->id)->update(['status' => 'cancelled']));
    try {
        expect(tecJouer('campaigns:start-scheduled'))->toBe(0)
            ->and(tecValeur('scraping_campaigns', $expiree, 'status'))->toBe('scheduled')
            ->and(tecValeur('scraping_campaigns', $annulee, 'status'))->toBe('cancelled');
        Queue::assertNothingPushed();
    } finally {
        ScrapingCampaign::flushEventListeners();
    }
});

test('rattachement puis synchronisation : le site qu\'un média a déjà n\'est jamais remplacé, sauf média extrait de sa fiche (naf-extract)', function () {
    $a = $this->espaces['a'];
    tecLigne('companies', $a, ['siren' => '900000441', 'denomination' => 'Nom Unique Exemple', 'website' => 'https://societe.example']);
    $parNom = tecLigne('media', $a, ['publisher' => 'Nom Unique Exemple', 'website' => 'https://blog.example', 'website_method' => 'curated']);
    $parSiren = tecLigne('media', $a, ['siren' => '900000441', 'website' => 'https://titre.example']);
    $sansSite = tecLigne('media', $a, ['siren' => '900000441']);
    $extrait = tecLigne('media', $a, ['siren' => '900000441', 'source' => 'naf-extract', 'website' => 'https://ancien.example']);

    expect(tecJouer('media:link-to-companies'))->toBe(0)->and(tecJouer('media:sync-from-companies'))->toBe(0);
    foreach ([$parNom => 'https://blog.example', $parSiren => 'https://titre.example', $sansSite => 'https://societe.example', $extrait => 'https://societe.example'] as $id => $site) {
        expect(tecValeur('media', $id, 'company_id'))->not->toBeNull()->and(tecValeur('media', $id, 'website'))->toBe($site);
    }
});

test('prospection:score-email-confidence : un contact à la corbeille n\'est pas noté et ne compte pas pour sa société', function () {
    $s = tecLigne('companies', $this->espaces['a'], ['website' => 'https://editions.example', 'website_method' => 'manual']);
    $jete = tecLigne('contacts', $this->espaces['a'], ['company_id' => $s, 'email' => 'accueil@editions.example', 'deleted_at' => now()]);
    $seule = tecLigne('companies', $this->espaces['a'], ['website' => 'https://seule.example', 'website_method' => 'manual']);
    tecLigne('contacts', $this->espaces['a'], ['company_id' => $s, 'email' => 'exemple@gmail.com']);
    tecLigne('contacts', $this->espaces['a'], ['company_id' => $seule, 'email' => 'accueil@seule.example', 'deleted_at' => now()]);

    tecJouer('prospection:score-email-confidence');
    expect(tecValeur('contacts', $jete, 'email_confidence'))->toBeNull()
        ->and(tecValeur('companies', $s, 'best_email_confidence'))->toBe('C')
        ->and(tecValeur('companies', $seule, 'best_email_confidence'))->toBeNull();
});

test('media:link-to-companies : chaque lien posé est journalisé dans son espace, identifiants et méthode seulement', function () {
    $attendus = [];
    foreach (['a', 'b'] as $cle) {
        $e = $this->espaces[$cle];
        $editeur = tecLigne('companies', $e, ['siren' => '900000441', 'denomination' => 'Editeur Exemple']);
        $unique = tecLigne('companies', $e, ['denomination' => 'Nom Unique Exemple']);
        $attendus[$cle] = [
            ['methode' => 'siren', 'liens' => [['media' => tecLigne('media', $e, ['siren' => '900000441']), 'entreprise' => $editeur]]],
            ['methode' => 'nom', 'liens' => [['media' => tecLigne('media', $e, ['publisher' => 'Nom Unique Exemple']), 'entreprise' => $unique]]],
        ];
        tecLigne('media', $e, ['publisher' => 'Sans Correspondance']);
    }

    tecJouer('media:link-to-companies');
    tecJouer('media:link-to-companies'); // plus rien à rattacher : aucune ligne de plus
    foreach ($attendus as $cle => $contextes) {
        $lignes = tecProprio()->table('business_events')->where('workspace_id', $this->espaces[$cle])->orderBy('id')->get();
        expect($lignes->pluck('action')->unique()->all())->toBe(['media.entreprise.rattachee'])
            ->and($lignes->map(static fn ($l): array => json_decode((string) $l->context, true))->all())->toEqual($contextes);
    }
});

test('campaigns:start-scheduled : une mise en file qui échoue rend la collecte à la programmation, sans arrêter les autres', function () {
    $c = fn (): int => tecLigne('scraping_campaigns', $this->espaces['a'], ['created_by' => $this->auteur, 'scheduled_at' => now()->subMinute()]);
    [$enPanne, $suivante] = [$c(), $c()];

    [$code, $erreurs, $parties] = tecFileEnPanne($enPanne);
    expect($code)->toBe(1)
        ->and(tecValeur('scraping_campaigns', $enPanne, 'status'))->toBe('scheduled')
        ->and(tecValeur('scraping_campaigns', $enPanne, 'started_at'))->toBeNull()
        ->and(tecValeur('scraping_campaigns', $suivante, 'status'))->toBe('running')
        ->and($parties)->toBe([$suivante])
        ->and($erreurs)->toHaveCount(1)
        ->and($erreurs[0]->context)->toBe(['workspace_id' => $this->espaces['a'], 'campaign_id' => $enPanne, 'exception' => RuntimeException::class, 'rendue' => true])
        ->and($erreurs[0]->message)->not->toContain('@');
});

test('campaigns:start-scheduled : si la mise en file échoue mais que la collecte a été changée entre-temps, ce changement reste', function (array $changement) {
    $id = tecLigne('scraping_campaigns', $this->espaces['a'], ['created_by' => $this->auteur, 'scheduled_at' => now()->subMinute()]);

    [$code, $erreurs] = tecFileEnPanne($id, static fn () => tecProprio()->table('scraping_campaigns')->where('id', $id)->update($changement));
    expect($code)->toBe(1)->and($erreurs[0]->context['rendue'])->toBeFalse();
    foreach ($changement as $colonne => $valeur) {
        expect((string) tecValeur('scraping_campaigns', $id, $colonne))->toStartWith($valeur);
    }
})->with([
    'annulée' => [['status' => 'cancelled']],
    'relancée' => [['status' => 'running', 'started_at' => '2026-01-05 10:00:00']],
    'déjà commencée' => [['status' => 'running', 'runs_total' => '1']],
]);
