<?php

/**
 * Les commandes d'écriture dans `media`, jouées SOUS LE RÔLE DE PRODUCTION (`axion_app`, RLS forcée).
 *
 * Sans espace courant, PostgreSQL refuse l'INSERT (42501) et rend les UPDATE muets (0 ligne, code 0). Les autres
 * tests tournent sous le propriétaire, qui contourne la RLS : ils ne voient pas ce défaut. Les commandes sont
 * lancées avec la ligne exacte du planificateur, sans `--workspace`. Réseau simulé, données inventées, semées et
 * retirées par le propriétaire.
 */

use App\Services\Email\MxEmailValidator;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** Les imports planifiés, tels qu'écrits dans `routes/console.php`. */
const MRLS_IMPORTS_PLANIFIES = [
    'media:import-opendatasoft cppap', 'media:import-opendatasoft spel', 'media:import-opendatasoft agences',
    'media:import-emissions-wikidata', 'media:import-arcom', 'media:import-blogs',
];

function mrlsProprio(): Connection
{
    return DB::connection('pgsql_owner');
}

/** Un espace factice ; le plus ancien de la base est celui que visent les imports sans `--workspace`. */
function mrlsEspace(string $creeLe): string
{
    $id = (string) Str::uuid();
    mrlsProprio()->table('workspaces')->insert(['id' => $id, 'slug' => 'mrls-' . Str::lower(Str::random(8)), 'name' => 'Mrls',
        'settings' => '{}', 'cost_cap_eur' => 100, 'is_active' => true, 'created_at' => $creeLe, 'updated_at' => now()]);

    return $id;
}

/** @param array<string, mixed> $colonnes */
function mrlsMedia(string $espace, array $colonnes): int
{
    return (int) mrlsProprio()->table('media')->insertGetId($colonnes + ['workspace_id' => $espace, 'name' => 'Titre Exemple', 'media_type' => 'presse_journal',
        'media_family' => 'editorial', 'source' => 'test', 'enrich_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
}

/** @param array<string, mixed> $colonnes */
function mrlsEntreprise(string $espace, array $colonnes): int
{
    return (int) mrlsProprio()->table('companies')->insertGetId($colonnes + ['workspace_id' => $espace, 'siren' => (string) random_int(100000000, 999999999),
        'denomination' => 'Editions Exemple', 'created_at' => now(), 'updated_at' => now()]);
}

/** Joue la commande sous `axion_app`, sans aucun espace posé au départ, et vérifie qu'elle n'en laisse aucun. */
function mrlsJouer(string $commande): int
{
    $precedente = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_app');
    try {
        WorkspaceContext::clear();
        expect(DB::selectOne('SELECT current_user AS u')->u)->toBe('axion_app');
        $code = Artisan::call($commande);
        expect(WorkspaceContext::current())->toBeNull();

        return $code;
    } finally {
        WorkspaceContext::clear();
        DB::setDefaultConnection($precedente);
    }
}

function mrlsXlsx(): string
{
    $ligne = static fn (array $v): string => '<row>' . implode('', array_map(
        static fn (string $t, int $i): string => '<c r="' . chr(65 + $i) . '1" t="inlineStr"><is><t>' . $t . '</t></is></c>',
        $v,
        array_keys($v),
    )) . '</row>';
    $chemin = (string) tempnam(sys_get_temp_dir(), 'mrls');
    $zip = new ZipArchive;
    $zip->open($chemin, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet><sheetData>'
        . $ligne(['Nom', 'Nature', 'Categorie', 'Denomination', 'Forme', 'Adresse', 'CP', 'Commune', 'Pays'])
        . $ligne(['Radio Exemple', 'Radio', 'A', 'Radio Exemple', 'Association', '1 rue Exemple', '38000', 'Grenoble', 'France']) . '</sheetData></worksheet>');
    $zip->close();
    $octets = (string) file_get_contents($chemin);
    unlink($chemin);

    return $octets;
}

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]); // exigée pour comparer un numéro aux oppositions
    $this->a = mrlsEspace('2001-01-01 00:00:00');
    $this->b = mrlsEspace('2001-01-02 00:00:00');
    $xlsx = mrlsXlsx();
    Http::fake(function (Request $q) use ($xlsx) {
        $requete = (string) ($q->data()['query'] ?? '');
        $sparql = static fn (array $lignes) => Http::response(['results' => ['bindings' => $lignes]]);

        return match (true) {
            str_contains($requete, 'P582') => $sparql([]),
            str_contains($requete, 'wd:Q15416 ') && str_contains($requete, 'OFFSET 0') => $sparql([['prog' => ['value' => 'http://www.wikidata.org/entity/Q900001'],
                'progLabel' => ['value' => 'Emission Exemple'], 'broadcasterLabel' => ['value' => 'Chaine Exemple'],
                'person' => ['value' => 'http://www.wikidata.org/entity/Q900002'], 'personLabel' => ['value' => 'Alix Exemple'], 'role' => ['value' => 'présentateur']]]),
            str_contains($requete, 'SELECT') => $sparql([]),
            str_contains($q->url(), 'culture.gouv') => Http::response([[
                'titre' => 'Journal Exemple', 'service' => 'Journal Exemple', 'identification_denomination_sociale' => 'Agence Exemple',
                'editeur' => 'Editions Exemple', 'departement' => '38', 'ndeg_cppap' => '1234 W 56789', 'numero_cppap' => '1234 W 56789',
            ]]),
            default => Http::response($xlsx),
        };
    });
});

afterEach(function () {
    $o = mrlsProprio();
    foreach (['journalists', 'media', 'companies'] as $table) {
        $o->table($table)->whereIn('workspace_id', [$this->a, $this->b])->delete();
    }
    $o->table('workspaces')->whereIn('id', [$this->a, $this->b])->delete();
    DB::connection('pgsql_app')->disconnect();
    $o->disconnect();
});

test('chaque import de médias planifié est couvert ici', function () {
    $planifies = collect(app(Schedule::class)->events())->map(static fn ($e): string => (string) $e->command)
        ->filter(static fn (string $c): bool => str_contains($c, 'media:import-'))
        ->map(static fn (string $c): string => Str::after($c, "'artisan' "))->sort()->values()->all();

    expect($planifies)->toEqualCanonicalizing(MRLS_IMPORTS_PLANIFIES);
});

test('import planifié sous axion_app : les médias sont écrits dans l\'espace visé, et là seulement', function (string $commande) {
    expect(mrlsJouer($commande))->toBe(0)
        ->and(mrlsProprio()->table('media')->where('workspace_id', $this->a)->count())->toBeGreaterThan(0)
        ->and(mrlsProprio()->table('media')->where('workspace_id', $this->b)->count())->toBe(0);
})->with(MRLS_IMPORTS_PLANIFIES);

test('import sous axion_app avec --workspace : l\'espace demandé est servi', function () {
    expect(mrlsJouer('media:import-blogs --workspace=' . $this->b))->toBe(0)
        ->and(mrlsProprio()->table('media')->where('workspace_id', $this->a)->count())->toBe(0)
        ->and(mrlsProprio()->table('media')->where('workspace_id', $this->b)->count())->toBeGreaterThan(0);
});

test('media:import-press-kit (non planifié) sous axion_app : médias et présentateurs sont écrits', function () {
    $this->mock(MxEmailValidator::class)->shouldReceive('quickStatus')->andReturn('verified');

    expect(mrlsJouer('media:import-press-kit'))->toBe(0)
        ->and(mrlsProprio()->table('media')->where('workspace_id', $this->a)->count())->toBeGreaterThan(0)
        ->and(mrlsProprio()->table('journalists')->where('workspace_id', $this->a)->count())->toBeGreaterThan(0);
});

test('media:tag-emissions-status sous axion_app : l\'émission est contrôlée', function () {
    $id = mrlsMedia($this->a, ['media_type' => 'tv_emission', 'socials' => json_encode(['wikidata_id' => 'Q900001'])]);

    expect(mrlsJouer('media:tag-emissions-status --limit=20000'))->toBe(0)
        ->and((string) mrlsProprio()->table('media')->where('id', $id)->value('socials'))->toContain('wikidata_status_checked_at');
});

test('traitement de tous les espaces sous axion_app : chaque espace est servi avec ses propres données', function (string $commande, Closure $semer, Closure $lire) {
    $ids = [$this->a => $semer($this->a), $this->b => $semer($this->b)];

    expect(mrlsJouer($commande))->toBe(0);
    foreach ($ids as $espace => $id) {
        expect($lire($espace, $id))->toBeTrue();
    }
})->with([
    'media:extract-from-companies' => ['media:extract-from-companies',
        fn (string $e): int => mrlsEntreprise($e, ['naf' => '5813Z']),
        fn (string $e, int $id): bool => mrlsProprio()->table('media')->where('workspace_id', $e)->where('company_id', $id)->count() === 1],
    'media:sync-from-companies' => ['media:sync-from-companies',
        fn (string $e): int => mrlsMedia($e, ['company_id' => mrlsEntreprise($e, ['website' => 'https://editions.example', 'phone' => '+33100000000'])]),
        fn (string $e, int $id): bool => mrlsProprio()->table('media')->where('id', $id)->where('website', 'https://editions.example')->whereNotNull('phone')->exists()],
    'media:sync-emissions-from-parent' => ['media:sync-emissions-from-parent',
        fn (string $e): int => mrlsMedia($e, ['media_type' => 'tv_emission', 'parent_media_id' => mrlsMedia($e, ['media_type' => 'tv', 'email' => 'redaction@chaine.example'])]),
        fn (string $e, int $id): bool => mrlsProprio()->table('media')->where('id', $id)->value('email') === 'redaction@chaine.example'],
    'media:score-confidence' => ['media:score-confidence',
        fn (string $e): int => mrlsMedia($e, ['email' => 'redaction@titre.example', 'website' => 'https://titre.example']),
        fn (string $e, int $id): bool => mrlsProprio()->table('media')->where('id', $id)->value('email_confidence') === 'A'],
    'media:link-emissions-to-channels' => ['media:link-emissions-to-channels',
        function (string $e): int {
            mrlsMedia($e, ['name' => 'Chaine Exemple', 'media_type' => 'tv']);

            return mrlsMedia($e, ['media_type' => 'tv_emission', 'socials' => json_encode(['broadcaster' => 'Chaine Exemple'])]);
        },
        fn (string $e, int $id): bool => mrlsProprio()->table('media')->where('id', $id)->whereNotNull('parent_media_id')->exists()],
]);
