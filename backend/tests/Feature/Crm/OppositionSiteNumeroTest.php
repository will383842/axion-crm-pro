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
use App\Models\Workspace;
use App\Support\ListeSuppression;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

// ── « À valider » ───────────────────────────────────────────────────────────

test('ses transmissions en attente sont refusées et vidées comme à la validation, la ligne reste ; celles d’une autre personne ne bougent pas', function () {
    osnTransmettre('Ida Exemple', OSN_IDA, OSN_MOBILE, 'site:carnet-interlocuteur:' . Str::uuid());
    osnTransmettre('Paul Voisin', 'paul@example.test', '+33700000030');
    osnOpposer()->assertOk();
    $lignes = DB::table('reseau_enrichissements')->orderBy('id')->get();
    expect($lignes->pluck('statut')->all())->toBe(['opposee', 'a_valider'])
        ->and($lignes[0]->charge)->toBe('{}')
        ->and($lignes[0]->lot_id)->not->toBeNull()
        ->and($lignes[1]->charge)->toContain('paul@example.test');
});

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

    expect(osnTraiter($type)['fiches_entreprise'])->toBe(['total' => 2, 'lignes' => [['id' => $this->entreprise, 'nom' => 'Exemple SAS'], ['id' => $canaux, 'nom' => 'Canaux SARL']]])
        ->and(DB::table('companies')->where('id', $this->entreprise)->value('phone'))->toBe($numero);
})->with(['erasure', 'opposition'])->with(['mobile' => OSN_MOBILE, 'fixe' => OSN_FIXE]);

test('aucune fiche entreprise ne porte son numéro : la liste est vide', function (string $type) {
    B::contact($this->ws, $this->entreprise, ['first_name' => 'Ida', 'email' => OSN_IDA, 'phone' => OSN_MOBILE]);
    expect(osnTraiter($type)['fiches_entreprise'])->toBe(['total' => 0, 'lignes' => []]);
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

test('propositions : clé d’empreinte absente, on ne sait pas : aucun numéro n’est montré, la ville l’est', function () {
    DB::table('companies')->where('id', $this->entreprise)->update(['phone' => OSN_FIXE, 'city' => 'Lyon']);
    B::dans($this->ws, fn () => array_map(fn (string $c, string $v): string => app(Propositions::class)->proposer($this->ws, Propositions::ENTREPRISE, $this->entreprise, $c, $v, 'apporteur', 'r1'), ['phone', 'city'], [OSN_MOBILE, 'Paris']));
    config(['crm.provenance_tiers.cle_empreinte_telephone' => '']);
    expect(array_map(fn (array $l): array => [$l['valeur_actuelle'], $l['valeur_proposee'], $l['numeros_opposes']], osnPropositions()))->toBe([[null, null, ['actuelle', 'proposee']], ['Lyon', 'Paris', []]]);
});
