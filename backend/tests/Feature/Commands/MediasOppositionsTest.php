<?php

/**
 * Les commandes `media:*` n'écrivent plus de coordonnée (site, adresse, numéro) pour une organisation, une adresse ou un numéro opposés.
 *
 * Jouées sous `axion_app` (RLS forcée), sauf `media:enrich` : planifiée sans espace, elle est aveugle sous ce rôle et doit le rester
 * (`TachesPlanifieesSansEspaceTest`). Chaque cas a son témoin non opposé et le même SIREN, libre, dans un autre espace. Données inventées.
 */

use App\Envoi\Conformite\RegistreOppositionManuel;
use App\Exceptions\OppositionsIllisibles;
use App\Services\Domain\DomainFinderService;
use App\Services\Email\MxEmailValidator;
use App\Services\Legal\MentionsLegalesScraperService;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
    mopMx();
    mopDevinette();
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
})->with(['media:enrich', 'media:import-opendatasoft spel', 'media:import-blogs --file=FICHIER', 'media:find-websites', 'media:generate-redaction-emails', 'media:import-press-kit']);

test('un espace en échec : rien n’y est écrit, les autres sont servis, et la commande sort en échec', function (string $commande, Closure $semer) {
    $ids = [$semer($this->a), $semer($this->b)];
    $a = $this->a;
    DB::connection()->beforeExecuting(function (string $sql) use ($a): void {
        if (str_contains($sql, 'envoi_oppositions_registre') && WorkspaceContext::current() === $a) {
            throw new PDOException('panne ' . MOP_ADRESSE);
        }
    });
    $journal = Log::spy();

    expect(Artisan::call($commande))->toBe(1)
        ->and(DB::table('media')->where('workspace_id', $this->a)->where('website', MOP_SITE)->where('id', '<>', $ids[0]['source'] ?? 0)->count())->toBe(0)
        ->and(DB::table('media')->where('workspace_id', $this->b)->where('website', MOP_SITE)->where('id', '<>', $ids[1]['source'] ?? 0)->count())->toBe(1);
    // Ni adresse, ni numéro, ni nom : l'espace et le type d'erreur.
    $journal->shouldHaveReceived('error')->once()->withArgs(fn (string $m, array $c): bool => $c === ['workspace_id' => $a, 'exception' => OppositionsIllisibles::class] && ! str_contains($m, '@'));
})->with([
    'media:extract-from-companies' => ['media:extract-from-companies', fn (string $e): array => ['fiche' => mopFiche($e)]],
    'media:sync-from-companies' => ['media:sync-from-companies', fn (string $e): array => ['media' => mopMedia($e, ['company_id' => mopFiche($e)])]],
    'media:sync-emissions-from-parent' => ['media:sync-emissions-from-parent', function (string $e): array {
        $chaine = mopMedia($e, ['media_type' => 'tv', 'website' => MOP_SITE]);
        mopMedia($e, ['media_type' => 'tv_emission', 'parent_media_id' => $chaine]);

        return ['source' => $chaine];
    }],
]);

test('copies ensemblistes : deux lectures du registre par lot (avant d’écrire, avant de valider), quel que soit le nombre de médias', function () {
    $lectures = function (int $medias): int {
        foreach (range(1, $medias) as $i) {
            mopMedia($this->a, ['company_id' => mopFiche($this->a, ['phone' => null])]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        mopJouer('media:sync-from-companies');

        return count(array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], '"envoi_oppositions_registre"')));
    };

    expect($lectures(1))->toBe(2)->and($lectures(8))->toBe(2);
});

/** Joue `$geste` une seule fois, juste avant la première écriture de cet espace dans `media` : après la lecture du lot. */
function mopAvantEcriture(string $espace, Closure $geste): void
{
    $fait = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$fait, $espace, $geste): void {
        if (! $fait && WorkspaceContext::current() === $espace && preg_match('/^\s*(UPDATE|INSERT INTO)\s+"?media"?\b/i', $sql) === 1) {
            $fait = true;
            $geste();
        }
    });
}

/** Un refus arrivé en cours de route, par une autre adresse et un autre numéro que ceux du début. */
function mopRefusTardif(): void
{
    DB::table('opt_out')->insert([
        ['email_hash' => ListeSuppression::empreinte('tardive@titre.example'), 'phone' => null, 'scope' => 'business', 'source' => 'test', 'created_at' => now()],
        ['email_hash' => null, 'phone' => '+33199000072', 'scope' => 'business', 'source' => 'test', 'created_at' => now()],
    ]);
}

test('une adresse ou un numéro opposés entre la lecture du lot et l’écriture : rien n’est gardé, les autres sont servis', function (string $commande, Closure $semer, string $bilan) {
    [$adresse, $numero, $libre] = [$semer($this->a, ['email' => 'tardive@titre.example']), $semer($this->a, ['phone' => '0199000072']), $semer($this->a, [])];
    mopAvantEcriture($this->a, mopRefusTardif(...));

    expect(Artisan::call($commande))->toBe(0)->and(Artisan::output())->toContain($bilan)
        ->and($adresse())->toBe(MOP_RIEN)->and($numero())->toBe(MOP_RIEN)->and($libre())->toBe(MOP_TOUT);
})->with([
    'media:extract-from-companies' => ['media:extract-from-companies', function (string $e, array $c): Closure {
        $fiche = mopFiche($e, array_filter(['email_generic' => $c['email'] ?? null, 'phone' => $c['phone'] ?? null]));

        return fn (): array => array_values((array) (DB::table('media')->where('company_id', $fiche)->first(['website', 'email', 'phone']) ?? MOP_RIEN));
    }, '1 médias extraits/ajoutés, écartées (opposition) : 2.'],
    'media:sync-from-companies' => ['media:sync-from-companies', function (string $e, array $c): Closure {
        $id = mopMedia($e, ['company_id' => mopFiche($e, array_filter(['email_generic' => $c['email'] ?? null, 'phone' => $c['phone'] ?? null]))]);

        return fn (): array => mopCoordonnees($id);
    }, '1 sites alignés, 1 contacts hérités, 2 écartés (opposition)'],
    'media:sync-emissions-from-parent' => ['media:sync-emissions-from-parent', function (string $e, array $c): Closure {
        $chaine = mopMedia($e, $c + ['media_type' => 'tv', 'website' => MOP_SITE, 'email' => 'contact@titre.example', 'phone' => '0199000001']);
        $id = mopMedia($e, ['media_type' => 'tv_emission', 'parent_media_id' => $chaine]);

        return fn (): array => mopCoordonnees($id);
    }, '1 emails, 1 sites, 1 téléphones hérités, 2 écartées (opposition)'],
]);

test('copies ensemblistes : plus de 500 candidats, tous servis, l’opposé seul écarté', function () {
    $fiche = mopFiche($this->a, ['phone' => null]);
    $ligne = ['workspace_id' => $this->a, 'name' => 'Titre Exemple', 'media_type' => 'presse_journal', 'media_family' => 'editorial', 'source' => 'test', 'enrich_status' => 'pending', 'company_id' => $fiche];
    DB::table('media')->insert(array_fill(0, 1001, $ligne));
    $oppose = mopMedia($this->a, ['company_id' => $fiche, 'siren' => MOP_SIREN]);

    expect(mopJouer('media:sync-from-companies'))->toContain('1001 sites alignés, 1001 contacts hérités, 1 écartés (opposition)')
        ->and(mopCoordonnees($oppose))->toBe(MOP_RIEN)
        ->and(DB::table('media')->where('company_id', $fiche)->where('website', MOP_SITE)->count())->toBe(1001);
});

test('media:enrich : le numéro d’un journaliste non opposé n’est pas compté comme une opposition', function () {
    $journaliste = fn (string $tel, array $c = []): bool => DB::table('journalists')->insert($c + ['workspace_id' => $this->a, 'last_name' => 'Exemple', 'phone' => $tel, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
    $journaliste('01 99 00 00 05', ['opt_out' => false]);
    $journaliste('01 99 00 00 06', ['opt_out' => true]);
    $ids = array_map(fn (string $s): int => mopMedia($this->a, ['website' => $s]), ['personne.example', 'refus.example', 'libre.example']);
    mopSites(static fn (string $site): array => [[], [['personne.example' => '0199000005', 'refus.example' => '0199000006', 'libre.example' => '0199000007'][$site]]]);

    expect(Artisan::call('media:enrich'))->toBe(0)
        ->and(Artisan::output())->toContain('Écartés (opposition) : 1. Numéro d’une personne connue, non posé : 1.')
        ->and(array_map(static fn (int $id): ?string => mopCoordonnees($id)[2], $ids))->toBe([null, null, '0199000007']);
});

/** La devinette de site, simulée ; `$pendant` joue pendant qu'elle cherche. */
function mopDevinette(?Closure $pendant = null): void
{
    $devin = Mockery::mock(DomainFinderService::class);
    $devin->shouldReceive('guessDomainsBatch')->andReturnUsing(static function ($medias) use ($pendant): array {
        $pendant === null ?: $pendant($medias);

        return $medias->mapWithKeys(static fn ($m): array => [$m->id => MOP_SITE])->all();
    });
    app()->instance(DomainFinderService::class, $devin);
}

test('media:find-websites : aucun site pour un média opposé, ni cherché ni posé, et une saisie est gardée', function () {
    $m = fn (array $c = [], ?string $e = null): int => mopMedia($e ?? $this->a, $c + ['website_status' => 'pending']);
    $provisoire = mopFiche($this->a, ['siren' => MOP_SIREN, 'foreign_id' => 'media:1']);
    $opposes = [$m(['siren' => MOP_SIREN]), $m(['company_id' => $provisoire]), $m(['email' => MOP_ADRESSE]), $m(['phone' => MOP_NUMERO])];
    [$tardif, $saisi, $libre, $ailleurs] = [$m(['email' => 'tardive@titre.example']), $m(), $m(), $m(['siren' => MOP_SIREN], $this->b)];
    $cherches = [];
    mopDevinette(function ($medias) use (&$cherches, $saisi): void {
        $cherches = [...$cherches, ...$medias->pluck('id')->all()];
        DB::statement("UPDATE media SET website = 'https://saisi.example' WHERE id = ?", [$saisi]);
        mopRefusTardif();
    });

    expect(Artisan::call('media:find-websites'))->toBe(0)->and(Artisan::output())->toContain('2 sites trouvés')->toContain('5 écartés (opposition)')
        ->and($cherches)->toEqualCanonicalizing([$tardif, $saisi, $libre, $ailleurs])
        ->and(mopCoordonnees($saisi)[0])->toBe('https://saisi.example')
        ->and(mopCoordonnees($libre)[0])->toBe(MOP_SITE)->and(mopCoordonnees($ailleurs)[0])->toBe(MOP_SITE);
    foreach ([...$opposes, $tardif] as $id) {
        expect(mopCoordonnees($id)[0])->toBeNull()->and(DB::table('media')->where('id', $id)->value('website_status'))->toBe('pending');
    }
});

/** Tout domaine répond ; `$pendant` joue pendant la vérification d'une adresse. */
function mopMx(?Closure $pendant = null): void
{
    $mx = Mockery::mock(MxEmailValidator::class);
    $mx->shouldReceive('resolveMxRecords')->andReturn(['mx.example']);
    $mx->shouldReceive('validate')->andReturnUsing(static function (string $a) use ($pendant): array {
        $pendant === null ?: $pendant($a);

        return ['status' => 'verified', 'email' => $a];
    });
    $mx->shouldReceive('quickStatus')->andReturn('verified');
    app()->instance(MxEmailValidator::class, $mx);
}

test('media:generate-redaction-emails : aucune adresse pour un média opposé, ni adresse opposée, et une saisie est gardée', function () {
    $m = fn (string $site, array $c = [], ?string $e = null): int => mopMedia($e ?? $this->a, $c + ['website' => 'https://' . $site, 'website_status' => 'found']);
    $oppose = static fn (string $a): bool => DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte($a), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    $oppose('redaction@refus.example');
    DB::table('journalists')->insert(['workspace_id' => $this->a, 'last_name' => 'Exemple', 'email' => 'redaction@journaliste.example', 'opt_out' => true, 'source' => 'test', 'created_at' => now(), 'updated_at' => now()]);
    $opposes = [$m('a.example', ['siren' => MOP_SIREN]), $m('b.example', ['company_id' => mopFiche($this->a, ['siren' => MOP_SIREN])]), $m('c.example', ['phone' => MOP_NUMERO]),
        $m('d.example', ['company_id' => mopFiche($this->a, ['email_generic' => MOP_ADRESSE])]), $m('refus.example'), $m('journaliste.example'), $m('tardif.example')];
    [$saisi, $libre, $ailleurs] = [$m('saisi.example'), $m('libre.example'), $m('ailleurs.example', ['siren' => MOP_SIREN], $this->b)];
    mopMx(function (string $a) use ($saisi, $oppose): void {
        $a !== 'redaction@tardif.example' ?: $oppose($a);
        $a !== 'redaction@saisi.example' ?: DB::statement("UPDATE media SET email = 'saisie@saisi.example' WHERE id = ?", [$saisi]);
    });

    expect(Artisan::call('media:generate-redaction-emails', ['--workspace' => $this->a, '--dry-run' => true]))->toBe(0)->and(Artisan::output())->toContain('1 emails rédaction')->toContain('7 écartés (opposition)')
        ->and(mopCoordonnees($libre)[1])->toBeNull();
    DB::table('media')->where('id', $saisi)->update(['email' => null]);
    expect(Artisan::call('media:generate-redaction-emails', ['--workspace' => $this->a]))->toBe(0)->and(Artisan::output())->toContain('1 emails rédaction')->toContain('7 écartés (opposition)')
        ->and(mopCoordonnees($libre)[1])->toBe('redaction@libre.example')->and(mopCoordonnees($saisi)[1])->toBe('saisie@saisi.example')
        ->and(mopCoordonnees($ailleurs)[1])->toBeNull();
    foreach ($opposes as $id) {
        expect(mopCoordonnees($id)[1])->toBeNull();
    }
    Artisan::call('media:generate-redaction-emails', ['--workspace' => $this->b]);
    expect(mopCoordonnees($ailleurs)[1])->toBe('redaction@ailleurs.example');
});

test('media:import-press-kit : aucune adresse opposée ni sur un média opposé, et une saisie est gardée', function () {
    // Deux médias et une chaîne du vrai fichier, retrouvés par leur nom ; seules leurs positions servent ici.
    $kit = static fn (string $f): array => json_decode((string) file_get_contents(database_path("data/press-kit/{$f}.json")), true);
    $adresses = array_count_values(array_map(static fn (array $l): string => strtolower(trim((string) $l['email'])), $kit('medias')));
    $lignes = array_values(array_filter($kit('medias'), static fn (array $l): bool => ($adresses[strtolower(trim((string) $l['email']))] ?? 0) === 1 && $l['department_code'] === null));
    [$parSiren, $saisie, $libre, $neuve] = $lignes;
    $emission = array_values(array_filter($kit('emissions'), static fn (array $l): bool => trim((string) $l['email']) !== ''))[0];
    $m = fn (array $l, array $c = []): int => mopMedia($this->a, $c + ['name' => $l['name'], 'socials' => '{"garde": 1}']);
    $ids = [$m($parSiren, ['siren' => MOP_SIREN]), $m($saisie, ['email' => 'saisie@titre.example']), $m($libre)];
    $chaine = mopMedia($this->a, ['name' => $emission['chaine'], 'media_type' => 'tv', 'phone' => MOP_NUMERO]);
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte((string) $neuve['email']), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    mopMx();

    expect(Artisan::call('media:import-press-kit', ['--workspace' => $this->a]))->toBe(0)->and(Artisan::output())->toMatch('/Adresses écartées \(opposition\)\s+: [1-9]/')
        ->and(array_map(static fn (int $id): ?string => mopCoordonnees($id)[1], $ids))->toBe([null, 'saisie@titre.example', strtolower(trim((string) $libre['email']))])
        ->and(json_decode((string) DB::table('media')->where('id', $ids[2])->value('socials'), true))->toBe(['garde' => 1, 'press_kit' => true])
        ->and(mopCoordonnees($chaine)[1])->toBeNull()
        // La chaîne est opposée : ses émissions sont créées sans adresse. Les autres en ont une.
        ->and(DB::table('media')->where('parent_media_id', $chaine)->count())->toBeGreaterThan(0)
        ->and(DB::table('media')->where('parent_media_id', $chaine)->whereNotNull('email')->count())->toBe(0)
        ->and(DB::table('media')->where('workspace_id', $this->a)->where('media_type', 'tv_emission')->whereNotNull('email')->count())->toBeGreaterThan(0)
        ->and(DB::table('media')->where('workspace_id', $this->a)->where('email', $neuve['email'])->count())->toBe(0)
        ->and(DB::table('media')->where('workspace_id', $this->b)->count())->toBe(0);
});

test('une tâche médias planifiée en échec alerte, sans aucune donnée ; un succès se tait', function () {
    Artisan::call('list');
    $taches = array_values(array_filter(app(Schedule::class)->events(), static fn (Event $e): bool => str_contains((string) $e->command, ' media:')));
    expect(count($taches))->toBe(16);
    $alertes = [];
    Log::spy()->shouldReceive('critical')->andReturnUsing(function (string $m, array $c = []) use (&$alertes): void {
        $alertes[] = [$m, $c];
    });
    foreach ($taches as $tache) {
        preg_match('/media:[a-z-]+/', (string) $tache->command, $nom);
        $tache->exitCode = 0;
        $tache->callAfterCallbacks(app());
        expect($alertes)->toBe([]);
        $tache->exitCode = 1;
        $tache->callAfterCallbacks(app());
        expect($alertes)->toBe([["[MEDIAS] {$nom[0]} : la tâche planifiée est sortie en échec. Voir les lignes précédentes du journal.", []]]);
        $alertes = [];
    }
});

const MOP_REBOND = 'rebond@titre.example';

/** Toutes les façons de fermer une adresse. Le rebond dur seul ne dit rien de la volonté du média. */
dataset('motifs', [
    'rebond dur' => [fn () => ListeSuppression::inscrire(MOP_REBOND, ListeSuppression::REBOND_DUR, 'test'), true],
    'rebonds temporaires répétés' => [fn () => ListeSuppression::inscrire(MOP_REBOND, ListeSuppression::REBOND_TEMPORAIRE, 'test'), true],
    'syntaxe invalide' => [fn () => ListeSuppression::inscrire(MOP_REBOND, ListeSuppression::SYNTAXE_INVALIDE, 'test'), true],
    'plainte' => [fn () => ListeSuppression::inscrire(MOP_REBOND, ListeSuppression::PLAINTE, 'test'), false],
    'décision humaine' => [fn () => ListeSuppression::inscrire(MOP_REBOND, ListeSuppression::MANUEL, 'test'), false],
    'rebond dur ET désinscription' => [function (): void {
        ListeSuppression::inscrire(MOP_REBOND, ListeSuppression::REBOND_DUR, 'test');
        DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte(MOP_REBOND), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    }, false],
]);

test('rebond dur : l’adresse n’est jamais recopiée, le média reçoit le reste ; tout autre refus ferme tout', function (Closure $fermer, bool $libre) {
    $fermer();
    $fiche = fn (): int => mopFiche($this->a, ['email_generic' => MOP_REBOND]);
    $tv = ['media_type' => 'tv', 'website' => MOP_SITE, 'phone' => '0199000001'];
    $extraite = $fiche();
    $herite = mopMedia($this->a, ['company_id' => $fiche()]);
    $porteur = mopMedia($this->a, ['company_id' => mopFiche($this->a), 'email' => MOP_REBOND]);
    $emission = mopMedia($this->a, ['media_type' => 'tv_emission', 'parent_media_id' => mopMedia($this->a, $tv + ['email' => MOP_REBOND])]);
    // Le rebond est celui de la fiche ; l'adresse de la chaîne, elle, est bonne.
    $autre = mopMedia($this->a, ['media_type' => 'tv_emission', 'company_id' => $fiche(), 'parent_media_id' => mopMedia($this->a, $tv + ['email' => 'contact@titre.example'])]);

    expect(mopJouer('media:sync-emissions-from-parent --dry-run'))->toContain($libre ? 'Hériteraient : 1 emails, 2 sites, 2 téléphones, 0 écartées' : 'Hériteraient : 0 emails, 0 sites, 0 téléphones, 2 écartées');
    foreach (['media:sync-emissions-from-parent', 'media:extract-from-companies', 'media:sync-from-companies'] as $commande) {
        mopJouer($commande);
    }

    $sansAdresse = [MOP_SITE, null, '0199000001'];
    $extrait = DB::table('media')->where('company_id', $extraite)->value('id');
    expect($extrait === null ? MOP_RIEN : mopCoordonnees((int) $extrait))->toBe($libre ? $sansAdresse : MOP_RIEN)
        ->and(mopCoordonnees($herite))->toBe($libre ? $sansAdresse : MOP_RIEN)
        ->and(mopCoordonnees($porteur))->toBe($libre ? [MOP_SITE, MOP_REBOND, '0199000001'] : [null, MOP_REBOND, null])
        ->and(mopCoordonnees($emission))->toBe($libre ? $sansAdresse : MOP_RIEN)
        ->and(mopCoordonnees($autre))->toBe($libre ? MOP_TOUT : MOP_RIEN);
})->with('motifs');

test('rebond dur, commandes qui cherchent : le média est servi, son adresse fermée n’est ni changée ni récrite', function (Closure $fermer, bool $libre) {
    $fermer();
    $devine = mopMedia($this->a, ['email' => MOP_REBOND, 'website_status' => 'pending']);
    $lu = mopMedia($this->a, ['email' => MOP_REBOND, 'website' => 'lu.example', 'website_status' => 'found']);
    $redaction = mopMedia($this->a, ['company_id' => mopFiche($this->a, ['email_generic' => MOP_REBOND]), 'website' => 'https://libre.example', 'website_status' => 'found', 'socials' => '{"contacts_scraped_at": "2026-01-01"}']);
    mopDevinette();
    mopSites(static fn (): array => [[MOP_REBOND], ['0199000002']]);
    Artisan::call('media:find-websites');
    Artisan::call('media:enrich');
    mopMx();
    Artisan::call('media:generate-redaction-emails', ['--workspace' => $this->a]);

    expect(mopCoordonnees($devine)[0])->toBe($libre ? MOP_SITE : null)->and(mopCoordonnees($devine)[1])->toBe(MOP_REBOND)
        ->and(mopCoordonnees($lu))->toBe(['lu.example', MOP_REBOND, $libre ? '0199000002' : null])
        ->and((string) DB::table('media')->where('id', $lu)->value('socials'))->not->toContain(MOP_REBOND)
        ->and(mopCoordonnees($redaction)[1])->toBe($libre ? 'redaction@libre.example' : null);
})->with('motifs');

test('rebond dur arrivé entre la lecture du lot et l’écriture : l’adresse n’est pas gardée, le reste l’est', function () {
    $id = mopMedia($this->a, ['company_id' => mopFiche($this->a, ['email_generic' => MOP_REBOND])]);
    mopAvantEcriture($this->a, static fn () => ListeSuppression::inscrire(MOP_REBOND, ListeSuppression::REBOND_DUR, 'test'));

    expect(Artisan::call('media:sync-from-companies'))->toBe(0)->and(mopCoordonnees($id))->toBe([MOP_SITE, null, '0199000001']);
});

test('faute de programmation pendant le contrôle : elle remonte telle quelle, rien n’est gardé', function (string $commande, int $lecture) {
    mopMedia($this->a, ['company_id' => mopFiche($this->a, ['phone' => null]), 'website' => 'https://libre.example', 'website_status' => 'found']);
    mopMx();
    $photo = fn (): string => (string) json_encode(DB::table('media')->orderBy('id')->get());
    $avant = $photo();
    $n = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$n, $lecture): void {
        if (str_contains($sql, '"envoi_oppositions_registre"') && ++$n === $lecture) {
            throw new TypeError('faute fictive');
        }
    });
    $journal = Log::spy();

    if ($commande === 'media:sync-from-companies') { // un espace en échec n'arrête pas les autres : l'erreur est au journal, sous son vrai nom
        expect(Artisan::call($commande))->toBe(1);
        $journal->shouldHaveReceived('error')->withArgs(fn (string $m, array $c): bool => ($c['exception'] ?? null) === TypeError::class);
    } else {
        expect(fn () => Artisan::call($commande, ['--workspace' => $this->a]))->toThrow(TypeError::class, 'faute fictive');
    }
    expect($n)->toBe($lecture)->and($photo())->toBe($avant);
})->with(['media:sync-from-companies', 'media:generate-redaction-emails', 'media:import-press-kit'])->with(['avant d’écrire' => 1, 'avant de valider' => 2]);

/** Lectures du registre par espace pendant `$geste`. */
function mopLectures(Closure $geste): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $geste();

    return count(array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], '"envoi_oppositions_registre"')));
}

test('media:generate-redaction-emails : un contrôle par lot, quel que soit le nombre de médias', function () {
    mopMx();
    $lectures = function (int $medias): int {
        foreach (range(1, $medias) as $i) {
            mopMedia($this->a, ['website' => "https://t{$medias}-{$i}.example", 'website_status' => 'found']);
        }

        return mopLectures(fn () => Artisan::call('media:generate-redaction-emails', ['--workspace' => $this->a]));
    };

    expect($un = $lectures(1))->toBeGreaterThan(0)->and($lectures(12))->toBe($un)
        ->and(DB::table('media')->where('email', 'like', 'redaction@t%')->count())->toBe(13);
});

test('media:generate-redaction-emails : --limit compte aussi les médias écartés et sans adresse', function (int $limite, array $attendus) {
    $ids = array_map(fn (string $s): int => mopMedia($this->a, ['website' => $s, 'website_status' => 'found']), ['https://refus.example', 'pas un site', 'https://un.example', 'https://deux.example']);
    DB::table('opt_out')->insert(['email_hash' => ListeSuppression::empreinte('redaction@refus.example'), 'scope' => 'business', 'source' => 'test', 'created_at' => now()]);
    mopMx();

    Artisan::call('media:generate-redaction-emails', ['--workspace' => $this->a, '--limit' => $limite]);

    expect(Artisan::output())->toContain(' : ' . min($limite ?: 4, 4) . ' médias · ')
        ->and(array_map(static fn (int $id): ?string => mopCoordonnees($id)[1], $ids))->toBe([null, null, ...$attendus]);
})->with([[1, [null, null]], [2, [null, null]], [3, ['redaction@un.example', null]], 'témoin : sans limite' => [0, ['redaction@un.example', 'redaction@deux.example']]]);

test('media:import-press-kit : contrôle par lot ; un refus arrivé pendant l’écriture du lot n’est pas gardé', function () {
    $kit = static fn (string $f): array => json_decode((string) file_get_contents(database_path("data/press-kit/{$f}.json")), true);
    [$medias, $emissions] = [$kit('medias'), $kit('emissions')];
    $chaines = array_unique(array_column($emissions, 'chaine'));
    // Une adresse présente UNE fois : le refus posé pendant l'écriture est annulé avec le lot, un lot suivant ne le verrait plus.
    $adresses = array_map(static fn (?string $a): string => strtolower(trim((string) $a)), [...array_column($medias, 'email'), ...array_column($emissions, 'email'), ...array_column($emissions, 'chaine_email')]);
    $adresse = (string) array_search(1, array_diff_key(array_count_values($adresses), ['' => 0]), true);
    mopMx();
    $fait = false;
    DB::connection()->beforeExecuting(function (string $sql, array $liaisons) use (&$fait, $adresse): void {
        if (! $fait && str_starts_with($sql, 'insert into "media"') && in_array($adresse, $liaisons, true)) {
            $fait = true;
            ListeSuppression::inscrire($adresse, ListeSuppression::REBOND_DUR, 'test');
        }
    });

    $lectures = mopLectures(fn () => Artisan::call('media:import-press-kit', ['--workspace' => $this->a]));

    // Deux contrôles par lot (une chaîne et ses émissions, ou 100 médias), un de plus pour le lot rejoué.
    expect($fait)->toBeTrue()->and($lectures)->toBeLessThanOrEqual(2 * (count($chaines) + (int) ceil(count($medias) / 100)) + 2)
        ->and(DB::table('media')->where('email', $adresse)->count())->toBe(0)
        ->and(DB::table('media')->where('workspace_id', $this->a)->whereNotNull('email')->count())->toBeGreaterThan(50);
    ListeSuppression::inscrire($adresse, ListeSuppression::REBOND_DUR, 'test');
    $photo = fn (): string => (string) json_encode(DB::table('media')->orderBy('id')->get());
    $avant = $photo();
    Artisan::call('media:import-press-kit', ['--workspace' => $this->a]);
    expect($photo())->toBe($avant); // rejouable : ni doublon, ni changement
});
