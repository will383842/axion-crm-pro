<?php

/**
 * TABLEAU des oppositions sortantes : première trace × geste suivant × apporteur connu ou non. Pour chaque case, ce qui PART vers le
 * site (portées business, reseau et `newsletter_reseau`), puis la même case avec la file en panne, réparée par le rattrapage.
 *
 * Règle : une opposition générale atteint les deux portées ; une opposition de prospection seule ne ferme pas le réseau ; une
 * opposition venue du site ne lui revient jamais ; rien ne part deux fois ; rien n'est perdu.
 *
 * Les gestes sont les VRAIS chemins (routes, commande, services). Données fictives (`example.test`), aucun envoi réel.
 */

use App\Crm\Rgpd\SiteGdprService;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Envoi\Desinscription\JetonDesinscription;
use App\Models\User;
use App\Models\Workspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const TAB_ADRESSE = 'tableau@example.test';
const TAB_REF = 'site:apporteur:00000000-0000-4000-8000-0000000000d1';
const TAB_REF_HORS_CONTRAT = 'autre-forme:d1';

// Ce qui part : b = consent_optout business, r = consent_optout reseau, n = newsletter_reseau false. '' = rien.
const TAB_PREMIERES = ['aucune' => '', 'prospection' => 'b', 'campagne' => 'b', 'journalistes' => 'b', 'site' => '', 'site_effacement' => '', 'reseau_crm' => 'rn', 'reseau_site' => ''];
const TAB_GENERALES = ['art21', 'art17', 'registre'];

/** Ce que le geste ajoute, l'adresse étant celle d'un apporteur CONNU. */
function tabAttendu(string $premiere, string $geste): string
{
    $business = in_array($premiere, ['aucune', 'reseau_crm', 'reseau_site'], true) ? 'b' : '';
    $reseau = str_starts_with($premiere, 'reseau_') ? '' : 'rn';

    return match (true) {
        in_array($geste, TAB_GENERALES, true) => $business . $reseau,
        $geste === 'stop_reseau' => $reseau,
        default => $business, // prospection
    };
}

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    $utilisateur = User::create(['id' => (string) Str::uuid(), 'email' => 'console@example.test', 'name' => 'Console', 'password_hash' => 'x',
        'current_workspace_id' => $this->espace, 'first_login_completed_at' => now()]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->espace);
    $utilisateur->assignRole('owner');
    $this->actingAs($utilisateur);
    config(['crm.ingest.business_workspace' => 'axion-ia', 'envoi.cle_desinscription' => 'cle-de-test-seulement-0123456789',
        'crm.outbound_enabled' => true, 'crm.outbound.site_webhook_url' => 'https://site.test/a', 'crm.outbound.reseau_webhook_url' => 'https://site.test/b',
        'crm.ingest.hmac_secret' => str_repeat('fixture-', 6)]);
    Http::fake(['*' => Http::response(['ok' => true])]);
});

/** L'apporteur a déjà reçu la lettre du réseau. Hors contrat : le CRM ne sait pas le nommer au site, il est donc « inconnu ». */
function tabInscrire(string $ws, bool $connu): void
{
    WorkspaceContext::run($ws, function () use ($ws, $connu): void {
        [$apporteur, $sequence] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::table('reseau_apporteurs')->insert(['id' => $apporteur, 'workspace_id' => $ws, 'reference_externe' => $connu ? TAB_REF : TAB_REF_HORS_CONTRAT, 'type' => 'particulier', 'statut' => 'actif']);
        DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Lettre fictive']);
        DB::table('envoi_inscriptions')->insert(['workspace_id' => $ws, 'sequence_id' => $sequence, 'population' => 'reseau', 'reseau_apporteur_id' => $apporteur,
            'empreinte_adresse' => ListeSuppression::empreinte(TAB_ADRESSE), 'prochaine_echeance' => now(), 'version_figee' => '{}', 'statut' => 'terminee']);
    });
}

function tabGeste(string $geste, string $espace, string $reseau): void
{
    $t = test();
    $lien = static fn (string $ws): string => '/desinscription/' . JetonDesinscription::emettre($ws, InscriptionsEnvoi::creer($ws, TAB_ADRESSE));
    $site = static fn (string $portee) => DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(TAB_ADRESSE), 'scope' => $portee, 'source' => 'site-sync:opt_out', 'created_at' => now()]);
    $rgpd = static function (string $type) use ($t, $espace): void {
        $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $espace, 'type' => $type, 'status' => 'pending', 'subject_email' => TAB_ADRESSE,
            'requested_at' => now(), 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $t->postJson("/api/v1/rgpd/requests/{$id}/process")->assertOk();
    };
    $campagne = static function () use ($t): void {
        $f = (string) tempnam(sys_get_temp_dir(), 'tab-');
        file_put_contents($f, json_encode(['type' => 'desinscription', 'email' => TAB_ADRESSE, 'campagne' => 'c1']) . "\n");
        $t->artisan('crm:campagne:retours', ['file' => $f])->assertExitCode(0)->run();
        unlink($f);
    };
    $journaliste = static function () use ($t, $espace): void {
        $id = DB::table('journalists')->insertGetId(['workspace_id' => $espace, 'last_name' => 'Fictif', 'email' => TAB_ADRESSE, 'source' => 'ours', 'opt_out' => false, 'created_at' => now(), 'updated_at' => now()]);
        $t->postJson("/api/v1/journalists/{$id}/opt-out")->assertOk();
    };
    match ($geste) {
        'aucune' => null,
        'prospection' => $t->post($lien($espace))->assertOk(),
        'stop_reseau', 'reseau_crm' => $t->post($lien($reseau))->assertOk(),
        'campagne' => $campagne(),
        'journalistes' => $journaliste(),
        'site' => $site('business'),
        'site_effacement' => app(SiteGdprService::class)->erase('pk-fictive', TAB_ADRESSE, 'business'),
        'reseau_site' => $site('reseau'),
        'art21' => $rgpd('opposition'),
        'art17' => $rgpd('erasure'),
        'registre' => WorkspaceContext::run($espace, fn () => (new RegistreOppositionManuel)->inscrire($espace, 'adresse', TAB_ADRESSE, 'demande fictive', 'test')),
    };
}

/** Passe l'émetteur et rend TOUT ce que le site a reçu depuis le début du test, vivier à part (hors tableau). */
function tabRecu(): string
{
    DB::table('crm_outbound_events')->whereIn('status', ['pending', 'failed'])->update(['next_attempt_at' => now()->subMinute()]);
    test()->artisan('crm:flush-outbound')->assertExitCode(0)->run();
    $codes = Http::recorded()->map(function (array $p): string {
        $c = json_decode($p[0]->body(), true);
        if ($c['event_type'] === 'reseau_apporteur_changed' || $c['scope'] === 'reseau') {
            expect($c['subject_ref'])->toBe(TAB_REF);
        }

        return $c['event_type'] === 'reseau_apporteur_changed' ? 'n' : ['business' => 'b', 'reseau' => 'r', 'vivier' => ''][$c['scope']];
    })->all();

    return tabTrie(implode('', $codes));
}

function tabTrie(string $codes): string
{
    $l = str_split($codes);
    sort($l);

    return implode('', $l);
}

function tabRattraper(): void
{
    test()->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true])->assertExitCode(0)->run();
}

dataset('tableau', function () {
    foreach (array_keys(TAB_PREMIERES) as $premiere) {
        foreach ([...TAB_GENERALES, 'stop_reseau', 'prospection'] as $geste) {
            yield "{$premiere} puis {$geste}" => [$premiere, $geste];
        }
    }
});

test('apporteur connu : chaque geste émet ce qui manque, rien de plus, et le rattrapage n’a rien à ajouter', function (string $premiere, string $geste) {
    tabInscrire($this->reseau, true);
    tabGeste($premiere, $this->espace, $this->reseau);
    expect(tabRecu())->toBe(tabTrie(TAB_PREMIERES[$premiere]));

    tabGeste($geste, $this->espace, $this->reseau);
    $total = tabTrie(TAB_PREMIERES[$premiere] . tabAttendu($premiere, $geste));
    expect(tabRecu())->toBe($total);

    tabGeste($geste, $this->espace, $this->reseau); // rejoué
    tabRattraper();
    expect(tabRecu())->toBe($total)
        ->and(DB::table('opt_out')->where('scope', 'reseau')->count())->toBe(str_contains($total, 'r') || $premiere === 'reseau_site' ? 1 : 0);
})->with('tableau');

test('apporteur connu, file en panne pendant les deux gestes : le rattrapage rend exactement la même case', function (string $premiere, string $geste) {
    tabInscrire($this->reseau, true);
    DB::statement('ALTER TABLE crm_outbound_events ADD CONSTRAINT panne_fictive CHECK (false)');
    tabGeste($premiere, $this->espace, $this->reseau);
    tabGeste($geste, $this->espace, $this->reseau);
    expect(DB::table('crm_outbound_events')->count())->toBe(0);
    DB::statement('ALTER TABLE crm_outbound_events DROP CONSTRAINT panne_fictive');

    tabRattraper();
    $total = tabTrie(TAB_PREMIERES[$premiere] . tabAttendu($premiere, $geste));
    expect(tabRecu())->toBe($total);
    tabRattraper();
    expect(tabRecu())->toBe($total);
})->with('tableau');

test('apporteur inconnu : seule la portée business part ; dès qu’il est connu, le rattrapage rend la case complète', function (string $premiere, string $geste) {
    tabInscrire($this->reseau, false);
    tabGeste($premiere, $this->espace, $this->reseau);
    tabGeste($geste, $this->espace, $this->reseau);
    $total = tabTrie(TAB_PREMIERES[$premiere] . tabAttendu($premiere, $geste));
    expect(tabRecu())->toBe(str_contains($total, 'b') ? 'b' : '');
    tabRattraper();
    expect(tabRecu())->toBe(str_contains($total, 'b') ? 'b' : '');

    WorkspaceContext::run($this->reseau, fn () => DB::table('reseau_apporteurs')->update(['reference_externe' => TAB_REF]));
    tabRattraper();
    expect(tabRecu())->toBe($total);
    tabRattraper();
    expect(tabRecu())->toBe($total);
})->with('tableau');

test('rattrapage : le second apporteur d’une adresse déjà signalée reçoit son événement, le premier n’est pas renvoyé', function () {
    tabInscrire($this->reseau, true);
    tabGeste('registre', $this->espace, $this->reseau);
    expect(tabRecu())->toBe('bnr');

    tabInscrire($this->reseau, false);
    $second = 'site:apporteur:00000000-0000-4000-8000-0000000000d2';
    WorkspaceContext::run($this->reseau, fn () => DB::table('reseau_apporteurs')->where('reference_externe', TAB_REF_HORS_CONTRAT)->update(['reference_externe' => $second]));
    tabRattraper();
    tabRattraper();
    expect(DB::table('crm_outbound_events')->where('status', 'pending')->selectRaw("COALESCE(person_key, payload ->> 'subject_ref') AS ref")->pluck('ref')->all())->toBe([$second, $second]);
});

test('rattrapage : un refus 422 du site n’est jamais repris ; un abandon ne l’est que sur demande, sans renvoyer la lettre déjà partie', function () {
    tabInscrire($this->reseau, true);
    tabGeste('registre', $this->espace, $this->reseau);
    expect(tabRecu())->toBe('bnr');
    $consent = fn () => DB::table('crm_outbound_events')->where('event_type', 'consent_optout')->where('scope', 'reseau');
    $lignes = fn (): int => DB::table('crm_outbound_events')->count();
    $avant = $lignes();

    $consent()->update(['status' => 'gave_up', 'last_error' => 'HTTP 422 (refus fictif)']);
    $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true, '--inclure-abandonnes' => true])->assertExitCode(0)->run();
    expect($lignes())->toBe($avant);

    $consent()->update(['last_error' => 'HTTP 500 (fictif)']);
    tabRattraper();
    expect($lignes())->toBe($avant);
    $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true, '--inclure-abandonnes' => true])->assertExitCode(0)->run();
    expect($lignes())->toBe($avant + 1)->and($consent()->where('status', 'pending')->count())->toBe(1);
});

test('rattrapage : la lettre abandonnée seule est reprise sur demande, une fois ; refusée en 422, jamais', function () {
    tabInscrire($this->reseau, true);
    tabGeste('registre', $this->espace, $this->reseau);
    expect(tabRecu())->toBe('bnr');
    $lettre = fn () => DB::table('crm_outbound_events')->where('event_type', 'reseau_apporteur_changed');
    $consent = fn () => DB::table('crm_outbound_events')->where('event_type', 'consent_optout')->where('scope', 'reseau');
    $reprendre = fn () => $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true, '--inclure-abandonnes' => true])->assertExitCode(0)->run();

    // Refus 422 de la lettre et abandon de l'opposition : seule l'opposition repart.
    $lettre()->update(['status' => 'gave_up', 'last_error' => 'HTTP 422 (refus fictif)']);
    $consent()->update(['status' => 'gave_up', 'last_error' => 'HTTP 500 (fictif)']);
    $reprendre();
    expect($lettre()->count())->toBe(1)->and($consent()->count())->toBe(2);

    $lettre()->update(['last_error' => 'HTTP 500 (fictif)']);
    tabRattraper();
    expect($lettre()->count())->toBe(1);
    $reprendre();
    $reprendre();
    expect($lettre()->count())->toBe(2)->and($consent()->count())->toBe(2);
});

test('émetteur : une file sans adresse de destination, ou en attente de référence, ne retient pas les oppositions suivantes', function () {
    config(['crm.outbound.reseau_webhook_url' => '', 'crm.outbound.batch_size' => 2]);
    $ligne = fn (string $type, string $portee, int $i): array => ['event_id' => (string) Str::uuid(), 'event_type' => $type, 'scope' => $portee, 'email_hash' => hash('sha256', $type . $portee . $i),
        'person_key' => $type === 'reseau_apporteur_changed' ? TAB_REF : null, 'origin' => 'crm', 'payload' => '{}', 'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now(), 'created_at' => now(), 'updated_at' => now()];
    foreach ([1, 2, 3] as $i) {
        DB::table('crm_outbound_events')->insert([$ligne('reseau_apporteur_changed', 'business', $i), $ligne('consent_optout', 'reseau', $i)]);
    }
    DB::table('crm_outbound_events')->insert($ligne('consent_optout', 'business', 1));

    $this->artisan('crm:flush-outbound')->assertExitCode(0);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r): bool => json_decode($r->body(), true)['scope'] === 'business');
    $gardees = DB::table('crm_outbound_events')->where('event_type', 'reseau_apporteur_changed')->get();
    expect($gardees)->toHaveCount(3)->and($gardees->pluck('status')->unique()->all())->toBe(['pending'])->and($gardees->sum('attempts'))->toBe(0)
        ->and($gardees->every(fn ($l): bool => str_contains((string) $l->last_error, 'SITE_CRM_RESEAU_WEBHOOK_URL')))->toBeTrue();

    // L'adresse arrive : tout part au passage suivant, sans attendre.
    config(['crm.outbound.reseau_webhook_url' => 'https://site.test/b', 'crm.outbound.batch_size' => 100]);
    $this->artisan('crm:flush-outbound')->assertExitCode(0);
    expect(DB::table('crm_outbound_events')->where('event_type', 'reseau_apporteur_changed')->where('status', 'sent')->count())->toBe(3);
});
