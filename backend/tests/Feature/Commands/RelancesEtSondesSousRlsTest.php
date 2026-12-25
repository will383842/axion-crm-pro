<?php

/**
 * Deux relances et deux sondes planifiées, jouées SOUS LE RÔLE DE PRODUCTION (`axion_app`, RLS forcée, sans BYPASSRLS), sans espace posé
 * au départ : elles ne voyaient aucune ligne et finissaient en succès. Données inventées, semées et retirées par le propriétaire ; file
 * simulée, aucun réseau.
 */

use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Jobs\EnrichCompanyJob;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function rssProprio(): Connection
{
    return DB::connection('pgsql_owner');
}

/** @param array<string, mixed> $colonnes */
function rssEspace(array $colonnes = []): string
{
    $id = (string) Str::uuid();
    rssProprio()->table('workspaces')->insert($colonnes + ['id' => $id, 'slug' => 'rss-' . Str::lower(Str::random(8)), 'name' => 'Rss',
        'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @param array<string, mixed> $colonnes */
function rssFiche(string $espace, array $colonnes = [], int $jours = 40): int
{
    return (int) rssProprio()->table('companies')->insertGetId($colonnes + ['workspace_id' => $espace, 'siren' => F::siren(), 'denomination' => 'ZZ LIBRE',
        'discovery_source' => 'insee', 'created_at' => now()->subDays($jours), 'updated_at' => now()->subDays($jours)]);
}

function rssContact(string $espace, ?string $email, ?string $cle = null): void
{
    rssProprio()->table('contacts')->insert(['workspace_id' => $espace, 'company_id' => rssFiche($espace), 'last_name' => 'Zz-' . Str::random(8),
        'email' => $email, 'person_key' => $cle, 'created_at' => now(), 'updated_at' => now()]);
}

/** @return array{0: int, 1: string} code et sortie, sous `axion_app`, sans espace au départ ni à l'arrivée */
function rssJouer(string $ligne): array
{
    $precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_app');
    try {
        WorkspaceContext::clear();
        $role = DB::selectOne('SELECT current_user AS u, rolbypassrls OR rolsuper AS contourne FROM pg_roles WHERE rolname = current_user');
        expect($role->u)->toBe('axion_app')->and($role->contourne)->toBeFalse();
        $code = Artisan::call($ligne);
        expect(WorkspaceContext::current())->toBeNull();

        return [$code, Artisan::output()];
    } finally {
        WorkspaceContext::clear();
        DB::setDefaultConnection($precedente);
    }
}

/** @return list<int> */
function rssEnFile(): array
{
    return Queue::pushed(EnrichCompanyJob::class)->map(static fn (EnrichCompanyJob $j): int => $j->companyId)->values()->all();
}

const RSS_ARCHIVEE = ['prospection_status' => 'archived_no_email', 'archive_reason' => 'no_email'];
const RSS_EN_ATTENTE = ['signals' => '{"google_places_pending": {"reason": "monthly_quota_exceeded"}}'];

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
    config(['crm.person_key.secret' => 'secret-fictif-de-test', 'crm.enrichissement.payant_actif' => true]);
    $this->espaces = ['a' => rssEspace(), 'b' => rssEspace(), 'inactif' => rssEspace(['is_active' => false]), 'corbeille' => rssEspace(['deleted_at' => now()])];
});

afterEach(function () {
    $o = rssProprio();
    foreach (['contacts', 'companies'] as $table) {
        $o->table($table)->whereIn('workspace_id', $this->espaces)->delete();
    }
    // Registre en ajout seul : déclencheur suspendu le temps de retirer CES lignes de test.
    $o->statement("SET session_replication_role = 'replica'");
    $o->table('envoi_oppositions_registre')->whereIn('workspace_id', $this->espaces)->delete();
    $o->statement("SET session_replication_role = 'origin'");
    $o->table('workspaces')->whereIn('id', $this->espaces)->delete();
    DB::connection('pgsql_app')->disconnect();
    $o->disconnect();
});

dataset('relances', [
    'archives' => ['companies:rescrape-archives', RSS_ARCHIVEE],
    'Google Places' => ['companies:retry-google-places', RSS_EN_ATTENTE],
]);

test('relance : les fiches de chaque espace ACTIF sont vues, chacune part dans SON espace, les plus anciennes d’abord', function (string $commande, array $etat) {
    $a = rssFiche($this->espaces['a'], $etat, 40);
    $b = rssFiche($this->espaces['b'], $etat, 60);
    $recente = rssFiche($this->espaces['a'], $etat, 35);
    rssFiche($this->espaces['a']); // ni archivée ni en attente
    rssFiche($this->espaces['inactif'], $etat, 90);
    rssFiche($this->espaces['corbeille'], $etat, 90);

    expect(rssJouer("{$commande} --appliquer --limit=2")[0])->toBe(0)->and(rssEnFile())->toBe([$b, $a]);
    Queue::assertPushed(EnrichCompanyJob::class, fn (EnrichCompanyJob $j): bool => $j->companyId === $b && $j->espaceCible === $this->espaces['b']);

    Queue::fake();
    rssJouer("{$commande} --appliquer --workspace={$this->espaces['a']}");
    expect(rssEnFile())->toBe([$a, $recente]);
})->with('relances');

test('relance, ligne EXACTE du planificateur : les fiches sont comptées, rien ne part', function (string $commande, array $etat) {
    rssFiche($this->espaces['a'], $etat);
    rssFiche($this->espaces['b'], $etat);
    $ligne = collect(app(Schedule::class)->events())->map(static fn ($e): string => Str::after((string) $e->command, "'artisan' "))
        ->sole(static fn (string $c): bool => explode(' ', $c)[0] === $commande);
    expect($ligne)->not->toContain('--appliquer');

    foreach ([$ligne, "{$commande} --appliquer --dry-run"] as $jouee) {
        [$code, $sortie] = rssJouer($jouee);
        expect($code)->toBe(0)->and($sortie)->toContain('Found 2 companies')->toContain('À blanc');
    }
    Queue::assertNothingPushed();
})->with('relances');

test('relance des archives : l’opposition est lue dans l’espace de la fiche', function () {
    $siren = F::siren();
    rssFiche($this->espaces['a'], RSS_ARCHIVEE + ['siren' => $siren], 60);
    $libre = rssFiche($this->espaces['b'], RSS_ARCHIVEE + ['siren' => $siren], 50);
    rssProprio()->table('envoi_oppositions_registre')->insert(['workspace_id' => $this->espaces['a'], 'portee' => 'organisation',
        'empreinte' => RegistreOppositionManuel::empreinte($siren), 'valeur' => $siren, 'motif' => 'test', 'auteur' => 'test']);

    rssJouer('companies:rescrape-archives --appliquer --limit=1');

    expect(rssEnFile())->toBe([$libre]);
});

test('relance, espace demandé inconnu, inactif, à la corbeille ou vide : dit, sortie en échec, rien ne part', function (string $commande, array $etat) {
    foreach ($this->espaces as $e) {
        rssFiche($e, $etat);
    }
    foreach ([(string) Str::uuid(), 'zz-inconnu', '', $this->espaces['inactif'], $this->espaces['corbeille']] as $demande) {
        [$code, $sortie] = rssJouer("{$commande} --appliquer --workspace=\"{$demande}\"");
        expect($code)->toBe(1)->and($sortie)->toContain('Espace inconnu ou inactif')->not->toContain('Found');
    }
    Queue::assertNothingPushed();

    expect(rssJouer("{$commande} --appliquer --workspace=" . strtoupper($this->espaces['a']))[0])->toBe(0); // témoin
    Queue::assertPushed(EnrichCompanyJob::class, 1);
})->with('relances');

test('relance Google Places : une fiche opposée ne prend pas de place, une adresse en rebond n’en est pas une ; registre illisible : rien ne part de cet espace', function () {
    $siren = F::siren();
    rssFiche($this->espaces['a'], RSS_EN_ATTENTE + ['siren' => $siren], 90);
    rssProprio()->table('envoi_oppositions_registre')->insert(array_map(fn (array $l): array => $l + ['workspace_id' => $this->espaces['a'], 'motif' => 'test', 'auteur' => 'test'], [
        ['portee' => 'organisation', 'empreinte' => RegistreOppositionManuel::empreinte($siren), 'valeur' => $siren],
        ['portee' => 'domaine', 'empreinte' => RegistreOppositionManuel::empreinte('zz-refus.example'), 'valeur' => 'zz-refus.example'],
    ]));
    rssFiche($this->espaces['a'], RSS_EN_ATTENTE + ['email_generic' => 'zz@zz-refus.example'], 80);
    $rebond = 'zz-' . Str::lower(Str::random(8)) . '@zz-a.example';
    rssProprio()->table('email_suppressions')->insert(['scope' => 'business', 'email_hash' => ListeSuppression::empreinte($rebond), 'reason' => ListeSuppression::REBOND_DUR, 'source' => 'test']);
    $a = [rssFiche($this->espaces['a'], RSS_EN_ATTENTE + ['email_generic' => $rebond], 70), rssFiche($this->espaces['a'], RSS_EN_ATTENTE, 60)];
    $b = rssFiche($this->espaces['b'], RSS_EN_ATTENTE + ['siren' => $siren], 50); // opposée dans l'AUTRE espace seulement

    try {
        foreach ([1 => [$a[0]], 2 => $a, 5 => [...$a, $b]] as $limite => $attendues) {
            Queue::fake();
            expect(rssJouer("companies:retry-google-places --appliquer --limit={$limite}")[0])->toBe(0)->and(rssEnFile())->toBe($attendues);
        }

        Queue::fake();
        rssPanne('envoi_oppositions_registre', $this->espaces['a']);
        expect(rssJouer('companies:retry-google-places --appliquer')[0])->toBe(1)->and(rssEnFile())->toBe([$b]);
    } finally {
        rssProprio()->table('email_suppressions')->where('email_hash', ListeSuppression::empreinte($rebond))->delete();
    }
});

test('relance, petite limite ou petit quota restant : les fiches opposées sont écartées par lots d’au moins 200, jamais plus de relances que demandé', function (string $commande, array $etat) {
    config(['services.google.places.monthly_quota_limit' => 1]);
    rssProprio()->table('envoi_oppositions_registre')->insert(['portee' => 'domaine', 'empreinte' => RegistreOppositionManuel::empreinte('zz-refus.example'), 'valeur' => 'zz-refus.example',
        'workspace_id' => $this->espaces['a'], 'motif' => 'test', 'auteur' => 'test']);
    foreach (range(1, 6) as $i) {
        rssFiche($this->espaces['a'], $etat + ['email_generic' => "zz{$i}@zz-refus.example"], 90);
    }
    $libres = [rssFiche($this->espaces['a'], $etat, 70), rssFiche($this->espaces['a'], $etat, 60)];
    $lectures = 0;
    DB::listen(function ($q) use (&$lectures): void {
        $lectures += str_starts_with($q->sql, 'select') && (str_contains($q->sql, 'google_places_pending') || str_contains($q->sql, '"archive_reason" =')) ? 1 : 0;
    });

    expect(rssJouer("{$commande} --appliquer --workspace={$this->espaces['a']}")[0])->toBe(0)
        ->and(rssEnFile())->toBe([$libres[0]])
        ->and($lectures)->toBe(1);
})->with([
    'archives' => ['companies:rescrape-archives --limit=1', RSS_ARCHIVEE],
    'Google Places' => ['companies:retry-google-places', RSS_EN_ATTENTE],
]);

test('relance des archives : une fiche opposée par son adresse connue ne prend pas de place, une adresse en rebond si', function () {
    rssProprio()->table('envoi_oppositions_registre')->insert(['portee' => 'domaine', 'empreinte' => RegistreOppositionManuel::empreinte('zz-refus.example'), 'valeur' => 'zz-refus.example',
        'workspace_id' => $this->espaces['a'], 'motif' => 'test', 'auteur' => 'test']);
    rssFiche($this->espaces['a'], RSS_ARCHIVEE + ['email_generic' => 'zz@zz-refus.example'], 90);
    $rebond = 'zz-' . Str::lower(Str::random(8)) . '@zz-a.example';
    rssProprio()->table('email_suppressions')->insert(['scope' => 'business', 'email_hash' => ListeSuppression::empreinte($rebond), 'reason' => ListeSuppression::REBOND_DUR, 'source' => 'test']);
    $a = [rssFiche($this->espaces['a'], RSS_ARCHIVEE + ['email_generic' => $rebond], 80), rssFiche($this->espaces['a'], RSS_ARCHIVEE, 70)];
    $b = rssFiche($this->espaces['b'], RSS_ARCHIVEE + ['email_generic' => 'zz@zz-refus.example'], 60); // opposée dans l'AUTRE espace seulement

    try {
        foreach ([1 => [$a[0]], 5 => [...$a, $b]] as $limite => $attendues) {
            Queue::fake();
            expect(rssJouer("companies:rescrape-archives --appliquer --limit={$limite}")[0])->toBe(0)->and(rssEnFile())->toBe($attendues);
        }
    } finally {
        rssProprio()->table('email_suppressions')->where('email_hash', ListeSuppression::empreinte($rebond))->delete();
    }
});

/** Une lecture en panne dans UN espace, une fois la requête partie. */
function rssPanne(string $table, string $espace): void
{
    DB::connection('pgsql_app')->beforeExecuting(static function (string $sql) use ($table, $espace): void {
        if (str_contains($sql, "from \"{$table}\"") && WorkspaceContext::current() === $espace) {
            throw new RuntimeException('panne fictive');
        }
    });
}

test('sonde des non diffusibles : elle voit chaque espace, inactif et corbeille compris, et n’écrit rien', function (string $cle) {
    foreach ($this->espaces as $e) {
        rssFiche($e);
    }
    [$code, $sortie] = rssJouer('crm:sonde-non-diffusibles');
    expect($code)->toBe(0)->and($sortie)->toContain('sur 4 fiches vivantes');

    $id = rssFiche($this->espaces[$cle], ['denomination' => '[ND] [ND]']);
    $photo = static fn (): string => (string) json_encode(rssProprio()->table('companies')->orderBy('id')->get());
    $avant = $photo();
    [$code, $sortie] = rssJouer('crm:sonde-non-diffusibles');
    expect($code)->toBe(1)->and($sortie)->toContain('1 fiche(s) VIVANTES')->and($photo())->toBe($avant)->and($id)->toBeGreaterThan(0);
})->with(['a', 'b', 'inactif', 'corbeille']);

test('sonde des clés de personne : elle compte les personnes de chaque espace', function () {
    rssContact($this->espaces['a'], 'zz-1@zz-a.example', 'cle-1');
    rssContact($this->espaces['b'], null);
    [$code, $sortie] = rssJouer('crm:sonde-cle-personne');
    expect($code)->toBe(0)->and($sortie)->toContain('1 fiche(s) rattachee(s)')->toContain('1 sans adresse');

    rssContact($this->espaces['a'], 'zz-2@zz-a.example');
    rssContact($this->espaces['b'], 'zz-3@zz-a.example');
    [$code, $sortie] = rssJouer('crm:sonde-cle-personne');
    expect($code)->toBe(1)->and($sortie)->toContain('2 fiche(s) portent une adresse SANS cle');
});

test('sonde qui n’a rien pu lire : elle le dit et sort en échec, au lieu d’annoncer zéro', function (string $commande, string $table, string $zero) {
    [$code, $sortie] = rssJouer($commande); // aucune ligne dans aucun espace
    expect($code)->toBe(1)->and($sortie)->toContain('SONDE AVEUGLE')->not->toContain($zero);

    foreach (['a', 'b'] as $cle) {
        rssContact($this->espaces[$cle], "zz-{$cle}@zz-a.example", "cle-{$cle}");
    }
    [$code, $sortie] = rssJouer($commande); // témoin : tout est lu
    expect($code)->toBe(0)->and($sortie)->toContain($zero)->not->toContain('SONDE');

    rssPanne($table, $this->espaces['a']);
    [$code, $sortie] = rssJouer($commande); // un espace en panne : les autres sont lus, le compte est dit incomplet
    expect($code)->toBe(1)->and($sortie)->toContain('SONDE PARTIELLE : 1 espace')->not->toContain($zero);
})->with([
    'non diffusibles' => ['crm:sonde-non-diffusibles', 'companies', 'Aucune fiche non diffusible'],
    'clés de personne' => ['crm:sonde-cle-personne', 'contacts', 'aucune fiche en attente'],
]);
