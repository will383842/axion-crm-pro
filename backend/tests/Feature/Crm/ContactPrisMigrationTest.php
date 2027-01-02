<?php

/**
 * La nature `contact_pris` en base : admise, indexée, sans effet sur les 90 jours entre campagnes ni sur la conservation.
 * Données fictives (example.test).
 */

use App\Crm\Conservation\DernierContact;
use App\Crm\Identite\CleDePersonne;
use App\Crm\Ingest\SiteSyncEvent;
use App\Crm\Ingest\SiteSyncRejection;
use App\Crm\Sollicitations\DerniereSollicitation;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const CPM_MIGRATIONS = [
    '2027_01_02_000960_activities_kind_contact_pris.php',
    '2027_01_02_000961_activities_kind_contact_pris_validate.php',
    '2027_01_02_000962_index_contact_pris.php',
];

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-01-02 10:00:00', 'UTC'));
    $this->espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-cpm', 'name' => 'Espace', 'settings' => []])->id;
});

afterEach(fn () => Carbon::setTestNow());
function cpmMigration(int $rang): object
{
    return require database_path('migrations/' . CPM_MIGRATIONS[$rang]);
}

/** @param array<string, mixed> $plus */
function cpmNoter(string $espace, string $nature, array $plus = []): void
{
    DB::table('activities')->insert($plus + [
        'workspace_id' => $espace, 'type' => $nature, 'kind' => $nature, 'title' => 'Essai', 'payload' => '{}',
        'occurred_at' => now(), 'created_at' => now(),
    ]);
}

function cpmContrainte(): object
{
    return DB::selectOne("SELECT convalidated AS valide, pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'activities_kind_check'");
}

function cpmIndex(): ?object
{
    return DB::selectOne("SELECT i.indisvalid AS valide, pg_get_indexdef(i.indexrelid) AS def FROM pg_index i WHERE i.indexrelid = to_regclass('idx_activities_contact_pris')");
}

it('admet la nature contact_pris et refuse toujours une nature inconnue', function () {
    cpmNoter($this->espace, 'contact_pris', ['subject_type' => 'candidate', 'subject_id' => 1]);
    expect(DB::table('activities')->where('kind', 'contact_pris')->count())->toBe(1)
        ->and(fn () => cpmNoter($this->espace, 'contact_inconnu'))->toThrow(QueryException::class, 'activities_kind_check');
});

it('laisse la contrainte validée et l’index partiel valide, et se rejoue deux fois', function () {
    foreach ([0, 1, 2, 0, 1, 2] as $rang) {
        cpmMigration($rang)->up();
    }
    expect((bool) cpmContrainte()->valide)->toBeTrue()
        ->and(cpmContrainte()->def)->toContain("'contact_pris'")->toContain("'note'")
        ->and((bool) cpmIndex()->valide)->toBeTrue()
        ->and(cpmIndex()->def)->toContain('(workspace_id, subject_type, subject_id, occurred_at DESC)')->toContain("'contact_pris'");
});

it('au retour arrière, retire l’index et garde la nature et ses lignes', function () {
    cpmNoter($this->espace, 'contact_pris');
    foreach ([2, 1, 0] as $rang) {
        cpmMigration($rang)->down();
    }
    expect(cpmIndex())->toBeNull()
        ->and(cpmContrainte()->def)->toContain("'contact_pris'")
        ->and(DB::table('activities')->where('kind', 'contact_pris')->count())->toBe(1);
    cpmMigration(2)->up();
    expect((bool) cpmIndex()->valide)->toBeTrue();
});

it('renonce vite quand la table est tenue par une autre connexion, sans rien changer', function () {
    DB::rollBack(); // la base est seulement migrée : rien à annuler, et l'autre connexion doit voir la table
    $c = config('database.connections.pgsql');
    $tiers = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'], $c['database']), $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $tiers->exec('BEGIN');
    $tiers->exec('LOCK TABLE activities IN ACCESS SHARE MODE');
    $migration = cpmMigration(0);
    [$migration->attente, $migration->essais, $migration->pause] = ['200ms', 2, 0];
    try {
        expect(fn () => $migration->up())->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $tiers = null; // PDO fermé : PostgreSQL annule sa transaction
    }
    expect((bool) cpmContrainte()->valide)->toBeTrue()->and(cpmContrainte()->def)->toContain("'contact_pris'");
    $migration->up();
    cpmMigration(1)->up();
    expect((bool) cpmContrainte()->valide)->toBeTrue();
});

it('refuse un événement du site nommé contact_pris', function () {
    expect(fn () => SiteSyncEvent::fromArray([
        'schema_version' => 1, 'event_id' => (string) Str::uuid(), 'event_type' => 'contact_pris', 'occurred_at' => now()->toIso8601String(),
    ]))->toThrow(SiteSyncRejection::class, 'contact_pris');
});

it('ne change ni la conservation de trois ans ni le délai entre deux campagnes', function () {
    $cle = CleDePersonne::pour('alice@example.test');
    $entreprise = (int) DB::table('companies')->insertGetId([
        'workspace_id' => $this->espace, 'siren' => '900000960', 'denomination' => 'ZZ TEST', 'discovery_source' => 'site',
        'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}', 'relation_type' => 'prospect', 'lifecycle_stage' => 'nouveau',
        'legal_basis' => 'legitimate_interest_b2b', 'field_origins' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $contact = (int) DB::table('contacts')->insertGetId([
        'workspace_id' => $this->espace, 'company_id' => $entreprise, 'first_name' => 'Alice', 'last_name' => 'Exemple',
        'email' => 'alice@example.test', 'person_key' => $cle, 'discovery_source' => 'site', 'sources' => '["site"]', 'metadata' => '{}',
        'legal_basis' => 'legitimate_interest_b2b', 'created_at' => now()->subYears(4), 'updated_at' => now()->subYears(4),
    ]);
    $lire = fn (): array => WorkspaceContext::run($this->espace, fn (): array => [
        'conservation' => DernierContact::pour($this->espace, [$contact]),
        'echange' => DB::table('contacts')->where('id', $contact)->value('dernier_echange_initiative_at'),
        'entreprise' => (new DerniereSollicitation)->pourEntreprises($this->espace, [$entreprise]),
        'personne' => (new DerniereSollicitation)->pourContacts($this->espace, [$contact]),
    ]);
    $avant = $lire();

    cpmNoter($this->espace, 'contact_pris', [
        'subject_type' => 'company', 'subject_id' => $entreprise, 'contact_id' => $contact, 'person_key' => $cle,
    ]);

    expect($lire())->toBe($avant)
        ->and($avant['conservation'][$contact])->toMatchArray(['nature' => 'creation', 'ancien' => true])
        ->and($avant['entreprise'])->toBe([])->and($avant['personne'])->toBe([]);
});
