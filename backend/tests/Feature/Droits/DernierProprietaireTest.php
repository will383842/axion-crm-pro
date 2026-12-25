<?php

/**
 * Un espace ne perd jamais son dernier propriétaire : lui seul nomme un autre propriétaire, et celui de l'espace principal règle l'IA commune.
 * Tous les chemins : changer un rôle, fermer un compte (dans tous ses espaces), traiter un effacement RGPD. Données FICTIVES.
 */

use App\Models\RgpdRequest;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Services\Auth\EspaceSansProprietaire;
use App\Services\Rgpd\GdprErasureService;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class);

// Sans `RefreshDatabase` : les deux demandes simultanées doivent voir des données validées. Tout est nettoyé ensuite.
beforeEach(function () {
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $this->sansRoles = DB::table('roles')->doesntExist();
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espaces = [$this->ws = F::espace('zz-proprietaire'), $this->autre = F::espace('zz-proprietaire-autre')];
    $this->comptes = [];
    $this->compte = function (string $role, array $attrs = [], ?string $ws = null): User {
        $u = User::create($attrs + ['id' => (string) Str::uuid(), 'email' => 'zz-' . Str::random(10) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'fictif',
            'current_workspace_id' => $ws ?? $this->ws, 'first_login_completed_at' => now()]);
        $this->comptes[] = $u->id;
        dpRole($u, $ws ?? $this->ws, $role);

        return $u;
    };
    $this->proprietaires = fn (?string $ws = null): int => DB::table('user_workspaces AS uw')->join('users AS u', 'u.id', '=', 'uw.user_id')
        ->where('uw.workspace_id', $ws ?? $this->ws)->where('uw.role_slug', 'owner')->whereNull('uw.revoked_at')->whereNull('u.deleted_at')->count();
});

afterEach(function () {
    DB::transaction(function (): void {
        DB::statement("SET LOCAL session_replication_role = 'replica'"); // journaux en ajout seul : ces lignes de test seulement
        foreach (['business_events', 'rgpd_requests', 'user_workspaces', 'contacts', 'companies'] as $table) {
            DB::table($table)->whereIn('workspace_id', $this->espaces)->delete();
        }
        DB::table('model_has_roles')->whereIn('team_id', $this->espaces)->delete();
        $adresses = DB::table('users')->whereIn('id', $this->comptes)->pluck('email')->map(fn ($e): string => hash('sha256', mb_strtolower((string) $e)));
        foreach (['opt_out', 'crm_outbound_events'] as $table) {
            DB::table($table)->whereIn('email_hash', $adresses)->delete();
        }
        DB::table('opt_out')->where('phone', '+33600000031')->delete();
        DB::table('users')->whereIn('id', $this->comptes)->delete();
        DB::table('workspaces')->whereIn('id', $this->espaces)->delete();
        foreach ($this->sansRoles ? ['role_has_permissions', 'roles', 'permissions'] : [] as $table) { // rendus comme trouvés
            DB::table($table)->delete();
        }
    });
});

function dpRole(User $u, string $ws, string $role): void
{
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $ws, 'role_slug' => $role]);
    setPermissionsTeamId($ws);
    $u->unsetRelation('roles')->assignRole($role);
    $u->unsetRelation('roles');
}

const DP_MESSAGE = 'Cet espace n’aurait plus aucun propriétaire. Nommez d’abord un autre propriétaire et attendez qu’il ait choisi son mot de passe.';

test('le dernier propriétaire ne change pas son propre rôle ; dès qu’il y en a un autre, il le peut', function () {
    $seul = ($this->compte)('owner');
    ($this->compte)('admin');
    $this->actingAs($seul);

    $this->putJson("/api/v1/users/{$seul->id}", ['role' => 'admin'])->assertStatus(422)->assertJsonPath('message', DP_MESSAGE);
    expect(($this->proprietaires)())->toBe(1);
    $this->putJson("/api/v1/users/{$seul->id}", ['name' => 'ZZ Neuf', 'role' => 'owner'])->assertOk(); // rien ne se perd

    ($this->compte)('owner');
    $this->putJson("/api/v1/users/{$seul->id}", ['role' => 'admin'])->assertOk();
    expect(($this->proprietaires)())->toBe(1);
});

test('ne compte pas comme propriétaire restant : invité sans mot de passe, compte fermé, appartenance révoquée, propriétaire d’un autre espace', function (string $cas) {
    $seul = ($this->compte)('owner');
    $second = ($this->compte)('owner', $cas === 'invité' ? ['password_hash' => null] : [], $cas === 'autre espace' ? $this->autre : null);
    match ($cas) {
        'fermé' => DB::table('users')->where('id', $second->id)->update(['deleted_at' => now()]),
        'révoqué' => DB::table('user_workspaces')->where('user_id', $second->id)->update(['revoked_at' => now()]),
        default => null,
    };

    $this->actingAs($seul)->putJson("/api/v1/users/{$seul->id}", ['role' => 'viewer'])->assertStatus(422)->assertJsonPath('message', DP_MESSAGE);
})->with(['invité', 'fermé', 'révoqué', 'autre espace']);

test('fermer un compte : refusé s’il est le dernier propriétaire d’un AUTRE espace, sans nommer cet espace', function () {
    $moi = ($this->compte)('owner');
    $collegue = ($this->compte)('admin');
    dpRole($collegue, $this->autre, 'owner');
    $this->actingAs($moi);

    $r = $this->deleteJson("/api/v1/users/{$collegue->id}")->assertStatus(422);
    expect($r->json('message'))->toStartWith('Un autre espace n’aurait plus aucun propriétaire.')->not->toContain('zz-proprietaire')
        ->and($collegue->fresh()->trashed())->toBeFalse();

    ($this->compte)('owner', [], $this->autre);
    $this->deleteJson("/api/v1/users/{$collegue->id}")->assertOk();
});

test('effacement RGPD du dernier propriétaire : refusé, mais la prospection s’arrête, une seule fois ; accepté dès qu’il y en a un autre', function (string $connexion) {
    $seul = ($this->compte)('owner');
    $fiche = F::contact($this->ws, F::sansSiren($this->ws, 'ZZ Proprietaire'), 'Zed', 'ZZPROPRIO', ['email' => $seul->email, 'phone' => '+33 6 00 00 00 31']);
    $demande = RgpdRequest::create(['workspace_id' => $this->ws, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => $seul->email, 'requested_at' => now()]);
    $empreinte = hash('sha256', mb_strtolower($seul->email));
    $traces = fn (): array => [DB::table('opt_out')->where('email_hash', $empreinte)->orderBy('scope')->pluck('reason', 'scope')->all(), DB::table('opt_out')->where('phone', '+33600000031')->count(),
        DB::table('crm_outbound_events')->where('email_hash', $empreinte)->count()];
    $traiter = function (User $par) use ($demande, $connexion): TestResponse {
        $this->actingAs($par);
        DB::setDefaultConnection($connexion);
        try {
            return $this->postJson("/api/v1/rgpd/requests/{$demande->id}/process");
        } finally {
            DB::setDefaultConnection('pgsql');
        }
    };

    $traiter($seul)->assertStatus(422)->assertJsonPath('prospection_arretee', true)
        ->assertJsonPath('message', 'La prospection est arrêtée pour cette personne. L’effacement, lui, reste à faire. ' . DP_MESSAGE);
    $apres = $traces();
    expect($apres)->toBe([['business' => 'gdpr_art21', 'vivier' => 'gdpr_art21'], 2, 2]) // comme une demande d'opposition
        ->and(DB::table('contacts')->where('id', $fiche)->first(['deleted_at', 'metadata']))->deleted_at->toBeNull()->metadata->toContain('telephone_ecarte_le')
        ->and($seul->fresh()->trashed())->toBeFalse()->and($demande->fresh())->status->toBe('pending')->processed_at->toBeNull();
    $marque = $demande->fresh()->metadata['prospection_arretee_le'];
    DB::table('crm_outbound_events')->where('email_hash', $empreinte)->update(['status' => 'gave_up']); // un nouveau geste repartirait vers le site

    $traiter($seul)->assertStatus(422)->assertJsonPath('prospection_arretee', true);
    expect($traces())->toBe($apres)->and($demande->fresh()->metadata['prospection_arretee_le'])->toBe($marque);

    $traiter(($this->compte)('owner'))->assertOk();
    expect($seul->fresh()->trashed())->toBeTrue()->and(($this->proprietaires)())->toBe(1)->and($demande->fresh()->status)->toBe('done')
        ->and($traces()[0])->toBe($apres[0]);
})->with(['propriétaire de la base' => ['pgsql'], 'rôle applicatif' => ['pgsql_app']]);

test('effacement refusé et opposition impossible à enregistrer : rien n’est dit arrêté, la demande reste intacte', function () {
    $seul = ($this->compte)('owner');
    $demande = RgpdRequest::create(['workspace_id' => $this->ws, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => $seul->email, 'requested_at' => now()]);
    $this->partialMock(GdprErasureService::class)->shouldReceive('erase')->andThrow(EspaceSansProprietaire::withMessages(['role' => DP_MESSAGE]))
        ->shouldReceive('opposerAuTelephone')->andThrow(new RuntimeException('registre illisible'));

    $this->actingAs($seul)->postJson("/api/v1/rgpd/requests/{$demande->id}/process")->assertStatus(500);

    expect(DB::table('opt_out')->where('email_hash', hash('sha256', mb_strtolower($seul->email)))->exists())->toBeFalse()
        ->and($demande->fresh())->status->toBe('pending')->metadata->not->toHaveKey('prospection_arretee_le');
});

test('deux propriétaires se retirent l’un l’autre EN MÊME TEMPS : un seul geste passe', function (string $methode) {
    [$a, $b] = [($this->compte)('owner'), ($this->compte)('owner')];
    $c = config('database.connections.pgsql');
    $tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tiers->beginTransaction(); // retient l'espace : les deux demandes ont passé leurs contrôles de droits avant que l'une n'écrive
    $tiers->prepare('SELECT 1 FROM workspaces WHERE id = ? FOR UPDATE')->execute([$this->ws]);
    $ouvriers = [];
    foreach ([[$a, $b], [$b, $a]] as [$acteur, $cible]) {
        $p = proc_open([PHP_BINARY, base_path('tests/Support/proprietaire-concurrent.php'), $acteur->id, $methode, $cible->id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, base_path(), array_merge(getenv(), [
            'APP_ENV' => 'testing', 'ENVOI_REEL_ACTIF' => 'false', 'DB_HOST' => (string) $c['host'], 'DB_PORT' => (string) $c['port'], 'DB_DATABASE' => (string) $c['database'],
            'DB_USERNAME' => (string) $c['username'], 'DB_PASSWORD' => (string) $c['password'], 'LOG_CHANNEL' => 'null', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
        ]));
        $ouvriers[] = [$p, $tubes];
    }
    for ($i = 0; $i < 400 && ($n = (int) DB::scalar('SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND cardinality(pg_blocking_pids(pid)) > 0')) < 2; $i++) {
        usleep(25000);
    }
    $tiers->rollBack();
    $codes = [];
    foreach ($ouvriers as [$p, $tubes]) {
        $codes[] = trim(stream_get_contents($tubes[1]) . stream_get_contents($tubes[2]));
        proc_close($p);
    }
    sort($codes);

    expect($codes)->toBe(['200', '422'])->and($n)->toBe(2)->and(($this->proprietaires)())->toBe(1);
})->with(['PUT', 'DELETE']);
