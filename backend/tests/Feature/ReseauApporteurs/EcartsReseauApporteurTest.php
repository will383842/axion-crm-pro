<?php

/**
 * V2-32 — écarts site ↔ CRM sur un apporteur du réseau : notés dans `audit_logs`, annoncés par une alerte par jour.
 * Données fictives seulement (adresses en .test, références inventées).
 */

use App\Crm\Ingest\EcartsReseauApporteur;
use App\Providers\CanalPartnersServiceProvider;
use App\Services\Audit\AuditHashChain;
use App\Socle\Alertes\AlerteMail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const EC_REF = 'ref-fixture-0001';
const EC_ADRESSE = 'zz.ecart@example.test';

function ecSecret(): string
{
    return hash('sha256', 'fixture-ecarts-reseau');
}

function ecEspace(string $slug = 'reseau-apporteurs'): string
{
    $id = DB::table('workspaces')->where('slug', $slug)->value('id');
    if ($id === null) {
        $id = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $id, 'slug' => $slug, 'name' => $slug, 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    return (string) $id;
}

/** @param array<string, mixed> $corps */
function ecPartners(string $route, array $corps, ?string $cle = null): TestResponse
{
    $chemin = '/api/internal/partners/v1/' . $route;
    $json = json_encode($corps, JSON_THROW_ON_ERROR);
    $cle ??= 'ec-' . Str::lower(Str::random(16));
    static $decalage = 0;
    $ts = (string) (now()->getTimestamp() + $decalage++);

    return test()->call('POST', $chemin, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PARTNERS_TIMESTAMP' => $ts, 'HTTP_X_PARTNERS_KID' => 'prod-2026-12', 'HTTP_IDEMPOTENCY_KEY' => $cle,
        'HTTP_X_PARTNERS_SIGNATURE' => hash_hmac('sha256', $ts . '.POST ' . $chemin . '.' . $cle . '.' . $json, ecSecret()),
    ], $json);
}

/** @param array<string, mixed> $plus */
function ecSynchro(array $plus = [], ?string $cle = null): TestResponse
{
    return ecPartners('reseau-apporteur-synchro', $plus + ['reference_externe' => EC_REF, 'type' => 'societe', 'statut' => 'actif', 'contrat_signe_le' => '2026-12-01', 'emis_le' => '2026-12-10T10:00:00Z'], $cle);
}

/** @param array<string, mixed> $plus */
function ecSite(string $type, string $sujet, array $plus = []): TestResponse
{
    $json = json_encode($plus + [
        'schema_version' => 1, 'event_id' => (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => '2026-12-10T10:00:00Z',
        'source_slug' => 'site-reseau-lettre', 'subject_ref' => $sujet,
        'person' => ['person_key' => hash('sha256', EC_ADRESSE), 'email' => EC_ADRESSE, 'phone' => '+33600000000', 'last_name' => 'ZZFICTIF'],
    ], JSON_THROW_ON_ERROR);
    $ts = (string) now()->getTimestamp();

    return test()->call('POST', '/api/internal/site-sync', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SITE_TIMESTAMP' => $ts, 'HTTP_X_SITE_SIGNATURE' => hash_hmac('sha256', $ts . '.' . $json, ecSecret()),
    ], $json);
}

/** @return Collection<int, stdClass> */
function ecEcarts(?string $espace = null): Collection
{
    return DB::table('audit_logs')->where('event_type', 'reseau.ecart_synchro')
        ->when($espace !== null, fn ($q) => $q->where('workspace_id', $espace))->orderBy('id')->get();
}

/** Simule une correction faite côté CRM après la dernière synchro. */
function ecModifierDansLeCrm(array $valeurs): void
{
    DB::table('reseau_apporteurs')->where('reference_externe', EC_REF)
        ->update($valeurs + ['modifie_le' => DB::raw("derniere_synchro_le + interval '1 minute'")]);
}

function ecPoserEcarts(string $espace, int $nombre, string $prefixe = 'ref-lot'): void
{
    for ($i = 0; $i < $nombre; $i++) {
        app(EcartsReseauApporteur::class)->noter($espace, 'fiche_introuvable', $prefixe . '-' . $i, 'reference');
    }
}

/** Une alerte partie = un courriel ; rend son corps, ou null. */
function ecCorpsDuCourriel(): ?string
{
    $m = Mail::sent(AlerteMail::class)->last();

    return $m === null ? null : $m->render();
}

beforeEach(function () {
    Mail::fake();
    Cache::flush();
    config([
        'crm.partners.mode' => 'actif', 'crm.partners.entrant_secrets' => 'prod-2026-12:' . ecSecret(),
        'crm.partners.sortant_secrets' => '', 'crm.partners.api3_tokens' => '', 'crm.partners.kid_essai' => '',
        'crm.partners.reseau_apporteur_synchro' => true, 'crm.partners.reseau_apporteur_declaration' => true, 'crm.partners.reseau_complement_entreprise' => true,
        'crm.ingest.enabled' => true, 'crm.ingest.hmac_secret' => ecSecret(), 'crm.ingest.personnes_enabled' => true,
        'crm.ingest.business_workspace' => 'axion-ia', 'crm.ingest.max_clock_skew_seconds' => 300, 'crm.ingest.replay_store' => 'array',
        'alertes.actif' => true, 'alertes.email.destinataire' => 'alertes@example.test',
    ]);
    (new CanalPartnersServiceProvider(app()))->boot();
    ecEspace('axion-ia');
});

afterEach(fn () => Carbon::setTestNow());

test('V2-32 valeur modifiée des deux côtés : notée et annoncée, aucune valeur écrite', function () {
    ecSynchro()->assertOk();
    ecModifierDansLeCrm(['statut' => 'suspendu']);
    $avant = DB::table('reseau_apporteurs')->first();

    ecSynchro(['statut' => 'termine', 'emis_le' => '2026-12-11T10:00:00Z'])->assertOk()->assertJson(['resultat' => 'ignore']);

    expect(DB::table('reseau_apporteurs')->first())->toEqual($avant);
    $ecarts = ecEcarts();
    expect($ecarts)->toHaveCount(1)
        ->and($ecarts[0]->workspace_id)->toBe(ecEspace())
        ->and($ecarts[0]->path)->toBe('reseau-apporteurs/' . EC_REF . '/modifie_des_deux_cotes/statut')
        ->and($ecarts[0]->payload_hash)->toMatch('/^[0-9a-f]{64}$/');

    expect(Artisan::call('reseau:alerter-ecarts'))->toBe(0);
    Mail::assertSent(AlerteMail::class, 1);
    expect(ecCorpsDuCourriel())->toContain('apporteurs du réseau : 1.');
});

test('V2-32 le CRM et le site finissent d’accord : aucun écart et la synchro reprend', function () {
    ecSynchro()->assertOk();
    ecModifierDansLeCrm(['statut' => 'suspendu']);

    ecSynchro(['statut' => 'suspendu', 'emis_le' => '2026-12-11T10:00:00Z'])->assertJson(['resultat' => 'mis_a_jour']);
    ecSynchro(['statut' => 'termine', 'emis_le' => '2026-12-12T10:00:00Z'])->assertJson(['resultat' => 'mis_a_jour']);

    expect(ecEcarts())->toHaveCount(0)->and(DB::table('reseau_apporteurs')->value('statut'))->toBe('termine');
});

test('V2-32 fiche modifiée dans le CRM mais jamais synchronisée : le message s’applique, aucun écart', function () {
    ecSynchro()->assertOk();
    DB::table('reseau_apporteurs')->update(['statut' => 'suspendu', 'derniere_synchro_le' => null, 'modifie_le' => now()->addMinute()]);

    ecSynchro(['statut' => 'termine', 'emis_le' => '2026-12-11T10:00:00Z'])->assertJson(['resultat' => 'mis_a_jour']);
    expect(ecEcarts())->toHaveCount(0)->and(DB::table('reseau_apporteurs')->value('statut'))->toBe('termine');
});

test('V2-32 version plus ancienne : un écart par champ différent, aucun si le contenu est égal', function () {
    ecSynchro()->assertOk();

    ecSynchro(['emis_le' => '2026-12-09T10:00:00Z'])->assertJson(['resultat' => 'ignore']);
    ecSynchro()->assertJson(['resultat' => 'ignore']);
    expect(ecEcarts())->toHaveCount(0);

    ecSynchro(['statut' => 'en_attente', 'contrat_signe_le' => null, 'emis_le' => '2026-12-09T10:00:00Z'])->assertJson(['resultat' => 'ignore']);
    expect(ecEcarts()->pluck('path')->all())->toBe([
        'reseau-apporteurs/' . EC_REF . '/version_ancienne/statut',
        'reseau-apporteurs/' . EC_REF . '/version_ancienne/contrat_signe_le',
    ])->and(DB::table('reseau_apporteurs')->value('statut'))->toBe('actif');
});

test('V2-32 rejeu : le même écart n’est noté qu’une fois, un écart différent l’est', function () {
    ecSynchro()->assertOk();
    $vieux = ['statut' => 'en_attente', 'emis_le' => '2026-12-09T10:00:00Z'];

    ecSynchro($vieux, 'ec-cle-rejeu-0001')->assertOk();
    ecSynchro($vieux, 'ec-cle-rejeu-0001')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    ecSynchro($vieux)->assertOk();
    ecSynchro(['emis_le' => '2026-12-08T10:00:00Z'] + $vieux)->assertOk();
    expect(ecEcarts())->toHaveCount(1);

    ecSynchro(['statut' => 'suspendu'] + $vieux)->assertOk();
    expect(ecEcarts())->toHaveCount(2);
});

test('V2-32 fiche introuvable : notée sans changer le refus', function (string $route, array $corps) {
    $corps += ['apporteur_ref' => 'apporteur-inconnu-9999', 'emis_le' => '2026-12-10T10:00:00Z'];
    ecPartners($route, $corps)->assertStatus(422)->assertJson(['erreur' => 'apporteur_inconnu']);
    ecPartners($route, $corps)->assertStatus(422);

    expect(ecEcarts(ecEspace())->pluck('path')->all())->toBe(['reseau-apporteurs/apporteur-inconnu-9999/fiche_introuvable/reference'])
        ->and(DB::table('reseau_apporteurs')->count())->toBe(0)->and(DB::table('companies')->count())->toBe(0);
})->with([
    'déclaration' => ['reseau-apporteur-declaration', ['declaration_ref' => 'decl-1', 'entreprise' => ['siret' => '12345678900012']]],
    'complément' => ['reseau-complement-entreprise', ['complement_ref' => 'cpl-1', 'siret' => '12345678900012', 'complements' => [['type' => 'ville', 'valeur' => 'Lyon']]]],
]);

test('V2-32 opposition contradictoire : l’opposition gagne, rien n’est écrit, aucune donnée en clair', function (bool $personnes) {
    config(['crm.ingest.personnes_enabled' => $personnes]);
    $sujet = 'site:apporteur:' . Str::uuid();
    ecSite('opt_out', $sujet, ['payload' => ['scope' => 'reseau']])->assertOk();
    expect(ecEcarts())->toHaveCount(0);
    $avant = DB::table('activities')->count();

    ecSite('newsletter_optin', $sujet)->assertOk()->assertJsonPath('result.status', 'opted_out');
    ecSite('newsletter_optin', $sujet)->assertOk()->assertJsonPath('result.status', 'opted_out');

    expect(DB::table('opt_out')->where('scope', 'reseau')->count())->toBe(1)
        ->and(DB::table('activities')->count())->toBe($avant)
        ->and(DB::table('personnes')->count())->toBe(0)
        ->and(DB::table('contacts')->count())->toBe(0);
    $ecarts = ecEcarts();
    expect($ecarts)->toHaveCount(1)
        ->and($ecarts[0]->workspace_id)->toBe(ecEspace())
        ->and($ecarts[0]->path)->toBe('reseau-apporteurs/' . $sujet . '/opposition_contradictoire/newsletter_reseau');

    Artisan::call('reseau:alerter-ecarts');
    $tout = json_encode($ecarts) . ecCorpsDuCourriel();
    expect($tout)->not->toContain(EC_ADRESSE)->not->toContain('33600000000')->not->toContain('ZZFICTIF')
        ->not->toContain(hash('sha256', EC_ADRESSE));
})->with(['flux personnes ouvert' => [true], 'flux personnes fermé' => [false]]);

test('V2-32 opposition générale déjà posée : l’inscription d’un apporteur est aussi un écart', function () {
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', EC_ADRESSE), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

    ecSite('newsletter_optin', 'site:apporteur:' . Str::uuid())->assertJsonPath('result.status', 'opted_out');
    expect(ecEcarts())->toHaveCount(1);
});

test('V2-32 un message qui porte lui-même l’opposition ne contredit rien : aucun écart', function () {
    $sujet = 'site:apporteur:' . Str::uuid();
    ecSite('opt_out', $sujet, ['payload' => ['scope' => 'reseau']])->assertOk();

    ecSite('newsletter_optin', $sujet, ['schema_version' => 2, 'opposition' => ['actif' => true, 'date' => '2026-12-10T10:00:00Z']])->assertOk();
    expect(ecEcarts())->toHaveCount(0);
});

test('V2-32 une inscription hors réseau n’est pas un écart, même si l’opposition réseau existe', function () {
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', EC_ADRESSE), 'scope' => 'reseau', 'source' => 'test', 'created_at' => now()]);

    ecSite('newsletter_optin', 'site:newsletter:' . Str::uuid())->assertOk();
    expect(ecEcarts())->toHaveCount(0);
});

test('V2-32 une alerte par jour, groupée ; les écarts suivants partent le lendemain', function () {
    $ws = ecEspace();
    Carbon::setTestNow('2026-12-15 09:00:00');
    ecPoserEcarts($ws, 3);
    Artisan::call('reseau:alerter-ecarts');
    ecPoserEcarts($ws, 2, 'ref-suite');
    Cache::flush(); // sans le regroupement de 15 minutes du socle, seule la borne du jour retient la seconde alerte
    Artisan::call('reseau:alerter-ecarts');
    Mail::assertSent(AlerteMail::class, 1);
    expect(ecCorpsDuCourriel())->toContain('apporteurs du réseau : 3.');

    Carbon::setTestNow('2026-12-16 09:00:00');
    Artisan::call('reseau:alerter-ecarts');
    Mail::assertSent(AlerteMail::class, 2);
    expect(ecCorpsDuCourriel())->toContain('apporteurs du réseau : 2.');

    Carbon::setTestNow('2026-12-17 09:00:00');
    Artisan::call('reseau:alerter-ecarts');
    Mail::assertSent(AlerteMail::class, 2);
});

test('V2-32 un écart noté pendant l’envoi de l’alerte est annoncé le lendemain, pas perdu', function () {
    $ws = ecEspace();
    Carbon::setTestNow('2026-12-15 09:00:00');
    ecPoserEcarts($ws, 2);
    $canal = Mail::getFacadeRoot();
    Mail::swap(Mockery::mock()->shouldReceive('to')->once()->andReturnUsing(function (array $adresses) use ($canal, $ws) {
        ecPoserEcarts($ws, 1, 'ref-pendant');

        return $canal->to($adresses);
    })->getMock());
    Artisan::call('reseau:alerter-ecarts');
    Mail::swap($canal);
    expect(ecCorpsDuCourriel())->toContain('apporteurs du réseau : 2.');

    Carbon::setTestNow('2026-12-16 09:00:00');
    Artisan::call('reseau:alerter-ecarts');
    Mail::assertSent(AlerteMail::class, 2);
    expect(ecCorpsDuCourriel())->toContain('apporteurs du réseau : 1.');
});

test('V2-32 mention au-delà de 10 écarts sur 30 jours, pas à 10, ni pour des écarts plus vieux', function () {
    $ws = ecEspace();
    Carbon::setTestNow('2026-11-01 09:00:00');
    ecPoserEcarts($ws, 5, 'ref-vieux');
    Artisan::call('reseau:alerter-ecarts');

    Carbon::setTestNow('2026-12-15 09:00:00');
    ecPoserEcarts($ws, 10);
    Artisan::call('reseau:alerter-ecarts');
    expect(ecCorpsDuCourriel())->toContain('apporteurs du réseau : 10.')->not->toContain('Attention');

    Carbon::setTestNow('2026-12-16 09:00:00');
    ecPoserEcarts($ws, 1, 'ref-onze');
    Artisan::call('reseau:alerter-ecarts');
    expect(ecCorpsDuCourriel())->toContain('Attention : 11 écarts sur 30 jours');
});

test('V2-32 alerte en panne : la réception répond, l’écart reste et repart à l’essai suivant', function () {
    ecSynchro()->assertOk();
    $canal = Mail::getFacadeRoot();
    Mail::swap(Mockery::mock()->shouldReceive('to')->once()->andThrow(new RuntimeException('panne fictive'))->getMock());
    ecSynchro(['statut' => 'en_attente', 'emis_le' => '2026-12-09T10:00:00Z'])->assertOk();
    expect(Artisan::call('reseau:alerter-ecarts'))->toBe(1)->and(ecEcarts())->toHaveCount(1);

    Mail::swap($canal);
    Cache::flush(); // le regroupement de 15 minutes du socle est passé
    expect(Artisan::call('reseau:alerter-ecarts'))->toBe(0);
    Mail::assertSent(AlerteMail::class, 1);
});

test('V2-32 journal en panne : la réception garde sa réponse et sa transaction', function () {
    // Le simulacre est posé AVANT la première requête : Laravel garde l'instance du contrôleur sur la route.
    $essais = 0;
    $this->mock(AuditHashChain::class)->shouldReceive('record')->andReturnUsing(function (array $ligne) use (&$essais): int {
        if ($ligne['method'] !== EcartsReseauApporteur::EVENEMENT) {
            return 1; // le journal générique des requêtes passe aussi par ce service
        }
        $essais++;

        return count(DB::select("SELECT 'zz-valeur-liee'::int")); // vraie erreur SQL, dont le message recopie une valeur
    });
    $journal = Log::spy();
    ecSynchro()->assertOk()->assertJson(['resultat' => 'cree']);
    expect($essais)->toBe(0);

    ecSynchro(['statut' => 'en_attente', 'emis_le' => '2026-12-09T10:00:00Z'], 'ec-cle-panne-0001')->assertOk()->assertJson(['resultat' => 'ignore']);

    expect($essais)->toBe(1)->and(ecEcarts())->toHaveCount(0)
        ->and(DB::table('partners_idempotence')->where('cle_idempotence', 'ec-cle-panne-0001')->count())->toBe(1);
    // L'erreur est signalée par sa classe seule, jamais par son message.
    $journal->shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $contexte): bool => str_contains($message, 'écart non noté')
        && $contexte === ['type' => 'version_ancienne', 'champ' => 'statut', 'exception' => QueryException::class]);
});

test('V2-32 cloisonnement : les écarts d’un autre espace ne sont ni comptés ni pris pour des doublons', function () {
    $autre = ecEspace('ec-autre-espace');
    ecPoserEcarts($autre, 12);
    Artisan::call('reseau:alerter-ecarts');
    Mail::assertNothingSent();

    ecPoserEcarts(ecEspace(), 1);
    expect(ecEcarts(ecEspace()))->toHaveCount(1);
    Artisan::call('reseau:alerter-ecarts');
    expect(ecCorpsDuCourriel())->toContain('apporteurs du réseau : 1.')->not->toContain('Attention');
});
