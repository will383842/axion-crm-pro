<?php

/**
 * D9 — un contact transmis n'est reçu que d'un apporteur connu et `actif`, comme un complément : sinon 422, rien n'est écrit ni mémorisé.
 * Les gestes de retrait (démenti, opposition, effacement) ne regardent jamais le statut de l'apporteur. Données fictives seulement.
 */

use App\Providers\CanalPartnersServiceProvider;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const TAA_PREFIXE = '/api/internal/partners/v1/';
const TAA_ROUTE = 'reseau-enrichissement-contact';
const TAA_EMAIL = 'alex@transmis.example.test';

function taaSecret(): string
{
    return hash('sha256', 'fixture-apporteur-actif');
}

/** @param array<string, mixed> $corps */
function taaAppel(array $corps, ?string $cle = null, string $route = TAA_ROUTE): TestResponse
{
    static $decalage = 0;
    $chemin = TAA_PREFIXE . $route;
    [$json, $cle, $ts] = [json_encode($corps, JSON_THROW_ON_ERROR), $cle ?? 'taa-' . Str::lower(Str::random(16)), (string) (time() + $decalage++)];

    return test()->call('POST', $chemin, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_PARTNERS_TIMESTAMP' => $ts, 'HTTP_X_PARTNERS_KID' => 'prod-2026-12',
        'HTTP_IDEMPOTENCY_KEY' => $cle, 'HTTP_X_PARTNERS_SIGNATURE' => hash_hmac('sha256', "{$ts}.POST {$chemin}.{$cle}.{$json}", taaSecret()),
    ], $json);
}

/** Le canal du site : oppositions et effacements. @param array<string, mixed> $corps */
function taaSite(string $chemin, array $corps): TestResponse
{
    [$json, $ts] = [json_encode($corps, JSON_THROW_ON_ERROR), (string) time()];

    return test()->call('POST', $chemin, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SITE_TIMESTAMP' => $ts, 'HTTP_X_SITE_SIGNATURE' => hash_hmac('sha256', "{$ts}.{$json}", taaSecret()),
    ], $json);
}

/** @return array<string, mixed> */
function taaCorps(): array
{
    $id = (string) Str::uuid();

    return [
        'event_id' => $id, 'event_type' => 'reseau_enrichissement_contact', 'schema_version' => 1, 'occurred_at' => '2026-12-17T10:00:00Z', 'sequence' => 1,
        'subject_ref' => 'site:transmission:' . $id, 'carnet_ref' => 'site:carnet-interlocuteur:00000000-0000-4000-8000-0000000000c1', 'apporteur_ref' => B::APPORTEUR,
        'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false],
        'personne' => ['prenom' => 'Alex', 'nom' => 'Exemple', 'email' => TAA_EMAIL],
        'attestation_art13' => true, 'information_art14' => ['version' => 'information-article-14/v5'],
    ];
}

/** Pose l'apporteur dans cet état ; `inconnu` : le CRM n'a aucune fiche à cette référence (la base refuse de supprimer : la fiche en porte une autre). */
function taaApporteur(string $statut): void
{
    $reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    $pose = WorkspaceContext::run($reseau, fn (): bool => DB::table('reseau_apporteurs')->where('workspace_id', $reseau)->exists());
    $pose || B::apporteur();
    WorkspaceContext::run($reseau, fn () => DB::table('reseau_apporteurs')->where('workspace_id', $reseau)
        ->update($statut === 'inconnu' ? ['reference_externe' => 'site:apporteur:00000000-0000-4000-8000-0000000000ff'] : ['reference_externe' => B::APPORTEUR, 'statut' => $statut]));
}

/** @return list<string> */
function taaEcarts(): array
{
    return DB::table('audit_logs')->where('event_type', 'reseau.ecart_synchro')->pluck('path')->all();
}

beforeEach(function (): void {
    B::ouvrir();
    config([
        'crm.partners.mode' => 'actif', 'crm.partners.entrant_secrets' => 'prod-2026-12:' . taaSecret(), 'crm.partners.sortant_secrets' => '',
        'crm.partners.api3_tokens' => '', 'crm.partners.kid_essai' => '', 'crm.partners.reseau_apporteur_declaration' => true, 'crm.partners.reseau_apporteur_dementi' => true,
        'crm.ingest.enabled' => true, 'crm.ingest.hmac_secret' => taaSecret(), 'crm.ingest.personnes_enabled' => true,
        'crm.ingest.max_clock_skew_seconds' => 300, 'crm.ingest.replay_store' => 'array', 'crm.ingest.business_workspace' => 'axion-ia',
    ]);
    (new CanalPartnersServiceProvider(app()))->boot();
    Cache::flush();
    DB::table('workspaces')->where('id', B::espace())->update(['slug' => 'axion-ia']);
});

dataset('taa_refus', [
    'inconnu' => ['inconnu', 'apporteur_inconnu'], 'en attente' => ['en_attente', 'apporteur_inactif'],
    'suspendu' => ['suspendu', 'apporteur_inactif'], 'terminé' => ['termine', 'apporteur_inactif'],
]);

test('D9 apporteur inconnu ou non actif : 422, rien d’écrit ni mémorisé ; la même clé et le même corps passent une fois l’apporteur actif', function (string $statut, string $erreur) {
    config(['crm.ingest.reseau_enrichissements_plafond' => 1]); // un refus ne consomme pas le plafond
    taaApporteur($statut);
    $corps = taaCorps();
    foreach ([1, 2] as $essai) {
        taaAppel($corps, 'taa-meme-cle-0001')->assertStatus(422)->assertExactJson(['erreur' => $erreur]);
    }
    expect(DB::table('reseau_enrichissements')->count())->toBe(0)->and(DB::table('partners_idempotence')->count())->toBe(0)
        ->and(DB::table('companies')->count())->toBe(0)->and(DB::table('contacts')->count())->toBe(0)
        // L'inconnu est noté une seule fois, par sa seule référence ; l'inactif n'est pas un écart.
        ->and(taaEcarts())->toBe($statut === 'inconnu' ? ['reseau-apporteurs/' . B::APPORTEUR . '/fiche_introuvable/reference'] : []);

    taaApporteur('actif');
    taaAppel($corps, 'taa-meme-cle-0001')->assertOk()->assertExactJson(['status' => 'queued'])->assertHeaderMissing('Idempotent-Replayed');
    expect(DB::table('reseau_enrichissements')->count())->toBe(1);
})->with('taa_refus');

test('D9 apporteur actif : reçu comme avant, puis rejoué ; le statut est contrôlé avant la relecture', function () {
    taaApporteur('actif');
    $corps = taaCorps();
    taaAppel($corps, 'taa-meme-cle-0002')->assertOk()->assertExactJson(['status' => 'queued']);
    taaAppel($corps, 'taa-meme-cle-0002')->assertOk()->assertExactJson(['status' => 'queued'])->assertHeader('Idempotent-Replayed', 'true');

    taaApporteur('suspendu');
    taaAppel($corps, 'taa-meme-cle-0002')->assertStatus(422)->assertExactJson(['erreur' => 'apporteur_inactif']);
    taaApporteur('actif');
    taaAppel($corps, 'taa-meme-cle-0002')->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    expect(DB::table('reseau_enrichissements')->count())->toBe(1)->and(taaEcarts())->toBe([]);
});

test('D9 sous l’isolation par espace (rôle applicatif) : l’apporteur actif est trouvé, l’inconnu est refusé et noté', function (string $statut, int $code, array $reponse, array $ecarts) {
    taaApporteur($statut);
    B::sousRls(fn () => taaAppel(taaCorps())->assertStatus($code)->assertExactJson($reponse));
    expect(DB::table('reseau_enrichissements')->count())->toBe($statut === 'actif' ? 1 : 0)->and(taaEcarts())->toBe($ecarts);
})->with([
    'actif' => ['actif', 200, ['status' => 'queued'], []],
    'inconnu' => ['inconnu', 422, ['erreur' => 'apporteur_inconnu'], ['reseau-apporteurs/' . B::APPORTEUR . '/fiche_introuvable/reference']],
]);

test('D9 canal fermé : 503 quel que soit l’apporteur, aucun écart noté', function (string $statut) {
    taaApporteur($statut);
    config(['crm.ingest.reseau_enrichissements_enabled' => false]);
    taaAppel(taaCorps())->assertStatus(503)->assertExactJson(['erreur' => 'canal_ferme']);
    expect(DB::table('reseau_enrichissements')->count())->toBe(0)->and(taaEcarts())->toBe([]);
})->with(['inconnu', 'suspendu', 'actif']);

test('D9 espace des apporteurs absent : 503 espace_absent, jamais « inconnu »', function () {
    DB::table('workspaces')->where('slug', 'reseau-apporteurs')->update(['slug' => 'reseau-apporteurs-ailleurs']);
    taaAppel(taaCorps())->assertStatus(503)->assertExactJson(['erreur' => 'espace_absent']);
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
});

test('D9 un retrait n’est jamais refusé à cause de l’apporteur : démenti, opposition et effacement passent', function (string $statut) {
    taaApporteur('actif');
    taaAppel(
        ['apporteur_ref' => B::APPORTEUR, 'declaration_ref' => 'decl-fixture-1', 'emis_le' => '2026-12-10T10:00:00Z', 'information_version' => 'information-article-14/v5',
            'entreprise' => ['siret' => '12345678200010', 'denomination' => 'Exemple SAS'], 'contact' => ['prenom' => 'Camille', 'nom' => 'Fictif', 'email' => 'camille@declare.example.test']],
        route: 'reseau-apporteur-declaration',
    )->assertOk();
    taaAppel(taaCorps())->assertOk()->assertJsonPath('status', 'queued');
    taaApporteur($statut);

    taaAppel(['apporteur_ref' => B::APPORTEUR, 'declaration_ref' => 'decl-fixture-1', 'dementi_par' => 'personne', 'emis_le' => '2026-12-20T10:00:00Z'], route: 'reseau-apporteur-dementi')
        ->assertOk()->assertJsonPath('resultat', 'presentation_dementie');

    $personne = ['person_key' => hash('sha256', TAA_EMAIL), 'email' => TAA_EMAIL];
    foreach (['business' => 'site:contact:' . Str::uuid(), 'reseau' => B::APPORTEUR] as $portee => $sujet) {
        taaSite('/api/internal/site-sync', ['schema_version' => 1, 'event_id' => (string) Str::uuid(), 'event_type' => 'opt_out', 'occurred_at' => '2026-12-20T10:00:00Z',
            'source_slug' => 'site-reseau-lettre', 'subject_ref' => $sujet, 'person' => $personne, 'payload' => ['scope' => $portee]])->assertOk();
        expect(DB::table('opt_out')->where('scope', $portee)->where('email_hash', hash('sha256', TAA_EMAIL))->exists())->toBeTrue($portee);
    }

    taaSite('/api/internal/site-sync/gdpr', ['action' => 'erase', 'scope' => 'both'] + $personne)->assertOk();
    expect(DB::table('reseau_enrichissements')->value('statut'))->toBe('opposee');
})->with(['inconnu', 'en_attente', 'suspendu', 'termine']);

test('espace à la corbeille : 503 espace_absent, rien n’est écrit', function (string $slug) {
    taaApporteur('actif');
    DB::table('workspaces')->where('slug', $slug === 'entreprises' ? (string) config('crm.ingest.business_workspace') : $slug)->update(['deleted_at' => now()]);

    taaAppel(taaCorps())->assertStatus(503)->assertExactJson(['erreur' => 'espace_absent']);

    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
})->with(['reseau-apporteurs', 'entreprises']);
