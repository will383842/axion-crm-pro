<?php

/**
 * DEUX ENREGISTREMENTS AU MÊME INSTANT, avec la même version lue : un seul passe, l'autre reçoit le refus habituel (409).
 *
 * La course est JOUÉE : deux processus PHP réels, chacun sa connexion, et une troisième qui retient la ligne jusqu'à ce que les deux
 * attendent. Sans `RefreshDatabase` : les sessions doivent voir des données validées. Espace propre au test, retiré à la fin.
 * Données fictives (dépôt public).
 */

use App\Models\User;
use App\Services\Audit\AuditHashChain;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EspaceValide;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Artisan::call('migrate', ['--force' => true]); // sans effet sur une base à jour
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    Gate::before(static fn (): bool => true);
    $this->ws = F::espace('zz-saisies');
    $this->compte = User::create([
        'id' => (string) Str::uuid(), 'email' => Str::uuid() . '@example.test', 'name' => 'Compte', 'password_hash' => Hash::make('MotDePasseDeTest12345!'),
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $this->compte->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner']);
    $this->actingAs($this->compte);
    $c = config('database.connections.pgsql');
    $this->tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
});

afterEach(function () {
    if ($this->tiers->inTransaction()) {
        $this->tiers->rollBack();
    }
    EspaceValide::retirer($this->ws);
    DB::table('users')->where('id', $this->compte->id)->delete();
});

/**
 * La ligne est retenue, les deux enregistrements partent, puis elle est rendue quand les deux attendent.
 *
 * @return list<string> les deux codes HTTP, triés
 */
function sasCourse(object $t, string $ligne, string $chemin, string $champ, string $version): array
{
    $t->tiers->beginTransaction();
    $t->tiers->query("SELECT 1 FROM {$ligne} FOR UPDATE")->fetchAll();

    $c = config('database.connections.pgsql');
    $ouvriers = [];
    foreach (['Saisie une', 'Saisie deux'] as $valeur) {
        $p = proc_open(
            [PHP_BINARY, base_path('tests/Support/ouvrier_saisie.php'), (string) $t->compte->id, $chemin, json_encode([$champ => $valeur]), $version],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $tubes,
            base_path(),
            array_merge(getenv(), [
                'APP_ENV' => 'testing', 'ENVOI_REEL_ACTIF' => 'false', 'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'],
                'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password'], 'LOG_CHANNEL' => 'null',
            ]),
        );
        expect($p)->not->toBeFalse();
        $ouvriers[] = [$p, $tubes];
    }

    $enAttente = 0;
    for ($i = 0; $i < 600 && $enAttente < 2; $i++) {
        usleep(100_000);
        $enAttente = (int) $t->tiers->query('SELECT count(DISTINCT pid) FROM pg_locks WHERE NOT granted')->fetchColumn();
    }
    $t->tiers->commit();

    $codes = [];
    foreach ($ouvriers as [$p, $tubes]) {
        $codes[] = trim(stream_get_contents($tubes[1]) . stream_get_contents($tubes[2]));
        proc_close($p);
    }
    sort($codes);
    expect($enAttente)->toBe(2, 'les deux enregistrements devaient attendre la ligne : ' . implode(' | ', $codes));

    return $codes;
}

test('segment : deux enregistrements au même instant, un seul passe', function () {
    $id = (int) DB::table('email_audiences')->insertGetId(['workspace_id' => $this->ws, 'name' => 'Avant', 'criteria' => '{"all":[]}', 'created_at' => now(), 'updated_at' => now()]);
    $url = "/api/v1/audiences/{$id}";
    $version = (string) $this->getJson($url)->assertOk()->json('data.version');

    expect(sasCourse($this, "email_audiences WHERE id = {$id}", $url, 'name', $version))->toBe(['200', '409']);
});

test('liste manuelle : deux enregistrements au même instant, un seul passe', function () {
    $id = (int) DB::table('listes_manuelles')->insertGetId(['workspace_id' => $this->ws, 'nom' => 'Avant', 'created_at' => now(), 'updated_at' => now()]);
    $url = "/api/v1/listes-manuelles/{$id}";
    $version = (string) $this->getJson($url)->assertOk()->json('data.version');

    expect(sasCourse($this, "listes_manuelles WHERE id = {$id}", $url, 'nom', $version))->toBe(['200', '409']);
});

test('secteur : deux renommages au même instant, un seul passe', function () {
    // Référentiel global et jamais effacé : le libellé d'origine est remis à la fin.
    $avant = (string) DB::table('referentiel_secteurs')->where('code', 'droit')->value('libelle');
    try {
        $ligne = collect($this->getJson('/api/v1/reglages/secteurs')->assertOk()->json())->firstWhere('code', 'droit');

        expect(sasCourse($this, "referentiel_secteurs WHERE code = 'droit'", '/api/v1/reglages/secteurs/droit', 'libelle', (string) $ligne['version']))->toBe(['200', '409']);
    } finally {
        DB::table('referentiel_secteurs')->where('code', 'droit')->update(['libelle' => $avant]);
    }
});
