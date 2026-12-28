<?php

/**
 * MC-08 — hors tableau ({@see TransmissionsSortantesTableauTest}) : éteint par défaut, anti-boucle, qui est la même personne, échec de la
 * file, retour neutre, alerte des 24 h, suivi des 72 h, contrat. Données fictives (`example.test`), aucun envoi réel.
 */

use App\Crm\Collecte\EcritureProspect;
use App\Crm\Ingest\AppliquerEnrichissement;
use App\Crm\Ingest\EnrichissementRefuse;
use App\Crm\Ingest\ReseauEnrichissementIngest;
use App\Crm\Outbound\AccuseTransmissions;
use App\Crm\Outbound\OppositionSortante;
use App\Crm\Outbound\SuiviTransmissions;
use App\Crm\Outbound\TransmissionsSortantes;
use App\Crm\Rgpd\SiteGdprService;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Envoi\Desinscription\EnregistrerOpposition;
use App\Envoi\Desinscription\InscriptionsEnvoi;
use App\Envoi\Desinscription\TerminerEffetsOpposition;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Dedup\DeduplicationService;
use App\Services\Rgpd\GdprPortabilityService;
use App\Socle\Alertes\AlerteMail;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const MC8B_EMAIL = 'transmise@example.test';
const MC8B_TEL = '01 99 00 00 71';

beforeEach(function () {
    $this->travelTo(now('Europe/Paris')->setTime(12, 0));
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->espace = (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'axion-ia', 'name' => 'WS', 'settings' => []])->id;
    $utilisateur = User::create(['id' => (string) Str::uuid(), 'email' => 'console@example.test', 'name' => 'Console', 'password_hash' => 'x', 'current_workspace_id' => $this->espace, 'first_login_completed_at' => now()]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->espace);
    $utilisateur->assignRole('owner');
    $this->actingAs($utilisateur);
    config(['crm.outbound.transmissions_enabled' => true, 'crm.ingest.business_workspace' => 'axion-ia', 'envoi.cle_desinscription' => 'cle-de-test-seulement-0123456789',
        'crm.outbound_enabled' => true, 'crm.outbound.site_webhook_url' => 'https://site.test/a', 'crm.outbound.reseau_webhook_url' => 'https://site.test/b',
        'crm.ingest.hmac_secret' => str_repeat('fixture-', 6), 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 32), 'crm.person_key.secret' => str_repeat('p', 32)]);
    Http::fake(['*' => Http::response(['ok' => true])]);
    $this->entreprise = mc8bDans(fn (): int => (int) DB::table('companies')->insertGetId(['workspace_id' => $this->espace, 'siren' => '123456782', 'denomination' => 'Exemple SAS', 'discovery_source' => 'test',
        'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}', 'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
});

function mc8bDans(Closure $f): mixed
{
    return WorkspaceContext::run(test()->espace, $f);
}

/** Une autre entreprise : la base interdit deux fois le même nom dans la même. */
function mc8bEntreprise(): int
{
    return mc8bDans(fn (): int => (int) DB::table('companies')->insertGetId(['workspace_id' => test()->espace, 'siren' => '732829320', 'denomination' => 'Autre Exemple SAS', 'discovery_source' => 'test',
        'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}', 'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
}

/** @param array<string, mixed> $plus */
function mc8bContact(array $plus = []): int
{
    return mc8bDans(fn (): int => (int) DB::table('contacts')->insertGetId($plus + ['workspace_id' => test()->espace, 'company_id' => test()->entreprise, 'first_name' => 'Jeanne', 'last_name' => 'Fictive',
        'email' => MC8B_EMAIL, 'phone' => MC8B_TEL, 'discovery_source' => 'test', 'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now(), 'updated_at' => now()]));
}

/** @param array<string, mixed> $personne  @param array<string, mixed> $plus */
function mc8bFile(array $personne = [], array $plus = [], ?string $carnet = null): string
{
    $ref = (string) ($plus['subject_ref'] ?? 'site:transmission:' . Str::uuid());
    $charge = ['sequence' => 1, 'carnet_ref' => $carnet ?? 'site:carnet-interlocuteur:' . Str::uuid(), 'entreprise' => ['siren' => '123456782', 'denomination' => 'Exemple SAS', 'est_media' => false],
        'personne' => $personne + ['prenom' => 'Jeanne', 'nom' => 'Fictive', 'email' => MC8B_EMAIL, 'telephone' => MC8B_TEL]];
    mc8bDans(fn () => DB::table('reseau_enrichissements')->insert($plus + ['workspace_id' => test()->espace, 'event_id' => (string) Str::uuid(), 'subject_ref' => $ref, 'apporteur_ref' => 'site:apporteur:' . Str::uuid(),
        'type' => 'entreprise_interlocuteur', 'charge' => json_encode($charge), 'candidats' => '[]', 'action_proposee' => 'creer', 'statut' => 'a_valider', 'recu_le' => now(), 'created_at' => now(), 'updated_at' => now()]));

    return $ref;
}

function mc8bProvenance(int $contact, ?string $ref = null): string
{
    $ref ??= 'site:transmission:' . Str::uuid();
    mc8bDans(fn () => DB::table('contacts_provenances_tiers')->insert(['workspace_id' => test()->espace, 'contact_id' => $contact, 'origine' => 'apporteur', 'reference_externe' => $ref, 'created_at' => now(), 'updated_at' => now()]));

    return $ref;
}

function mc8bRegistre(string $adresse = MC8B_EMAIL): void
{
    mc8bDans(fn () => (new RegistreOppositionManuel)->inscrire(test()->espace, 'adresse', $adresse, 'demande fictive', 'test'));
}

function mc8bRgpd(string $type, array $metadata = []): void
{
    $id = DB::table('rgpd_requests')->insertGetId(['workspace_id' => test()->espace, 'type' => $type, 'status' => 'pending', 'subject_email' => MC8B_EMAIL, 'requested_at' => now(), 'metadata' => json_encode((object) $metadata), 'created_at' => now(), 'updated_at' => now()]);
    test()->postJson("/api/v1/rgpd/requests/{$id}/process")->assertOk();
}

/** @return list<string> « type référence » des oppositions de transmissions, triés */
function mc8bRecus(): array
{
    return TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->selectRaw("event_type || ' ' || (payload ->> 'subject_ref') AS l")->pluck('l')->sort()->values()->all();
}

/** @param array<string, mixed> $options */
function mc8bRattraper(array $options = []): void
{
    test()->artisan('crm:outbound-rattraper', $options + ['--depuis' => '2020-01-01', '--appliquer' => true])->assertExitCode(0)->run();
}

function mc8bEmettre(): void
{
    test()->artisan('crm:flush-outbound')->assertExitCode(0)->run();
}

/** La migration 2026_12_22_000871, déjà jouée dans la base de test ; `down` : son retour arrière. */
function mc8bElargirLaBase(string $sens = 'up'): void
{
    (require database_path('migrations/2026_12_22_000871_reseau_transmissions.php'))->{$sens}();
}

function mc8bContrat(): string
{
    return (string) file_get_contents(base_path('../docs/contrats/reseau-transmissions-sortant-v1.md'));
}

/** @return list<array<string, mixed>> accusés neutres reçus par le site */
function mc8bAccuses(): array
{
    return Http::recorded()->map(fn ($p): array => json_decode($p[0]->body(), true))->where('event_type', AccuseTransmissions::EVENT_TYPE)->values()->all();
}

/** @return ArrayObject<int, string> tout ce que le journal reçoit ensuite */
function mc8bJournal(): ArrayObject
{
    $journal = new ArrayObject;
    Event::listen(MessageLogged::class, static function (MessageLogged $m) use ($journal): void {
        $contexte = array_map(static fn (mixed $v): mixed => $v instanceof Throwable ? $v->getMessage() . $v->getPrevious()?->getMessage() : $v, $m->context);
        $journal[] = $m->level . ' ' . $m->message . ' ' . json_encode($contexte);
    });

    return $journal;
}

// ── Éteint ──────────────────────────────────────────────────────────────────

test('éteint par défaut : le geste n’écrit rien, rien ne part, le rattrapage ne cherche rien ; ouvert ensuite, il retrouve tout', function () {
    expect((require config_path('crm.php'))['outbound']['transmissions_enabled'])->toBeFalse();
    config(['crm.outbound.transmissions_enabled' => false]);
    mc8bElargirLaBase();
    $ref = mc8bFile([], ['recu_le' => now()->subDays(3)]);
    mc8bRegistre();
    mc8bEmettre();
    mc8bRattraper();
    expect(mc8bRecus())->toBe([])->and(DB::table('crm_outbound_events')->where('event_type', AccuseTransmissions::EVENT_TYPE)->count())->toBe(0);

    config(['crm.outbound.transmissions_enabled' => true]);
    mc8bRattraper();
    expect(mc8bRecus())->toBe(["consent_optout {$ref}"]);
});

test('réglage refermé après coup : ce qui est en file attend, sans essai consommé ; les oppositions ordinaires partent', function () {
    mc8bFile();
    mc8bRegistre();
    config(['crm.outbound.transmissions_enabled' => false]);
    mc8bEmettre();
    $lignes = TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->get();
    expect($lignes->map(fn ($l): array => [$l->status, $l->attempts])->all())->toBe([['pending', 0]])
        ->and(DB::table('crm_outbound_events')->where('status', 'sent')->count())->toBe(1);
});

// ── Anti-boucle ─────────────────────────────────────────────────────────────

test('une opposition ou un effacement venu du site ne repart pas, ni à chaud ni par le rattrapage', function (Closure $duSite) {
    mc8bProvenance(mc8bContact());
    mc8bFile();
    $duSite();
    expect(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(MC8B_EMAIL))->exists())->toBeTrue() // témoin : le geste a eu lieu
        ->and(mc8bRecus())->toBe([]);
    mc8bRattraper();
    expect(mc8bRecus())->toBe([]);
})->with([
    'effacement demandé par le site' => [fn () => app(SiteGdprService::class)->erase('pk-fictive', MC8B_EMAIL, 'business')],
    'demande du site traitée en console (art. 17)' => [fn () => mc8bRgpd('erasure', ['origin' => 'site-sync-gdpr'])],
    'demande du site traitée en console (art. 21)' => [fn () => mc8bRgpd('opposition', ['origin' => 'site-sync-gdpr'])],
    'synchro' => [fn () => DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(MC8B_EMAIL), 'scope' => 'business', 'source' => 'site-sync:opt_out', 'created_at' => now()])],
]);

test('l’adresse déjà opposée par le site, puis un geste neuf au CRM : la transmission part, l’opposition ordinaire non', function () {
    $ref = mc8bFile();
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(MC8B_EMAIL), 'scope' => 'business', 'source' => 'site-sync:opt_out', 'created_at' => now()]);
    mc8bRegistre();
    expect(mc8bRecus())->toBe(["consent_optout {$ref}"])->and(DB::table('crm_outbound_events')->count())->toBe(1);
});

// ── Une seule fois ──────────────────────────────────────────────────────────

test('opposition puis effacement : les deux partent ; effacement puis opposition : l’effacement seul', function () {
    $ref = mc8bFile();
    mc8bRgpd('opposition');
    mc8bRegistre();
    mc8bRgpd('erasure');
    expect(mc8bRecus())->toBe(["consent_optout {$ref}", "erasure {$ref}"]);
    DB::table('crm_outbound_events')->where('event_type', 'consent_optout')->update(['status' => 'gave_up']);
    DB::table('crm_outbound_events')->where('event_type', 'erasure')->update(['status' => 'sent']);
    mc8bRgpd('opposition');
    expect(mc8bRecus())->toBe(["consent_optout {$ref}", "erasure {$ref}"]);
});

test('se désinscrire ne ferme que la prospection : une opposition du vivier ne touche pas la transmission', function () {
    mc8bFile();
    (new DeduplicationService)->addOptOut(MC8B_EMAIL, null, 'desinscription_lien', 'unsubscribe', ['vivier']);
    (new OppositionSortante)->signalerAdresse(MC8B_EMAIL, 'vivier', 'desinscription_lien', 'page');
    expect(mc8bRecus())->toBe([]);
});

// ── Qui est la même personne ────────────────────────────────────────────────

test('le même carnet sous une autre adresse, et une transmission remplacée, partent aussi', function () {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $refs = [mc8bFile([], ['statut' => 'remplacee'], $carnet), mc8bFile(['email' => 'nouvelle@example.test', 'telephone' => null], [], $carnet)];
    mc8bRegistre();
    expect(mc8bRecus())->toBe(collect($refs)->map(fn (string $r): string => "consent_optout {$r}")->sort()->values()->all());
    // Chacune porte l'empreinte de l'adresse TRANSMISE, celle que le site peut retrouver.
    $hash = TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->whereRaw("payload ->> 'subject_ref' = ?", [$refs[1]])->selectRaw("payload ->> 'personne_email_hash' AS h")->value('h');
    expect($hash)->toBe(hash('sha256', 'nouvelle@example.test'));
});

test('un homonyme ailleurs, et un collègue au même standard, ne sont jamais signalés', function () {
    mc8bContact();
    mc8bFile(['email' => 'homonyme@example.test', 'telephone' => '01 99 00 00 88']);
    mc8bFile(['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => 'paul@example.test']);
    mc8bProvenance(mc8bContact(['first_name' => 'Paul', 'last_name' => 'Voisin', 'email' => 'paul@example.test']));
    mc8bRegistre();
    mc8bRgpd('erasure');
    mc8bRattraper();
    expect(mc8bRecus())->toBe([]);
});

test('sa seconde fiche, sans adresse, au même nom et au même numéro : signalée ; même déjà à la corbeille', function () {
    $corbeille = ['deleted_at' => now()->subDay()];
    mc8bContact();
    $a = mc8bProvenance(mc8bContact(['email' => null, 'last_name' => 'FICTIVE', 'company_id' => mc8bEntreprise()] + $corbeille));
    mc8bRegistre();
    expect(mc8bRecus())->toBe(["consent_optout {$a}"]);
});

test('fiche transmise déjà à la corbeille, STOP par le lien (l’empreinte seule est connue) : elle et sa seconde fiche sont signalées', function () {
    $refs = [mc8bProvenance(mc8bContact(['deleted_at' => now()->subDay()])), mc8bProvenance(mc8bContact(['email' => null, 'company_id' => mc8bEntreprise()]))];
    app(EnregistrerOpposition::class)->executer($this->espace, InscriptionsEnvoi::creer($this->espace, MC8B_EMAIL), EnregistrerOpposition::CANAL_PAGE);
    expect(mc8bRecus())->toBe(collect($refs)->map(fn (string $r): string => "consent_optout {$r}")->sort()->values()->all());
});

test('un journaliste qui n’a qu’un numéro : aucune empreinte dans le corps, la référence suffit, avec ou sans clé', function (?string $cle) {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => $cle]);
    $ref = mc8bFile(['email' => null]);
    $id = DB::table('journalists')->insertGetId(['workspace_id' => $this->espace, 'first_name' => 'Jeanne', 'last_name' => 'Fictive', 'phone' => MC8B_TEL, 'source' => 'ours', 'opt_out' => false, 'created_at' => now(), 'updated_at' => now()]);
    $this->postJson("/api/v1/journalists/{$id}/opt-out")->assertOk();
    mc8bEmettre();
    $corps = json_decode(Http::recorded()->first()[0]->body(), true);
    expect($corps['subject_ref'])->toBe($ref)->and($corps['email_hash'])->toBeNull()->and($corps)->not->toHaveKey('telephone_hash');
})->with(['avec clé' => [str_repeat('k', 32)], 'sans clé' => [null]]);

// ── Une ligne vidée ne dit plus de qui il s'agit ───────────────────────────

test('opposition, qui garde la ligne, puis effacement : `erasure` part, à chaud et par le rattrapage, même si la ligne avait été vidée', function (bool $panne, bool $videe) {
    config(['crm.ingest.reseau_enrichissements_enabled' => true, 'crm.ingest.reseau_enrichissements_charge_classement' => 'couverte', 'crm.ingest.reseau_enrichissements_journal_classement' => 'couverte']);
    $ref = mc8bFile();
    mc8bRgpd('opposition');
    $id = (int) DB::table('reseau_enrichissements')->where('subject_ref', $ref)->value('id');
    expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->espace, $id, (string) Str::uuid()))->toThrow(EnrichissementRefuse::class)
        ->and(DB::table('reseau_enrichissements')->where('id', $id)->value('charge'))->toContain(MC8B_EMAIL);
    // Une ligne refusée autrefois à la validation, ou à l'arrivée, est vide : l'avis doit partir quand même.
    $videe && DB::table('reseau_enrichissements')->where('id', $id)->update(['charge' => '{}', 'candidats' => '[]']);
    if ($panne) {
        config(['crm.outbound.transmissions_enabled' => false]);
    }
    mc8bRgpd('erasure');
    config(['crm.outbound.transmissions_enabled' => true]);
    if ($panne) {
        expect(mc8bRecus())->toBe(["consent_optout {$ref}"]);
        mc8bRattraper();
    }
    expect(mc8bRecus())->toBe(["consent_optout {$ref}", "erasure {$ref}"]);
})->with(['à chaud' => [false], 'rattrapage' => [true]])->with(['ligne gardée' => [false], 'ligne vidée' => [true]]);

test('rattrapage : une opposition traitée après l’effacement, ou au même instant, ne le masque pas', function (int $minutes) {
    config(['crm.ingest.reseau_enrichissements_enabled' => true, 'crm.ingest.reseau_enrichissements_charge_classement' => 'couverte', 'crm.ingest.reseau_enrichissements_journal_classement' => 'couverte']);
    $ref = mc8bFile();
    mc8bRgpd('opposition');
    $id = (int) DB::table('reseau_enrichissements')->where('subject_ref', $ref)->value('id');
    expect(fn () => app(AppliquerEnrichissement::class)->appliquer($this->espace, $id, (string) Str::uuid()))->toThrow(EnrichissementRefuse::class);
    config(['crm.outbound.transmissions_enabled' => false]);
    mc8bRgpd('erasure');
    $effaceLe = now()->toIso8601String();
    $this->travel($minutes)->minutes();
    mc8bRgpd('opposition');
    config(['crm.outbound.transmissions_enabled' => true]);
    mc8bRattraper();
    expect(mc8bRecus())->toBe(["consent_optout {$ref}", "erasure {$ref}"]);
    // L'avis porte la date de l'effacement, pas celle de l'opposition qui l'a suivi.
    $geste = TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->where('event_type', 'erasure')->selectRaw("payload ->> 'geste_le' AS le")->value('le');
    expect($geste)->toBe($effaceLe);
})->with(['au même instant' => [0], 'une heure après' => [60]]);

test('rattrapage : reçue APRÈS l’effacement, une transmission du même carnet est opposée, jamais effacée', function (bool $finale) {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $t1 = mc8bFile([], [], $carnet);
    $this->travel(1)->minutes();
    if ($finale) {
        mc8bRgpd('opposition');
    }
    mc8bRgpd('erasure');
    $this->travel(1)->minutes();
    $t2 = mc8bFile(['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => 'voisin@example.test', 'telephone' => '01 99 00 00 88'], [], $carnet);
    $this->travel(1)->minutes();
    if ($finale) {
        mc8bRgpd('opposition');
    }
    mc8bRattraper();
    expect(mc8bRecus())->toBe(collect(["consent_optout {$t2}", "erasure {$t1}", ...($finale ? ["consent_optout {$t1}"] : [])])->sort()->values()->all());
})->with(['opposition, effacement, transmission, opposition' => [true], 'effacement, transmission' => [false]]);

test('une transmission arrivée vidée (carnet déjà fermé) est retrouvée par l’empreinte de son carnet ; celle d’un autre carnet, jamais', function (bool $panne) {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $vide = static fn (string $c): string => mc8bFile([], ['statut' => 'opposee', 'charge' => '{}', 'lot_id' => ReseauEnrichissementIngest::empreinteCarnet($c)]);
    $refs = [mc8bFile([], ['statut' => 'refusee', 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now()], $carnet), $vide($carnet), $vide($carnet)];
    $vide('site:carnet-interlocuteur:' . Str::uuid());
    config(['crm.outbound.transmissions_enabled' => ! $panne]);
    mc8bRgpd('erasure');
    config(['crm.outbound.transmissions_enabled' => true]);
    if ($panne) {
        mc8bRattraper();
    }
    expect(mc8bRecus())->toBe(collect($refs)->map(fn (string $r): string => "erasure {$r}")->sort()->values()->all());
})->with(['à chaud' => [false], 'rattrapage' => [true]]);

test('sans fiche contact, de proche en proche : l’adresse, puis son carnet, puis le numéro que ce carnet donne', function (bool $panne) {
    $carnet = 'site:carnet-interlocuteur:' . Str::uuid();
    $refs = [mc8bFile(['telephone' => null], [], $carnet), mc8bFile(['email' => null], [], $carnet), mc8bFile(['email' => null, 'prenom' => 'JEANNE'])];
    mc8bFile(['prenom' => 'Paul', 'nom' => 'Voisin', 'email' => null]); // collègue, même standard
    mc8bFile(['email' => null, 'telephone' => '01 99 00 00 88']); // homonyme
    config(['crm.outbound.transmissions_enabled' => ! $panne]);
    mc8bRgpd('opposition');
    config(['crm.outbound.transmissions_enabled' => true]);
    if ($panne) {
        mc8bRattraper();
    }
    expect(mc8bRecus())->toBe(collect($refs)->map(fn (string $r): string => "consent_optout {$r}")->sort()->values()->all());
})->with(['à chaud' => [false], 'rattrapage' => [true]]);

// ── Lire qui est la personne ne coûte ni ne casse le geste ─────────────────

test('console presse et prospect : éteint, rien n’est lu pour le site ; ouvert, une lecture qui échoue ne défait pas le geste', function (string $table, Closure $geste, Closure $acquis) {
    $lectures = 0;
    $casser = false;
    // La lecture de la personne, reconnue à qui la demande. Celles que le geste fait pour lui-même ne comptent pas.
    DB::connection()->beforeExecuting(function (string $sql) use (&$lectures, &$casser, $table): void {
        $pile = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 60))->map(fn (array $a): string => ($a['class'] ?? '') . '::' . $a['function']);
        if (str_contains($sql, "FROM {$table}") && $pile->contains(fn (string $a): bool => str_ends_with($a, 'PersonneDuRefus::journaliste') || str_ends_with($a, 'PersonneDuRefus::prospect'))
            && ! $pile->contains(fn (string $a): bool => str_contains($a, 'LienJournalisteContact') || str_contains($a, 'EcartTelephone') || str_contains($a, 'OppositionParCanal') || str_ends_with($a, 'inscrireNumeros'))) {
            $lectures++;
            if ($casser) {
                throw new RuntimeException('lecture en panne (fictive)');
            }
        }
    });
    config(['crm.outbound.transmissions_enabled' => false]);
    $geste();
    expect($lectures)->toBe(0);
    config(['crm.outbound.transmissions_enabled' => true]);
    $casser = true;
    $geste();
    expect($lectures)->toBe(1)->and($acquis())->toBe(2);
})->with([
    'console presse' => ['journalists', fn () => test()->postJson('/api/v1/journalists/' . DB::table('journalists')->insertGetId(['workspace_id' => test()->espace, 'first_name' => 'Jeanne', 'last_name' => 'Fictive' . Str::random(4), 'email' => Str::random(6) . '@example.test', 'source' => 'ours', 'opt_out' => false, 'created_at' => now(), 'updated_at' => now()]) . '/opt-out')->assertOk(),
        fn (): int => DB::table('journalists')->where('opt_out', true)->count()],
    'prospect' => ['commerciaux_collectes', function (): void {
        $id = (string) Str::uuid();
        DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => test()->espace, 'domaine' => substr($id, 0, 8) . '.example.test']);
        DB::table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => test()->espace, 'site_id' => $id, 'url' => "https://annuaire.example/{$id}", 'moteur' => 'http', 'nom' => 'Jeanne Fictive', 'telephone' => '+331990' . random_int(10000, 99999)]);
        mc8bDans(fn () => DB::transaction(fn () => EcritureProspect::opposer(test()->espace, $id, 'appel')));
    }, fn (): int => DB::table('commerciaux_collectes_oppositions_canaux')->count()],
]);

// ── Le geste n'est jamais perdu ─────────────────────────────────────────────

test('la file échoue, même sur un interblocage : le geste reste acquis, rien ne fuit au journal, le rattrapage retrouve', function (string $sqlstate, string $message) {
    $ref = mc8bFile();
    DB::unprepared("CREATE FUNCTION mc8b_panne() RETURNS trigger LANGUAGE plpgsql AS \$f\$ BEGIN IF NEW.payload ->> 'subject_ref' IS NOT NULL THEN RAISE EXCEPTION '{$message} %', NEW.payload USING ERRCODE = '{$sqlstate}'; END IF; RETURN NEW; END \$f\$;
        CREATE TRIGGER mc8b_panne BEFORE INSERT ON crm_outbound_events FOR EACH ROW EXECUTE FUNCTION mc8b_panne()");
    $journal = mc8bJournal();
    mc8bRgpd('opposition');
    $texte = implode("\n", $journal->getArrayCopy());
    expect(mc8bRecus())->toBe([])->and(DB::table('opt_out')->where('email_hash', ListeSuppression::empreinte(MC8B_EMAIL))->where('scope', 'business')->count())->toBe(1)
        ->and(DB::table('crm_outbound_events')->where('scope', 'business')->count())->toBe(1) // l'opposition ordinaire, elle, est partie
        ->and($texte)->toContain('crm.outbound.transmission_non_signalee')->not->toContain(MC8B_EMAIL)->not->toContain(ListeSuppression::empreinte(MC8B_EMAIL))->not->toContain('insert into');

    DB::unprepared('DROP TRIGGER mc8b_panne ON crm_outbound_events');
    mc8bRattraper();
    expect(mc8bRecus())->toBe(["consent_optout {$ref}"]);
})->with(['erreur ordinaire' => ['23514', 'panne'], 'interblocage' => ['40P01', 'deadlock detected']]);

test('STOP par le lien : écrit dans la transaction du geste, avant les effets différés', function () {
    $ref = mc8bFile();
    $effets = new TerminerEffetsOpposition(static fn () => throw new RuntimeException('panne fictive'));
    (new EnregistrerOpposition($effets, app(DeduplicationService::class)))->executer($this->espace, InscriptionsEnvoi::creer($this->espace, MC8B_EMAIL), EnregistrerOpposition::CANAL_PAGE);
    expect(mc8bRecus())->toBe(["consent_optout {$ref}"]);
});

test('le geste est annulé : l’événement l’est avec lui', function () {
    mc8bFile();
    try {
        DB::transaction(function (): void {
            mc8bRegistre();
            expect(mc8bRecus())->toHaveCount(1);
            throw new RuntimeException('annulé');
        });
    } catch (RuntimeException) {
    }
    expect(mc8bRecus())->toBe([]);
});

test('rattrapage : la date, la limite, les abandons sur demande, jamais un refus 422 ; l’heure du geste est gardée', function () {
    config(['crm.outbound.transmissions_enabled' => false]);
    $refs = collect([mc8bFile(), mc8bFile()])->sort()->values();
    mc8bRegistre();
    $geste = now()->toImmutable();
    config(['crm.outbound.transmissions_enabled' => true]);
    $this->travel(2)->days();
    mc8bRattraper(['--depuis' => now()->toDateString()]);
    expect(mc8bRecus())->toBe([]);
    mc8bRattraper(['--limit' => 1]);
    expect(mc8bRecus())->toHaveCount(1);
    mc8bRattraper();
    expect(mc8bRecus())->toHaveCount(2);
    $le = json_decode((string) TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->value('payload'), true)['geste_le'];
    expect(abs($geste->diffInSeconds($le)))->toBeLessThan(5 + 86400); // le registre date sa ligne par l'horloge de la base

    $abandonner = fn (string $erreur) => TransmissionsSortantes::lignes(DB::table('crm_outbound_events'))->update(['status' => 'gave_up', 'last_error' => $erreur]);
    $abandonner('HTTP 422 (fictif)');
    $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true, '--inclure-abandonnes' => true])->expectsOutputToContain('apporteur : 0 à rattraper')->assertExitCode(0)->run();
    expect(mc8bRecus())->toHaveCount(2);
    $abandonner('HTTP 500 (fictif)');
    mc8bRattraper();
    expect(mc8bRecus())->toHaveCount(2);
    mc8bRattraper(['--inclure-abandonnes' => true]);
    expect(mc8bRecus())->toHaveCount(4);
});

test('rattrapage : une source ancienne sans demande de la console qui la prouve est exclue et comptée', function () {
    mc8bFile();
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(MC8B_EMAIL), 'scope' => 'business', 'source' => 'gdpr_erasure', 'created_at' => now()]);
    $this->artisan('crm:outbound-rattraper', ['--depuis' => '2020-01-01', '--appliquer' => true])->expectsOutputToContain('1 exclues (origine douteuse)')->assertExitCode(0)->run();
    expect(mc8bRecus())->toBe([]);
});

test('rattrapage : le refus d’un collègue prospect, au même standard, n’est pas le sien', function () {
    mc8bFile();
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $id, 'workspace_id' => $this->espace, 'domaine' => 'annuaire.example.test']);
    DB::table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => $this->espace, 'site_id' => $id, 'url' => 'https://annuaire.example/1', 'moteur' => 'http', 'nom' => 'Paul Voisin', 'telephone' => '+33199000071']);
    mc8bDans(fn () => DB::transaction(fn () => EcritureProspect::opposer($this->espace, $id, 'appel')));
    mc8bRattraper();
    expect(mc8bRecus())->toBe([]);
});

// ── Retour neutre ───────────────────────────────────────────────────────────

test('retour neutre : tant que la base refuse ce type (migration pas encore jouée), rien n’est mis en file, le journal nomme la contrainte, les oppositions partent', function () {
    mc8bElargirLaBase('down');
    expect(AccuseTransmissions::baseAccepte())->toBeFalse();
    mc8bFile([], ['recu_le' => now()->subDays(2)]);
    mc8bRegistre();
    $journal = mc8bJournal();
    mc8bEmettre();
    expect(mc8bAccuses())->toBe([])->and(implode("\n", $journal->getArrayCopy()))->toContain('crm.outbound.accuse_transmission_impossible')->toContain('crm_outbound_events_event_type_check')
        ->and(DB::table('crm_outbound_events')->where('status', 'sent')->count())->toBe(2);
});

test('retour neutre refusé par la base : l’avertissement est écrit une fois, pas à chaque passage', function () {
    mc8bElargirLaBase('down');
    $journal = mc8bJournal();
    foreach (range(1, 3) as $_) {
        mc8bEmettre();
        $this->travel(5)->minutes();
    }
    expect(collect($journal->getArrayCopy())->filter(fn (string $l): bool => str_contains($l, 'accuse_transmission_impossible')))->toHaveCount(1);
});

test('la migration : elle garde les types déjà admis, se rejoue, valide sa contrainte, et son retour arrière refuse dès qu’une ligne du nouveau type existe', function () {
    $definition = static fn (): string => (string) DB::selectOne('SELECT pg_get_constraintdef(oid) AS d FROM pg_constraint WHERE conname = ?', [AccuseTransmissions::CONTRAINTE])->d;
    expect(AccuseTransmissions::baseAccepte())->toBeTrue(); // jouée avec les autres
    mc8bElargirLaBase('down');
    $avant = $definition();
    expect(AccuseTransmissions::baseAccepte())->toBeFalse()->and($avant)->toContain("'reseau_apporteur_changed'");
    mc8bElargirLaBase();
    mc8bElargirLaBase(); // rejouable
    expect(DB::selectOne("SELECT count(*) AS n, bool_and(convalidated) AS ok FROM pg_constraint WHERE conrelid = 'crm_outbound_events'::regclass AND conname LIKE 'crm_outbound_events_event_type_check%'"))->toEqual((object) ['n' => 1, 'ok' => true]);
    expect(AccuseTransmissions::baseAccepte())->toBeTrue()->and(str_replace(", '" . AccuseTransmissions::EVENT_TYPE . "'::text", '', $definition()))->toBe($avant);
    mc8bElargirLaBase('down');
    expect($definition())->toBe($avant);
    mc8bElargirLaBase();
    mc8bFile([], ['recu_le' => now()->subDays(2)]);
    (new AccuseTransmissions)->mettreEnFile();
    expect(fn () => mc8bElargirLaBase('down'))->toThrow(RuntimeException::class, 'Retour arrière refusé')
        ->and(AccuseTransmissions::baseAccepte())->toBeTrue()->and(DB::table('crm_outbound_events')->where('event_type', AccuseTransmissions::EVENT_TYPE)->count())->toBe(1);
});

test('retour neutre : mêmes champs, même moment pour toutes les issues, une fois ; le lendemain 6 h, jamais à la décision', function () {
    mc8bElargirLaBase();
    $decidee = ['decidee_par' => (string) Str::uuid(), 'decidee_le' => now()];
    $refs = [];
    foreach (['a_valider' => [], 'a_arbitrer' => [], 'validee' => $decidee, 'refusee' => $decidee, 'remplacee' => [], 'annulee' => [], 'opposee' => ['charge' => '{}'], 'effacee' => ['charge' => '{}']] as $statut => $plus) {
        $refs[] = mc8bFile([], $plus + ['statut' => $statut]);
    }
    mc8bEmettre();
    expect(mc8bAccuses())->toBe([]);
    $this->travelTo(now('Europe/Paris')->addDay()->setTime(5, 55));
    mc8bEmettre();
    expect(mc8bAccuses())->toBe([]);
    $tardive = mc8bFile(); // reçue ce matin : demain
    $this->travelTo(now('Europe/Paris')->setTime(6, 0));
    mc8bEmettre();

    $recus = collect(mc8bAccuses());
    expect($recus->pluck('subject_ref')->sort()->values()->all())->toBe(collect($refs)->sort()->values()->all())
        ->and($recus->pluck('occurred_at')->unique()->count())->toBe(1);
    foreach ($recus as $c) {
        expect(array_keys($c))->toBe(['schema_version', 'event_id', 'event_type', 'subject_ref', 'origin', 'occurred_at']);
    }
    // L'ordre d'émission suit l'empreinte de la référence : il ne dit rien de l'arrivée ni de l'état.
    expect($recus->pluck('subject_ref')->all())->toBe(collect($refs)->sortBy(fn (string $r): string => hash('sha256', $r))->values()->all());

    mc8bDans(fn () => DB::table('reseau_enrichissements')->where('statut', 'a_valider')->where('subject_ref', '<>', $tardive)->update(['statut' => 'refusee'] + $decidee));
    mc8bFile([], ['subject_ref' => $refs[0]]); // la même transmission, renvoyée
    $this->travel(2)->days();
    mc8bEmettre();
    expect(collect(mc8bAccuses())->slice(count($refs))->pluck('subject_ref')->values()->all())->toBe([$tardive]);
});

test('retour neutre : vers la console du réseau, et jamais devant une opposition', function () {
    mc8bElargirLaBase();
    config(['crm.outbound.batch_size' => 1]);
    mc8bFile(['email' => 'autre@example.test', 'telephone' => null], ['recu_le' => now()->subDays(2)]);
    (new AccuseTransmissions)->mettreEnFile();
    mc8bRegistre(); // plus récente que l'accusé
    mc8bEmettre();
    mc8bEmettre();
    expect(Http::recorded()->map(fn ($p): array => [$p[0]->url(), json_decode($p[0]->body(), true)['event_type']])->all())
        ->toBe([['https://site.test/a', 'consent_optout'], ['https://site.test/b', AccuseTransmissions::EVENT_TYPE]]);
});

// ── 24 h et 72 h ────────────────────────────────────────────────────────────

test('alerte et suivi : même sans adresse ni secret, une seule fois, sans aucune donnée personnelle', function (array $reglage) {
    $ref = mc8bFile();
    mc8bRegistre();
    config($reglage);
    $journal = mc8bJournal();
    foreach ([23, 1, 1, 46, 1, 1] as $heures) { // 23, 24, 25, 71, 72, 73
        $this->travel($heures)->hours();
        $this->artisan('crm:flush-outbound')->run();
    }
    $lignes = collect($journal->getArrayCopy());
    // Le retour neutre, admis par la base, a sa propre alerte : une chacun.
    $neutres = $lignes->filter(fn (string $l): bool => str_contains($l, '[ALERTE]') && str_contains($l, 'Retours neutres'));
    $alertes = $lignes->filter(fn (string $l): bool => str_contains($l, '[ALERTE]') && ! str_contains($l, 'Retours neutres'));
    expect($neutres)->toHaveCount(1)->and($alertes->first())->toContain('Oppositions');
    $suivis = $lignes->filter(fn (string $l): bool => str_contains($l, 'transmission_suivi_72h'));
    expect($alertes)->toHaveCount(1)->and($suivis)->toHaveCount(1)->and($suivis->first())->toStartWith('error')->toContain('"etat":"en_attente"')->toContain('"heures":72');
    foreach ([MC8B_EMAIL, hash('sha256', MC8B_EMAIL), $ref, 'Fictive', '99000071'] as $interdit) {
        expect($alertes->first() . $suivis->first())->not->toContain($interdit)->and($neutres->first())->not->toContain($interdit);
    }
})->with([
    'adresse absente' => [['crm.outbound.site_webhook_url' => '', 'crm.outbound.reseau_webhook_url' => '']],
    'secret absent' => [['crm.ingest.hmac_secret' => '']],
]);

test('alerte : marquée faite seulement une fois partie, et son titre dit de quel message il s’agit', function () {
    mc8bElargirLaBase();
    config(['alertes.actif' => true, 'alertes.email.destinataire' => 'alerte@example.test', 'crm.outbound.site_webhook_url' => '', 'crm.outbound.reseau_webhook_url' => '']); // rien ne part vers le site
    Mail::fake();
    Cache::flush();
    $marquees = fn (): int => DB::table('crm_outbound_events')->whereRaw("payload ->> 'alerte_24h_le' IS NOT NULL")->count();
    mc8bFile();
    mc8bFile(['email' => 'autre@example.test', 'telephone' => null], ['recu_le' => now()->subDays(2)]);
    mc8bRegistre();
    $this->travel(5)->minutes();
    mc8bRegistre('autre@example.test');
    $this->travel(24)->hours();
    $this->travel(-3)->minutes(); // le premier message seul a 24 h
    (new SuiviTransmissions)->passer();
    expect($marquees())->toBe(1);
    $this->travel(4)->minutes(); // le second aussi : même titre, absorbé par le regroupement (15 min), donc pas encore dit
    (new SuiviTransmissions)->passer();
    expect($marquees())->toBe(1);
    $this->travel(15)->minutes();
    (new SuiviTransmissions)->passer();
    expect($marquees())->toBe(2);

    (new AccuseTransmissions)->mettreEnFile();
    $this->travel(25)->hours();
    (new SuiviTransmissions)->passer();
    $titres = Mail::sent(AlerteMail::class)->map(fn (AlerteMail $m): string => $m->titre)->values()->all();
    expect($titres)->toHaveCount(3)->and($titres[1])->toBe($titres[0])->toContain('Oppositions')->and($titres[2])->toContain('Retours neutres')->not->toContain('pposition');
});

test('suivi : acquitté dans les 72 h, la ligne le dit, sans alerte ; acquitté après, elle dit que le délai est dépassé', function () {
    mc8bFile();
    mc8bRegistre();
    $journal = mc8bJournal();
    mc8bEmettre();
    $this->travel(73)->hours();
    mc8bEmettre();
    $texte = implode("\n", $journal->getArrayCopy());
    expect($texte)->toContain('info crm.outbound.transmission_suivi_72h')->toContain('"dans_le_delai":true')->not->toContain('[ALERTE]');

    DB::table('crm_outbound_events')->update(['sent_at' => now(), 'payload' => DB::raw("payload - 'suivi_72h_le'")]);
    mc8bEmettre();
    expect(implode("\n", $journal->getArrayCopy()))->toContain('error crm.outbound.transmission_suivi_72h')->toContain('"dans_le_delai":false');
});

// ── Contrat et droits de la personne ────────────────────────────────────────

test('le contrat dit vrai : les trois événements ont exactement les champs du document', function () {
    preg_match_all('/<!-- exemple: (\S+) -->\n```json\n(.*?)\n```/s', mc8bContrat(), $m);
    $exemples = array_combine($m[1], array_map(fn (string $j): array => json_decode($j, true, 512, JSON_THROW_ON_ERROR), $m[2]));
    mc8bElargirLaBase();
    mc8bFile([], ['subject_ref' => 'site:transmission:00000000-0000-4000-8000-000000000001', 'recu_le' => now()->subDays(2)]);
    mc8bRgpd('opposition');
    mc8bRgpd('erasure');
    mc8bEmettre();
    $emis = Http::recorded()->map(fn ($p): array => json_decode($p[0]->body(), true))->filter(fn (array $c): bool => isset($c['subject_ref']))->keyBy('event_type')->all();
    expect(array_keys($exemples))->toEqualCanonicalizing(array_keys($emis));
    $variables = ['event_id' => 1, 'occurred_at' => 1, 'email_hash' => 1];
    foreach ($exemples as $type => $attendu) {
        expect(array_keys($emis[$type]))->toBe(array_keys($attendu))->and(array_diff_key($emis[$type], $variables))->toBe(array_diff_key($attendu, $variables));
    }
});

test('l’export de la personne montre aussi les signaux de ses transmissions', function () {
    Storage::fake('local');
    mc8bFile();
    mc8bFile(['email' => null]);
    mc8bRegistre();
    $export = app(GdprPortabilityService::class)->export(MC8B_EMAIL);
    $contenu = json_decode(Crypt::decryptString((string) Storage::disk('local')->get(Storage::disk('local')->allFiles('gdpr-exports')[0])), true);
    expect($export)->toHaveKey('token')->and($contenu['signaux_envoyes_au_site'])->toHaveCount(3);
});

test('import d’un registre de 200 adresses inconnues : le coût ajouté ne dépend pas du nombre d’adresses', function () {
    $compter = function (int $n): int {
        $empreintes = array_map(static fn (int $i): string => hash('sha256', "inconnue{$n}-{$i}@example.test"), range(1, $n));
        DB::flushQueryLog();
        DB::enableQueryLog();
        (new TransmissionsSortantes)->signalerLotSansBloquer($empreintes, 'registre_manuel', 'registre_manuel');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    expect($compter(200))->toBe($compter(1));
});
