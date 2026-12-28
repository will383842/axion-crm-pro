<?php

/**
 * V3-05 — « présentation démentie » : le site signale qu'une entreprise ou une personne déclarée par un apporteur dément la
 * présentation. Le contact déclaré sort de toute campagne et l'historique le dit ; rien n'est supprimé, aucune opposition n'est
 * inventée. Données fictives seulement.
 */

use App\Crm\Fiche\ChronologieContact;
use App\Crm\FileContact\PersonnesReunies;
use App\Crm\ProvenanceTiers\ProvenanceTiers;
use App\Envoi\Campagnes\SelectionDestinataires;
use App\Envoi\Sequence\LecteurFicheDb;
use App\Models\User;
use App\Providers\CanalPartnersServiceProvider;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\DoublonsFixtures as F;
use Tests\Support\EntreprisesOrdinaires as O;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const DEM_PREFIXE = '/api/internal/partners/v1/';
const DEM_ROUTE = 'reseau-apporteur-dementi';
const DEM_REF = 'site:apporteur:00000000-0000-4000-8000-000000000001';

/** @param array<string, mixed> $reglages */
function demConfigurer(array $reglages = []): void
{
    config(array_combine(array_map(fn (string $c): string => "crm.partners.{$c}", array_keys($r = $reglages + [
        'mode' => 'actif', 'entrant_secrets' => 'partners-1:' . hash('sha256', 'fixture-dementi-p'), 'sortant_secrets' => '', 'api3_tokens' => '', 'kid_essai' => '',
        'site_secrets' => 'site-1:' . hash('sha256', 'fixture-dementi-s'), 'site_routes' => 'reseau-apporteur-declaration,reseau-apporteur-dementi',
        'reseau_apporteur_declaration' => true, 'reseau_apporteur_dementi' => true,
    ])), $r) + ['crm.ingest.max_clock_skew_seconds' => 300, 'crm.ingest.replay_store' => 'array', 'crm.ingest.business_workspace' => 'axion-ia']);
    (new CanalPartnersServiceProvider(app()))->boot();
}

/** @param array<string, mixed> $corps */
function demAppel(array $corps, string $route = DEM_ROUTE, ?string $cle = null, ?string $secret = null): TestResponse
{
    static $decalage = 0;
    [$json, $cle, $ts] = [json_encode($corps, JSON_THROW_ON_ERROR), $cle ?? 'dem-' . Str::lower(Str::random(16)), (string) (time() + $decalage++)];

    return test()->call('POST', DEM_PREFIXE . $route, [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_PARTNERS_TIMESTAMP' => $ts, 'HTTP_X_PARTNERS_KID' => 'site-1',
        'HTTP_IDEMPOTENCY_KEY' => $cle, 'HTTP_X_PARTNERS_SIGNATURE' => hash_hmac('sha256', "{$ts}.POST " . DEM_PREFIXE . "{$route}.{$cle}.{$json}", $secret ?? hash('sha256', 'fixture-dementi-s')),
    ], $json);
}

/** @return array<string, mixed> */
function demCorps(array $plus = []): array
{
    return $plus + ['apporteur_ref' => DEM_REF, 'declaration_ref' => 'presentation-fixture-0001', 'dementi_par' => 'personne', 'emis_le' => '2026-12-20T10:00:00Z'];
}

function demDeclarer(string $ref = 'presentation-fixture-0001', array $contact = []): void
{
    demAppel(['apporteur_ref' => DEM_REF, 'declaration_ref' => $ref, 'emis_le' => '2026-12-10T10:00:00Z', 'information_version' => 'information-article-14/v5',
        'entreprise' => ['siret' => '12345678200010', 'denomination' => 'Société Fictive Test'],
        'contact' => $contact + ['prenom' => 'Alex', 'nom' => 'Exemple', 'email' => 'alex@societe-fictive.test', 'telephone' => '0100000001']], 'reseau-apporteur-declaration')->assertOk();
}

function demContact(): stdClass
{
    return DB::table('contacts')->orderBy('id')->first();
}

beforeEach(function () {
    demConfigurer();
    $this->ws = F::espace('axion-ia');
    DB::table('workspaces')->where('id', $this->ws)->update(['slug' => 'axion-ia']);
    $reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    WorkspaceContext::run($reseau, fn () => DB::table('reseau_apporteurs')->insert(['workspace_id' => $reseau, 'reference_externe' => DEM_REF, 'type' => 'societe', 'statut' => 'actif',
        // Sans aucune adresse connue, la prospection attendrait (`GardeApporteurs`).
        'empreintes' => '{' . hash('sha256', 'apporteur@societe-fictive.test') . '}']));
    demDeclarer();
});

test('éteinte par défaut : 503, rien n’est écrit ; fermée aux clés du site tant qu’elle n’est pas dans la liste', function () {
    expect((require base_path('config/crm.php'))['partners']['reseau_apporteur_dementi'])->toBeFalse();
    demConfigurer(['reseau_apporteur_dementi' => false]);
    demAppel(demCorps())->assertStatus(503)->assertExactJson(['erreur' => 'canal_ferme']);
    demConfigurer(['site_routes' => 'reseau-apporteur-declaration']);
    demAppel(demCorps())->assertStatus(401);
    demConfigurer();
    demAppel(demCorps(), secret: str_repeat('0', 64))->assertStatus(401);

    expect(DB::table('activities')->count())->toBe(0)->and(json_decode(demContact()->metadata, true))->not->toHaveKey('presentation_dementie_le');
});

test('un démenti écarte le contact de toute campagne, écrit l’historique, ne supprime rien et n’invente aucune opposition', function (string $par) {
    $avant = demContact();
    $eligible = fn (): array => WorkspaceContext::run($this->ws, fn (): array => (array) DB::selectOne('SELECT ' . ProvenanceTiers::informationInsuffisanteSql('c') . ' AS exclu FROM contacts c WHERE id = ?', [$avant->id]));
    expect($eligible()['exclu'])->toBeFalse();

    demAppel(demCorps(['dementi_par' => $par]))->assertOk()->assertExactJson(['ok' => true, 'resultat' => 'presentation_dementie']);

    $apres = demContact();
    expect($eligible()['exclu'])->toBeTrue()->and($apres->deleted_at)->toBeNull()
        ->and(array_diff_key((array) $apres, ['metadata' => 1, 'updated_at' => 1]))->toEqual(array_diff_key((array) $avant, ['metadata' => 1, 'updated_at' => 1]))
        ->and(json_decode($apres->metadata, true)['presentation_dementie_le'])->toBe('2026-12-20');
    // La porte de chaque envoi lit la fiche ainsi, relances déjà lancées comprises.
    $fiche = WorkspaceContext::run($this->ws, fn () => (new LecteurFicheDb)->lire($this->ws, (int) $avant->id));
    expect($fiche->occurrences[0]['information_tiers_insuffisante'])->toBeTrue();

    $h = DB::table('activities')->get();
    expect($h)->toHaveCount(1)->and($h[0]->title)->toBe('Présentation démentie')->and((int) $h[0]->contact_id)->toBe((int) $avant->id)
        ->and($h[0]->subject_type)->toBe('company')->and((int) $h[0]->subject_id)->toBe((int) $avant->company_id)
        ->and(json_decode($h[0]->payload, true))->toBe(['surface' => 'reseau:dementi', 'dementi_par' => $par]);
    foreach (['opt_out', 'email_suppressions', 'crm_outbound_events', 'envoi_oppositions_registre'] as $table) {
        expect(DB::table($table)->count())->toBe(0);
    }
})->with(['personne', 'entreprise']);

test('sélection d’une campagne : le contact démenti est compté sous son motif, sans repli sur l’adresse générale', function () {
    $c = demContact();
    DB::table('companies')->where('id', $c->company_id)->update(O::fiche($this->ws, ['email_generic' => 'contact@societe-fictive.test', 'siren' => O::siren()]));
    $campagne = (string) Str::uuid();
    WorkspaceContext::run($this->ws, fn () => DB::table('envoi_campagnes')->insert(['id' => $campagne, 'workspace_id' => $this->ws, 'nom' => 'Campagne fictive', 'nb_etapes' => 1, 'cree_par' => 'test',
        'cible' => json_encode(['type' => 'carnet', 'reference' => (string) $c->company_id, 'libelle' => 'Fiche fictive']), 'saisie' => '{}']));
    // Contact transmis par un tiers : informé depuis plus de 15 jours, sinon il attendrait l'information (art. 14).
    DB::table('contacts')->where('id', $c->id)->update(['first_info_at' => now()->subDays(20)]);
    $lot = fn () => (new SelectionDestinataires)->lot($this->ws, $campagne, 'entreprises');
    expect($lot()->destinataires)->toHaveCount(1);

    demAppel(demCorps())->assertOk();
    $l = $lot();
    expect($l->destinataires)->toBe([])->and($l->compteurs['presentation_dementie'])->toBe(1)->and($l->compteurs['opposition'])->toBe(0);
});

test('file d’appels : la personne démentie est écartée', function () {
    $c = demContact();
    demAppel(demCorps())->assertOk();
    WorkspaceContext::run($this->ws, function () use ($c): void {
        $p = new PersonnesReunies($this->ws);
        $p->charger([(int) $c->id]);
        expect($p->valeurs($p->groupe((int) $c->id), 'ecartee'))->not->toBe([]);
    });
});

test('un second signalement ne change rien : même clé = réponse rejouée, autre clé = deja_dementie', function () {
    demAppel(demCorps(), cle: 'cle-fixture-dementi-1')->assertOk();
    $etat = fn (): array => [(array) demContact(), DB::table('activities')->get()->map(fn ($l) => (array) $l)->all()];
    $avant = $etat();

    demAppel(demCorps(), cle: 'cle-fixture-dementi-1')->assertOk()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('resultat', 'presentation_dementie');
    demAppel(demCorps(['dementi_par' => 'entreprise']), cle: 'cle-fixture-dementi-1')->assertStatus(409)->assertExactJson(['erreur' => 'cle_reutilisee']);
    demAppel(demCorps(['dementi_par' => 'entreprise', 'emis_le' => '2026-12-21T10:00:00Z']))->assertOk()->assertJsonPath('resultat', 'deja_dementie');

    expect($etat())->toEqual($avant);
});

test('signalement inconnu : 422 declaration_inconnue, non mémorisé (il repasse une fois la déclaration reçue)', function () {
    $corps = demCorps(['declaration_ref' => 'presentation-fixture-0002']);
    demAppel($corps, cle: 'cle-fixture-dementi-2')->assertStatus(422)->assertExactJson(['erreur' => 'declaration_inconnue']);
    demAppel(demCorps(['apporteur_ref' => 'site:apporteur:00000000-0000-4000-8000-000000000009']))->assertStatus(422)->assertExactJson(['erreur' => 'declaration_inconnue']);
    expect(DB::table('activities')->count())->toBe(0);

    demDeclarer('presentation-fixture-0002');
    demAppel($corps, cle: 'cle-fixture-dementi-2')->assertOk()->assertJsonPath('resultat', 'presentation_dementie');
});

test('un apporteur suspendu ou parti peut encore être démenti', function (string $statut) {
    $reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    WorkspaceContext::run($reseau, fn () => DB::table('reseau_apporteurs')->where('workspace_id', $reseau)->update(['statut' => $statut]));
    demAppel(demCorps())->assertOk();
})->with(['suspendu', 'termine']);

test('corps à clés fermées : champ manquant, inconnu ou mal formé = 422 corps_invalide', function (array $plus, ?string $sans = null) {
    $corps = demCorps($plus);
    unset($corps[(string) $sans]);
    demAppel($corps)->assertStatus(422)->assertExactJson(['erreur' => 'corps_invalide']);
    expect(DB::table('activities')->count())->toBe(0);
})->with([
    'motif libre' => [['motif' => 'texte fictif']],
    'auteur inconnu' => [['dementi_par' => 'apporteur']],
    'date sans fuseau' => [['emis_le' => '2026-12-20 10:00:00']],
    'date impossible' => [['emis_le' => '2026-13-45T10:00:00Z']],
    'référence absente' => [[], 'declaration_ref'],
    'référence en liste' => [['declaration_ref' => ['a']]],
]);

test('un contact à la corbeille garde la marque sans être restauré', function () {
    DB::table('contacts')->update(['deleted_at' => now()]);
    demAppel(demCorps())->assertOk();
    expect(demContact()->deleted_at)->not->toBeNull()->and(json_decode(demContact()->metadata, true))->toHaveKey('presentation_dementie_le');
});

test('à l’écran : l’historique de la personne montre « Présentation démentie » et sa fiche est à l’écart', function () {
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    $cle = hash('sha256', 'zz-dementi');
    DB::table('contacts')->update(['person_key' => $cle]);
    demAppel(demCorps())->assertOk();

    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'lecteur@example.test', 'name' => 'Personne factice', 'password_hash' => Hash::make('MotDePasseDeTest12345!'),
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    setPermissionsTeamId($this->ws);
    $u->assignRole('owner');
    DB::table('user_workspaces')->insertOrIgnore(['user_id' => $u->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner', 'invited_at' => now(), 'joined_at' => now()]);

    $r = $this->actingAs($u)->getJson("/api/v1/crm/persons/{$cle}/timeline")->assertOk();
    expect(array_column($r->json('data'), 'title'))->toBe(['Présentation démentie'])
        ->and($r->json('fiche.ecart'))->toBe(['le' => '2026-12-20', 'motif' => 'presentation_dementie'])
        ->and($r->json('fiche.droit_ecrire.verdict'))->toBe('non')->and($r->json('fiche.efface'))->toBeFalse();
    expect(array_column((new ChronologieContact)->page($this->ws, null, $cle, null, 10)['data'], 'titre'))->toBe(['Présentation démentie']);
});
