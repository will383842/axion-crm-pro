<?php

/**
 * Deux clics SIMULTANÉS sur « Créer la fiche » ne créent ni deux entreprises ni deux contacts. La course est JOUÉE : deux vrais processus, sous le rôle
 * applicatif (RLS armée), retenus ensemble par une connexion tierce puis lâchés. Sans `RefreshDatabase` ; espace propre au test, retiré à la fin.
 * Données fictives.
 */

use App\Crm\Ingest\SituationEnrichissement;
use Illuminate\Support\Facades\DB;
use Tests\Support\BancMicroCrm as B;
use Tests\Support\EspaceValide;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    B::ouvrir();
    $this->ws = B::espace();
});

afterEach(fn () => EspaceValide::retirer($this->ws));

/** @return array{0: resource, 1: array<int, resource>} */
function clicLancer(string $ws, int $id, string $empreinte): array
{
    $c = config('database.connections.pgsql');
    $p = proc_open([PHP_BINARY, base_path('tests/Support/validations-concurrentes.php'), $ws, (string) $id, $empreinte], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path(), array_merge(getenv(), [
        'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'ENVOI_REEL_ACTIF' => 'false', 'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'],
        'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password'], 'CRM_DB_APP_ROLE_ENABLED' => 'true',
        'DB_APP_USERNAME' => (string) config('database.connections.pgsql_app.username'), 'DB_APP_PASSWORD' => (string) config('database.connections.pgsql_app.password'),
        'CRM_OPT_OUT_PHONE_HMAC_KEY' => str_repeat('k', 32), 'LOG_CHANNEL' => 'null',
    ]));
    expect($p)->not->toBeFalse();

    return [$p, $tubes];
}

/** @param array{0: resource, 1: array<int, resource>} $clic */
function clicFinir(array $clic): string
{
    $sortie = trim(stream_get_contents($clic[1][1]) . stream_get_contents($clic[1][2]));
    proc_close($clic[0]);

    return $sortie;
}

it('deux clics en même temps : une seule entreprise, un seul contact, le second doit revoir', function (bool $memeLigne, string $second): void {
    $un = B::file($this->ws);
    $lignes = [$un, $memeLigne ? $un : B::file($this->ws, [], ['prenom' => 'Paul', 'nom' => 'Modele', 'email' => 'paul@exemple.test', 'telephone' => null])];
    $empreintes = array_map(fn (int $id): string => B::dans($this->ws, fn (): string => (string) app(SituationEnrichissement::class)->detail($this->ws, $id)['empreinte']), $lignes);

    $c = config('database.connections.pgsql');
    $tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tiers->beginTransaction();
    $tiers->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))')->execute(['reseau_enrichissements:' . $this->ws]);
    $clics = array_map(fn (int $id, string $e): array => clicLancer($this->ws, $id, $e), $lignes, $empreintes);
    $bloques = 0;
    for ($i = 0; $i < 600 && $bloques < 2; $i++) { // les deux attendent vraiment, ensemble
        usleep(25000);
        $bloques = (int) DB::selectOne("SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND wait_event = 'advisory'")->n;
    }
    $tiers->rollBack();
    $sorties = array_map(clicFinir(...), $clics);
    sort($sorties);

    expect($bloques)->toBe(2)->and($sorties)->toBe(['FAIT', $second])
        ->and(B::dans($this->ws, fn (): array => [DB::table('companies')->where('workspace_id', $this->ws)->count(), DB::table('contacts')->where('workspace_id', $this->ws)->count()]))->toBe([1, 1]);
})->with(['double clic sur la même ligne' => [true, 'deja_decidee'], 'deux lignes de la même entreprise nouvelle' => [false, 'situation_changee']]);
