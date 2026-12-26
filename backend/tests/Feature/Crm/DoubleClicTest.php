<?php

/**
 * Recette V1-V2, m1, m4 et m8 — un double clic ne fait qu'une action, et le second appel rend le compte rendu du premier.
 * De vrais appels simultanés : deux processus, deux connexions, sous `axion_app` (RLS active). Données FICTIVES.
 */

use App\Models\ScrapingCampaign;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Support\Partners\IdempotencePartners;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\RolesPartages;
use Tests\TestCase;

uses(TestCase::class);

// Sans `RefreshDatabase` : les deux appels simultanés doivent voir des données validées. Tout est nettoyé ensuite.
beforeEach(function () {
    config(['crm.console_v2' => true]);
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $this->roles = RolesPartages::lire();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->registre = (int) DB::table(IdempotencePartners::TABLE)->max('id');
    $this->cache = sys_get_temp_dir() . '/double-clic-' . Str::random(8);
    $this->ws = F::espace('zz-double-clic');
    $this->compte = dcCompte($this->ws);
    $this->comptes = [$this->compte->id];
});

afterEach(function () {
    File::deleteDirectory($this->cache);
    DB::transaction(function (): void {
        DB::statement("SET LOCAL session_replication_role = 'replica'"); // journaux en ajout seul : ces lignes de test seulement
        $tables = DB::select("SELECT c.relname AS nom FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid WHERE a.attname = 'workspace_id' AND NOT a.attisdropped AND c.relkind IN ('r', 'p') AND NOT c.relispartition AND c.relnamespace = 'public'::regnamespace");
        foreach ($tables as $table) {
            DB::table($table->nom)->where('workspace_id', $this->ws)->delete();
        }
        DB::table(IdempotencePartners::TABLE)->where('id', '>', $this->registre)->delete();
        DB::table('model_has_roles')->where('team_id', $this->ws)->delete();
        DB::table('users')->whereIn('id', $this->comptes)->delete();
        DB::table('workspaces')->where('id', $this->ws)->delete();
        RolesPartages::rendre($this->roles);
    });
});

function dcCompte(string $ws): User
{
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'zz-' . Str::random(10) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'fictif',
        'current_workspace_id' => $ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($ws);
    $u->unsetRelation('roles')->assignRole('owner');

    return $u->unsetRelation('roles');
}

/** @return array{0: string, 1: string, 2: array<string, mixed>, 3: Closure(): int} [méthode, chemin, corps, nombre d'actions faites] */
function dcGeste(string $geste, string $ws, string $compte): array
{
    $collecte = ['name' => 'ZZ Collecte', 'sources' => ['insee'], 'zones' => [['type' => 'department', 'code' => '38']], 'max_companies' => 10, 'max_duration_minutes' => 10, 'max_requests_per_minute' => 5];
    $prospect = function () use ($ws): string {
        DB::table('collecte_sites')->insert(['id' => $site = (string) Str::uuid(), 'workspace_id' => $ws, 'domaine' => 's-' . Str::lower(Str::random(8)) . '.exemple.test']);
        DB::table('commerciaux_collectes')->insert(['id' => $id = (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'url' => 'https://exemple.test/a',
            'nom' => 'Agent Fictif', 'telephone' => '+33612345678', 'departement' => '38', 'moteur' => 'http']);

        return $id;
    };
    $compter = static fn (string $table): Closure => static fn (): int => DB::table($table)->where('workspace_id', $ws)->count();

    if ($geste === 'créer une collecte') {
        return ['POST', 'collectes', $collecte, $compter('scraping_campaigns')];
    }
    if ($geste === 'lancer une collecte') {
        $id = ScrapingCampaign::create($collecte + ['workspace_id' => $ws, 'created_by' => $compte, 'status' => 'draft'])->id;

        return ['POST', "collectes/{$id}/start", [], static fn (): int => DB::table('scraping_campaigns')->where('id', $id)->where('status', 'running')->count()];
    }
    if ($geste === 'créer une demande RGPD') {
        return ['POST', 'rgpd/requests', ['type' => 'access', 'subject_email' => 'zz-demande@example.test'], $compter('rgpd_requests')];
    }
    if ($geste === 'corriger un prospect') {
        $id = $prospect();
        $lu = DB::table('commerciaux_collectes')->where('id', $id)->value('modifie_le');

        return ['PUT', "prospects-apporteurs/{$id}", ['nom' => 'Agent Corrige', 'updated_at' => $lu],
            static fn (): int => DB::table('commerciaux_collectes')->where('id', $id)->where('nom', 'Agent Corrige')->count()];
    }
    if ($geste === 'créer un segment de contacts') {
        $prospect();

        return ['POST', 'prospects-segments', ['canal' => 'appel', 'criteres' => ['departement' => ['38']], 'nom' => 'ZZ Segment'], $compter('segments_prospects')];
    }
    F::fiche($ws, 'ZZ Usine', ['siren' => '900000611']);
    if ($geste === 'importer des contacts') {
        return ['POST', 'crm/contacts/import', ['lignes' => [['ligne' => 2, 'prenom' => 'Zoe', 'nom' => 'ZZCLIC', 'email' => 'zoe@zz-usine.example.test', 'organisation' => 'ZZ Usine', 'provenance' => 'salon']]], $compter('contacts')];
    }
    $liste = DB::table('listes_manuelles')->insertGetId(['workspace_id' => $ws, 'nom' => 'ZZ Liste', 'created_at' => now(), 'updated_at' => now()]);

    return ['POST', "listes-manuelles/{$liste}/import", ['contenu' => "siren\n900000611", 'a_blanc' => false], $compter('listes_manuelles_membres')];
}

const DC_GESTES = ['créer une collecte', 'lancer une collecte', 'créer une demande RGPD', 'corriger un prospect', 'créer un segment de contacts', 'importer des contacts', 'importer dans une liste'];

test('deux clics EN MÊME TEMPS : une seule action, deux fois le même compte rendu', function (string $geste) {
    [$methode, $chemin, $corps, $faites] = dcGeste($geste, $this->ws, $this->compte->id);
    $c = config('database.connections.pgsql');
    $appel = json_encode(['compte' => $this->compte->id, 'methode' => $methode, 'chemin' => $chemin, 'corps' => $corps, 'cle' => (string) Str::uuid(), 'cache' => $this->cache], JSON_THROW_ON_ERROR);
    $ouvriers = [];
    foreach ([1, 2] as $_) {
        $p = proc_open([PHP_BINARY, base_path('tests/Support/appel-concurrent.php'), $appel], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $tubes, base_path(), array_merge(getenv(), [
            'APP_ENV' => 'testing', 'ENVOI_REEL_ACTIF' => 'false', 'CRM_DB_APP_ROLE_ENABLED' => 'true', 'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'],
            'DB_DATABASE' => (string) $c['database'], 'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password'],
            'LOG_CHANNEL' => 'null', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]));
        $ouvriers[] = [$p, $tubes];
    }
    foreach ($ouvriers as [, $tubes]) {
        expect(fgets($tubes[1]))->toBe("pret\n");
    }
    foreach ($ouvriers as [, $tubes]) {
        fwrite($tubes[0], "partez\n");
    }
    $rendus = [];
    foreach ($ouvriers as [$p, $tubes]) {
        $rendus[] = json_decode($brut = stream_get_contents($tubes[1]) . stream_get_contents($tubes[2]), true) ?? $brut;
        proc_close($p);
    }

    expect($rendus[0]['role'] ?? $rendus[0])->toBe('axion_app')
        ->and($faites())->toBe(1, json_encode($rendus, JSON_UNESCAPED_UNICODE))
        ->and($rendus[0]['code'])->toBe($rendus[1]['code'])->toBeIn([200, 201])
        ->and(array_filter($rendus[0]['corps']))->toEqual(array_filter($rendus[1]['corps'])) // un compteur encore à zéro n'est pas dit à la création
        ->and($rendus[0]['rejoue'])->not->toBe($rendus[1]['rejoue'])
        ->and($rendus[0]['departs'] + $rendus[1]['departs'])->toBe($geste === 'lancer une collecte' ? 1 : 0);
    if ($geste === 'importer des contacts') {
        expect($rendus[1]['corps']['rapport'])->toMatchArray(['crees' => 1, 'doublons' => []]);
    }
    if ($geste === 'importer dans une liste') {
        expect($rendus[1]['corps']['data']['ajout'])->toMatchArray(['ajoutes' => 1, 'deja_presents' => 0]);
    }
})->with(DC_GESTES);

test('une clé ne sert qu’à son geste, à son compte, et un refus n’est pas retenu', function () {
    $this->actingAs($this->compte);
    $creer = fn (string $adresse, ?string $cle) => $this->postJson('/api/v1/rgpd/requests', ['type' => 'access', 'subject_email' => $adresse], $cle === null ? [] : ['Idempotency-Key' => $cle]);
    $cle = (string) Str::uuid();

    $creer('illisible', $cle)->assertStatus(422);
    $premiere = $creer('zz-un@example.test', $cle)->assertCreated()->json('id');
    $creer('zz-un@example.test', $cle)->assertCreated()->assertJsonPath('id', $premiere)->assertHeader('Idempotent-Replayed', 'true');
    $creer('zz-deux@example.test', $cle)->assertStatus(409)->assertJsonPath('error', 'cle_reutilisee');
    $creer('zz-un@example.test', 'x')->assertStatus(400);

    // Vouloir deux demandes reste possible : autre clé, ou aucune.
    expect($creer('zz-un@example.test', (string) Str::uuid())->assertCreated()->json('id'))->not->toBe($premiere)
        ->and($creer('zz-un@example.test', null)->assertCreated()->json('id'))->not->toBe($premiere);

    $collegue = dcCompte($this->ws);
    $this->comptes[] = $collegue->id;
    $this->actingAs($collegue);
    expect($creer('zz-un@example.test', $cle)->assertCreated()->json('id'))->not->toBe($premiere);

    // Ni adresse ni clé en clair dans le registre.
    $registre = json_encode(DB::table(IdempotencePartners::TABLE)->where('id', '>', $this->registre)->get());
    expect($registre)->not->toContain($cle)->not->toContain('example.test');
});

test('un geste refusé se retente avec la même clé ; une vraie saisie concurrente reste refusée', function () {
    $this->actingAs($this->compte);
    [, $chemin, $corps] = dcGeste('corriger un prospect', $this->ws, $this->compte->id);
    $cle = ['Idempotency-Key' => (string) Str::uuid()];
    $this->putJson("/api/v1/{$chemin}", ['updated_at' => '2020-01-01 00:00:00'] + $corps, $cle)->assertStatus(409)->assertJsonPath('error', 'version_conflict');
    $this->putJson("/api/v1/{$chemin}", $corps, $cle)->assertOk();
    $this->putJson("/api/v1/{$chemin}", ['nom' => 'Autre Saisie'] + $corps, ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(409)->assertJsonPath('error', 'version_conflict');
});
