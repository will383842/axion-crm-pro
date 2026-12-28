<?php

/**
 * MC-03 — réception signée de `reseau_enrichissement_contact` (plan 14 §3). Données fictives seulement.
 * 503 fermé · 422 liste fermée / attestation / média sans personne · opposition vérifiée avant toute écriture ·
 * plafond 429 · rejeu · ordre des transmissions · rapprochement → file.
 */

use App\Providers\CanalPartnersServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BancMicroCrm as B;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const ENR_ROUTE = '/api/internal/partners/v1/reseau-enrichissement-contact';
const ENR_KID = 'prod-2026-12';
const ENR_APPORTEUR = 'site:apporteur:00000000-0000-4000-8000-0000000000a1';
const ENR_AUTRE_CARNET = 'site:carnet-interlocuteur:00000000-0000-4000-8000-0000000000c2';

function enrSecret(): string
{
    return hash('sha256', 'fixture-enrichissements');
}

function enrConfigurer(bool $drapeau, int $plafond = 100): void
{
    config([
        'crm.partners.mode' => 'actif',
        'crm.partners.entrant_secrets' => ENR_KID . ':' . enrSecret(),
        'crm.partners.sortant_secrets' => '',
        'crm.partners.api3_tokens' => '',
        'crm.partners.kid_essai' => '',
        'crm.ingest.reseau_enrichissements_enabled' => $drapeau,
        'crm.ingest.reseau_enrichissements_plafond' => $plafond,
        // Le classement du dépôt (décision du 24/12/2026), posé en clair ici : le verrou a ses propres tests, plus bas.
        'crm.ingest.reseau_enrichissements_charge_classement' => 'couverte',
        'crm.ingest.reseau_enrichissements_journal_classement' => 'couverte',
        'crm.ingest.max_clock_skew_seconds' => 300,
        'crm.ingest.replay_store' => 'array',
        'crm.ingest.business_workspace' => 'axion-ia',
    ]);
    (new CanalPartnersServiceProvider(app()))->boot();
    Cache::flush();
}

function mc03Espace(): string
{
    $id = DB::table('workspaces')->where('slug', 'axion-ia')->value('id');
    if ($id !== null) {
        return (string) $id;
    }
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'slug' => 'axion-ia', 'name' => 'Axion-IA', 'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @param array<string, mixed> $corps */
function enrAppel(array $corps, ?string $cle = null): TestResponse
{
    $json = json_encode($corps, JSON_THROW_ON_ERROR);
    $cle ??= 'enr-' . Str::lower(Str::random(16));
    static $decalage = 0;
    $ts = (string) (time() + $decalage++);
    $signature = hash_hmac('sha256', $ts . '.POST ' . ENR_ROUTE . '.' . $cle . '.' . $json, enrSecret());

    return test()->call('POST', ENR_ROUTE, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_PARTNERS_TIMESTAMP' => $ts, 'HTTP_X_PARTNERS_KID' => ENR_KID,
        'HTTP_IDEMPOTENCY_KEY' => $cle, 'HTTP_X_PARTNERS_SIGNATURE' => $signature,
    ], $json);
}

/** @return array<string, mixed> */
function enrCorps(array $entreprise = [], ?array $personne = [], array $plus = []): array
{
    $id = (string) Str::uuid();

    return $plus + [
        'event_id' => $id, 'event_type' => 'reseau_enrichissement_contact', 'schema_version' => 1,
        'occurred_at' => '2026-12-17T10:00:00Z', 'sequence' => 1768903200000,
        'subject_ref' => 'site:transmission:' . $id,
        'carnet_ref' => 'site:carnet-interlocuteur:00000000-0000-4000-8000-0000000000c1',
        'apporteur_ref' => ENR_APPORTEUR,
        'entreprise' => $entreprise + ['siren' => '123456782', 'siret' => null, 'denomination' => 'Exemple SAS', 'code_postal' => '75000', 'ville' => 'Paris', 'site_web' => null, 'est_media' => false],
        'personne' => $personne === null ? null : $personne + ['prenom' => 'Jeanne', 'nom' => 'Exemple', 'fonction' => 'Directrice', 'email' => 'jeanne@exemple.test', 'telephone' => '0600000000'],
        'attestation_art13' => true,
        'information_art14' => ['version' => 'information-article-14/v5'],
    ];
}

beforeEach(function () {
    enrConfigurer(true);
    mc03Espace();
    B::apporteur(ENR_APPORTEUR); // connu et actif : les refus ont leurs essais (TransmissionApporteurActifTest)
});

test('MC-03 drapeau fermé : 503, rien n’est écrit', function () {
    enrConfigurer(false);
    enrAppel(enrCorps())->assertStatus(503);
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
});

test('MC-03 le dépôt tel qu’il part en production : les deux classements sont « couverte », et le drapeau seul ferme encore la réception', function () {
    $reel = (require config_path('crm.php'))['ingest'];
    config(['crm.ingest.reseau_enrichissements_charge_classement' => $reel['reseau_enrichissements_charge_classement'],
        'crm.ingest.reseau_enrichissements_journal_classement' => $reel['reseau_enrichissements_journal_classement'],
        'crm.ingest.reseau_enrichissements_enabled' => $reel['reseau_enrichissements_enabled']]);
    expect($reel['reseau_enrichissements_enabled'])->toBeFalse()->and($reel['reseau_enrichissements_charge_classement'])->toBe('couverte')->and($reel['reseau_enrichissements_journal_classement'])->toBe('couverte');

    enrAppel(enrCorps())->assertStatus(503)->assertJsonPath('erreur', 'canal_ferme');
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
});

test('MC-03 verrou RGPD : drapeau OUVERT mais colonne charge hors-portee = 503, rien n’est écrit', function () {
    config(['crm.ingest.reseau_enrichissements_charge_classement' => 'hors-portee']);
    expect(config('crm.ingest.reseau_enrichissements_enabled'))->toBeTrue();

    enrAppel(enrCorps())->assertStatus(503)->assertJsonPath('erreur', 'canal_ferme');
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
});

test('MC-03 verrou RGPD : échec fermé, seule la valeur exacte « couverte » ouvre', function () {
    foreach ([null, '', true, 1, 'hors-portee', 'COUVERTE', 'couverte '] as $valeur) {
        config(['crm.ingest.reseau_enrichissements_charge_classement' => $valeur]);
        enrAppel(enrCorps())->assertStatus(503);
    }
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
});

test('MC-03 verrou RGPD : le classement du code est celui de l’inventaire des colonnes JSON, jamais une variable d’environnement', function () {
    $inventaire = [];
    foreach (glob(base_path('tests/Feature/Rgpd/colonnes-json/*.json')) ?: [] as $fragment) {
        $inventaire += json_decode((string) file_get_contents($fragment), true, 512, JSON_THROW_ON_ERROR);
    }
    $declare = explode(':', (string) ($inventaire['reseau_enrichissements.charge'] ?? 'absente'))[0];
    $source = (string) file_get_contents(config_path('crm.php'));

    expect((require config_path('crm.php'))['ingest']['reseau_enrichissements_charge_classement'] ?? null)->toBe($declare)
        // Écrit en toutes lettres : aucun réglage du serveur ne peut lever le verrou.
        ->and(preg_match("/'reseau_enrichissements_charge_classement' => '(hors-portee|couverte)',/", $source))->toBe(1);
});

test('MC-03 verrou RGPD : la charge couverte ne suffit pas, le journal (e-mail et téléphone en texte) doit l’être aussi', function () {
    foreach ([null, '', true, 'hors-portee', 'COUVERTE'] as $valeur) {
        config(['crm.ingest.reseau_enrichissements_journal_classement' => $valeur]);
        enrAppel(enrCorps())->assertStatus(503)->assertJsonPath('erreur', 'canal_ferme');
    }
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
});

test('MC-03 verrou RGPD : le journal ne se déclare couvert que si l’export ET l’effacement le lisent, jamais par l’environnement', function () {
    // Colonnes en texte : l'inventaire des colonnes JSON ne les voit pas. On regarde donc le code lui-même, sans ses commentaires : la classe commune
    // lit le journal, et chaque porte (console et site, copie et effacement) appelle le geste qui la concerne.
    $code = static function (string $classe): string {
        $fichiers = array_filter(
            iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS))),
            static fn (SplFileInfo $f): bool => $f->getFilename() === $classe . '.php',
        );
        expect($fichiers)->toHaveCount(1);

        return php_strip_whitespace((string) array_key_first($fichiers));
    };
    $gestes = ['TransmissionsDuDemandeur' => ["DB::table('reseau_enrichissements_journal')"], 'GdprPortabilityService' => ['new TransmissionsDuDemandeur', '->copie('],
        'GdprErasureService' => ['new TransmissionsDuDemandeur', '->relever(', '->ecarter('], 'SiteGdprService' => ['new TransmissionsDuDemandeur', '->copie(', '->relever(', '->ecarter(']];
    $manquent = [];
    foreach ($gestes as $classe => $appels) {
        $manquent = [...$manquent, ...array_filter($appels, static fn (string $a): bool => ! str_contains($code($classe), $a))];
    }
    $valeur = (require config_path('crm.php'))['ingest']['reseau_enrichissements_journal_classement'] ?? null;

    expect($valeur)->toBe($manquent === [] ? 'couverte' : 'hors-portee')
        ->and(preg_match("/'reseau_enrichissements_journal_classement' => '(hors-portee|couverte)',/", (string) file_get_contents(config_path('crm.php'))))->toBe(1);
});

test('MC-03 sans signature : 401', function () {
    $this->postJson(ENR_ROUTE, enrCorps())->assertStatus(401);
});

test('MC-03 clé inconnue (note, date de contact, nom d’apporteur) : 422, rien n’est écrit', function () {
    foreach (['note' => 'x', 'date_contact' => '2026-12-01', 'apporteur_nom' => 'x'] as $cle => $v) {
        enrAppel(enrCorps(plus: [$cle => $v]))->assertStatus(422)->assertJsonPath('erreur', 'cle_inconnue');
    }
    enrAppel(enrCorps(['montant' => 5]))->assertStatus(422)->assertJsonPath('erreur', 'cle_inconnue');
    enrAppel(enrCorps(personne: ['note' => 'x']))->assertStatus(422)->assertJsonPath('erreur', 'cle_inconnue');
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
});

test('MC-03 attestation art. 13 absente ou fausse : 422', function () {
    enrAppel(enrCorps(plus: ['attestation_art13' => false]))->assertStatus(422)->assertJsonPath('erreur', 'attestation_absente');
    $c = enrCorps();
    unset($c['attestation_art13']);
    enrAppel($c)->assertStatus(422);
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
});

test('MC-03 média avec personne : 422 hors_perimetre ; média sans personne : mis en file', function () {
    enrAppel(enrCorps(['est_media' => true]))->assertStatus(422)->assertJsonPath('erreur', 'hors_perimetre');
    enrAppel(enrCorps(['est_media' => true], null))->assertOk()->assertJsonPath('status', 'queued');
    expect(DB::table('reseau_enrichissements')->value('type'))->toBe('media');
});

test('MC-03 personne sans moyen de contact, ou sans nom : 422', function () {
    enrAppel(enrCorps(personne: ['email' => null, 'telephone' => null]))->assertStatus(422);
    enrAppel(enrCorps(personne: ['nom' => null]))->assertStatus(422);
});

test('MC-03 transmission valide, aucune fiche connue : file à valider, action « creer », aucune fiche créée', function () {
    enrAppel(enrCorps())->assertOk()->assertJsonPath('status', 'queued');

    $l = DB::table('reseau_enrichissements')->first();
    expect($l->statut)->toBe('a_valider')->and($l->action_proposee)->toBe('creer')->and($l->type)->toBe('entreprise_interlocuteur')
        ->and($l->information_tiers_version)->toBe('information-article-14/v5')->and($l->apporteur_ref)->toBe(ENR_APPORTEUR);
    $charge = json_decode($l->charge, true);
    expect($charge['personne']['email'])->toBe('jeanne@exemple.test')->and($charge)->not->toHaveKey('apporteur_ref');
    // Ce tuyau ne crée ni ne modifie aucune fiche : c'est la décision d'un humain (MC-04).
    expect(DB::table('companies')->count())->toBe(0)->and(DB::table('contacts')->count())->toBe(0);
});

test('MC-03 fiche existante au même SIREN : « mettre_a_jour », candidat certain, fiche inchangée', function () {
    DB::table('companies')->insert(['workspace_id' => mc03Espace(), 'siren' => '123456782', 'denomination' => 'Nom Existant', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);

    enrAppel(enrCorps())->assertOk();

    $l = DB::table('reseau_enrichissements')->first();
    $cand = json_decode($l->candidats, true);
    expect($l->action_proposee)->toBe('mettre_a_jour')->and($cand)->toHaveCount(1)->and($cand[0]['motif'])->toBe('meme_siren');
    expect(DB::table('companies')->value('denomination'))->toBe('Nom Existant');
});

test('MC-03 rejeu (même event_id, autre clé d’idempotence) : noop_idempotent, une seule ligne', function () {
    $c = enrCorps();
    enrAppel($c)->assertOk()->assertJsonPath('status', 'queued');
    enrAppel($c)->assertOk()->assertJsonPath('status', 'noop_idempotent');
    expect(DB::table('reseau_enrichissements')->count())->toBe(1);
});

test('MC-03 opposition (e-mail) : statut opposee, charge vidée, rien de nominatif gardé, jamais rouvert', function () {
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'jeanne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    $c = enrCorps();

    enrAppel($c)->assertOk()->assertJsonPath('status', 'opposee');

    $l = DB::table('reseau_enrichissements')->first();
    expect($l->statut)->toBe('opposee')->and(json_decode($l->charge, true))->toBe([])->and(json_decode($l->candidats, true))->toBe([]);
    expect(DB::table('companies')->count())->toBe(0)->and(DB::table('contacts')->count())->toBe(0);
    expect(json_encode(DB::table('reseau_enrichissements')->get()))->not->toContain('jeanne')->not->toContain('Exemple SAS');

    // Rejeu après retrait imaginaire de l'opposition : la ligne reste opposée.
    DB::table('opt_out')->delete();
    enrAppel($c)->assertOk()->assertJsonPath('status', 'noop_idempotent');
    expect(DB::table('reseau_enrichissements')->value('statut'))->toBe('opposee');
});

test('MC-03 opposition (téléphone, autre écriture du numéro) : opposee', function () {
    DB::table('opt_out')->insert(['phone' => '06 00 00 00 00', 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    enrAppel(enrCorps(personne: ['email' => null]))->assertOk()->assertJsonPath('status', 'opposee');
});

/** Une source d'opposition lue par `StatutOpposition` (au-delà de `opt_out` business), pour l'adresse fictive donnée. */
function mc03Opposer(string $source, string $email): void
{
    $ws = mc03Espace();
    $h = hash('sha256', mb_strtolower(trim($email)));
    match ($source) {
        'registre_adresse' => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $ws, 'portee' => 'adresse', 'empreinte' => $h,
            'valeur' => null, 'valeur_chiffree' => Crypt::encryptString($email), 'motif' => 'test', 'auteur' => 'test']),
        'registre_siren' => DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $ws, 'portee' => 'organisation',
            'empreinte' => hash('sha256', '123456782'), 'valeur' => '123456782', 'valeur_chiffree' => null, 'motif' => 'test', 'auteur' => 'test']),
        'email_suppressions' => DB::table('email_suppressions')->insert(['scope' => 'business', 'email_hash' => $h, 'reason' => 'complaint', 'source' => 'test', 'occurrences' => 1]),
        'personne_ecartee' => DB::table('personnes')->insert(['workspace_id' => $ws, 'person_key' => hash('sha256', 'mc03|' . $email), 'email' => $email,
            'email_hash' => $h, 'email_nature' => 'pro', 'premiere_source' => 'newsletter', 'premiere_source_at' => now(), 'derniere_interaction_at' => now(),
            'legal_basis' => 'consent', 'opposition_at' => now(), 'created_at' => now(), 'updated_at' => now()]),
        'opt_out_lettre' => DB::table('opt_out')->insert(['email_hash' => $h, 'scope' => 'lettre', 'source' => 'test', 'reason' => 'test']),
    };
}

test('MC-03 opposition lue comme StatutOpposition (registre, liste de refus, mise à l’écart, lettre) : opposee, rien de nominatif', function (string $source) {
    mc03Opposer($source, 'jeanne@exemple.test');

    enrAppel(enrCorps())->assertOk()->assertJsonPath('status', 'opposee');
    expect(DB::table('reseau_enrichissements')->value('statut'))->toBe('opposee');
    expect(json_encode(DB::table('reseau_enrichissements')->get()))->not->toContain('jeanne');
})->with(['registre_adresse', 'registre_siren', 'email_suppressions', 'personne_ecartee', 'opt_out_lettre']);

test('MC-03 opposition d’un contact rapproché lue comme StatutOpposition (registre) : opposee', function () {
    $e = (int) DB::table('companies')->insertGetId(['workspace_id' => mc03Espace(), 'siren' => '123456782', 'denomination' => 'Nom Existant', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);
    DB::table('contacts')->insert(['workspace_id' => mc03Espace(), 'company_id' => $e, 'first_name' => 'Jeanne', 'last_name' => 'Exemple', 'email' => 'ancien@exemple.test', 'discovery_source' => 'test', 'sources' => '[]', 'metadata' => '{}']);
    mc03Opposer('registre_adresse', 'ancien@exemple.test');

    enrAppel(enrCorps(personne: ['email' => null]))->assertOk()->assertJsonPath('status', 'opposee');
});

test('MC-03 opposition portée par la coordonnée déjà enregistrée d’un contact rapproché : opposee', function () {
    $e = (int) DB::table('companies')->insertGetId(['workspace_id' => mc03Espace(), 'siren' => '123456782', 'denomination' => 'Nom Existant', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);
    DB::table('contacts')->insert(['workspace_id' => mc03Espace(), 'company_id' => $e, 'first_name' => 'Jeanne', 'last_name' => 'Exemple', 'email' => 'ancien@exemple.test', 'discovery_source' => 'test', 'sources' => '[]', 'metadata' => '{}']);
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'ancien@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);

    enrAppel(enrCorps(personne: ['email' => null]))->assertOk()->assertJsonPath('status', 'opposee');
    expect(DB::table('reseau_enrichissements')->value('statut'))->toBe('opposee');
});

test('MC-03 média sans la clé « personne » : mis en file (jamais 500)', function () {
    $c = enrCorps(['est_media' => true], null);
    unset($c['personne']);
    enrAppel($c)->assertOk()->assertJsonPath('status', 'queued');
});

test('MC-03 personne vide (objet {}) : 422, jamais 500, rien n’est écrit', function () {
    $c = enrCorps();
    $c['personne'] = new stdClass;
    enrAppel($c)->assertStatus(422);
    $m = enrCorps(['est_media' => true]);
    $m['personne'] = new stdClass;
    enrAppel($m)->assertStatus(422);
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
});

test('MC-03 SIREN ou SIRET qui ne passe pas Luhn : 422', function (array $entreprise) {
    enrAppel(enrCorps($entreprise))->assertStatus(422);
    expect(DB::table('reseau_enrichissements')->count())->toBe(0);
})->with([
    'siren' => [['siren' => '123456789']],
    'siret' => [['siren' => '123456782', 'siret' => '12345678200011']],
]);

test('MC-03 SIREN et SIRET Luhn valides : mis en file', function () {
    enrAppel(enrCorps(['siret' => '12345678200010']))->assertOk()->assertJsonPath('status', 'queued');
});

test('MC-03 un collègue opposé dans la même entreprise ne bloque pas la transmission d’une autre personne', function () {
    $e = (int) DB::table('companies')->insertGetId(['workspace_id' => mc03Espace(), 'siren' => '123456782', 'denomination' => 'Nom Existant', 'discovery_source' => 'test', 'signals' => '{}', 'metadata' => '{}']);
    DB::table('contacts')->insert(['workspace_id' => mc03Espace(), 'company_id' => $e, 'first_name' => 'Paul', 'last_name' => 'Autre', 'email' => 'paul@exemple.test', 'phone' => '0611111111', 'discovery_source' => 'test', 'sources' => '[]', 'metadata' => '{}']);
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'paul@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    DB::table('opt_out')->insert(['phone' => '06 11 11 11 11', 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);

    enrAppel(enrCorps())->assertOk()->assertJsonPath('status', 'queued');
    expect(DB::table('reseau_enrichissements')->value('statut'))->not->toBe('opposee');

    // L'opposition de Paul reste respectée : sa propre transmission (même e-mail, ou même nom sans e-mail) est opposée. Paul a son propre
    // carnet (un carnet = un interlocuteur) : son opposition ne touche pas la transmission de Jeanne, toujours à valider.
    $paul = ['carnet_ref' => ENR_AUTRE_CARNET];
    enrAppel(enrCorps(personne: ['prenom' => 'Paul', 'nom' => 'Autre', 'email' => 'paul@exemple.test'], plus: $paul))->assertOk()->assertJsonPath('status', 'opposee');
    enrAppel(enrCorps(personne: ['prenom' => 'Paul', 'nom' => 'Autre', 'email' => null, 'telephone' => '0622222222'], plus: $paul))->assertOk()->assertJsonPath('status', 'opposee');
    expect(DB::table('reseau_enrichissements')->where('statut', 'opposee')->count())->toBe(2)
        ->and(DB::table('reseau_enrichissements')->where('statut', '!=', 'opposee')->count())->toBe(1);
});

test('MC-03 plafond par apporteur : 429, rien n’est écrit ni mémorisé ; un rejeu ne consomme rien', function () {
    enrConfigurer(true, 2);
    $a = enrCorps();
    enrAppel($a)->assertOk();
    enrAppel($a)->assertOk()->assertJsonPath('status', 'noop_idempotent');
    enrAppel(enrCorps())->assertOk();

    $cle = 'enr-plafond-0001';
    $refuse = enrCorps();
    enrAppel($refuse, $cle)->assertStatus(429);
    expect(DB::table('reseau_enrichissements')->count())->toBe(2);

    // Le lendemain (compteur expiré) : la même clé réussit, la réponse 429 n'a pas été mémorisée.
    Cache::flush();
    enrAppel($refuse, $cle)->assertOk()->assertJsonPath('status', 'queued');
    expect(DB::table('reseau_enrichissements')->count())->toBe(3);
});

test('MC-03 plafond : une transmission opposée ne consomme pas le plafond', function () {
    enrConfigurer(true, 1);
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'jeanne@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
    enrAppel(enrCorps())->assertOk()->assertJsonPath('status', 'opposee');
    // D'autres interlocuteurs, donc un autre carnet : celui de la personne opposée reste fermé (tests « même carnet » ci-dessous).
    enrAppel(enrCorps(personne: ['email' => 'autre@exemple.test'], plus: ['carnet_ref' => ENR_AUTRE_CARNET]))->assertOk()->assertJsonPath('status', 'queued');
    enrAppel(enrCorps(personne: ['email' => 'autre2@exemple.test'], plus: ['carnet_ref' => ENR_AUTRE_CARNET]))->assertStatus(429);
});

test('MC-03 transmission plus récente du même interlocuteur : l’ancienne devient remplacee', function () {
    enrAppel(enrCorps(plus: ['sequence' => 1000]))->assertOk();
    enrAppel(enrCorps(plus: ['sequence' => 2000]))->assertOk();

    $s = DB::table('reseau_enrichissements')->orderBy('id')->pluck('statut')->all();
    expect($s)->toBe(['remplacee', 'a_valider']);
});

test('MC-03 transmission plus ancienne arrivée en retard : gardée remplacee d’emblée', function () {
    enrAppel(enrCorps(plus: ['sequence' => 2000]))->assertOk();
    enrAppel(enrCorps(plus: ['sequence' => 1000]))->assertOk();

    expect(DB::table('reseau_enrichissements')->orderBy('id')->pluck('statut')->all())->toBe(['a_valider', 'remplacee']);
});

test('MC-03 une transmission déjà validée n’est jamais touchée par une plus récente', function () {
    enrAppel(enrCorps(plus: ['sequence' => 1000]))->assertOk();
    DB::table('reseau_enrichissements')->update(['statut' => 'validee', 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now()]);
    enrAppel(enrCorps(plus: ['sequence' => 2000]))->assertOk();

    expect(DB::table('reseau_enrichissements')->orderBy('id')->pluck('statut')->all())->toBe(['validee', 'a_valider']);
});

// ── Même carnet = même interlocuteur : une opposition ferme TOUT le carnet, dans les deux ordres d'arrivée ──

/** L'adresse que la personne a refusée ; ses autres transmissions en portent une autre. */
function mc03RefuserAncienneAdresse(): void
{
    DB::table('opt_out')->insert(['email_hash' => hash('sha256', 'refusee@exemple.test'), 'scope' => 'business', 'source' => 'test', 'reason' => 'test']);
}

/** Tout le carnet est opposé, vidé, sans rien de nominatif. */
function mc03ExigerCarnetFerme(int $lignes): void
{
    $l = DB::table('reseau_enrichissements')->orderBy('id')->get();
    expect($l->pluck('statut')->all())->toBe(array_fill(0, $lignes, 'opposee'))
        ->and($l->pluck('charge')->unique()->all())->toBe(['{}'])->and($l->pluck('candidats')->unique()->all())->toBe(['[]'])
        ->and(json_encode($l))->not->toContain('exemple.test')->not->toContain('Jeanne')->not->toContain('carnet-interlocuteur');
}

test('MC-03 même carnet : l’opposition écarte aussi les transmissions déjà en file (à valider, à arbitrer, remplacée), plus anciennes ou plus récentes', function (int $sequence) {
    enrAppel(enrCorps(plus: ['sequence' => 1000]))->assertOk();
    enrAppel(enrCorps(plus: ['sequence' => 2000]))->assertOk();
    enrAppel(enrCorps(plus: ['sequence' => 2000]))->assertOk();
    DB::table('reseau_enrichissements')->orderByDesc('id')->limit(1)->update(['statut' => 'a_arbitrer']);
    expect(DB::table('reseau_enrichissements')->orderBy('id')->pluck('statut')->all())->toBe(['remplacee', 'a_valider', 'a_arbitrer']);

    mc03RefuserAncienneAdresse();
    enrAppel(enrCorps(personne: ['email' => 'refusee@exemple.test'], plus: ['sequence' => $sequence]))->assertOk()->assertJsonPath('status', 'opposee');
    mc03ExigerCarnetFerme(4);
})->with(['opposée plus récente' => 3000, 'opposée arrivée en retard' => 500]);

test('MC-03 même carnet : toute transmission arrivée APRÈS l’opposition est opposée, plus ancienne ou plus récente, même sous une autre adresse', function (int $sequence) {
    mc03RefuserAncienneAdresse();
    enrAppel(enrCorps(personne: ['email' => 'refusee@exemple.test'], plus: ['sequence' => 2000]))->assertOk()->assertJsonPath('status', 'opposee');
    enrAppel(enrCorps(personne: ['nom' => 'Autrement', 'telephone' => '0633333333'], plus: ['sequence' => $sequence]))->assertOk()->assertJsonPath('status', 'opposee');
    mc03ExigerCarnetFerme(2);
})->with(['plus ancienne' => 1000, 'plus récente' => 3000]);

test('MC-03 même carnet : ni un autre carnet, ni un autre espace, ni une transmission déjà validée ne sont touchés', function () {
    enrAppel(enrCorps(personne: ['prenom' => 'Paul', 'email' => 'paul@exemple.test'], plus: ['carnet_ref' => ENR_AUTRE_CARNET]))->assertOk();
    enrAppel(enrCorps(plus: ['sequence' => 1000]))->assertOk();
    DB::table('reseau_enrichissements')->orderByDesc('id')->limit(1)->update(['statut' => 'validee', 'decidee_par' => (string) Str::uuid(), 'decidee_le' => now()]);
    $ailleurs = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ailleurs, 'slug' => 'mc03-autre', 'name' => 'Autre', 'created_at' => now(), 'updated_at' => now()]);
    DB::statement("INSERT INTO reseau_enrichissements (workspace_id, event_id, subject_ref, apporteur_ref, type, charge, action_proposee)
        SELECT ?::uuid, gen_random_uuid(), subject_ref, apporteur_ref, type, charge, action_proposee FROM reseau_enrichissements WHERE statut = 'validee'", [$ailleurs]);

    mc03RefuserAncienneAdresse();
    enrAppel(enrCorps(personne: ['email' => 'refusee@exemple.test'], plus: ['sequence' => 3000]))->assertOk()->assertJsonPath('status', 'opposee');

    $l = DB::table('reseau_enrichissements')->orderBy('id')->get();
    expect($l->pluck('statut')->all())->toBe(['a_valider', 'validee', 'a_valider', 'opposee'])
        ->and($l->take(3)->every(fn (stdClass $x): bool => $x->charge !== '{}'))->toBeTrue();
});

test('MC-03 marque du carnet fermé : jamais la référence elle-même, ni un numéro de lot possible', function () {
    mc03RefuserAncienneAdresse();
    enrAppel(enrCorps(personne: ['email' => 'refusee@exemple.test']))->assertOk();
    // Rangée dans `lot_id` (colonne libre d'une ligne opposée). Version 8 : un lot de décision est toujours un UUID version 4.
    expect(DB::table('reseau_enrichissements')->value('lot_id'))->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-8[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});
