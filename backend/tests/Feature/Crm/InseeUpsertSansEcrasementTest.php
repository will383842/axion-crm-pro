<?php

/**
 * UNE COLLECTE INSEE N'EFFACE RIEN sur une fiche déjà connue : `metadata`
 * fusionné, jamais une valeur remplacée par du vide, retouches manuelles et
 * fiches protégées gardées. Fixtures FICTIVES : SIREN 94xxxxxxx, noms « ZZ ».
 */

use App\Contracts\InseeClient;
use App\Crm\FichesProtegees;
use App\Data\Sources\InseeCompanyData;
use App\Jobs\LaunchZoneScrapingJob;
use App\Models\Company;
use App\Models\Workspace;
use App\Services\FranceTravail\FranceTravailDiscoveryClient;
use App\Services\Waterfall\WaterfallOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->espace = (string) Str::uuid();
    Workspace::create(['id' => $this->espace, 'slug' => 'zz-upsert-' . Str::random(6), 'name' => 'ZZ upsert']);
});

/** @param  array<string, mixed>  $attrs */
function iuFiche(string $espace, string $siren, array $attrs = []): int
{
    return (int) DB::table('companies')->insertGetId(array_merge([
        'workspace_id' => $espace, 'siren' => $siren, 'denomination' => 'ZZ Ancienne', 'naf' => '47.73Z',
        'legal_form' => '5499', 'effectif_range' => '12', 'size_category' => 'pme', 'sector_main' => 'sante',
        'naf_nomenclature' => 'naf_rev2', 'naf_rev2' => '47.73Z', 'enseigne' => 'ZZ Enseigne',
        'siret' => $siren . '00011', 'address' => '1 RUE FICTIVE', 'postcode' => '38000', 'city' => 'ZZVILLE',
        'city_name' => 'ZZVILLE', 'insee' => '38185', 'department_code' => '38', 'region_code' => '84',
        'discovery_source' => 'finess', 'created_at' => now(), 'updated_at' => now(),
    ], $attrs));
}

function iuInsee(InseeCompanyData ...$donnees): void
{
    app()->instance(InseeClient::class, new class($donnees) implements InseeClient
    {
        /** @param  array<int, InseeCompanyData>  $donnees */
        public function __construct(private array $donnees) {}

        public function fetchBySiren(string $siren): ?InseeCompanyData
        {
            return collect($this->donnees)->firstWhere('siren', $siren);
        }

        public function searchByCriteria(array $criteria): array
        {
            return $this->donnees;
        }

        public function iterateByCriteria(array $criteria): Generator
        {
            yield from $this->donnees;
        }
    });
}

function iuCollecter(string $espace): void
{
    expect(Artisan::call('prospection:collect', ['department' => '38', '--workspace' => $espace, '--req-delay' => 0]))->toBe(0);
}

/** @return array<string, mixed> */
function iuLire(int $id): array
{
    $ligne = (array) DB::table('companies')->where('id', $id)->first();
    $ligne['metadata'] = json_decode((string) $ligne['metadata'], true);

    return $ligne;
}

function iuComplete(string $siren): InseeCompanyData
{
    return new InseeCompanyData(
        siren: $siren,
        denomination: 'ZZ Nouvelle',
        naf: '62.01Z',
        legalForm: '5710',
        effectifRange: '52',
        address: '2 AVENUE FICTIVE',
        postcode: '38100',
        city: 'ZZBOURG',
        insee: '38200',
        raw: ['siret' => $siren . '00029', 'uniteLegale' => ['categorieEntreprise' => 'GE']],
    );
}

test('metadata est fusionne cle par cle : les cles des autres traitements restent', function () {
    $id = iuFiche($this->espace, '940000001', ['metadata' => json_encode([
        'type_etablissement' => 'non_officine', 'ecartee_motif' => 'zz', 'groupement' => 'ZZ', 'finess_categorie' => '101',
        'categorie_entreprise' => 'PME', 'sigle' => 'ZZS',
    ])]);
    iuInsee(iuComplete('940000001'));
    iuCollecter($this->espace);

    expect(iuLire($id)['metadata'])->toEqual([
        'type_etablissement' => 'non_officine', 'ecartee_motif' => 'zz', 'groupement' => 'ZZ', 'finess_categorie' => '101',
        'categorie_entreprise' => 'GE', 'sigle' => 'ZZS', 'siret' => '94000000100029',
    ]);
});

test('une metadata nulle ou qui n est pas un objet recoit les cles INSEE', function (?string $avant) {
    $id = iuFiche($this->espace, '940000002', $avant === null ? [] : ['metadata' => $avant]);
    iuInsee(iuComplete('940000002'));
    iuCollecter($this->espace);

    expect(iuLire($id)['metadata'])->toEqual(['siret' => '94000000200029', 'categorie_entreprise' => 'GE']);
})->with([null, '[]', 'null']);

test('aucune valeur connue n est remplacee par du vide, classement compris', function (?string $vide) {
    $id = iuFiche($this->espace, '940000003');
    $avant = iuLire($id);
    iuInsee(new InseeCompanyData(
        siren: '940000003',
        denomination: '',
        naf: $vide,
        legalForm: $vide,
        effectifRange: $vide,
        address: $vide,
        postcode: $vide,
        city: $vide,
        insee: $vide,
    ));
    iuCollecter($this->espace);

    unset($avant['updated_at'], $avant['metadata']);
    expect(iuLire($id))->toMatchArray($avant);
})->with([null, '']);

test('temoin : une donnee INSEE renseignee met bien la fiche a jour, sans toucher sa provenance', function () {
    $id = iuFiche($this->espace, '940000004');
    iuInsee(iuComplete('940000004'));
    iuCollecter($this->espace);

    expect(iuLire($id))->toMatchArray([
        'denomination' => 'ZZ Nouvelle', 'naf' => '62.01Z', 'naf_rev2' => '62.01Z', 'legal_form' => '5710',
        'effectif_range' => '52', 'size_category' => 'grand_groupe', 'sector_main' => 'numerique_telecoms',
        'address' => '2 AVENUE FICTIVE', 'postcode' => '38100', 'city' => 'ZZBOURG', 'city_name' => 'ZZBOURG',
        'insee' => '38200', 'siret' => '94000000400029', 'enseigne' => 'ZZ Enseigne', 'discovery_source' => 'finess',
    ]);
});

test('une adresse INSEE sans rue ne se melange pas a l adresse connue, mais comble une fiche sans adresse', function () {
    $connue = iuFiche($this->espace, '940000005');
    $vide = iuFiche($this->espace, '940000006', ['address' => null, 'postcode' => null, 'city' => '', 'city_name' => null]);
    iuInsee(...array_map(static fn (string $s) => new InseeCompanyData(siren: $s, postcode: '38100', city: 'ZZBOURG', insee: '38200'), ['940000005', '940000006']));
    iuCollecter($this->espace);

    expect(iuLire($connue))->toMatchArray(['address' => '1 RUE FICTIVE', 'postcode' => '38000', 'city' => 'ZZVILLE', 'insee' => '38185'])
        ->and(iuLire($vide))->toMatchArray(['address' => null, 'postcode' => '38100', 'city' => 'ZZBOURG', 'city_name' => 'ZZBOURG', 'insee' => '38200']);
});

test('une retouche manuelle ou declaree est gardee, le reste de la fiche suit', function () {
    $id = iuFiche($this->espace, '940000007', ['field_origins' => json_encode([
        'denomination' => 'manual', 'postcode' => 'declared', 'legal_form' => 'collected',
    ])]);
    iuInsee(iuComplete('940000007'));
    iuCollecter($this->espace);

    expect(iuLire($id))->toMatchArray([
        'denomination' => 'ZZ Ancienne', 'legal_form' => '5710',
        // L'adresse forme un tout : un seul de ses champs corrigé la garde entière.
        'address' => '1 RUE FICTIVE', 'postcode' => '38000', 'city' => 'ZZVILLE',
    ]);
});

test('une fiche protegee n est pas touchee, sa voisine du meme lot l est', function (string $slug) {
    $protegee = iuFiche($this->espace, '940000008');
    $voisine = iuFiche($this->espace, '940000009');
    $tag = (int) DB::table('tags')->insertGetId([
        'workspace_id' => $this->espace, 'slug' => $slug, 'name' => $slug, 'category' => 'custom', 'kind' => 'auto',
        'rules' => '[]', 'is_locked' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('company_tag')->insert([
        'company_id' => $protegee, 'tag_id' => $tag, 'workspace_id' => $this->espace, 'assigned_at' => now(), 'assigned_by' => 'auto-rule',
    ]);
    $avant = iuLire($protegee);
    iuInsee(iuComplete('940000008'), iuComplete('940000009'));
    iuCollecter($this->espace);

    expect(iuLire($protegee))->toEqual($avant)
        ->and(iuLire($voisine)['denomination'])->toBe('ZZ Nouvelle');

    // Même règle pour la découverte par zone.
    (new LaunchZoneScrapingJob($this->espace, '38', null, 'tpe', 10, enrich: false))
        ->handle(app(InseeClient::class), app(FranceTravailDiscoveryClient::class));
    expect(iuLire($protegee))->toEqual($avant);
})->with(FichesProtegees::TAGS);

test('l ecriture reste en lot : le nombre de requetes ne depend pas du nombre de fiches', function () {
    $compter = function (int $n, int $base): int {
        $donnees = [];
        for ($i = 0; $i < $n; $i++) {
            iuFiche($this->espace, (string) ($base + $i));
            $donnees[] = iuComplete((string) ($base + $i));
        }
        iuInsee(...$donnees);
        DB::flushQueryLog();
        DB::enableQueryLog();
        iuCollecter($this->espace);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($compter(60, 941000100))->toBe($compter(2, 941000000));
});

test('la decouverte par zone ne vide ni ne reclasse une fiche connue', function () {
    $id = iuFiche($this->espace, '940000010', ['field_origins' => json_encode(['denomination' => 'manual'])]);
    $avant = iuLire($id);
    iuInsee(new InseeCompanyData(siren: '940000010', denomination: 'ZZ Nouvelle', legalForm: '5710'));

    (new LaunchZoneScrapingJob($this->espace, '69', '62.01Z', null, 10, enrich: false))
        ->handle(app(InseeClient::class), app(FranceTravailDiscoveryClient::class));

    unset($avant['updated_at']);
    expect(iuLire($id))->toMatchArray(['legal_form' => '5710'] + $avant);
});

test('l etape INSEE de l enrichissement garde les retouches et ne vide rien', function () {
    $id = iuFiche($this->espace, '940000011', ['field_origins' => json_encode(['naf' => 'manual'])]);
    iuInsee(new InseeCompanyData(siren: '940000011', denomination: '', naf: '62.01Z', legalForm: '5710'));

    $etape = new ReflectionMethod(WaterfallOrchestrator::class, 'step1_insee');
    $etape->invoke(app(WaterfallOrchestrator::class), Company::withoutGlobalScopes()->findOrFail($id));

    expect(iuLire($id))->toMatchArray([
        'denomination' => 'ZZ Ancienne', 'naf' => '47.73Z', 'legal_form' => '5710', 'effectif_range' => '12',
    ]);
});
