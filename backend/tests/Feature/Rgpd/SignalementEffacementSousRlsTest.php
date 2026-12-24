<?php

/**
 * Une demande d'effacement est SIGNALÉE sous le rôle de production.
 *
 * `notifications` porte une RLS stricte et forcée : hors contexte d'espace, `axion_app` ne peut rien y écrire. `SiteGdprService`
 * appelle le signalement APRÈS avoir rendu ce contexte ; le refus était attrapé, donc ni notification ni e-mail. La suite tourne
 * sous un SUPERUSER et ne le voyait pas : ici, tout passe par la connexion `pgsql_app`, données semées et nettoyées par le propriétaire.
 */

use App\Crm\Ingest\AlerteArchiveOrigines;
use App\Crm\Rgpd\SignalementDemandeEffacement;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Socle\Alertes\AlerteMail;
use App\Support\WorkspaceContext;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function serProprio(): Connection
{
    return DB::connection('pgsql_owner');
}

/** Un espace et son compte `owner` (rôle propre à l'espace : il part avec lui). */
function serEspace(): string
{
    $o = serProprio();
    [$ws, $user] = [(string) Str::uuid(), (string) Str::uuid()];
    $slug = 'zz-ser-' . substr($ws, 0, 8);
    $dates = ['created_at' => now(), 'updated_at' => now()];
    $o->table('workspaces')->insert(['id' => $ws, 'slug' => $slug, 'name' => 'ZZ SER', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true] + $dates);
    $o->table('users')->insert(['id' => $user, 'email' => $slug . '@example.invalid', 'name' => 'ZZ owner', 'current_workspace_id' => $ws, 'first_login_completed_at' => now()] + $dates);
    $role = $o->table('roles')->insertGetId(['team_id' => $ws, 'name' => 'owner', 'guard_name' => 'web'] + $dates);
    $o->table('model_has_roles')->insert(['role_id' => $role, 'model_type' => User::class, 'model_id' => $user, 'team_id' => $ws]);
    $o->table('permissions')->insertOrIgnore(['name' => 'rgpd.handle', 'guard_name' => 'web'] + $dates);
    $o->table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $o->table('permissions')->where('name', 'rgpd.handle')->value('id')]);

    return $ws;
}

function serDemande(string $ws, string $statut = 'pending'): void
{
    serProprio()->table('rgpd_requests')->insert(['workspace_id' => $ws, 'type' => 'erasure', 'status' => $statut,
        'subject_email' => 'zz.demande.' . Str::lower(Str::random(6)) . '@example.invalid', 'requested_at' => now()->subHour(), 'metadata' => '{}']);
}

function serNotifications(string $ws, string $type = SignalementDemandeEffacement::TYPE): int
{
    return serProprio()->table('notifications')->where('workspace_id', $ws)->where('type', $type)->count();
}

/** L'effacement par la VRAIE route signée du site. */
function serPosterSite(string $ws, string $email, int $decalage = 0): TestResponse
{
    config(['crm.ingest.enabled' => true, 'crm.ingest.hmac_secret' => 'secret-de-test', 'crm.ingest.business_workspace' => 'zz-ser-' . substr($ws, 0, 8)]);
    $corps = json_encode(['action' => 'erase', 'person_key' => hash('sha256', $email), 'email' => $email, 'scope' => 'business'], JSON_THROW_ON_ERROR);
    $heure = (string) (time() - $decalage);

    return test()->call('POST', '/api/internal/site-sync/gdpr', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_SITE_TIMESTAMP' => $heure,
        'HTTP_X_SITE_SIGNATURE' => hash_hmac('sha256', $heure . '.' . $corps, 'secret-de-test'),
    ], $corps);
}

beforeEach(function () {
    // La chaîne d'audit est partagée : aucune écriture validée ici.
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturn(1);
    $this->permissionDejaLa = serProprio()->table('permissions')->where('name', 'rgpd.handle')->exists();
    $this->precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_app');
    Mail::fake();
});

afterEach(function () {
    WorkspaceContext::clear();
    DB::setDefaultConnection($this->precedente);
    DB::connection('pgsql_app')->disconnect();
    $o = serProprio();
    $o->table('opt_out')->where('email_hash', hash('sha256', 'zz.ser@example.invalid'))->delete();
    $o->table('users')->where('email', 'like', 'zz-ser-%')->update(['current_workspace_id' => null]);
    $o->table('workspaces')->where('slug', 'like', 'zz-ser-%')->delete();
    $o->table('users')->where('email', 'like', 'zz-ser-%')->delete();
    if (! $this->permissionDejaLa) {
        $o->table('permissions')->where('name', 'rgpd.handle')->delete();
    }
    $o->disconnect();
});

test('TÉMOIN : le rôle de ce fichier subit la RLS', function () {
    $role = DB::selectOne('SELECT rolsuper OR rolbypassrls AS voit FROM pg_roles WHERE rolname = current_user');
    expect($role->voit)->toBeFalse();
});

test('route du site : notification ET e-mail, contexte rendu, et un rejeu ne re-signale pas', function () {
    $ws = serEspace();
    config(['alertes.actif' => true, 'alertes.email.destinataire' => 'zz-ser-' . substr($ws, 0, 8) . '@example.invalid']);

    serPosterSite($ws, 'zz.ser@example.invalid')->assertOk();
    expect(serProprio()->table('rgpd_requests')->where('workspace_id', $ws)->where('status', 'pending')->count())->toBe(1)
        ->and(serNotifications($ws))->toBe(1)
        ->and(WorkspaceContext::current())->toBeNull()
        ->and((string) DB::selectOne("SELECT current_setting('app.current_workspace_id', true) AS v")->v)->toBe('');
    // Le compte des demandes ouvertes est lu DANS l'espace (hors contexte, il valait 0).
    expect((string) serProprio()->table('notifications')->where('workspace_id', $ws)->where('type', 'alerte.attention')->value('body'))->toContain('Demandes ouvertes : 1');
    Mail::assertSent(AlerteMail::class, 1);

    serPosterSite($ws, 'zz.ser@example.invalid', -1)->assertOk(); // signé APRÈS le premier, même si la seconde change entre les deux : sinon 401 anti-rejeu
    expect(serNotifications($ws))->toBe(1);
});

test('route de la console : la demande est signalée une fois', function () {
    $ws = serEspace();

    $this->actingAs(User::where('current_workspace_id', $ws)->firstOrFail())
        ->postJson('/api/v1/rgpd/requests', ['type' => 'erasure', 'subject_email' => 'zz.ser@example.invalid'])->assertCreated();

    expect(serNotifications($ws))->toBe(1);
});

test('appelé depuis un AUTRE espace, dans une transaction : l’appelant retrouve son contexte et sa transaction, même si le signal échoue', function () {
    [$ws, $autre] = [serEspace(), serEspace()];
    $signalerPuisEcrire = function () use ($ws, $autre): void {
        WorkspaceContext::run($autre, fn () => DB::transaction(function () use ($ws, $autre): void {
            SignalementDemandeEffacement::signaler($ws, 'site');
            expect(WorkspaceContext::current())->toBe($autre);
            // Écrit sous la RLS de l'appelant : refusé si le contexte n'est pas rendu, ou si la transaction est morte.
            DB::table('rgpd_requests')->insert(['workspace_id' => $autre, 'type' => 'access', 'status' => 'pending', 'subject_email' => 'zz.suite@example.invalid']);
        }));
    };

    $signalerPuisEcrire();
    expect(serNotifications($ws))->toBe(1);

    serProprio()->statement("ALTER TABLE notifications ADD CONSTRAINT zz_ser_panne CHECK (workspace_id <> '{$ws}') NOT VALID");
    try {
        $signalerPuisEcrire();
    } finally {
        serProprio()->statement('ALTER TABLE notifications DROP CONSTRAINT zz_ser_panne');
    }
    expect(serNotifications($ws))->toBe(1)
        ->and(serProprio()->table('rgpd_requests')->where('workspace_id', $autre)->count())->toBe(2);
});

test('rattrapage du matin : une demande ouverte jamais signalée l’est UNE fois, les autres jamais', function () {
    [$oubliee, $signalee, $soldee] = [serEspace(), serEspace(), serEspace()];
    serDemande($oubliee);
    serDemande($signalee);
    SignalementDemandeEffacement::signaler($signalee, 'console');
    serDemande($soldee, 'done');

    $this->artisan('rgpd:verifications-en-attente')->assertSuccessful();
    expect([serNotifications($oubliee), serNotifications($signalee), serNotifications($soldee)])->toBe([1, 1, 0]);

    $this->artisan('rgpd:verifications-en-attente')->assertSuccessful();
    expect(serNotifications($oubliee))->toBe(1);
});

test('rattrapage : sans propriétaire à prévenir, aucune alerte n’est répétée chaque matin', function () {
    $ws = serEspace();
    serProprio()->table('roles')->where('team_id', $ws)->delete();
    serDemande($ws);
    config(['alertes.actif' => true, 'alertes.email.destinataire' => 'zz-ser@example.invalid']);

    $this->artisan('rgpd:verifications-en-attente')->assertSuccessful();

    expect(serNotifications($ws))->toBe(0);
    Mail::assertNothingSent();
});

test('AlerteArchiveOrigines, dans le contexte que pose l’ingestion, s’écrit bien sous axion_app', function () {
    $ws = serEspace();

    WorkspaceContext::run($ws, fn () => DB::transaction(fn () => AlerteArchiveOrigines::siFranchi($ws, 1, 200, 201)));

    expect(serNotifications($ws, AlerteArchiveOrigines::TYPE))->toBe(1);
});

test('la route du site ne journalise que la classe et le code d’une erreur SQL, jamais ses valeurs', function () {
    $ws = serEspace();
    $journal = [];
    Log::listen(function ($e) use (&$journal): void {
        $journal[] = json_encode([$e->message, $e->context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    });
    serProprio()->statement("ALTER TABLE rgpd_requests ADD CONSTRAINT zz_ser_refus CHECK (workspace_id <> '{$ws}') NOT VALID");
    try {
        serPosterSite($ws, 'zz.ser@example.invalid')->assertStatus(500)->assertExactJson(['error' => 'gdpr_failed']);
    } finally {
        serProprio()->statement('ALTER TABLE rgpd_requests DROP CONSTRAINT zz_ser_refus');
    }

    expect(implode("\n", $journal))->toContain('site-sync/gdpr en erreur')->toContain('QueryException')->toContain('23514')
        ->not->toContain('zz.ser@example.invalid')->not->toContain('insert into');
});
