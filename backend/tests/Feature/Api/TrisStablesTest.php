<?php

/**
 * Tris paginés : à valeur égale, l'identifiant départage, pour qu'une ligne ne soit ni répétée ni sautée d'une page à l'autre.
 * Les premières lignes sont réécrites après coup : sans départage, l'ordre rendu suit alors le rangement sur disque. Fixtures FICTIVES.
 */

use App\Console\Commands\CrmOutboundRattraper;
use App\Models\User;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    $this->ws = F::espace('zz-tris');
    $u = User::create(['id' => (string) Str::uuid(), 'email' => 'tri-' . Str::random(8) . '@example.test', 'name' => 'ZZ', 'password_hash' => 'x',
        'current_workspace_id' => $this->ws, 'first_login_completed_at' => now()]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $this->ws, 'role_slug' => 'owner']);
    setPermissionsTeamId($this->ws);
    $u->assignRole('owner');
    Sanctum::actingAs($u);
    $this->u = $u;
    $this->le = '2026-01-05 10:00:00+00';
});

/** Réécrit les deux premières lignes : elles passent en fin de table. */
function triMelanger(string $table, array $ids): void
{
    foreach (array_slice($ids, 0, 2) as $id) {
        DB::table($table)->where('id', $id)->update(['id' => $id]);
    }
}

/** @return list<int|string> identifiants lus page de 2 par page de 2 */
function triPages(object $t, string $url, int $n, string $taille = 'per_page'): array
{
    $lus = [];
    for ($page = 1; $page <= (int) ceil($n / 2); $page++) {
        $sep = str_contains($url, '?') ? '&' : '?';
        array_push($lus, ...array_column($t->getJson("{$url}{$sep}{$taille}=2&page={$page}")->assertOk()->json('data'), 'id'));
    }

    return $lus;
}

test('entreprises : dénomination, date de création ou d’enrichissement égales', function (string $tri) {
    $ids = [];
    foreach (range(1, 6) as $i) {
        $ids[] = F::fiche($this->ws, 'ZZ MEME NOM', ['siren' => "94200000{$i}", 'created_at' => $this->le, 'enriched_at' => $this->le]);
    }
    triMelanger('companies', $ids);

    expect(triPages($this, "/api/v1/companies?vue=liste&sort={$tri}", 6))->toBe($ids);
})->with(['denomination', '-denomination', 'created_at', '-created_at', 'enriched_at', '-enriched_at']);

test('médias : type, date de création ou d’enrichissement égaux', function (string $tri) {
    $ids = [];
    foreach (range(1, 6) as $i) {
        $ids[] = DB::table('media')->insertGetId(['workspace_id' => $this->ws, 'name' => "ZZ Radio {$i}", 'media_type' => 'radio',
            'created_at' => $this->le, 'enriched_at' => $this->le]);
    }
    triMelanger('media', $ids);

    expect(triPages($this, "/api/v1/media?sort={$tri}", 6))->toBe($ids);
})->with(['media_type', '-media_type', 'created_at', '-created_at', 'enriched_at', '-enriched_at']);

test('journalistes : même nom ou même date', function (string $tri) {
    $ids = [];
    foreach (range(1, 6) as $i) {
        $ids[] = DB::table('journalists')->insertGetId(['workspace_id' => $this->ws, 'last_name' => 'Zed', 'first_name' => ['Ada', 'Bob', 'Cyd', 'Dan', 'Eve', 'Flo'][$i - 1], 'created_at' => $this->le]);
    }
    triMelanger('journalists', $ids);

    expect(triPages($this, "/api/v1/journalists?sort={$tri}", 6))->toBe($ids);
})->with(['last_name', '-last_name', 'created_at', '-created_at']);

test('journaux de collecte, campagnes, envois presse : même instant, le plus récent identifiant d’abord', function () {
    $runs = $campagnes = $envois = [];
    foreach (range(1, 6) as $i) {
        $runs[] = DB::table('scraper_runs')->insertGetId(['workspace_id' => $this->ws, 'source' => 'test', 'status' => 'success', 'started_at' => $this->le]);
        $campagnes[] = DB::table('scraping_campaigns')->insertGetId(['workspace_id' => $this->ws, 'created_by' => $this->u->id, 'name' => "ZZ {$i}", 'created_at' => $this->le]);
        $envois[] = DB::table('activities')->insertGetId(['workspace_id' => $this->ws, 'type' => 'email', 'kind' => 'press_release_sent',
            'subject_type' => 'media', 'subject_id' => 1, 'title' => 'ZZ', 'occurred_at' => $this->le]);
    }
    triMelanger('scraper_runs', $runs);
    triMelanger('scraping_campaigns', $campagnes);
    triMelanger('activities', $envois);

    expect(triPages($this, '/api/v1/scraper-runs', 6))->toBe(array_reverse($runs))
        ->and(triPages($this, '/api/v1/campaigns', 6))->toBe(array_reverse($campagnes))
        ->and(triPages($this, '/api/v1/presse/envois', 6))->toBe(array_reverse($envois));
});

test('passages d’un site : même instant de début', function () {
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $this->ws, 'domaine' => 'tri.example.test']);
    $ids = [];
    foreach (range(1, 6) as $i) {
        $ids[] = $id = "00000000-0000-4000-8000-00000000000{$i}";
        DB::table('collecte_passages')->insert(['id' => $id, 'workspace_id' => $this->ws, 'systeme' => 'sites', 'site_id' => $site, 'mode' => 'essai',
            'declencheur' => 'ecran', 'debut_le' => $this->le]);
    }
    triMelanger('collecte_passages', $ids);

    expect(triPages($this, "/api/v1/collecte/sites/{$site}/passages", 6, 'limite'))->toBe(array_reverse($ids));
});

test('rattrapage des oppositions générales : deux traces au même instant, la dernière écrite l’emporte', function () {
    $reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    $empreinte = ListeSuppression::empreinte('tri@example.test');
    triApporteur($reseau, $empreinte);
    $ids = [];
    foreach (['vivier' => 'registre_manuel', 'business' => 'gdpr_erasure'] as $scope => $source) {
        $ids[] = DB::table('opt_out')->insertGetId(['email_hash' => $empreinte, 'scope' => $scope, 'source' => $source, 'created_at' => $this->le]);
    }
    triMelanger('opt_out', [$ids[0]]);

    $lire = new ReflectionMethod(CrmOutboundRattraper::class, 'generalesSansReseau');
    $traces = iterator_to_array($lire->invoke(
        app(CrmOutboundRattraper::class),
        Carbon::parse('2026-01-01'),
        ['console' => [$empreinte => true], 'site' => [], 'traitees' => []],
    ), false);

    expect(array_column($traces, 'source'))->toBe(['gdpr_erasure']);
});

/** Un apporteur inscrit à une campagne du réseau : son adresse devient « connue ». */
function triApporteur(string $ws, string $empreinte): void
{
    WorkspaceContext::run($ws, function () use ($ws, $empreinte): void {
        [$apporteur, $sequence] = [(string) Str::uuid(), (string) Str::uuid()];
        DB::table('reseau_apporteurs')->insert(['id' => $apporteur, 'workspace_id' => $ws, 'reference_externe' => 'site:apporteur:00000000-0000-4000-8000-0000000000b1',
            'type' => 'particulier', 'statut' => 'actif']);
        DB::table('envoi_sequences')->insert(['id' => $sequence, 'workspace_id' => $ws, 'nom' => 'Lettre fictive']);
        DB::table('envoi_inscriptions')->insert(['workspace_id' => $ws, 'sequence_id' => $sequence, 'population' => 'reseau', 'reseau_apporteur_id' => $apporteur,
            'empreinte_adresse' => $empreinte, 'prochaine_echeance' => now(), 'version_figee' => '{}', 'statut' => 'terminee']);
    });
}
