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
use App\Events\NotificationCreated;
use App\Models\User;
use App\Services\Audit\AuditHashChain;
use App\Socle\Alertes\AlerteMail;
use App\Support\DelaiRequeteSql;
use App\Support\WorkspaceContext;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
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
    // Mémoire durable des requêtes signées : un essai peut signer la même requête que le précédent, dans la même seconde.
    $o->table('canaux_requetes_vues')->where('canal', 'site-sync/gdpr')->delete();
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

    $journal = serJournal(fn () => $this->artisan('rgpd:verifications-en-attente')->assertSuccessful());

    expect(serNotifications($ws))->toBe(0)
        // Mais l'espace n'est pas muet : le journal technique le dit, sans personne dedans.
        ->and($journal)->toContain('aucun propriétaire actif')->toContain($ws)->not->toContain('@')->not->toContain('zz.demande');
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

// ── Suites de la relecture de #1145 : signalement partiel, destinataires isolés, passages simultanés, journal, plusieurs espaces ──

/** Un propriétaire de plus ; `$etat` : valide, supprime (corbeille douce) ou absent (le rôle pointe vers un compte inexistant). */
function serAutreProprietaire(string $ws, string $etat = 'valide'): string
{
    $id = (string) Str::uuid();
    if ($etat !== 'absent') {
        serProprio()->table('users')->insert(['id' => $id, 'email' => 'zz-ser-' . $id . '@example.invalid', 'name' => 'ZZ owner bis', 'current_workspace_id' => $ws,
            'first_login_completed_at' => now(), 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => $etat === 'supprime' ? now() : null]);
    }
    serProprio()->table('model_has_roles')->insert(['role_id' => serProprio()->table('roles')->where('team_id', $ws)->value('id'),
        'model_type' => User::class, 'model_id' => $id, 'team_id' => $ws]);

    return $id;
}

function serRecues(string $user): int
{
    return serProprio()->table('notifications')->where('user_id', $user)->where('type', SignalementDemandeEffacement::TYPE)->count();
}

function serAlertesAllumees(): void
{
    config(['alertes.actif' => true, 'alertes.email.destinataire' => 'zz-ser@example.invalid']);
}

/** @param  callable(): void  $geste */
function serJournal(callable $geste): string
{
    $journal = [];
    Log::listen(function ($e) use (&$journal): void {
        $journal[] = json_encode([$e->level, $e->message, $e->context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    });
    $geste();

    return implode("\n", array_filter($journal, static fn (string $l): bool => ! str_contains($l, 'Broadcasting [')));
}

/** Refuse toute notification à ce compte le temps du geste. */
function serRefuser(string $user, callable $geste): void
{
    serProprio()->statement("ALTER TABLE notifications ADD CONSTRAINT zz_ser_compte CHECK (user_id <> '{$user}') NOT VALID");
    try {
        $geste();
    } finally {
        serProprio()->statement('ALTER TABLE notifications DROP CONSTRAINT zz_ser_compte');
    }
}

test('diffusion en panne : chaque propriétaire a sa notification, l’e-mail part, le journal ne recopie pas le message', function () {
    $ws = serEspace();
    serAutreProprietaire($ws);
    serDemande($ws);
    serAlertesAllumees();
    Event::listen(NotificationCreated::class, fn () => throw new RuntimeException('panne zz.secret@example.invalid'));

    $journal = serJournal(fn () => SignalementDemandeEffacement::signaler($ws, 'site'));

    expect(serNotifications($ws))->toBe(2)
        ->and($journal)->toContain('diffusion en échec')->toContain('RuntimeException')->not->toContain('zz.secret');
    Mail::assertSent(AlerteMail::class, 1);

    $this->artisan('rgpd:verifications-en-attente')->assertSuccessful();
    expect(serNotifications($ws))->toBe(2);
    Mail::assertSent(AlerteMail::class, 1);
});

test('signalement partiel : le rattrapage ne prévient QUE le propriétaire oublié, sans second e-mail', function () {
    $ws = serEspace();
    $premier = (string) serProprio()->table('model_has_roles')->where('team_id', $ws)->value('model_id');
    $second = serAutreProprietaire($ws);
    serDemande($ws);
    serAlertesAllumees();

    // Chacun son tour est refusé : l'ordre de lecture des propriétaires ne compte pas.
    $journal = serJournal(fn () => serRefuser($premier, fn () => SignalementDemandeEffacement::signaler($ws, 'site')));
    expect([serRecues($premier), serRecues($second)])->toBe([0, 1])
        ->and($journal)->toContain('notification refusée')->toContain('23514')
        ->not->toContain('insert into')->not->toContain($premier)->not->toContain('@');
    Mail::assertSent(AlerteMail::class, 1);

    foreach ([1, 2] as $passage) {
        $this->artisan('rgpd:verifications-en-attente')->assertSuccessful();
        expect([serRecues($premier), serRecues($second)])->toBe([1, 1]);
    }
    Mail::assertSent(AlerteMail::class, 1);
});

test('e-mail en panne : il part au rattrapage, une seule fois, sans nouvelle notification', function (string $metadata) {
    $ws = serEspace();
    serDemande($ws);
    serProprio()->table('rgpd_requests')->where('workspace_id', $ws)->update(['metadata' => $metadata]);
    serAlertesAllumees();
    $boite = Mail::getFacadeRoot();
    Mail::shouldReceive('to')->andThrow(new RuntimeException('serveur injoignable'));
    SignalementDemandeEffacement::signaler($ws, 'console');
    expect(serNotifications($ws))->toBe(1);

    Mail::swap($boite);
    foreach ([1, 2] as $passage) {
        $this->travel(1)->days();
        $this->artisan('rgpd:verifications-en-attente')->assertSuccessful();
        Mail::assertSent(AlerteMail::class, 1);
    }
    expect(serNotifications($ws))->toBe(1);
    // La marque s'ajoute, elle n'efface rien de ce que la demande portait.
    $apres = json_decode((string) serProprio()->table('rgpd_requests')->where('workspace_id', $ws)->value('metadata'), true);
    expect(array_diff_key($apres, [SignalementDemandeEffacement::MARQUE => 1]))->toBe(json_decode($metadata, true));
})->with(['console, sans note' => '[]', 'site' => '{"origin": "site-sync-gdpr"}'])->after(fn () => $this->travelBack());

test('alertes éteintes : la demande n’est pas annotée et rien n’est à rattraper', function () {
    $ws = serEspace();
    serDemande($ws);
    SignalementDemandeEffacement::signaler($ws, 'site');

    serAlertesAllumees();
    $this->artisan('rgpd:verifications-en-attente')->assertSuccessful();

    expect(serProprio()->table('rgpd_requests')->where('workspace_id', $ws)->value('metadata'))->toBe('{}');
    Mail::assertNothingSent();
});

test('propriétaire inexistant ou supprimé : les autres sont prévenus, l’écart est visible sans identifiant, rien ne se répète', function (string $etat) {
    $ws = serEspace();
    $invalide = serAutreProprietaire($ws, $etat);
    serDemande($ws);
    serAlertesAllumees();

    $journal = serJournal(fn () => $this->artisan('rgpd:verifications-en-attente')->assertSuccessful());
    expect([serNotifications($ws), serRecues($invalide)])->toBe([1, 0])
        ->and($journal)->toContain('propriétaires sans compte actif')->toContain('"nombre":1')->not->toContain($invalide)->not->toContain('@');

    $this->artisan('rgpd:verifications-en-attente')->assertSuccessful();
    expect(serNotifications($ws))->toBe(1);
    Mail::assertSent(AlerteMail::class, 1);
})->with(['absent', 'supprime']);

test('deux rattrapages simultanés : le second passe son tour ; une demande qui vient d’arriver n’est pas « oubliée »', function () {
    [$ws, $recente] = [serEspace(), serEspace()];
    serDemande($ws);
    serDemande($recente);
    serProprio()->table('rgpd_requests')->where('workspace_id', $recente)->update(['requested_at' => now()->subMinute()]);
    $cle = SignalementDemandeEffacement::TYPE . ':rattrapage:' . $ws;

    serProprio()->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$cle]);
    expect(SignalementDemandeEffacement::rattraper($ws))->toBeFalse()->and(serNotifications($ws))->toBe(0);

    serProprio()->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$cle]);
    expect(SignalementDemandeEffacement::rattraper($ws))->toBeTrue()->and(serNotifications($ws))->toBe(1)
        ->and(SignalementDemandeEffacement::rattraper($recente))->toBeFalse();
    // Le verrou est rendu : une autre session peut le prendre.
    expect(serProprio()->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS ok', [$cle])->ok)->toBeTrue();
});

test('trois espaces : trois e-mails, chacun nomme son espace ; dans un même espace, le regroupement tient', function () {
    $espaces = [serEspace(), serEspace(), serEspace()];
    serAlertesAllumees();
    foreach ($espaces as $i => $ws) {
        serProprio()->table('workspaces')->where('id', $ws)->update(['name' => 'ZZ Espace ' . $i]);
        serDemande($ws);
        SignalementDemandeEffacement::signaler($ws, 'site');
        SignalementDemandeEffacement::signaler($ws, 'site');
    }

    Mail::assertSent(AlerteMail::class, 3);
    foreach ([0, 1, 2] as $i) {
        Mail::assertSent(AlerteMail::class, fn (AlerteMail $m): bool => str_contains($m->render(), 'ZZ Espace ' . $i));
    }
});

// ── Suites de la relecture de #1157 : un serveur d'e-mail muet ne retarde ni l'opposition ni la réponse ──

test('route du site : opposition écrite et réponse prête AVANT l’alerte, même quand l’effacement échoue en chemin', function (bool $panne) {
    $ws = serEspace();
    serAlertesAllumees();
    $opposee = fn (): bool => serProprio()->table('opt_out')->where('email_hash', hash('sha256', 'zz.ser@example.invalid'))->exists();
    $etapes = [];
    Event::listen(RequestHandled::class, function () use (&$etapes): void {
        $etapes[] = 'réponse';
    });
    Mail::shouldReceive('to')->once()->andReturnUsing(function () use (&$etapes, $opposee): never {
        $etapes[] = $opposee() ? 'alerte, opposition écrite' : 'alerte, SANS opposition';
        throw new RuntimeException('serveur muet');
    });
    if ($panne) {
        $this->mock(AuditHashChain::class)->shouldReceive('record')->andThrow(new RuntimeException('journal en panne'));
    }

    serPosterSite($ws, 'zz.ser@example.invalid')->assertStatus($panne ? 500 : 200);

    expect($etapes)->toBe(['réponse', 'alerte, opposition écrite'])->and(serNotifications($ws))->toBe(1);
})->with(['effacement complet' => false, 'panne après l’opposition' => true]);

test('après la réponse, le signalement garde le délai SQL des écrans, puis le rend : une base bloquée ne retient pas le processus', function () {
    config(['database.statement_timeout_web_ms' => 12000]);
    $ws = serEspace();
    $delais = [];
    Event::listen(NotificationCreated::class, function () use (&$delais): void {
        $delais[] = DelaiRequeteSql::courantMs();
    });

    serPosterSite($ws, 'zz.ser@example.invalid')->assertOk();

    expect($delais)->toBe([12000])->and(DelaiRequeteSql::courantMs())->toBe(0);
});

test('délai SQL des écrans : il ne rallonge jamais un délai plus court, et rend toujours celui d’avant', function (int $avant, int $pendant) {
    config(['database.statement_timeout_web_ms' => 12000]);
    DelaiRequeteSql::poser($avant);
    $lu = null;
    DelaiRequeteSql::borner(function () use (&$lu): void {
        $lu = DelaiRequeteSql::courantMs();
    });
    expect([$lu, DelaiRequeteSql::courantMs()])->toBe([$pendant, $avant]);
})->with(['plus court' => [300, 300], 'plus long' => [60000, 12000], 'aucun' => [0, 12000]]);

test('route de la console : la réponse n’attend pas l’alerte', function () {
    $ws = serEspace();
    serAlertesAllumees();
    $avant = null;
    Event::listen(RequestHandled::class, function () use (&$avant, $ws): void {
        $avant = serNotifications($ws);
    });

    $this->actingAs(User::where('current_workspace_id', $ws)->firstOrFail())
        ->postJson('/api/v1/rgpd/requests', ['type' => 'erasure', 'subject_email' => 'zz.ser@example.invalid'])->assertCreated();

    expect([$avant, serNotifications($ws)])->toBe([0, 1]);
    Mail::assertSent(AlerteMail::class, 1);
});

test('le transport SMTP abandonne un serveur muet au bout de 10 secondes au plus', function () {
    $transport = (new MailManager(app()))->createSymfonyTransport(config('mail.mailers.smtp'));

    expect($transport)->toBeInstanceOf(EsmtpTransport::class)
        ->and($transport->getStream()->getTimeout())->toBeGreaterThan(0.0)->toBeLessThanOrEqual(10.0);
});
