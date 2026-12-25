<?php

/**
 * Les veilles qui LISENT les tables cloisonnées, jouées SOUS LE RÔLE DE PRODUCTION (`axion_app`, RLS forcée).
 *
 * Sans espace courant, PostgreSQL rend 0 ligne : la veille finit en succès et n'alerte jamais. Les autres tests tournent
 * sous le propriétaire, qui contourne la RLS : ils ne voient pas ce défaut. Chaque cas est joué sous les deux rôles, pour
 * prouver aussi qu'aucun espace n'est compté deux fois. Données inventées, aucun réseau (sonde factice).
 */

use App\Envoi\Sante\Constat;
use App\Envoi\Sante\DepotSante;
use App\Envoi\Sante\EmetteurAlerteSante;
use App\Envoi\Sante\EmetteurAlerteSocle;
use App\Envoi\Sante\MesuresSante;
use App\Envoi\Sante\SondeSante;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

dataset('rôles', ['proprio', 'app']);

function vrlsEspace(float $plafondEur = 100): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Vrls', 'slug' => 'vrls-' . substr($id, 0, 8), 'cost_cap_eur' => $plafondEur, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function vrlsPassages(string $ws, int $echecs, int $succes): void
{
    foreach (['failed' => $echecs, 'success' => $succes] as $statut => $n) {
        for ($i = 0; $i < $n; $i++) {
            DB::table('scraper_runs')->insert(['workspace_id' => $ws, 'source' => 'test', 'status' => $statut]);
        }
    }
}

function vrlsCout(string $ws, float $eur): void
{
    DB::table('llm_usage')->insert(['workspace_id' => $ws, 'use_case_slug' => 'test', 'provider' => 'test', 'model' => 'test', 'cost_eur' => $eur]);
}

function vrlsServeur(string $ws, string $source, bool $actif = true): void
{
    DB::table('envoi_serveurs')->insert(['workspace_id' => $ws, 'source' => $source, 'url_base' => 'https://envoi.example.test', 'actif' => $actif]);
}

/**
 * Joue `$corps` sans aucun espace posé, sous le rôle demandé, et vérifie qu'aucun espace ne reste posé.
 *
 * @template T
 *
 * @param  Closure(): T  $corps
 * @return T
 */
function vrlsSous(string $role, Closure $corps): mixed
{
    WorkspaceContext::clear();
    if ($role === 'app') {
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
        expect(DB::selectOne('SELECT current_user AS u')->u)->toBe('axion_app')->and(DB::table('scraper_runs')->count())->toBe(0);
    }
    try {
        $rendu = $corps();
        expect(WorkspaceContext::current())->toBeNull();

        return $rendu;
    } finally {
        if ($role === 'app') {
            DB::statement('RESET ROLE');
        }
    }
}

/** @return list<array<string, mixed>> les anomalies de l'unique alerte partie (liste vide : aucune alerte) */
function vrlsAnomalies(string $role): array
{
    config(['alertes.actif' => false]); // journal seul : c'est lui qu'on lit
    $alertes = [];
    Log::shouldReceive('critical')->andReturnUsing(function (string $m, array $c) use (&$alertes): void {
        $alertes[] = $c['anomalies'];
    });
    Log::shouldReceive('warning', 'info', 'error', 'debug');
    expect(vrlsSous($role, fn (): int => Artisan::call('anomaly:detect')))->toBe(0)->and(count($alertes))->toBeLessThanOrEqual(1);

    return $alertes[0] ?? [];
}

test('anomaly:detect voit les échecs de collecte, additionnés entre espaces comme avant', function (string $role) {
    // 12 + 12 : aucun espace n'atteint seul le minimum de 20 passages, la plateforme oui.
    vrlsPassages(vrlsEspace(), 6, 6);
    vrlsPassages(vrlsEspace(), 0, 12);

    expect(vrlsAnomalies($role))->toBe([['kind' => 'scraping_failure_rate', 'value' => 0.25, 'threshold' => 0.15, 'window' => '1h']]);
})->with('rôles');

test('anomaly:detect voit le coût de chaque espace, comparé à SON plafond', function (string $role) {
    [$a, $b] = [vrlsEspace(10), vrlsEspace(100)];
    vrlsCout($a, 5);
    vrlsCout($a, 4);
    vrlsCout($b, 9);

    expect(vrlsAnomalies($role))->toBe([['kind' => 'llm_cost_near_cap', 'workspace_id' => $a, 'value' => 9.0, 'threshold' => 8.0]]);
})->with('rôles');

test('anomaly:detect : un plafond de coût à 0 veut dire « pas de plafond » (comme LLMRouterService), donc aucune alerte', function (string $role) {
    vrlsCout(vrlsEspace(0), 50);

    expect(vrlsAnomalies($role))->toBe([]);
})->with('rôles');

test('anomaly:detect : le message dit les seuils réellement appliqués, pas une moyenne qui n’existe pas', function () {
    vrlsCout(vrlsEspace(10), 9);
    config(['alertes.actif' => false]);
    $corps = '';
    Log::shouldReceive('critical')->once()->andReturnUsing(function (string $m, array $c) use (&$corps): void {
        $corps = $c['corps'];
    });
    Log::shouldReceive('warning', 'info', 'error', 'debug');
    Artisan::call('anomaly:detect');

    expect($corps)->not->toContain('moyenne mobile')->toContain('15 %')->toContain('20 passages')->toContain('80 %')->toContain('depuis le début du mois')->not->toContain('depuis minuit');
});

test('anomaly:detect se tait quand tout va bien', function (string $role) {
    $ws = vrlsEspace();
    vrlsPassages($ws, 1, 24);
    vrlsCout($ws, 5);

    expect(vrlsAnomalies($role))->toBe([]);
})->with('rôles');

test('la liste des serveurs actifs couvre tous les espaces, chacun une fois, sans les serveurs éteints', function (string $role) {
    $espaces = [vrlsEspace(), vrlsEspace()];
    sort($espaces);
    vrlsServeur($espaces[1], 'src-c');
    vrlsServeur($espaces[0], 'src-b');
    vrlsServeur($espaces[0], 'src-a');
    vrlsServeur($espaces[0], 'src-d', false);

    expect(vrlsSous($role, fn (): array => app(DepotSante::class)->serveursActifs()))
        ->toBe([[$espaces[0], 'src-a'], [$espaces[0], 'src-b'], [$espaces[1], 'src-c']]);
})->with('rôles');

test('l’expéditeur des alertes est comparé aux boîtes et domaines de TOUS les espaces, corbeille comprise', function (string $role) {
    [$a, $b, $c] = [vrlsEspace(), vrlsEspace(), vrlsEspace()];
    DB::table('envoi_domaines')->insert(['workspace_id' => $b, 'nom' => 'news.prospect.example', 'achete_le' => '2026-01-01']);
    DB::table('envoi_domaines')->insert(['workspace_id' => $c, 'nom' => 'corbeille.example', 'achete_le' => '2026-01-01']);
    DB::table('envoi_boites')->insert(['workspace_id' => $a, 'adresse' => 'Commercial@Autre.Example', 'hote' => 'smtp.exemple.test', 'port' => 587, 'chiffrement' => 'starttls', 'identifiants_chiffres' => 'x']);
    DB::table('workspaces')->where('id', $c)->update(['deleted_at' => now()]);
    $adresses = ['alertes@app.prospect.example', 'commercial@autre.example', 'alertes@corbeille.example', 'alertes@app.example.test'];

    expect(vrlsSous($role, fn (): array => array_map(EmetteurAlerteSocle::expediteurEstDeProspection(...), $adresses)))->toBe([true, true, true, false]);

    // L'espace courant de l'appelant est rendu, côté PHP comme côté PostgreSQL.
    WorkspaceContext::run($a, function () use ($a, $adresses): void {
        EmetteurAlerteSocle::expediteurEstDeProspection($adresses[3]);
        expect(WorkspaceContext::current())->toBe($a)
            ->and(DB::selectOne("SELECT current_setting('app.current_workspace_id', true) AS e")->e)->toBe($a);
    });
})->with('rôles');

test('alerte de santé refusée ou invérifiable : rien ne part, et son contenu reste dans une trace critique', function (string $cas) {
    Mail::fake();
    config(['alertes.actif' => true, 'alertes.email.destinataire' => 'resp@example.test', 'mail.from.address' => 'alertes@app.prospect.example']);
    $ws = vrlsEspace();
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => 'prospect.example', 'achete_le' => '2026-01-01']);
    if ($cas === 'panne de lecture') {
        config(['mail.from.address' => 'alertes@app.example.test']);
        DB::statement('ALTER TABLE envoi_domaines RENAME TO envoi_domaines_absente'); // annulé avec la transaction du test
    }
    $traces = [];
    Log::shouldReceive('critical')->andReturnUsing(function (string $m, array $c) use (&$traces): void {
        $traces[] = $c;
    });
    Log::shouldReceive('warning', 'info', 'error', 'debug');
    $emis = vrlsSous('app', function () use ($ws): bool {
        DB::beginTransaction(); // la lecture en panne ne casse que ce point de reprise, pas la transaction du test
        try {
            return app(EmetteurAlerteSocle::class)->alerter($ws, 'src', new Constat('disque', Constat::CRITIQUE, 'disque libre : 5 %'));
        } finally {
            DB::rollBack();
        }
    });

    expect($emis)->toBeFalse()->and($traces)->toHaveCount(1)
        ->and($traces[0])->toMatchArray(['workspace_id' => $ws, 'source' => 'src', 'code' => 'disque', 'gravite' => Constat::CRITIQUE, 'detail' => 'disque libre : 5 %']);
    Mail::assertNothingSent();
})->with(['expéditeur de prospection', 'panne de lecture']);

test('envoi:supervision-sante sonde les serveurs de chaque espace et alerte', function (string $role) {
    $espaces = [vrlsEspace(), vrlsEspace()];
    sort($espaces);
    foreach ($espaces as $ws) {
        vrlsServeur($ws, 'src');
    }
    config(['envoi.reel_actif' => true, 'envoi.k1_actif' => true, 'envoi.sante.actif' => true]);
    app()->instance(SondeSante::class, new class implements SondeSante
    {
        public function mesurer(string $workspaceId, string $source): MesuresSante
        {
            return MesuresSante::depuis(['file_age_s' => 10, 'disque_libre_pct' => 60.0, 'memoire_libre_pct' => 14.0, 'certificat_jours' => 80,
                'tunnel_ok' => true, 'ntp_synchro' => true, 'horloge_unix' => now()->getTimestamp()]);
        }
    });
    app()->instance(EmetteurAlerteSante::class, $emetteur = new class implements EmetteurAlerteSante
    {
        /** @var list<array{string, string}> */
        public array $envoyees = [];

        public function alerter(string $workspaceId, string $source, Constat $c): bool
        {
            $this->envoyees[] = [$workspaceId, $c->code];

            return true;
        }
    });

    expect(vrlsSous($role, fn (): int => Artisan::call('envoi:supervision-sante')))->toBe(0)
        ->and($emetteur->envoyees)->toBe([[$espaces[0], 'memoire'], [$espaces[1], 'memoire']]);
})->with('rôles');
