<?php

/**
 * U4 et m7 de la recette par l'écran (25/12/2026) : le dossier d'une demande d'accès est fabriqué, remis par un lien, et ne contient que la personne.
 * Chaque appel passe sous le rôle APPLICATIF (`axion_app`) : la RLS décide, comme en production. Données fictives (`.test`).
 */

use App\Models\RgpdRequest;
use App\Models\User;
use App\Services\Rgpd\JetonDossier;
use App\Support\SentryFiltre;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Sentry\Event as EvenementSentry;
use Tests\Support\BancMicroCrm as Banc;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DAR_SUJET = 'marie_l@dossier.test';

beforeEach(function () {
    Storage::fake('local');
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = Banc::espace();
    $this->proprio = Banc::compte($this->espace);
    $this->fiche = Banc::fiche($this->espace);
    Banc::contact($this->espace, $this->fiche, ['first_name' => 'Marie', 'last_name' => 'Exemple', 'email' => DAR_SUJET, 'person_key' => 'cle-marie']);
});

function darDemande(string $espace, string $type = 'access', string $adresse = DAR_SUJET): int
{
    return (int) RgpdRequest::create(['workspace_id' => $espace, 'type' => $type, 'status' => 'pending', 'subject_email' => $adresse, 'requested_at' => now()])->id;
}

function darPoster(User $compte, int $id, string $geste = 'process'): TestResponse
{
    setPermissionsTeamId($compte->current_workspace_id);

    return Banc::sousRls(fn () => test()->actingAs($compte)->postJson("/api/v1/rgpd/requests/{$id}/{$geste}"));
}

/** Ouvre le lien comme la personne : aucun compte, aucun espace. */
function darOuvrir(string $jeton): TestResponse
{
    auth()->forgetGuards();
    WorkspaceContext::clear();
    RateLimiter::clear(md5('magic-link127.0.0.1'));

    return Banc::sousRls(fn () => test()->getJson('/api/v1/rgpd/export/' . $jeton));
}

function darLigne(int $id): stdClass
{
    return DB::table('rgpd_requests')->where('id', $id)->first();
}

test('U4 — le lien s’ouvre sans session sous axion_app, pendant 7 jours, sans laisser d’espace courant', function (string $type) {
    $jeton = darPoster($this->proprio, darDemande($this->espace, $type))->assertOk()->json('result.token');

    $r = darOuvrir($jeton)->assertOk();
    expect($r->json('subject'))->toBe(DAR_SUJET)->and($r->json('contacts'))->toHaveCount(1)
        ->and($r->headers->get('Cache-Control'))->toContain('no-store')
        ->and(WorkspaceContext::current())->toBeNull()
        ->and((string) DB::scalar("select current_setting('app.current_workspace_id', true)"))->toBe('');

    $this->travel(6)->days();
    darOuvrir($jeton)->assertOk();
    $this->travel(25)->hours();
    darOuvrir($jeton)->assertNotFound();
})->with(['access', 'portability']);

test('U4 — tout échec rend la même réponse 404', function () {
    $id = darDemande($this->espace);
    $jeton = darPoster($this->proprio, $id)->json('result.token');
    $temoin = darOuvrir('inconnu')->assertNotFound()->getContent();
    [$v, $ws, $num, $secret, $signature] = explode('.', $jeton);
    $autre = Banc::espace();

    $faux = ["{$v}.{$autre}.{$num}.{$secret}.{$signature}", "{$v}.{$ws}." . ($num + 1) . ".{$secret}.{$signature}", "{$v}.{$ws}.{$num}." . strrev($secret) . ".{$signature}",
        "{$v}.{$ws}.{$num}.{$secret}." . str_repeat('0', 64), "{$v}.{$ws}.{$num}.{$secret}", $secret, $jeton . 'a',
        // Bien signés, mais jamais remis : c'est l'empreinte gardée en base qui tranche, dans le bon espace comme dans un autre.
        JetonDossier::emettre($ws, $id), JetonDossier::emettre($autre, $id)];
    foreach ($faux as $f) {
        expect(darOuvrir($f)->assertNotFound()->getContent())->toBe($temoin);
    }

    // Mal signé, même si son empreinte était en base et son fichier sur le disque : refusé sans lire la moindre demande.
    $malSigne = "{$v}.{$ws}.{$num}.{$secret}." . str_repeat('0', 64);
    $bonne = darLigne($id)->export_token;
    Storage::disk('local')->copy("gdpr-exports/{$bonne}.enc", 'gdpr-exports/' . hash('sha256', $malSigne) . '.enc');
    DB::table('rgpd_requests')->where('id', $id)->update(['export_token' => hash('sha256', $malSigne)]);
    $lectures = 0;
    DB::listen(function ($q) use (&$lectures): void {
        $lectures += (int) str_contains($q->sql, 'rgpd_requests');
    });
    expect(darOuvrir($malSigne)->assertNotFound()->getContent())->toBe($temoin)->and($lectures)->toBe(0);

    // Une demande d'un autre type n'a pas de dossier.
    DB::table('rgpd_requests')->where('id', $id)->update(['export_token' => $bonne, 'type' => 'erasure']);
    expect(darOuvrir($jeton)->assertNotFound()->getContent())->toBe($temoin);
    DB::table('rgpd_requests')->where('id', $id)->update(['type' => 'access']);

    darOuvrir($jeton)->assertOk();
    Storage::disk('local')->delete('gdpr-exports/' . hash('sha256', $malSigne) . '.enc');
    $fichier = Storage::disk('local')->allFiles('gdpr-exports')[0];
    Storage::disk('local')->put($fichier, 'illisible');
    expect(darOuvrir($jeton)->assertNotFound()->getContent())->toBe($temoin);
    Storage::disk('local')->delete($fichier);
    expect(darOuvrir($jeton)->assertNotFound()->getContent())->toBe($temoin);
});

test('U4 — les essais sont limités', function () {
    foreach (range(1, 3) as $_) {
        $this->getJson('/api/v1/rgpd/export/inconnu')->assertNotFound();
    }
    $this->getJson('/api/v1/rgpd/export/inconnu')->assertStatus(429);
});

test('U4 — le jeton n’est gardé qu’en empreinte : ni base, ni nom de fichier, ni journaux', function () {
    $vus = [];
    Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$vus): void {
        $vus[] = $m->message . json_encode($m->context);
    });
    $id = darDemande($this->espace);
    $jeton = darPoster($this->proprio, $id)->json('result.token');
    darOuvrir($jeton)->assertOk();
    Storage::disk('local')->put(Storage::disk('local')->allFiles('gdpr-exports')[0], 'illisible');
    darOuvrir($jeton)->assertNotFound();
    $secret = explode('.', $jeton)[3];

    expect(darLigne($id)->export_token)->toBe(hash('sha256', $jeton))
        ->and(json_encode(darLigne($id)))->not->toContain($secret)
        ->and(implode('|', Storage::disk('local')->allFiles()))->not->toContain($secret)
        ->and(DB::table('audit_logs')->get()->toJson())->not->toContain($secret)->toContain('rgpd\/export\/{token}')
        ->and($vus)->not->toBeEmpty()->and(implode('|', $vus))->not->toContain($secret);

    // La liste ne rend même pas l'empreinte.
    $liste = Banc::sousRls(fn () => $this->actingAs($this->proprio)->getJson('/api/v1/rgpd/requests'))->assertOk();
    expect($liste->getContent())->not->toContain(hash('sha256', $jeton));

    $evenement = EvenementSentry::createEvent();
    $evenement->setRequest(['url' => "https://app.exemple.test/api/v1/rgpd/export/{$jeton}?x=1", 'method' => 'GET']);
    expect(json_encode(SentryFiltre::avantEnvoi($evenement)->getRequest()))->not->toContain($secret)->toContain('GET');
});

test('U4 — dossier non fabriqué : la demande reste ouverte, sans lien, et peut être reprise', function () {
    $id = darDemande($this->espace);
    // Disque plein : l'écriture rend faux, sans exception.
    Storage::set('local', Mockery::mock(Storage::disk('local'))->shouldReceive('put')->andReturn(false)->getMock());

    $r = darPoster($this->proprio, $id)->assertStatus(503)->assertJsonPath('error', 'dossier_non_fabrique');
    expect($r->json('message'))->toContain('reste ouverte')
        ->and(darLigne($id)->status)->toBe('pending')->and(darLigne($id)->processed_at)->toBeNull()
        ->and(darLigne($id)->processed_by)->toBeNull()->and(darLigne($id)->export_token)->toBeNull();

    Storage::fake('local');
    darPoster($this->proprio, $id)->assertOk();
    expect(darLigne($id)->status)->toBe('done');
});

test('U4 — double clic : un seul dossier, le premier lien marche encore', function () {
    $id = darDemande($this->espace);
    $autre = darDemande($this->espace);
    $verrous = 0;
    DB::listen(function ($q) use (&$verrous): void {
        $verrous += (int) (str_contains($q->sql, 'rgpd_requests') && str_contains($q->sql, 'for update'));
    });
    $jeton = darPoster($this->proprio, $id)->json('result.token');
    darPoster($this->proprio, $id)->assertStatus(409)->assertJsonPath('error', 'already_processed');

    expect(Storage::disk('local')->allFiles('gdpr-exports'))->toHaveCount(1)->and($verrous)->toBeGreaterThanOrEqual(1)
        // Une autre demande de la même personne n'est pas fermée au passage : personne ne l'a traitée.
        ->and(darLigne($autre)->status)->toBe('pending');
    darOuvrir($jeton)->assertOk();
});

test('U4 — lien perdu ou expiré : le propriétaire en refait un, l’ancien ne marche plus', function () {
    $id = darDemande($this->espace);
    darPoster($this->proprio, $id, 'lien')->assertStatus(409); // pas encore traitée
    $ancien = darPoster($this->proprio, $id)->json('result.token');
    $avant = darLigne($id);

    $this->travel(8)->days();
    $r = darPoster($this->proprio, $id, 'lien')->assertOk();
    darOuvrir($r->json('result.token'))->assertOk();
    darOuvrir($ancien)->assertNotFound();
    expect(darLigne($id)->processed_at)->toBe($avant->processed_at)->and(darLigne($id)->processed_by)->toBe($avant->processed_by)
        ->and(darLigne($id)->status)->toBe('done');

    foreach (['admin', 'operator', 'viewer'] as $role) {
        darPoster(Banc::compte($this->espace, $role), $id, 'lien')->assertForbidden();
    }
    darPoster(Banc::compte(Banc::espace()), $id, 'lien')->assertNotFound();
    $opposition = darDemande($this->espace, 'opposition', 'autre@dossier.test');
    darPoster($this->proprio, $opposition)->assertOk();
    darPoster($this->proprio, $opposition, 'lien')->assertStatus(409);
});

test('U4 — le dossier couvre la personne et elle seule', function () {
    $tiers = 'paul@tiers.test';
    // Homonyme, et adresses voisines : préfixe, suffixe, joker SQL « _ ».
    $homonyme = Banc::contact($this->espace, Banc::fiche($this->espace, ['siren' => '732829320']), ['first_name' => 'Marie', 'last_name' => 'Exemple', 'email' => 'marie.homonyme@dossier.test', 'person_key' => 'cle-homonyme']);
    $marie = (int) DB::table('contacts')->where('email', DAR_SUJET)->value('id');
    $activite = fn (string $titre, array $plus) => DB::table('activities')->insert($plus + ['workspace_id' => $this->espace, 'type' => 'inbound', 'kind' => 'note', 'title' => $titre, 'occurred_at' => now(), 'created_at' => now(), 'payload' => '{}']);
    $activite('Sa note', ['person_key' => 'cle-marie', 'user_id' => $this->proprio->id, 'payload' => json_encode(['message' => "Copie à {$tiers}\n" . DAR_SUJET])]);
    $activite('Par sa fiche', ['contact_id' => $marie]);
    $activite('Libre', ['content' => "Appeler\n" . DAR_SUJET . '.']);
    $activite('Secret homonyme', ['person_key' => 'cle-homonyme', 'contact_id' => $homonyme]);
    $activite('Secret voisin', ['content' => 'x' . DAR_SUJET . ' et mariezl@dossier.test et ' . DAR_SUJET . '.org']);
    $activite('Secret de Paul', ['person_key' => 'cle-paul', 'content' => 'Paul, 0600000001, cite ' . DAR_SUJET]);

    $courriel = function (string $ws, string $de, array $a, string $sujet, string $corps): void {
        $fil = Banc::dans($ws, fn () => DB::table('email_threads')->insertGetId(['workspace_id' => $ws, 'contact_id' => DB::table('contacts')->where('workspace_id', $ws)->value('id'), 'subject' => $sujet]));
        DB::table('email_messages')->insert(['thread_id' => $fil, 'direction' => 'inbound', 'from_address' => $de, 'to_addresses' => '{' . implode(',', $a) . '}', 'subject' => $sujet, 'body_text' => $corps]);
    };
    $courriel($this->espace, $tiers, [DAR_SUJET, 'autre@tiers.test'], 'Pour elle', "Bonjour, {$tiers}");
    $courriel($this->espace, $tiers, ['x' . DAR_SUJET], 'Secret voisin courriel', '');

    // Autre espace : même adresse, rien ne doit en sortir.
    $b = Banc::espace();
    Banc::contact($b, Banc::fiche($b, ['denomination' => 'Secret espace B', 'email_generic' => DAR_SUJET]), ['email' => DAR_SUJET, 'last_name' => 'SecretB', 'person_key' => 'cle-marie']);
    $activite('Secret activité B', ['workspace_id' => $b, 'person_key' => 'cle-marie']);
    $courriel($b, DAR_SUJET, [$tiers], 'Secret courriel B', '');
    darDemande($b);

    $r = darOuvrir(darPoster($this->proprio, darDemande($this->espace))->assertOk()->json('result.token'))->assertOk();
    $texte = (string) json_encode($r->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    expect($texte)->not->toContain('Secret')->not->toContain('tiers.test')->not->toContain('0600000001')->not->toContain('homonyme')
        ->not->toContain('export_token')->not->toContain('processed_by')->not->toContain((string) $this->proprio->id)
        ->and($r->json('contacts'))->toHaveCount(1)->and($r->json('rgpd_requests'))->toHaveCount(1)
        ->and(array_column($r->json('activities'), 'title'))->toEqualCanonicalizing(['Sa note', 'Par sa fiche', 'Libre', null])
        ->and($r->json('email_messages'))->toHaveCount(1)->and($r->json('email_messages.0.subject'))->toBe('Pour elle')
        ->and($r->json('fiches_organisation_perimetre'))->toBe('espace_courant');
});

test('m7 — une demande traitée garde qui l’a traitée, quel que soit son type', function (string $type) {
    $id = darDemande($this->espace, $type);
    setPermissionsTeamId($this->espace);
    Banc::sousRls(fn () => $this->actingAs($this->proprio)->postJson("/api/v1/rgpd/requests/{$id}/process", ['note' => 'Fait.']))->assertOk();
    expect(darLigne($id)->processed_by)->toBe($this->proprio->id)->and(darLigne($id)->status)->toBe('done');
})->with(['access', 'portability', 'erasure', 'rectification', 'opposition']);

test('fabriquer un dossier a 300 s par requête SQL ; les autres demandes gardent le délai ordinaire', function (string $type, bool $elargi) {
    $delais = [];
    DB::listen(function ($q) use (&$delais): void {
        if (preg_match('/^SET statement_timeout = (\d+)$/', $q->sql, $m) === 1) {
            $delais[] = (int) $m[1];
        }
    });
    darPoster($this->proprio, darDemande($this->espace, $type))->assertOk();
    expect($delais[0])->toBeLessThan(300_000)->and(in_array(300_000, $delais, true))->toBe($elargi);
})->with([['access', true], ['opposition', false]]);

test('n6 — adresse inconnue : le dossier est dit vide, à l’écran et dans le fichier ; une personne connue ne l’est pas', function () {
    $inconnue = darPoster($this->proprio, darDemande($this->espace, 'access', 'personne@dossier.test'))->assertOk();
    expect($inconnue->json('result.vide'))->toBeTrue();
    expect(darOuvrir($inconnue->json('result.token'))->assertOk()->json('aucune_donnee'))->toContain('aucune donnée');

    $connue = darPoster($this->proprio, darDemande($this->espace))->assertOk();
    expect($connue->json('result.vide'))->toBeFalse();
    expect(darOuvrir($connue->json('result.token'))->assertOk()->json())->not->toHaveKey('aucune_donnee');
});

test('n6 — une seule opposition connue suffit : le dossier n’est pas vide', function () {
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'opposee@dossier.test'), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);

    expect(darPoster($this->proprio, darDemande($this->espace, 'access', 'opposee@dossier.test'))->assertOk()->json('result.vide'))->toBeFalse();
});
