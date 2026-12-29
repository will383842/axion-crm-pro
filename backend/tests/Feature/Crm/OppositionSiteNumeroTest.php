<?php

/**
 * Une opposition GÉNÉRALE reçue du site ferme aussi les numéros de la personne, comme le même geste fait au CRM ; ses transmissions en attente sont refusées.
 * Au traitement d'une demande, les fiches ENTREPRISE qui portent encore son numéro sont dites, et l'écran des propositions ne montre plus un numéro opposé.
 * Par les vraies routes et les vrais services, sous le rôle applicatif (RLS). Données fictives.
 */

use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\ReseauComplementIngest;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Propositions\Propositions;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Jobs\FermerNumerosJob;
use App\Models\RgpdRequest;
use App\Models\Workspace;
use App\Services\Rgpd\GdprPortabilityService;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const OSN_IDA = 'ida@example.test';
const OSN_MOBILE = '+33700000010';
const OSN_FIXE = '+33100000020';
// Valeur de banc tirée au hasard à chaque lancement : aucune valeur fixe dans le dépôt.
define('OSN_SECRET', 'osn-' . bin2hex(random_bytes(24)));

beforeEach(function (): void {
    B::ouvrir();
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    config(['crm.ingest.business_workspace' => 'axion-ia', 'crm.ingest.enabled' => true, 'crm.ingest.personnes_enabled' => true, 'crm.ingest.hmac_secret' => OSN_SECRET]);
    $this->entreprise = B::fiche($this->ws);
});

/** @param  array<string, mixed>  $plus */
function osnSite(string $type, string $sujet, array $plus = [], string $adresse = OSN_IDA, ?string $evenement = null): TestResponse
{
    $corps = json_encode($plus + ['schema_version' => 2, 'event_id' => $evenement ?? (string) Str::uuid(), 'event_type' => $type, 'occurred_at' => now()->toIso8601ZuluString(),
        'subject_ref' => $sujet . Str::uuid(), 'person' => ['person_key' => CleDePersonne::pour($adresse), 'email' => $adresse]], JSON_THROW_ON_ERROR);
    $h = (string) time();

    return B::sousRls(fn () => test()->call('POST', '/api/internal/site-sync', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_SITE_TIMESTAMP' => $h,
        'HTTP_X_SITE_SIGNATURE' => hash_hmac('sha256', $h . '.' . $corps, OSN_SECRET)], $corps));
}

function osnOpposer(?string $evenement = null): TestResponse
{
    return osnSite('newsletter_optout', 'site:email_opposition:', evenement: $evenement);
}

function osnTransmettre(string $nom, ?string $email, ?string $telephone, ?string $carnet = null): string
{
    $e = (string) Str::uuid();

    return B::sousRls(fn () => B::dans(test()->ws, fn (): string => app(ReseauEnrichissementIngest::class)->recevoir(test()->ws, ['event_id' => $e, 'subject_ref' => 'site:transmission:' . $e,
        'carnet_ref' => $carnet ?? 'site:carnet-interlocuteur:' . $e, 'apporteur_ref' => B::APPORTEUR, 'sequence' => 1768903200001, 'entreprise' => ['siren' => B::SIREN, 'denomination' => 'Exemple SAS', 'est_media' => false],
        'personne' => ['prenom' => explode(' ', $nom)[0], 'nom' => explode(' ', $nom)[1], 'email' => $email, 'telephone' => $telephone, 'fonction' => null], 'information_art14' => ['version' => 'information-article-14/v5']])));
}

function osnCompleter(string $telephone): string
{
    return B::sousRls(fn () => B::dans(test()->ws, fn (): string => app(ReseauComplementIngest::class)->ingerer(test()->ws, ['siren' => B::SIREN, 'apporteur_ref' => 'a1', 'complement_ref' => (string) Str::uuid(),
        'complements' => [['type' => 'telephone', 'valeur' => $telephone]]], new DateTimeImmutable)));
}

function osnOppose(string $telephone): bool
{
    return DB::table('opt_out')->where('scope', 'business')->where('phone', $telephone)->exists();
}

/** @return array<string, mixed> le bilan de la demande, traitée à l'écran */
function osnTraiter(string $type, string $email = OSN_IDA, ?string $espace = null): array
{
    $espace ??= test()->ws;
    test()->actingAs(B::compte($espace));
    $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $espace, 'type' => $type, 'status' => 'pending', 'subject_email' => $email, 'requested_at' => now(), 'metadata' => '{}']);
    $rendu = B::sousRls(fn () => test()->postJson("/api/v1/rgpd/requests/{$id}/process"))->assertOk();
    // Aucun numéro ne sort, ni dans la réponse, ni dans ce que la demande garde.
    expect($rendu->getContent() . DB::table('rgpd_requests')->where('id', $id)->value('metadata'))->not->toContain(substr(OSN_MOBILE, 3))->not->toContain(substr(OSN_FIXE, 3));

    return $rendu->json('result');
}

/** @return list<array<string, mixed>> */
function osnPropositions(): array
{
    test()->actingAs(B::compte(test()->ws));

    return B::sousRls(fn () => test()->getJson('/api/v1/crm/propositions'))->assertOk()->json('data');
}

// ── L'opposition reçue du site ──────────────────────────────────────────────

test('opposée au site, puis transmise par son seul numéro : refusée ; un complément qui porte ce numéro n’est pas écrit ; rien ne repart vers le site', function (string $type, string $sujet, array $plus) {
    expect(osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE))->toBe('queued');
    osnSite($type, $sujet, $plus)->assertOk();

    expect(osnOppose(OSN_MOBILE))->toBeTrue()
        ->and(osnTransmettre('Ida Exemple', null, OSN_MOBILE))->toBe('opposee');
    osnCompleter('07 00 00 00 10');
    expect(DB::table('companies')->where('id', $this->entreprise)->value('phone'))->toBeNull()
        ->and(DB::table('crm_outbound_events')->count())->toBe(0)
        ->and(DB::table('opt_out')->whereNotNull('email')->count())->toBe(0);
})->with([
    'désinscription générale' => ['newsletter_optout', 'site:email_opposition:', []],
    'opposition' => ['opt_out', 'site:email_opposition:', []],
    'accords portés par un autre message' => ['lead_magnet_requested', 'site:guide_request:', ['opposition' => ['actif' => true, 'date' => '2026-12-01T10:00:00Z']]],
]);

test('ses numéros viennent aussi de ses fiches, et sa fiche refuse les appels', function () {
    $fiche = B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    osnOpposer()->assertOk();
    expect(osnOppose(OSN_MOBILE))->toBeTrue()
        ->and((string) DB::table('contacts')->where('id', $fiche)->value('metadata'))->toContain('telephone_ecarte_le')
        ->and(DB::table('contacts')->where('id', $fiche)->value('deleted_at'))->toBeNull();
});

test('une AUTRE personne qui partage le standard n’est ni opposée ni marquée', function () {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_FIXE]);
    $ida = B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_FIXE]);
    $paul = B::contact($this->ws, $this->entreprise, ['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => 'paul@example.test', 'phone' => OSN_FIXE]);
    osnOpposer()->assertOk();

    expect(osnOppose(OSN_FIXE))->toBeFalse()
        ->and((string) DB::table('contacts')->where('id', $ida)->value('metadata'))->toContain('telephone_ecarte_le')
        ->and((string) DB::table('contacts')->where('id', $paul)->value('metadata'))->not->toContain('telephone_ecarte_le');
});

test('un simple désabonnement de la lettre ne ferme aucun numéro, interrupteur ouvert ou fermé', function (bool $ouvert) {
    config(['crm.ingest.personnes_enabled' => $ouvert]);
    osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE);
    osnSite('newsletter_optout', 'site:newsletter_subscriber:')->assertOk();
    expect(osnOppose(OSN_MOBILE))->toBeFalse()
        ->and(DB::table('reseau_enrichissements')->value('statut'))->toBe('a_valider');
})->with([true, false]);

test('même événement reçu deux fois, puis une seconde opposition : aucun effet double', function () {
    osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE);
    $evenement = (string) Str::uuid();
    osnOpposer($evenement)->assertOk();
    $etat = fn (): array => [DB::table('opt_out')->count(), DB::table('envoi_oppositions_registre')->count(), DB::table('reseau_enrichissements')->get()->toJson()];
    $avant = $etat();
    osnOpposer($evenement)->assertOk()->assertJsonPath('result.status', 'noop_idempotent');
    expect($etat())->toBe($avant)->and(DB::table('activities')->count())->toBe(1);
    osnOpposer()->assertOk();
    expect($etat())->toBe($avant);
});

test('clé d’empreinte absente : erreur, rien d’écrit ; la clé revenue, le même message aboutit', function () {
    osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE);
    $cle = config('crm.provenance_tiers.cle_empreinte_telephone');
    $photo = B::photo($this->ws);
    $evenement = (string) Str::uuid();
    config(['crm.provenance_tiers.cle_empreinte_telephone' => '']);
    osnOpposer($evenement)->assertStatus(500);
    expect(DB::table('opt_out')->count())->toBe(0)->and(DB::table('activities')->count())->toBe(0)->and(B::photo($this->ws))->toBe($photo);

    config(['crm.provenance_tiers.cle_empreinte_telephone' => $cle]);
    osnOpposer($evenement)->assertOk();
    expect(osnOppose(OSN_MOBILE))->toBeTrue();
});

test('adresse inconnue du CRM : l’opposition est enregistrée, aucun numéro, aucune erreur', function () {
    osnOpposer()->assertOk();
    expect(DB::table('opt_out')->get(['email_hash', 'phone', 'scope'])->map(fn ($l): array => (array) $l)->all())->toBe([['email_hash' => ListeSuppression::empreinte(OSN_IDA), 'phone' => null, 'scope' => 'business']]);
});

// ── La tâche de file ────────────────────────────────────────────────────────

test('l’adresse est validée seule et tout de suite ; les numéros se ferment dans une tâche, redemandée si le site renvoie le même message', function () {
    Queue::fake();
    osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE);
    $evenement = (string) Str::uuid();
    osnOpposer($evenement)->assertOk();
    expect(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(OSN_IDA))->count())->toBe(1)->and(osnOppose(OSN_MOBILE))->toBeFalse();
    osnOpposer($evenement)->assertOk()->assertJsonPath('result.status', 'noop_idempotent');
    Queue::assertPushed(FermerNumerosJob::class, 2);
    Queue::assertPushed(FermerNumerosJob::class, fn (FermerNumerosJob $j): bool => $j->espaceCible === $this->ws && $j->email === OSN_IDA);

    $tache = (new FermerNumerosJob(OSN_IDA))->pourEspace($this->ws);
    foreach ([1, 2] as $fois) { // rejouable
        B::sousRls(fn () => app()->call([$tache, 'handle']));
        expect(DB::table('opt_out')->where('phone', OSN_MOBILE)->count())->toBe(2);
    }
});

test('la file ne prend pas la tâche : erreur, l’adresse reste opposée, et le site qui renvoie relance la fermeture', function () {
    osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE);
    config(['queue.connections.osn' => ['driver' => 'inconnu'], 'queue.default' => 'osn']);
    $evenement = (string) Str::uuid();
    osnOpposer($evenement)->assertStatus(500);
    expect(DB::table('opt_out')->whereNotNull('email_hash')->count())->toBe(1)->and(osnOppose(OSN_MOBILE))->toBeFalse();
    config(['queue.default' => 'sync']);
    osnOpposer($evenement)->assertOk();
    expect(osnOppose(OSN_MOBILE))->toBeTrue();
});

test('tâche abandonnée : l’échec se voit, sans adresse ni numéro ; la clé absente la fait échouer', function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => '']);
    $tache = (new FermerNumerosJob(OSN_IDA))->pourEspace($this->ws);
    expect(fn () => app()->call([$tache, 'handle']))->toThrow(RuntimeException::class);
    Log::spy();
    $tache->failed(new RuntimeException('message avec ' . OSN_IDA));
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m, array $c): bool => str_contains($m, 'numéros') && ! str_contains($m . json_encode($c), OSN_IDA))->once();
});

test('les numéros fermés mais le signalement des fiches en panne : l’alerte ne dit pas « numéros non fermés »', function () {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    Queue::fake();
    osnOpposer()->assertOk();
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'insert into "rgpd_requests"')) {
            throw new QueryException('pgsql', $sql, [], new PDOException('erreur simulée ' . OSN_IDA));
        }
    });
    $tache = (new FermerNumerosJob(OSN_IDA))->pourEspace($this->ws);
    $erreur = null;
    try {
        B::sousRls(fn () => app()->call([$tache, 'handle']));
    } catch (RuntimeException $e) {
        $erreur = $e;
    }
    expect($erreur)->not->toBeNull()->and($erreur->getMessage())->not->toContain('non fermés')->not->toContain(OSN_IDA)
        ->and(osnOppose(OSN_MOBILE))->toBeTrue();
    Log::spy();
    $tache->failed($erreur);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m, array $c): bool => str_contains($m, 'fiches entreprise non signalées') && ! str_contains($m . json_encode($c), 'non fermés'))->once();
});

test('recherche des fiches en panne : la tâche n’est pas finie, et son rejeu complète la même demande', function (bool $numeroSurFiche) {
    $numeroSurFiche && DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    Queue::fake();
    osnOpposer()->assertOk();
    $trace = (int) DB::table('activities')->where('workspace_id', $this->ws)->whereRaw("payload ->> 'numeros' = 'a_fermer'")->value('id');
    $panne = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$panne): void {
        if ($panne && str_contains($sql, '"denomination", "phone", "signals" from "companies"')) {
            throw new QueryException('pgsql', $sql, [], new PDOException('erreur simulée'));
        }
    });
    $tache = fn () => B::sousRls(fn () => app()->call([(new FermerNumerosJob(OSN_IDA))->pourEspace($this->ws)->pourTrace($trace), 'handle']));
    expect($tache)->toThrow(RuntimeException::class);
    expect(json_decode(DB::table('rgpd_requests')->sole()->metadata, true)['result']['fiches_entreprise'])->toBeNull()
        ->and((string) DB::table('activities')->where('id', $trace)->value('payload'))->toContain('a_fermer')
        ->and(osnOppose(OSN_MOBILE))->toBeTrue(); // fermé malgré la panne : l'opposition ne dépend jamais du signalement
    $registre = fn (): array => DB::table('opt_out')->orderBy('id')->get()->all();
    $avant = $registre();
    expect($tache)->toThrow(RuntimeException::class); // toujours en panne : rien en double
    expect($registre())->toEqual($avant)->and(DB::table('rgpd_requests')->count())->toBe(1);

    $panne = false;
    $tache();
    expect($registre())->toEqual($avant);
    expect(json_decode(DB::table('rgpd_requests')->sole()->metadata, true)['result']['fiches_entreprise']['total'])->toBe($numeroSurFiche ? 1 : 0)
        ->and((string) DB::table('activities')->where('id', $trace)->value('payload'))->toContain('traites');
})->with(['une fiche' => true, 'aucune fiche' => false]);

// ── « À valider » ───────────────────────────────────────────────────────────

test('ses transmissions en attente sont mises de côté sans être vidées, et « À valider » n’en montre plus rien ; une autre personne ne bouge pas', function (Closure $opposer) {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE, $carnet);
    osnTransmettre('Paul Voisin', 'paul@example.test', '+33700000030');
    $avant = DB::table('reseau_enrichissements')->orderBy('id')->get();
    $opposer();
    $apres = DB::table('reseau_enrichissements')->orderBy('id')->get();
    expect($apres->pluck('statut')->all())->toBe(['opposee', 'a_valider'])
        ->and($apres->pluck('charge')->all())->toBe($avant->pluck('charge')->all())
        ->and($apres->pluck('candidats')->all())->toBe($avant->pluck('candidats')->all())
        ->and($apres[0]->lot_id)->toBe(ReseauEnrichissementIngest::empreinteCarnet($carnet));

    test()->actingAs(B::compte($this->ws));
    foreach (['', '?statut=opposee', '/' . $apres[0]->id] as $suite) {
        expect(B::sousRls(fn () => test()->getJson('/api/v1/crm/reseau/a-valider' . $suite))->assertOk()->getContent())->not->toContain(OSN_IDA)->not->toContain('Ida')->not->toContain(substr(OSN_MOBILE, 3));
    }
    // Le même carnet, renvoyé sous une autre adresse et sans numéro : toujours refusé, et rien n'est vidé pour autant.
    expect(osnTransmettre('Ida Exemple', 'ida-autre@example.test', null, $carnet))->toBe('opposee')
        ->and(DB::table('reseau_enrichissements')->where('id', $apres[0]->id)->value('charge'))->toBe($avant[0]->charge);
})->with(['depuis le site' => [fn () => osnOpposer()->assertOk()], 'à la console' => [fn () => osnTraiter('opposition')]]);

test('même carnet, un AUTRE nom encore en file : ni refusé ni vidé, un humain décide ; elle, renvoyée dans ce carnet, reste refusée', function (Closure $opposer) {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE, $carnet);
    $paul = B::file($this->ws, [], ['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => 'paul@example.test', 'telephone' => '+33700000030']);
    DB::update("UPDATE reseau_enrichissements SET charge = charge || jsonb_build_object('carnet_ref', ?::text) WHERE id = ?", [$carnet, $paul]);
    $avant = DB::table('reseau_enrichissements')->where('id', $paul)->first();
    $opposer();
    expect((array) DB::table('reseau_enrichissements')->where('id', $paul)->first())->toBe((array) $avant)
        ->and(DB::table('reseau_enrichissements')->where('id', '<', $paul)->value('statut'))->toBe('opposee')
        ->and(DB::table('reseau_enrichissements')->where('id', '<', $paul)->value('charge'))->toContain(OSN_IDA)
        ->and(app(ReseauEnrichissementIngest::class)->carnetOppose($this->ws, $carnet))->toBeFalse()
        ->and(osnTransmettre('Ida Exemple', 'ida-autre@example.test', null, $carnet))->toBe('opposee')
        ->and((array) DB::table('reseau_enrichissements')->where('id', $paul)->first())->toBe((array) $avant);
})->with(['depuis le site' => [fn () => osnOpposer()->assertOk()], 'à la console' => [fn () => osnTraiter('opposition')]]);

test('deux noms à la même adresse : on ne sait pas qui s’oppose, aucune transmission n’est vidée, aucun numéro des deux n’est opposé à l’autre', function () {
    osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE);
    osnTransmettre('Paul Voisin', OSN_IDA, '+33700000030');
    osnOpposer()->assertOk();
    expect(DB::table('reseau_enrichissements')->pluck('statut')->contains('opposee'))->toBeFalse()
        ->and(DB::table('opt_out')->whereNotNull('phone')->count())->toBe(0);
});

// ── Les fiches entreprise au traitement d'une demande ───────────────────────

test('au traitement, les fiches entreprise qui portent encore son numéro sont dites ; le numéro reste', function (string $type, string $numero) {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => $numero]);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => $numero]);
    $canaux = B::fiche($this->ws, ['siren' => '223456785', 'denomination' => 'Canaux SARL', 'signals' => json_encode(['contact_channels' => ['phones' => [$numero]]])]);
    B::fiche($this->ws, ['siren' => '323456788', 'phone' => '+33100000099']);
    B::fiche($this->ws, ['siren' => '423456781', 'phone' => $numero, 'deleted_at' => now()]);

    expect(osnTraiter($type)['fiches_entreprise'])->toBe(['total' => 2, 'coupee' => false, 'lignes' => [['id' => $this->entreprise, 'nom' => 'Exemple SAS'], ['id' => $canaux, 'nom' => 'Canaux SARL']]])
        ->and(DB::table('companies')->where('id', $this->entreprise)->value('phone'))->toBe($numero);
})->with(['erasure', 'opposition'])->with(['mobile' => OSN_MOBILE, 'fixe' => OSN_FIXE]);

/** La recherche des fiches entreprise échoue, elle seule. */
function osnPanneDeLaListe(): void
{
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_contains($sql, '"denomination", "phone", "signals" from "companies"')) {
            expect(DB::transactionLevel())->toBe(1); // celle de l'essai seule : l'opposition est déjà validée
            throw new QueryException('pgsql', $sql, [], new PDOException('erreur simulée ' . OSN_IDA));
        }
    });
}

test('la recherche des fiches échoue : la demande se clôt quand même, l’opposition reste, et l’écran saura que rien n’a été cherché', function (string $type) {
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    osnPanneDeLaListe();
    $bilan = osnTraiter($type);
    $demande = DB::table('rgpd_requests')->first();
    expect($bilan)->toHaveKey('fiches_entreprise')->and($bilan['fiches_entreprise'])->toBeNull()
        ->and($demande->status)->toBe('done')
        ->and(json_decode($demande->metadata, true)['result'])->toHaveKey('fiches_entreprise')
        ->and(osnOppose(OSN_MOBILE))->toBeTrue();
})->with(['erasure', 'opposition']);

test('dernier propriétaire : l’opposition est validée avant la recherche ; en panne ou non, elle reste, et la demande reste à traiter', function (bool $panne) {
    $seul = B::compte($this->ws);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => $seul->email, 'phone' => OSN_MOBILE]);
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    $panne && osnPanneDeLaListe();
    test()->actingAs($seul);
    $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $this->ws, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => $seul->email, 'requested_at' => now(), 'metadata' => '{}']);
    $rendu = B::sousRls(fn () => test()->postJson("/api/v1/rgpd/requests/{$id}/process"))->assertStatus(422)->assertJsonPath('prospection_arretee', true);
    expect($rendu->json())->toHaveKey('fiches_entreprise')->and($rendu->json('fiches_entreprise.total'))->toBe($panne ? null : 1)
        ->and($rendu->getContent() . DB::table('rgpd_requests')->where('id', $id)->value('metadata'))->not->toContain(substr(OSN_MOBILE, 3))
        ->and(osnOppose(OSN_MOBILE))->toBeTrue()
        ->and(DB::table('rgpd_requests')->where('id', $id)->value('status'))->toBe('pending');
})->with([false, true]);

test('second effacement : les numéros, déjà mis à l’écart, sont encore retrouvés ; la liste est la même', function (bool $transmise) {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    $transmise ? osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE) : B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    expect([osnTraiter('erasure')['fiches_entreprise']['total'], osnTraiter('erasure')['fiches_entreprise']['total']])->toBe([1, 1]);
})->with(['connue par une fiche' => false, 'connue par une transmission' => true]);

test('un numéro porté par beaucoup d’entreprises : la lecture est bornée en base et l’écran sait qu’il en manque', function () {
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_FIXE]);
    B::dans($this->ws, fn () => DB::insert("INSERT INTO companies (workspace_id, siren, denomination, phone, discovery_source, legal_basis) SELECT ?, (500000000 + g)::text, 'Groupe ' || g, ?, 'test', 'legitimate_interest_b2b' FROM generate_series(1, 210) g", [$this->ws, OSN_FIXE]));
    $liste = osnTraiter('opposition')['fiches_entreprise'];
    expect($liste['lignes'])->toHaveCount(50)->and($liste['coupee'])->toBeTrue();
});

test('dossier d’accès : le nom des entreprises qui partagent son numéro n’en sort pas', function () {
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_FIXE]);
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_FIXE]);
    B::fiche($this->ws, ['siren' => '223456785', 'denomination' => 'Voisine du palier SARL', 'phone' => OSN_FIXE]);
    expect(osnTraiter('opposition')['fiches_entreprise']['total'])->toBe(2);
    DB::update("UPDATE rgpd_requests SET metadata = metadata || jsonb_build_object('opposition', metadata -> 'result')");
    $acces = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $this->ws, 'type' => 'access', 'status' => 'pending', 'subject_email' => OSN_IDA, 'requested_at' => now(), 'metadata' => '{}']);
    $dossier = (string) B::sousRls(fn () => B::dans($this->ws, function () use ($acces): ?string {
        $service = app(GdprPortabilityService::class);

        return $service->retrieve((string) $service->export(OSN_IDA, RgpdRequest::query()->findOrFail($acces))['token']);
    }));
    expect($dossier)->toContain('opt_out_scopes')->not->toContain('Voisine du palier')->not->toContain('fiches_entreprise');
});

test('aucune fiche entreprise ne porte son numéro : la liste est vide', function (string $type) {
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    expect(osnTraiter($type)['fiches_entreprise'])->toBe(['total' => 0, 'coupee' => false, 'lignes' => []]);
})->with(['erasure', 'opposition']);

test('deux espaces : seules les fiches de l’espace de la demande sont dites', function (string $type) {
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    $autre = B::espace();
    $ailleurs = B::fiche($autre, ['phone' => OSN_MOBILE]);
    expect(osnTraiter($type)['fiches_entreprise']['total'])->toBe(0);

    B::contact($autre, $ailleurs, ['first_name' => 'Ida', 'email' => 'ida2@example.test', 'phone' => OSN_MOBILE]);
    expect(osnTraiter($type, 'ida2@example.test', $autre)['fiches_entreprise']['lignes'])->toBe([['id' => $ailleurs, 'nom' => 'Exemple SAS']]);
})->with(['erasure', 'opposition']);

test('effacement, fixe remplacé : la proposition est écartée si plus aucune entreprise ne le porte ; encore sur une fiche, il peut être son standard et rien ne change', function (bool $encorePorte) {
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_FIXE]);
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => $encorePorte ? OSN_FIXE : '+33100000099']);
    $id = B::dans($this->ws, fn () => DB::table('propositions_champs')->insertGetId(['workspace_id' => $this->ws, 'entite' => 'entreprise', 'entite_id' => $this->entreprise, 'champ' => 'phone', 'valeur_actuelle' => '+33100000098',
        'valeur_proposee' => OSN_FIXE, 'valeur_remplacee' => '+33100000098', 'origine' => 'apporteur', 'statut' => 'acceptee', 'decidee_par' => Propositions::SANS_PERSONNE, 'decidee_le' => now(), 'created_at' => now(), 'updated_at' => now()]));
    osnTraiter('erasure');
    expect(DB::table('propositions_champs_ecartees')->where('proposition_id', $id)->exists())->toBe(! $encorePorte);
})->with(['encore sur la fiche' => true, 'plus sur aucune' => false]);

// ── L'opposition du site signale les fiches entreprise ──────────────────────

test('opposée au site : les fiches entreprise qui portent son numéro sont signalées une fois ; rien n’est vidé, rien ne repart', function () {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    osnOpposer()->assertOk();
    osnOpposer()->assertOk();

    $demandes = DB::table('rgpd_requests')->get();
    expect($demandes)->toHaveCount(1)
        ->and([$demandes[0]->type, $demandes[0]->status, $demandes[0]->subject_email])->toBe(['opposition', 'done', OSN_IDA])
        ->and(json_decode($demandes[0]->metadata, true))->toMatchArray(['origin' => 'site-sync-gdpr',
            'result' => ['fiches_entreprise' => ['total' => 1, 'coupee' => false, 'lignes' => [['id' => $this->entreprise, 'nom' => 'Exemple SAS']]]]])
        ->and($demandes[0]->metadata)->not->toContain(substr(OSN_MOBILE, 3))
        ->and(DB::table('companies')->where('id', $this->entreprise)->value('phone'))->toBe(OSN_MOBILE)
        ->and(DB::table('companies')->where('id', $this->entreprise)->value('deleted_at'))->toBeNull()
        ->and(DB::table('crm_outbound_events')->count())->toBe(0);
});

test('opposée au site : la cloche prévient une seule fois les comptes qui voient les demandes RGPD, sans coordonnée ni nom', function () {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    $voient = [B::compte($this->ws)->id, B::compte($this->ws, 'viewer')->id];
    $parti = B::compte($this->ws);
    DB::table('users')->where('id', $parti->id)->update(['deleted_at' => now()]);
    $sansDroit = B::compte($this->ws, 'viewer');
    DB::table('model_has_roles')->where('model_id', $sansDroit->id)->delete();
    $ailleurs = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'autre', 'name' => 'Autre', 'settings' => []])->id;
    B::compte($ailleurs);

    osnOpposer()->assertOk();
    osnOpposer()->assertOk();

    $cloche = DB::table('notifications')->get();
    expect($cloche->pluck('user_id')->sort()->values()->all())->toBe(collect($voient)->sort()->values()->all())
        ->and($cloche->pluck('workspace_id')->unique()->all())->toBe([$this->ws])
        ->and($cloche->pluck('body')->unique()->all())->toBe(['Une opposition venue du site concerne une fiche entreprise. Ouvrez les demandes RGPD.'])
        ->and($cloche->pluck('action_url')->unique()->all())->toBe(['/rgpd/requests?demande=' . DB::table('rgpd_requests')->sole()->id])
        ->and(json_encode($cloche))->not->toContain(OSN_IDA)->not->toContain(substr(OSN_MOBILE, 3))->not->toContain('Exemple SAS');
});

test('opposée au site, recherche des fiches d’abord en panne : la cloche attend le rejeu qui les trouve, et ne sonne qu’une fois', function () {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    B::compte($this->ws);
    Queue::fake([FermerNumerosJob::class]);
    osnOpposer()->assertOk();
    $panne = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$panne): void {
        if ($panne && str_contains($sql, '"denomination", "phone", "signals" from "companies"')) {
            throw new QueryException('pgsql', $sql, [], new PDOException('erreur simulée'));
        }
    });
    $tache = fn () => B::sousRls(fn () => app()->call([(new FermerNumerosJob(OSN_IDA))->pourEspace($this->ws), 'handle']));
    expect($tache)->toThrow(RuntimeException::class);
    expect(DB::table('notifications')->count())->toBe(0);

    $panne = false;
    $tache();
    $tache();
    expect(DB::table('notifications')->count())->toBe(1);
});

test('opposée au site : une panne de la cloche, même un interblocage, ne défait ni la demande ni les numéros fermés, et ne fait pas échouer la tâche', function (string $code, string $message) {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    B::compte($this->ws);
    // Une vraie erreur de la base : elle met la transaction en échec, ce qu'une exception simulée ne fait pas.
    DB::unprepared("CREATE FUNCTION osn_cloche_en_panne() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION '{$message}' USING ERRCODE = '{$code}'; END \$\$;
        CREATE TRIGGER osn_cloche_en_panne BEFORE INSERT ON notifications FOR EACH ROW EXECUTE FUNCTION osn_cloche_en_panne()");

    osnOpposer()->assertOk();

    expect(DB::table('rgpd_requests')->where('type', 'opposition')->count())->toBe(1)
        ->and(osnOppose(OSN_MOBILE))->toBeTrue()
        ->and(DB::table('notifications')->count())->toBe(0);
})->with(['interblocage' => ['40P01', 'deadlock detected'], 'autre erreur' => ['P0001', 'panne simulée']]);

test('opposée au site : un compte dont l’accès à l’espace est retiré n’est pas prévenu', function () {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    $membre = B::compte($this->ws);
    $retire = B::compte($this->ws);
    foreach ([[$membre, null], [$retire, now()]] as [$compte, $le]) {
        DB::table('user_workspaces')->insert(['user_id' => $compte->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner', 'joined_at' => now(), 'revoked_at' => $le]);
    }

    osnOpposer()->assertOk();

    expect(DB::table('notifications')->pluck('user_id')->all())->toBe([$membre->id]);
});

test('opposée au site, tâche rejouée : la demande garde ce que d’autres traitements y ont noté, et dit le jour de la réception', function () {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    Queue::fake();
    osnOpposer()->assertOk();
    $trace = DB::table('activities')->where('workspace_id', $this->ws)->whereRaw("payload ->> 'numeros' = 'a_fermer'")->sole(['id']);
    DB::table('activities')->where('id', $trace->id)->update(['created_at' => '2026-12-01 10:00:00+00']); // reprise tardive : reçue bien avant
    $tache = fn () => B::sousRls(fn () => app()->call([(new FermerNumerosJob(OSN_IDA))->pourEspace($this->ws)->pourTrace((int) $trace->id), 'handle']));
    $tache();
    DB::update("UPDATE rgpd_requests SET metadata = metadata || '{\"note_d_un_autre_traitement\": true}'::jsonb");
    $tache();

    $demande = DB::table('rgpd_requests')->sole();
    expect(json_decode($demande->metadata, true))->toMatchArray(['origin' => 'site-sync-gdpr', 'note_d_un_autre_traitement' => true])
        ->and(json_decode($demande->metadata, true)['result']['fiches_entreprise']['total'])->toBe(1)
        ->and(Carbon::parse($demande->requested_at)->equalTo('2026-12-01 10:00:00+00'))->toBeTrue()
        ->and(Carbon::parse($demande->processed_at)->isAfter('2026-12-01 10:00:00+00'))->toBeTrue();
});

test('opposée au site sans fiche entreprise à son numéro : aucune demande n’est créée', function () {
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    osnOpposer()->assertOk();
    expect(DB::table('rgpd_requests')->count())->toBe(0);
});

// ── L'écran des propositions ────────────────────────────────────────────────

test('propositions : un numéro opposé n’est plus montré, proposé ou en place ; les autres le restent', function (string $numero) {
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => $numero]);
    osnTraiter('erasure');
    $libre = '+33100000099';
    $seconde = B::fiche($this->ws, ['siren' => '223456785', 'phone' => $numero]);
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => $libre]);
    B::contact($this->ws, $seconde, ['first_name' => 'Ida', 'last_name' => 'Ailleurs', 'phone' => $numero, 'metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])]);
    $proposer = fn (int $fiche, string $n): string => B::dans($this->ws, fn (): string => app(Propositions::class)->proposer($this->ws, Propositions::ENTREPRISE, $fiche, 'phone', $n, 'apporteur', (string) Str::uuid()));
    expect([$proposer($this->entreprise, $numero), $proposer($seconde, $libre)])->toBe([Propositions::PROPOSEE, Propositions::PROPOSEE]);

    $lignes = osnPropositions();
    expect(array_map(fn (array $l): array => [$l['valeur_actuelle'], $l['valeur_proposee'], $l['numeros_opposes']], $lignes))
        ->toBe([[$libre, null, ['proposee']], [null, $libre, ['actuelle']]])
        ->and(json_encode($lignes))->not->toContain(substr($numero, 3));
})->with(['mobile' => OSN_MOBILE, 'fixe' => OSN_FIXE]);

test('propositions : un champ à deux numéros est caché si l’un des deux est refusé ; une entreprise opposée par son seul SIREN aussi', function () {
    $marque = ['metadata' => json_encode(['telephone_ecarte_le' => '2026-12-01'])];
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'phone' => OSN_FIXE] + $marque);
    $opposee = B::fiche($this->ws, ['siren' => '223456781']);
    $libre = B::fiche($this->ws, ['siren' => '323456788']);
    B::dans($this->ws, fn () => app(RegistreOppositionManuel::class)->inscrire($this->ws, 'organisation', '223456781', 'essai', 'essai'));
    foreach ([$this->entreprise => '01 00 00 00 99 / 01 00 00 00 20', $opposee => '+33100000098', $libre => '+33100000097'] as $fiche => $numero) {
        DB::table('propositions_champs')->insert(['workspace_id' => $this->ws, 'entite' => 'entreprise', 'entite_id' => $fiche, 'champ' => 'phone', 'valeur_proposee' => $numero, 'origine' => 'apporteur', 'created_at' => now(), 'updated_at' => now()]);
    }
    expect(array_column(osnPropositions(), 'valeur_proposee'))->toBe([null, null, '+33100000097']);
});

test('propositions : clé d’empreinte absente, on ne sait pas : aucun numéro n’est montré, la ville l’est', function () {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_FIXE, 'city' => 'Lyon']);
    B::dans($this->ws, fn () => array_map(fn (string $c, string $v): string => app(Propositions::class)->proposer($this->ws, Propositions::ENTREPRISE, $this->entreprise, $c, $v, 'apporteur', 'r1'), ['phone', 'city'], [OSN_MOBILE, 'Paris']));
    config(['crm.provenance_tiers.cle_empreinte_telephone' => '']);
    expect(array_map(fn (array $l): array => [$l['valeur_actuelle'], $l['valeur_proposee'], $l['numeros_opposes']], osnPropositions()))->toBe([[null, null, ['actuelle', 'proposee']], ['Lyon', 'Paris', []]]);
});

test('dernier propriétaire, second essai : la liste relevée au premier est rendue, sans numéro gardé', function () {
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_MOBILE]);
    $seul = B::compte($this->ws);
    test()->actingAs($seul);
    $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => $this->ws, 'type' => 'erasure', 'status' => 'pending', 'subject_email' => $seul->email, 'requested_at' => now(), 'metadata' => '{}']);
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Seul', 'email' => $seul->email, 'phone' => OSN_MOBILE]);
    $traiter = fn () => B::sousRls(fn () => test()->postJson("/api/v1/rgpd/requests/{$id}/process"))->assertStatus(422);

    $premier = $traiter()->json('fiches_entreprise');
    expect($premier['total'])->toBeGreaterThan(0)->and($traiter()->json('fiches_entreprise'))->toBe($premier)
        ->and(DB::table('rgpd_requests')->where('id', $id)->value('metadata'))->not->toContain(substr(OSN_MOBILE, 3));
});
