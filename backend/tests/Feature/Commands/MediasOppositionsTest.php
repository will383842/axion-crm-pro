<?php

/**
 * Les commandes `media:*` n'écrivent plus de coordonnée (site, adresse, numéro) pour une organisation, une adresse ou un numéro opposés.
 *
 * Jouées sous `axion_app` (RLS forcée), sauf `media:enrich` : planifiée sans espace, elle est aveugle sous ce rôle et doit le rester
 * (`TachesPlanifieesSansEspaceTest`). Chaque cas a son témoin non opposé et le même SIREN, libre, dans un autre espace. Données inventées.
 */

use App\Crm\Medias\OppositionsIllisibles;
use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Services\Email\MxEmailValidator;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Support\ListeSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const MOP_SIREN = '900000441';
const MOP_ADRESSE = 'opposee@titre.example';
const MOP_NUMERO = '0199000071';
const MOP_SITE = 'https://titre.example';

beforeEach(function () {
    config(['crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]);
    [$this->a, $this->b] = [mopEspace('2001-01-01'), mopEspace('2001-01-02')];
    DB::table('envoi_oppositions_registre')->insert(['workspace_id' => $this->a, 'portee' => 'organisation', 'motif' => 'test', 'auteur' => 'test',
        'empreinte' => RegistreOppositionManuel::empreinte(MOP_SIREN), 'valeur' => MOP_SIREN]);
    DB::table('opt_out')->insert([
        ['email_hash' => ListeSuppression::empreinte(MOP_ADRESSE), 'phone' => null, 'scope' => 'business', 'source' => 'test', 'created_at' => now()],
        ['email_hash' => null, 'phone' => '+33199000071', 'scope' => 'business', 'source' => 'test', 'created_at' => now()],
    ]);
});

function mopEspace(string $creeLe): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'slug' => 'mop-' . Str::lower(Str::random(8)), 'name' => 'Mop', 'settings' => '{}', 'cost_cap_eur' => 100,
        'is_active' => true, 'created_at' => $creeLe, 'updated_at' => now()]);

    return $id;
}

/** @param array<string, mixed> $colonnes */
function mopFiche(string $espace, array $colonnes = []): int
{
    return (int) DB::table('companies')->insertGetId($colonnes + ['workspace_id' => $espace, 'siren' => (string) random_int(100000000, 899999999), 'denomination' => 'Editions Exemple',
        'naf' => '5813Z', 'website' => MOP_SITE, 'email_generic' => 'contact@titre.example', 'phone' => '0199000001', 'created_at' => now(), 'updated_at' => now()]);
}

/** @param array<string, mixed> $colonnes */
function mopMedia(string $espace, array $colonnes = []): int
{
    return (int) DB::table('media')->insertGetId($colonnes + ['workspace_id' => $espace, 'name' => 'Titre Exemple', 'media_type' => 'presse_journal', 'media_family' => 'editorial',
        'source' => 'test', 'enrich_status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
}

/** Joue la commande sous le rôle de production ; rend sa sortie. */
function mopJouer(string $commande): string
{
    DB::statement('SET LOCAL ROLE axion_app');
    try {
        expect(Artisan::call($commande))->toBe(0);
    } finally {
        DB::statement('RESET ROLE');
    }

    return Artisan::output();
}

/** @return list<string|null> site, adresse, numéro */
function mopCoordonnees(int $id): array
{
    return array_values((array) DB::table('media')->where('id', $id)->first(['website', 'email', 'phone']));
}

const MOP_RIEN = [null, null, null];
const MOP_TOUT = [MOP_SITE, 'contact@titre.example', '0199000001'];

test('media:extract-from-companies : une fiche opposée ne devient pas un média', function () {
    $opposees = [mopFiche($this->a, ['siren' => MOP_SIREN]), mopFiche($this->a, ['email_generic' => MOP_ADRESSE]), mopFiche($this->a, ['phone' => '+33 1 99 00 00 71'])];
    $libres = [mopFiche($this->a), mopFiche($this->a, ['siren' => null, 'foreign_id' => 'test:1', 'country_code' => 'BE']), mopFiche($this->b, ['siren' => MOP_SIREN])];

    expect(mopJouer('media:extract-from-companies'))->toContain('écartées (opposition) : 3')
        ->and(DB::table('media')->whereIn('company_id', $opposees)->count())->toBe(0);
    foreach ($libres as $fiche) {
        expect(mopCoordonnees((int) DB::table('media')->where('company_id', $fiche)->value('id')))->toBe(MOP_TOUT);
    }
});

test('media:sync-from-companies : rien n’est hérité si le média ou sa fiche est opposé', function () {
    $opposes = [
        mopMedia($this->a, ['siren' => MOP_SIREN, 'company_id' => mopFiche($this->a)]),
        mopMedia($this->a, ['company_id' => mopFiche($this->a, ['siren' => MOP_SIREN])]),
        mopMedia($this->a, ['company_id' => mopFiche($this->a, ['email_generic' => MOP_ADRESSE])]),
        mopMedia($this->a, ['company_id' => mopFiche($this->a, ['phone' => MOP_NUMERO])]),
    ];
    $saisi = mopMedia($this->a, ['siren' => MOP_SIREN, 'email' => 'saisie@titre.example', 'company_id' => mopFiche($this->a)]);
    $libres = [mopMedia($this->a, ['company_id' => mopFiche($this->a)]), mopMedia($this->b, ['siren' => MOP_SIREN, 'company_id' => mopFiche($this->b, ['siren' => MOP_SIREN])])];

    // Chaque média écarté l'est du site ET des contacts : il n'est compté qu'une fois.
    expect(mopJouer('media:sync-from-companies'))->toContain('1 sites alignés, 1 contacts hérités, 5 écartés (opposition)')
        ->and(mopCoordonnees($saisi))->toBe([null, 'saisie@titre.example', null]);
    foreach ($opposes as $id) {
        expect(mopCoordonnees($id))->toBe(MOP_RIEN);
    }
    foreach ($libres as $id) {
        expect(mopCoordonnees($id))->toBe(MOP_TOUT);
    }
});

test('media:sync-emissions-from-parent : rien n’est hérité si l’émission, la chaîne ou leurs fiches sont opposées', function () {
    $tout = ['website' => MOP_SITE, 'email' => 'contact@titre.example', 'phone' => '0199000001'];
    $emission = fn (string $e, array $chaine = [], array $colonnes = []): int => mopMedia($e, $colonnes + ['media_type' => 'tv_emission', 'parent_media_id' => mopMedia($e, $chaine + $tout + ['media_type' => 'tv'])]);
    $fiche = mopFiche($this->a, ['siren' => MOP_SIREN]);
    $opposees = [
        $emission($this->a, [], ['siren' => MOP_SIREN]), $emission($this->a, ['siren' => MOP_SIREN]),
        $emission($this->a, [], ['company_id' => $fiche]), $emission($this->a, ['company_id' => $fiche]),
        $emission($this->a, ['email' => MOP_ADRESSE]), $emission($this->a, ['phone' => MOP_NUMERO]),
    ];
    $libres = [$emission($this->a), $emission($this->b, ['siren' => MOP_SIREN])];

    expect(mopJouer('media:sync-emissions-from-parent --dry-run'))->toContain('Hériteraient : 1 emails, 1 sites, 1 téléphones, 6 écartées (opposition)')
        ->and(mopCoordonnees($libres[0]))->toBe(MOP_RIEN)
        ->and(mopJouer('media:sync-emissions-from-parent'))->toContain('1 emails, 1 sites, 1 téléphones hérités, 6 écartées (opposition)');
    foreach ($opposees as $id) {
        expect(mopCoordonnees($id))->toBe(MOP_RIEN);
    }
    foreach ($libres as $id) {
        expect(mopCoordonnees($id))->toBe(MOP_TOUT);
    }
});

/** Les sites sont lus par un faux lecteur : `$lire` rend [adresses, numéros] d'un site. */
function mopSites(Closure $lire): void
{
    $lecteur = Mockery::mock(MentionsLegalesScraperService::class);
    $lecteur->shouldReceive('harvestFromWebsite')->andReturnUsing(static fn (string $site): array => array_combine(['emails', 'phones'], $lire($site)));
    app()->instance(MentionsLegalesScraperService::class, $lecteur);
    $mx = Mockery::mock(MxEmailValidator::class);
    $mx->shouldReceive('validate')->andReturn(['status' => 'valid']);
    app()->instance(MxEmailValidator::class, $mx);
}

test('media:enrich : ni adresse, ni numéro, ni canal d’un média ou d’une coordonnée opposés, et aucune reprise sans fin', function () {
    $m = fn (string $site, array $colonnes = [], ?string $espace = null): int => mopMedia($espace ?? $this->a, $colonnes + ['website' => $site]);
    $ids = [
        'siren.example' => $m('siren.example', ['siren' => MOP_SIREN]),
        'fiche.example' => $m('fiche.example', ['company_id' => mopFiche($this->a, ['siren' => MOP_SIREN])]),
        'connue.example' => $m('connue.example', ['email' => MOP_ADRESSE]),
        'melange.example' => $m('melange.example'),
        'libre.example' => $m('libre.example', ['socials' => json_encode(['contact_channels' => ['emails' => ['ancien@libre.example'], 'phones' => []]])]),
        'ailleurs.example' => $m('ailleurs.example', ['siren' => MOP_SIREN], $this->b),
    ];
    $lus = [];
    mopSites(function (string $site) use (&$lus): array {
        $lus[] = $site;

        return $site === 'melange.example' ? [[MOP_ADRESSE, 'presse@melange.example'], [MOP_NUMERO, '0199000003']] : [['redaction@' . $site], ['0199000002']];
    });

    expect(Artisan::call('media:enrich'))->toBe(0)->and(Artisan::output())->toContain('Médias traités : 4, enrichis (email/tél posé) : 3. Écartés (opposition) : 4.')
        // L'organisation opposée n'est pas même visitée.
        ->and($lus)->toEqualCanonicalizing(['connue.example', 'melange.example', 'libre.example', 'ailleurs.example']);
    $lire = fn (string $site): array => (array) DB::table('media')->where('id', $ids[$site])->first(['email', 'phone', 'socials']);
    $canaux = fn (string $site): ?array => json_decode((string) $lire($site)['socials'], true)['contact_channels'] ?? null;
    expect($lire('siren.example'))->toBe(['email' => null, 'phone' => null, 'socials' => null])
        ->and($lire('fiche.example'))->toBe(['email' => null, 'phone' => null, 'socials' => null])
        ->and([$lire('connue.example')['email'], $lire('connue.example')['phone'], $canaux('connue.example')])->toBe([MOP_ADRESSE, null, ['emails' => [], 'phones' => []]])
        ->and([$lire('melange.example')['email'], $lire('melange.example')['phone']])->toBe(['presse@melange.example', '0199000003'])
        ->and($canaux('melange.example'))->toBe(['emails' => ['presse@melange.example'], 'phones' => ['0199000003']])
        ->and($canaux('libre.example'))->toBe(['emails' => ['ancien@libre.example', 'redaction@libre.example'], 'phones' => ['0199000002']])
        ->and($lire('ailleurs.example')['email'])->toBe('redaction@ailleurs.example');

    $lus = [];
    expect(Artisan::call('media:enrich'))->toBe(0)->and($lus)->toBe([]);
});

test('media:enrich : une adresse saisie pendant la lecture du site est gardée', function () {
    $id = mopMedia($this->a, ['website' => 'lent.example']);
    mopSites(function () use ($id): array {
        DB::table('media')->where('id', $id)->update(['email' => 'saisie@lent.example']);

        return [['redaction@lent.example'], []];
    });

    expect(Artisan::call('media:enrich'))->toBe(0)->and(DB::table('media')->where('id', $id)->value('email'))->toBe('saisie@lent.example');
});

test('media:import-opendatasoft : le site du registre n’est pas posé sur un média dont l’organisation est opposée', function () {
    $m = fn (string $n, array $colonnes = []): int => mopMedia($this->a, $colonnes + ['source' => 'spel', 'cppap_number' => $n, 'name' => 'Ancien nom']);
    $opposes = [$m('0001 W 1', ['siren' => MOP_SIREN]), $m('0002 W 2', ['company_id' => mopFiche($this->a, ['siren' => MOP_SIREN])])];
    $libre = $m('0003 W 3');
    Http::fake(['*' => Http::response(array_map(fn (string $n): array => ['service' => 'Titre Exemple', 'numero_cppap' => $n, 'url' => MOP_SITE], ['0001 W 1', '0002 W 2', '0003 W 3', '0004 W 4']))]);

    expect(mopJouer('media:import-opendatasoft spel'))->toContain('1 creees, 3 mises a jour')->toContain('2 sites non poses (opposition)');
    foreach ($opposes as $id) {
        expect(mopCoordonnees($id))->toBe(MOP_RIEN)->and(DB::table('media')->where('id', $id)->value('name'))->toBe('Titre Exemple');
    }
    expect(mopCoordonnees($libre)[0])->toBe(MOP_SITE)->and(DB::table('media')->where('cppap_number', '0004 W 4')->value('website'))->toBe(MOP_SITE);
});

test('media:import-blogs : un blog dont le SIREN connu est opposé n’est pas importé', function () {
    $fichier = (string) tempnam(sys_get_temp_dir(), 'mop');
    file_put_contents($fichier, json_encode([['name' => 'Blog A', 'website' => 'https://a.example', 'siren' => '900 000 441'], ['name' => 'Blog B', 'website' => 'https://b.example', 'siren' => '900000458'],
        ['name' => 'Blog C', 'website' => 'https://c.example']]));

    expect(mopJouer("media:import-blogs --file={$fichier}"))->toContain('Blogs importés : 2, ignorés (déjà présents/invalides) : 0, écartés (opposition) : 1.')
        ->and(DB::table('media')->where('workspace_id', $this->a)->orderBy('website')->pluck('website')->all())->toBe(['https://b.example', 'https://c.example']);
    mopJouer("media:import-blogs --file={$fichier} --workspace={$this->b}");
    expect(DB::table('media')->where('workspace_id', $this->b)->count())->toBe(3);
    unlink($fichier);
});

test('registre illisible : rien n’est écrit, et la commande échoue en le disant', function (string $commande) {
    $fiche = mopFiche($this->a);
    mopMedia($this->a, ['company_id' => $fiche]);
    mopMedia($this->a, ['media_type' => 'tv_emission', 'parent_media_id' => mopMedia($this->a, ['email' => 'contact@chaine.example', 'website' => 'chaine.example'])]);
    mopMedia($this->a, ['source' => 'spel', 'cppap_number' => '0001 W 1']);
    mopSites(static fn (): array => [['redaction@chaine.example'], []]);
    Http::fake(['*' => Http::response([['service' => 'Autre nom', 'numero_cppap' => '0001 W 1', 'url' => MOP_SITE]])]);
    $fichier = (string) tempnam(sys_get_temp_dir(), 'mop');
    file_put_contents($fichier, json_encode([['name' => 'Blog B', 'website' => 'https://b.example', 'siren' => '900000458']]));
    $photo = fn (): string => (string) json_encode(DB::table('media')->orderBy('id')->get());
    $avant = $photo();
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_contains($sql, 'envoi_oppositions_registre')) {
            throw new PDOException('panne ' . MOP_ADRESSE);
        }
    });

    // Le message ne répète pas celui de la base, qui peut porter une adresse.
    expect(fn () => Artisan::call(str_replace('FICHIER', $fichier, $commande)))->toThrow(OppositionsIllisibles::class, 'Oppositions illisibles (PDOException) : arrêt')
        ->and($photo())->toBe($avant);
    unlink($fichier);
})->with(['media:extract-from-companies', 'media:sync-from-companies', 'media:sync-emissions-from-parent', 'media:enrich', 'media:import-opendatasoft spel', 'media:import-blogs --file=FICHIER']);

test('copies ensemblistes : une seule lecture du registre par lot, quel que soit le nombre de médias', function () {
    $lectures = function (int $medias): int {
        foreach (range(1, $medias) as $i) {
            mopMedia($this->a, ['company_id' => mopFiche($this->a, ['phone' => null])]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        mopJouer('media:sync-from-companies');

        return count(array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], '"envoi_oppositions_registre"')));
    };

    expect($lectures(1))->toBe(1)->and($lectures(8))->toBe(1);
});
