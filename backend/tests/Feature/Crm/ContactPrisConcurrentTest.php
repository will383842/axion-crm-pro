<?php

/**
 * Deux « contact pris » EN MÊME TEMPS sur la même fiche : deux processus PHP réels, retenus par une troisième connexion pour que le
 * croisement ait lieu à chaque passage. Sans `RefreshDatabase` : les sessions doivent voir des données validées. Données fictives.
 */

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EspaceValide;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->ws = F::espace('zz-contact-pris');
    $this->auteur = User::create(['id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Personne factice', 'password_hash' => 'x'])->id;
});
afterEach(function () {
    EspaceValide::retirer($this->ws);
    DB::table('users')->where('id', $this->auteur)->delete();
});

it('n’écrit qu’une ligne quand deux appels arrivent ensemble', function () {
    $fiche = F::sansSiren($this->ws, 'ZZ Contact Pris');
    $c = config('database.connections.pgsql');
    $tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tiers->beginTransaction();
    $tiers->query("SELECT pg_advisory_xact_lock(hashtextextended('contact-pris:{$this->ws}:company:{$fiche}', 0))");
    $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'ENVOI_REEL_ACTIF' => 'false', 'LOG_CHANNEL' => 'null', 'DB_HOST' => (string) $c['host'],
        'DB_PORT' => (string) $c['port'], 'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password']]);
    $ouvriers = [];
    foreach ([0, 1] as $i) {
        $ouvriers[$i] = [proc_open([PHP_BINARY, base_path('tests/Support/contact-pris-concurrent.php'), $this->ws, (string) $fiche, $this->auteur], [1 => ['pipe', 'w']], $tubes, base_path(), $env), $tubes[1]];
    }
    for ($i = 0; $i < 600; $i++) {
        $bloques = (int) DB::selectOne('SELECT count(*) AS n FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0')->n;
        if ($bloques >= 2) {
            break;
        }
        usleep(25000);
    }
    $tiers->rollBack(); // les deux partent
    $rendus = [];
    foreach ($ouvriers as [$processus, $tube]) {
        $rendus[] = trim((string) stream_get_contents($tube));
        proc_close($processus);
    }
    sort($rendus);

    expect($bloques)->toBe(2)->and($rendus)->toBe(['DEJA', 'NOTE'])
        ->and(DB::table('activities')->where('workspace_id', $this->ws)->where('kind', 'contact_pris')->count())->toBe(1);
});
