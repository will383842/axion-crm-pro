<?php

/**
 * VITESSE DES LISTES (audit du 27/12/2026, C6, C7, C9) : mêmes fiches, mêmes nombres, même ordre, par des lectures que les index servent.
 * Ces essais tiennent le PLAN ou la forme des lectures, jamais une durée. Données inventées.
 */

use App\Crm\Campagnes\GardeConsoleClient;
use App\Crm\FichesProtegees;
use App\Http\Controllers\Api\DashboardController;
use App\Models\ListeManuelle;
use App\Models\User;
use App\Models\Workspace;
use App\Support\RechercheDenomination;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    config(['crm.console_v2' => true]);
    $this->seed(PermissionsAndRolesSeeder::class);
    [$this->espace, $this->autre] = array_map(fn (string $slug): string => Workspace::create([
        'id' => (string) Str::uuid(), 'slug' => $slug, 'name' => $slug, 'settings' => [],
    ])->id, ['ws-vitesse', 'ws-vitesse-autre']);
    $this->actingAs(accorderLectureEspace(User::create([
        'id' => (string) Str::uuid(), 'email' => 'vitesse@example.test', 'name' => 'U', 'password_hash' => Hash::make('PasswordTest12345!'),
        'current_workspace_id' => $this->espace, 'first_login_completed_at' => now(),
    ])));
});

/** Une fiche à cette note exacte (le déclencheur de score la recalculerait). */
function vlFiche(string $espace, int $note, array $attrs = []): int
{
    DB::statement('SET LOCAL session_replication_role = replica');
    $id = F::fiche($espace, 'Société inventée', ['quality_score' => $note] + $attrs);
    DB::statement('SET LOCAL session_replication_role = origin');

    return $id;
}

/** @return list<string> le SQL des lectures faites pendant l'appel */
function vlSql(callable $appel): array
{
    $sql = [];
    $ecoute = true;
    DB::listen(function ($q) use (&$sql, &$ecoute): void {
        if ($ecoute) {
            $sql[] = $q->sql;
        }
    });
    $appel();
    $ecoute = false;

    return $sql;
}

test('ex æquo : l’identifiant départage, aucune fiche répétée ni sautée d’une page à l’autre', function (string $demande, string $sens) {
    $ids = [];
    foreach (range(1, 23) as $i) {
        $ids[] = vlFiche($this->espace, 40, $i % 4 === 0 ? ['insee_ferme_le' => '2026-01-01'] : []);
        vlFiche($this->autre, 40);
    }
    vlFiche($this->espace, 40, ['deleted_at' => now()]);
    $attendus = DB::table('companies')->where('workspace_id', $this->espace)->whereNull('deleted_at')
        ->when(! str_contains($demande, 'inclure'), fn ($q) => str_contains($demande, 'seules') ? $q->whereNotNull('insee_ferme_le') : $q->whereNull('insee_ferme_le'))
        ->orderBy('id', $sens)->pluck('id')->all();

    $lus = [];
    foreach (range(1, 6) as $page) {
        $r = $this->getJson("/api/v1/companies?per_page=4&page={$page}&vue=liste{$demande}")->assertOk();
        $lus = [...$lus, ...array_column($r->json('data'), 'id')];
        expect($r->json('meta.total'))->toBe(count($attendus));
    }
    expect($lus)->toBe($attendus);
})->with([['', 'desc'], ['&sort=-quality_score', 'desc'], ['&sort=quality_score', 'asc'], ['&fermees=inclure', 'desc'], ['&fermees=seules', 'desc'], ['&filter[quality]=basique', 'desc']]);

test('la page choisit ses identifiants dans l’index seul, note puis identifiant, sans trier', function (string $demande) {
    foreach (range(1, 30) as $i) {
        vlFiche($this->espace, $i);
    }
    DB::statement('ANALYZE companies');
    $plan = '';
    DB::listen(function ($q) use (&$plan): void {
        if ($plan === '' && preg_match('/^select "companies"\."id" from "companies" .* limit /', $q->sql) === 1) {
            $plan = implode("\n", array_column(DB::select('EXPLAIN ' . $q->sql, $q->bindings), 'QUERY PLAN'));
        }
    });
    $this->getJson('/api/v1/companies?per_page=5&page=2000&vue=liste' . $demande)->assertOk()->assertJsonMissingPath('degraded');

    expect($plan)->toContain('Index Only Scan')->toContain('idx_companies_ws_note_id')->not->toContain('Sort')
        ->and(DB::scalar('SHOW enable_sort'))->toBe('on');
})->with(['', '&fermees=inclure', '&sort=quality_score', '&filter[quality]=basique']);

test('qualité : les bornes de la note rendent exactement les fiches du badge', function () {
    foreach ([0, 1, 49, 50, 51, 89, 90, 91, 100] as $note) {
        vlFiche($this->espace, $note);
    }
    $parBadge = DB::table('companies')->where('workspace_id', $this->espace)->orderByDesc('quality_score')->get(['id', 'quality_badge']);

    foreach (['complete', 'partielle', 'basique', 'basique,complete', 'inconnue', 'inconnue,partielle'] as $demande) {
        $attendus = $parBadge->whereIn('quality_badge', explode(',', $demande))->pluck('id')->all();
        $sql = vlSql(function () use ($demande, $attendus): void {
            $r = $this->getJson('/api/v1/companies?per_page=50&filter[quality]=' . $demande)->assertOk();
            expect(array_column($r->json('data'), 'id'))->toBe($attendus)->and($r->json('meta.total'))->toBe(count($attendus));
        });
        expect(implode("\n", $sql))->not->toContain('quality_badge');
    }
});

test('la fiche lue en deux temps rend les mêmes colonnes, libellé NAF compris', function () {
    $id = vlFiche($this->espace, 12, ['naf' => '62.01Z']);

    $liste = $this->getJson('/api/v1/companies?vue=liste')->assertOk()->json('data.0');
    expect($liste['id'])->toBe($id)->and($liste)->toHaveKeys(['denomination', 'naf_label', 'insee_ferme_le'])->not->toHaveKey('signals');
    expect($this->getJson('/api/v1/companies')->json('data.0'))->toHaveKeys(['signals', 'metadata', 'naf_label']);
});

/** Liste ET export refusent ce nom, avec ce message. */
function vlRefuse(string $nom, string $message): void
{
    $sql = vlSql(function () use ($nom, $message): void {
        $r = test()->getJson('/api/v1/companies?filter[denomination]=' . urlencode($nom))->assertOk()
            ->assertJsonPath('indice', 'trop_court')->assertJsonPath('message', $message);
        expect($r->json('data'))->toBe([])->and($r->json('meta.total'))->toBeNull()->and($r->json('meta.a_relire'))->toBeFalse();
    });
    expect(implode("\n", $sql))->not->toContain('from "companies"');
    auth()->user()->givePermissionTo('data.export');
    test()->getJson('/api/v1/companies/export?filter[denomination]=' . urlencode($nom))->assertStatus(422)->assertJsonPath('message', $message);
}

/** @return list<string> les dénominations du fichier exporté, triées */
function vlExport(string $espace, string $demande): array
{
    auth()->user()->givePermissionTo('data.export');
    $r = test()->get('/api/v1/companies/export?' . $demande)->assertOk();
    DB::select('SELECT set_config(?, ?, false)', ['app.current_workspace_id', $espace]); // posé pendant l'envoi, en production
    $lignes = array_map('str_getcsv', array_filter(explode("\n", ltrim($r->streamedContent(), "\xEF\xBB\xBF"))));
    $noms = array_map(static fn (array $l): string => (string) $l[1], array_slice($lignes, 1));
    sort($noms);

    return $noms;
}

test('un nom trop court est refusé et dit pourquoi : le total est inconnu, jamais zéro', function (string $nom, string $message) {
    F::fiche($this->espace, 'Bois du Lac');
    vlRefuse($nom, $message);
})->with([
    ['b', RechercheDenomination::MESSAGE_DEUX_LETTRES], ['La b', RechercheDenomination::MESSAGE_DEUX_LETTRES],
    ['b & o', RechercheDenomination::MESSAGE_DEUX_LETTRES], ['%%%', RechercheDenomination::MESSAGE_DEUX_LETTRES],
    ['bois,EY', '« EY » est trop court : quand vous cherchez plusieurs noms, chacun doit avoir au moins 3 lettres ou chiffres. Un nom de 2 lettres se cherche seul.'],
]);

test('un nom de deux lettres ou chiffres se cherche au début d’un mot, dans la liste comme à l’export, et une seule fois', function (string $nom, array $attendus) {
    foreach (['3M France', 'Groupe 3M', 'A3MB', 'BP', 'Stations-BP', 'Subpart', 'Éy Conseil', '100% BP_X'] as $n) {
        F::fiche($this->espace, $n);
    }
    F::fiche($this->espace, 'BP fermée', ['insee_ferme_le' => '2026-01-01']);
    F::fiche($this->espace, 'BP jetée', ['deleted_at' => now()]);
    F::fiche($this->autre, 'BP et 3M ailleurs');

    $sql = vlSql(function () use ($nom, $attendus): void {
        $r = $this->getJson('/api/v1/companies?filter[denomination]=' . urlencode($nom))->assertOk()->assertJsonMissingPath('indice')->assertJsonMissingPath('degraded');
        expect(collect($r->json('data'))->pluck('denomination')->sort()->values()->all())->toBe($attendus)->and($r->json('meta.total'))->toBe(count($attendus));
    });
    expect(array_filter($sql, static fn (string $s): bool => str_contains($s, 'FROM public.fiches_recherche_ids(')))->toHaveCount(1)
        ->and(vlExport($this->espace, 'filter[denomination]=' . urlencode($nom)))->toBe($attendus);
})->with([
    ['3M', ['3M France', 'Groupe 3M']], ['bp', ['100% BP_X', 'BP', 'Stations-BP']], ['ey', ['Éy Conseil']], ['La BP', ['100% BP_X', 'BP', 'Stations-BP']], ['zz', []],
]);

test('un nom de deux lettres trop répandu est refusé, rien n’est coupé en silence', function () {
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::insert("INSERT INTO companies (workspace_id, siren, denomination, signals, metadata) SELECT ?, (930000000 + g)::text, 'Bo ' || g, '{}', '{}' FROM generate_series(1, 5001) g", [$this->espace]);
    DB::statement('SET LOCAL session_replication_role = origin');
    vlRefuse('bo', 'Trop de noms ont un mot qui commence par « bo » : ajoutez au moins une lettre.');
    DB::delete("DELETE FROM companies WHERE denomination = 'Bo 5001'");
    $this->getJson('/api/v1/companies?filter[denomination]=bo')->assertOk()->assertJsonMissingPath('indice')->assertJsonPath('meta.total', 5000);
});

test('avant la migration de recherche, un nom de deux lettres garde le refus d’avant', function () {
    DB::statement('DROP FUNCTION public.fiches_recherche_ids(UUID, TEXT, TEXT[], BOOLEAN, INT)');
    vlRefuse('bo', RechercheDenomination::MESSAGE_TROP_COURT);
});

test('un filtre égal à 0 est un filtre : la page n’est pas forcée dans l’index de la note', function (string $demande, bool $force) {
    vlFiche($this->espace, 40);
    $sql = vlSql(fn () => $this->getJson('/api/v1/companies?' . $demande)->assertOk()->assertJsonMissingPath('degraded'));
    expect(in_array('SET enable_sort = off', $sql, true))->toBe($force);
})->with([['filter[effectif]=0', false], ['filter[eligible_campagne]=0', false], ['filter[effectif]=', true], ['', true]]);

test('trois lettres suffisent, et un nom vide ne refuse rien', function () {
    $id = F::fiche($this->espace, 'Bois du Lac');
    foreach (['boi', 'Bois du Lac', 'B.O.I', ''] as $nom) {
        $r = $this->getJson('/api/v1/companies?filter[denomination]=' . urlencode($nom))->assertOk()->assertJsonMissingPath('indice');
        expect(array_column($r->json('data'), 'id'))->toBe($nom === 'B.O.I' ? [] : [$id]);
    }
});

test('liste manuelle : mêmes membres et mêmes nombres, sans la jointure que l’index ne sert pas', function () {
    $liste = ListeManuelle::create(['workspace_id' => $this->espace, 'nom' => 'Liste inventée']);
    $cochee = F::fiche($this->espace, 'Cochée');
    $fermee = F::fiche($this->espace, 'Fermée', ['insee_ferme_le' => '2026-01-01']);
    $jetee = F::fiche($this->espace, 'Jetée', ['deleted_at' => now()]);
    $employeur = F::fiche($this->espace, 'Employeur');
    $presse = F::fiche($this->espace, 'Presse');
    F::proteger($this->espace, $presse, 'src:scraping-presse-2026');
    $personnes = [];
    foreach ([[$employeur, []], [$fermee, []], [$presse, []], [$employeur, ['deleted_at' => now()]], [$employeur, ['sources' => '["presse-2026"]']]] as $i => [$fiche, $attrs]) {
        $personnes[] = F::contact($this->espace, $fiche, 'P' . $i, 'Inventé', $attrs);
    }
    $lignes = array_merge(
        array_map(fn (int $id): array => ['company_id' => $id, 'contact_id' => null], [$cochee, $fermee, $jetee, $presse]),
        array_map(fn (int $id): array => ['company_id' => null, 'contact_id' => $id], $personnes),
    );
    foreach ($lignes as $i => $l) {
        DB::table('listes_manuelles_membres')->insert($l + ['workspace_id' => $this->espace, 'liste_id' => $liste->id, 'origine' => 'coche', 'ajoute_le' => now()->subMinutes($i)]);
    }

    $sql = vlSql(function () use ($liste, $cochee, $employeur, $personnes): void {
        $r = $this->getJson("/api/v1/listes-manuelles/{$liste->id}/membres")->assertOk();
        expect($r->json('meta.total'))->toBe(2)
            ->and(array_column($r->json('data'), 'organisation_id'))->toBe([$cochee, $employeur])
            ->and(array_column($r->json('data'), 'contact_id'))->toBe([null, $personnes[0]]);
        $this->getJson('/api/v1/listes-manuelles?contact_id=' . $personnes[0])->assertOk()
            ->assertJsonPath('data.0.organisations', 1)->assertJsonPath('data.0.personnes', 1)->assertJsonPath('data.0.contient', true);
    });
    expect(strtolower(implode("\n", $sql)))->toContain('listes_manuelles_membres')->not->toContain('coalesce(m.company_id');
});

test('le réchauffage du déploiement prépare aussi l’accueil : l’écran le lit sans rien recompter', function () {
    F::fiche($this->espace, 'Accueil');
    $this->artisan('crm:entreprises:rechauffer-cache', ['--workspace' => $this->espace])->assertSuccessful();
    expect(Cache::get(DashboardController::cle($this->espace)))->toBeArray()->toHaveKey('companies_total', 1);

    $sql = vlSql(fn () => $this->getJson('/api/v1/dashboard/stats')->assertOk()->assertJsonPath('companies_total', 1));
    expect(array_filter($sql, static fn (string $s): bool => preg_match('/^select count\(\*\)/i', $s) === 1 && str_contains($s, '"companies"')))->toBe([]);
});

test('contacts : l’ensemble des fermées a sa place en mémoire pendant la lecture de la page, et seulement là', function (string $demande) {
    // Avec des statistiques justes, PostgreSQL refuse cet ensemble à 4 Mo et compare chaque contact à toutes les fermées (15 s mesurées).
    F::contact($this->espace, F::fiche($this->espace, 'Employeur'), 'Zoé', 'Inventée');
    $place = null;
    DB::listen(function ($q) use (&$place): void {
        if ($place === null && str_starts_with($q->sql, 'select "contacts"."id"')) {
            $place = DB::scalar('SHOW work_mem') . ' ' . DB::scalar('SHOW max_parallel_workers_per_gather');
        }
    });
    $reglages = static fn (): string => DB::scalar('SHOW work_mem') . ' ' . DB::scalar('SHOW max_parallel_workers_per_gather');
    $habituels = $reglages();
    $this->getJson('/api/v1/contacts?per_page=10' . $demande)->assertOk()->assertJsonCount(1, 'data');

    // Sans parallélisme : chaque processus refait l'ensemble entier (47 Mo mesurés, trois fois).
    expect($place)->toBe('16MB 0')->and($reglages())->toBe($habituels);
})->with(['page simple' => '', 'filtrée' => '&filter[last_name]=inv', 'triée' => '&sort=last_name']);

test('étiquettes : lues par leur identifiant, toutes exigées ; une étiquette inconnue ne rend rien', function (string $route, string $filtre) {
    $tags = array_map(fn (string $s): int => F::tag($this->espace, $s), ['zz-une', 'zz-deux']);
    [$une, $deux, $aucune] = array_map(fn (string $n): int => F::fiche($this->espace, $n), ['Une', 'Deux', 'Aucune']);
    F::lier($this->espace, $une, $tags[0]);
    F::lier($this->espace, $deux, $tags[0]);
    F::lier($this->espace, $deux, $tags[1]);
    F::lier($this->autre, F::fiche($this->autre, 'Ailleurs'), F::tag($this->autre, 'zz-une'));
    $lire = fn (array $slugs): array => collect($this->getJson($route . implode('', array_map(static fn (string $s): string => $filtre . $s, $slugs)))->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

    $sql = vlSql(function () use ($lire, $une, $deux): void {
        expect($lire(['zz-une']))->toBe([$une, $deux])->and($lire(['zz-inconnue']))->toBe([]);
    });
    expect(implode("\n", array_filter($sql, static fn (string $s): bool => str_contains($s, 'from "companies"'))))->toContain('"company_tag"."tag_id" in (')->not->toContain('"tags"."slug"');
    expect($filtre === '&tags[]=' ? $lire(['zz-une', 'zz-deux']) : $lire(['zz-une,zz-deux']))->toBe([$deux]);
})->with(['liste' => ['/api/v1/companies?vue=liste', '&filter[tag]='], 'hub' => ['/api/v1/crm/contacts-hub?temperature=tous', '&tags[]=']]);

test('hub : un mot fréquent se cherche fiche par fiche, sans relire tous les contacts d’abord', function () {
    $fiche = F::fiche($this->espace, 'Employeur');
    F::contact($this->espace, $fiche, 'Zoé', 'Inventée');
    F::fiche($this->espace, 'Inventée SARL');
    $sql = vlSql(fn () => $this->getJson('/api/v1/crm/contacts-hub?temperature=tous&q=inventee')->assertOk()->assertJsonCount(2, 'data'));
    expect(implode("\n", $sql))->toMatch('/exists \(select \* from "contacts" .* offset 0\)/');
});

test('avant la migration, ou si la pose a échoué, la liste répond comme avant : triée par note, sans départage', function () {
    foreach ([10, 90, 50] as $note) {
        $ids[$note] = vlFiche($this->espace, $note);
    }
    DB::statement('DROP INDEX idx_companies_ws_note_id');
    $sql = vlSql(function () use ($ids): void {
        $r = $this->getJson('/api/v1/companies?per_page=2&vue=liste')->assertOk()->assertJsonMissingPath('degraded');
        expect(array_column($r->json('data'), 'id'))->toBe([$ids[90], $ids[50]])->and($r->json('meta.total'))->toBe(3);
    });
    expect(implode("\n", $sql))->toContain('order by "quality_score" desc limit');
});

test('clients de la console : la garde part des fiches étiquetées et lit chacune par sa clé, quel que soit le choix de PostgreSQL', function () {
    // Avec des statistiques justes, il relisait toutes les adresses de l'espace : 1,6 s par lot de destinataires au lieu de 0,1.
    foreach (['client@console.example.test' => true, 'libre@ailleurs.example.test' => false] as $adresse => $client) {
        $fiche = F::fiche($this->espace, 'Société inventée', ['email_generic' => ' ' . mb_strtoupper($adresse)]);
        $client ? F::proteger($this->espace, $fiche, FichesProtegees::TAG_CONSOLE_CLIENT) : null;
    }
    F::proteger($this->autre, F::fiche($this->autre, 'Ailleurs', ['email_generic' => 'libre@ailleurs.example.test']), FichesProtegees::TAG_CONSOLE_CLIENT);
    $plan = '';
    DB::listen(function ($q) use (&$plan): void {
        if ($plan === '' && str_contains($q->sql, 'gc_ct2') && ! str_starts_with($q->sql, 'EXPLAIN')) {
            foreach (['seqscan', 'nestloop'] as $r) {
                DB::statement("SET LOCAL enable_{$r} = off");
            }
            $plan = implode("\n", array_column(DB::select('EXPLAIN ' . $q->sql, $q->bindings), 'QUERY PLAN'));
        }
    });

    expect(GardeConsoleClient::exclues($this->espace, ['client@console.example.test', 'libre@ailleurs.example.test']))->toBe(['client@console.example.test' => true])
        ->and($plan)->toContain('Index Cond: (id = gc_ct2.company_id)')->not->toContain('idx_companies_email_generic_norm');
});
