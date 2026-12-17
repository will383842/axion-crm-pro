<?php

use App\Crm\Outbound\ConsentOutboundRecorder;
use App\Crm\Outbound\OutboundRejection;
use App\Crm\Outbound\ReseauApporteurOutbound;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * V2-29 — retour CRM → console limité à l'abonnement à la lettre réseau.
 * Téléphone et e-mail restent côté console seule : le corps n'en porte jamais.
 */
const RESEAU_TEST_SECRET = 'secret-de-test-reseau-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const RESEAU_TEST_URL = 'https://reseau.test/api/internal/crm-reseau';
const RESEAU_UUID = '3f2b8c1e-5a4d-4e6f-9b7a-1c2d3e4f5a6b';

function reseauEnable(string $urlReseau = RESEAU_TEST_URL): void
{
    config([
        'crm.outbound_enabled' => true,
        'crm.outbound.site_webhook_url' => 'https://site.test/api/internal/crm-webhook',
        'crm.outbound.reseau_webhook_url' => $urlReseau,
        'crm.ingest.hmac_secret' => RESEAU_TEST_SECRET,
    ]);
}

test('le type reseau_apporteur_changed est dans le vocabulaire sortant', function () {
    expect(ConsentOutboundRecorder::EVENT_TYPES)->toContain('reseau_apporteur_changed');
});

test('le producteur pose subject_ref site:apporteur:<uuid> et l\'abonnement, rien d\'autre', function () {
    $id = (new ReseauApporteurOutbound(new ConsentOutboundRecorder))->abonnementLettreChange(RESEAU_UUID, true);

    $ligne = DB::table('crm_outbound_events')->where('event_id', $id)->first();
    expect($ligne->event_type)->toBe('reseau_apporteur_changed')
        ->and($ligne->person_key)->toBe('site:apporteur:' . RESEAU_UUID)
        ->and($ligne->origin)->toBe('crm')
        ->and(json_decode($ligne->payload, true))->toBe(['newsletter_reseau' => true]);
});

test('un identifiant qui n\'est pas un uuid est refusé, rien n\'est écrit', function () {
    expect(fn () => (new ReseauApporteurOutbound(new ConsentOutboundRecorder))->abonnementLettreChange('pas-un-uuid', true))
        ->toThrow(OutboundRejection::class);
    expect(DB::table('crm_outbound_events')->count())->toBe(0);
});

test('le flush route le type vers SITE_CRM_RESEAU_WEBHOOK_URL, signé, sans téléphone ni e-mail', function () {
    reseauEnable();
    Http::fake([RESEAU_TEST_URL => Http::response(['ok' => true], 200)]);
    (new ReseauApporteurOutbound(new ConsentOutboundRecorder))->abonnementLettreChange(RESEAU_UUID, false);

    $this->artisan('crm:flush-outbound')->assertExitCode(0);

    Http::assertSent(function ($request): bool {
        $corps = json_decode($request->body(), true);
        $cles = array_keys($corps);
        sort($cles);
        $attendu = ['event_id', 'event_type', 'newsletter_reseau', 'occurred_at', 'origin', 'schema_version', 'subject_ref'];

        return $request->url() === RESEAU_TEST_URL
            && $cles === $attendu
            && $corps['subject_ref'] === 'site:apporteur:' . RESEAU_UUID
            && $corps['newsletter_reseau'] === false
            && hash_hmac('sha256', $request->header('X-Crm-Timestamp')[0] . '.' . $request->body(), RESEAU_TEST_SECRET)
                === $request->header('X-Crm-Signature')[0];
    });
    expect(DB::table('crm_outbound_events')->where('status', 'sent')->count())->toBe(1);
});

test('un événement de consentement ne part pas vers l\'adresse réseau', function () {
    reseauEnable();
    Http::fake(['*' => Http::response(['ok' => true], 200)]);
    (new ConsentOutboundRecorder)->recordForEmail('consent_optout', 'x@example.test', 'business');

    $this->artisan('crm:flush-outbound')->assertExitCode(0);

    Http::assertSent(fn ($r): bool => $r->url() === 'https://site.test/api/internal/crm-webhook');
    Http::assertNotSent(fn ($r): bool => $r->url() === RESEAU_TEST_URL);
});

test('adresse réseau vide : refus tracé, rien ne part, la ligne reste en attente', function () {
    reseauEnable('');
    Http::fake();
    $id = (new ReseauApporteurOutbound(new ConsentOutboundRecorder))->abonnementLettreChange(RESEAU_UUID, true);

    $this->artisan('crm:flush-outbound')->assertExitCode(0);

    Http::assertNothingSent();
    $ligne = DB::table('crm_outbound_events')->where('event_id', $id)->first();
    expect($ligne->status)->toBe('pending')
        ->and((int) $ligne->attempts)->toBe(0)
        ->and($ligne->last_error)->toContain('SITE_CRM_RESEAU_WEBHOOK_URL');
});

test('deux changements en attente ne font qu\'un message, le plus récent gagne', function () {
    $producteur = new ReseauApporteurOutbound(new ConsentOutboundRecorder);
    $a = $producteur->abonnementLettreChange(RESEAU_UUID, true);
    $b = $producteur->abonnementLettreChange(RESEAU_UUID, false);

    expect($b)->toBe($a);
    expect(json_decode(DB::table('crm_outbound_events')->value('payload'), true))->toBe(['newsletter_reseau' => false]);
});

test('le retour de la migration refuse dès qu\'une ligne réseau existe, sans rien effacer', function () {
    (new ReseauApporteurOutbound(new ConsentOutboundRecorder))->abonnementLettreChange(RESEAU_UUID, true);
    $migration = require database_path('migrations/2026_12_17_060200_crm_outbound_type_reseau_apporteur.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(DB::table('crm_outbound_events')->where('event_type', 'reseau_apporteur_changed')->count())->toBe(1);
});
