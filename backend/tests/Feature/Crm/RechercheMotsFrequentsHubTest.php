<?php

use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

// Hub Contacts, mot de plus de 5 000 réponses : mêmes fiches, même ordre, mêmes curseurs, sans tout parcourir. Données inventées.
beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config()->set('crm.console_v2', true);
    [$this->espace, $this->autre] = [rmfEspace(), rmfEspace()];
});

function rmfEspace(): string
{
    return (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'rmf-' . Str::random(8), 'name' => 'Rmf'])->id;
}

function rmfCompte(string $espace, string $role = 'admin'): void
{
    $u = User::create([
        'id' => (string) Str::uuid(), 'email' => 'u-' . Str::random(8) . '@exemple.test', 'name' => 'Compte test',
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $u->id, 'workspace_id' => $espace, 'role_slug' => $role]);
    setPermissionsTeamId($espace);
    $u->assignRole($role);
    Sanctum::actingAs($u);
}

/** Fiches froides, `$age` en jours. Les `updated_at` sont égaux par paquets de dix : le départage par identifiant compte. */
function rmfFiches(string $espace, int $base, int $nombre, string $nom, int $age): void
{
    DB::insert(<<<'SQL'
        INSERT INTO companies (workspace_id, siren, denomination, signals, metadata, lifecycle_stage, relation_type, quality_score, created_at, updated_at)
        SELECT ?::uuid, (?::int + g)::text, ? || ' ' || lpad(((g * 7919) % 100000)::text, 6, '0'), '{}', '{}', 'nouveau', 'prospect', g % 101,
               timestamptz '2026-01-01' + ((g * 31) % 5000) * interval '1 minute', timestamptz '2026-06-01' - ? * interval '1 day' - (g / 10) * interval '1 second'
          FROM generate_series(1, ?::int) g
    SQL, [$espace, $base, $nom, $age, $nombre]);
}

/** @return list<array{sql: string, bindings: array<int, mixed>}> les requêtes parties pendant `$geste` */
function rmfRequetes(Closure $geste): array
{
    $vues = [];
    $ecoute = true;
    DB::listen(function ($r) use (&$vues, &$ecoute): void {
        if ($ecoute) {
            $vues[] = ['sql' => $r->sql, 'bindings' => $r->bindings];
        }
    });
    $geste();
    $ecoute = false;

    return $vues;
}

function rmfAppels(array $requetes): int
{
    return count(array_filter($requetes, static fn (array $r): bool => str_contains($r['sql'], 'FROM public.fiches_recherche_ids(')));
}

/** @return array{sql: string, bindings: array<int, mixed>} la dernière requête de page */
function rmfPage(array $requetes): array
{
    $pages = array_filter($requetes, static fn (array $r): bool => str_contains($r['sql'], 'order by "updated_at" desc, "id" desc limit'));
    expect($pages)->not->toBeEmpty();

    return end($pages);
}

function rmfPlan(array $requete): string
{
    return implode("\n", array_column(DB::select('EXPLAIN (ANALYZE) ' . $requete['sql'], $requete['bindings']), 'QUERY PLAN'));
}

/**
 * Trois pages en avant puis le retour : identifiants et curseurs.
 *
 * @return list<array{ids: list<int>, suivant: ?string, precedent: ?string}>
 */
function rmfParcours(object $test, string $suite): array
{
    $lues = [];
    $curseur = null;
    foreach (['suivant', 'suivant', 'suivant', 'precedent', 'precedent'] as $sens) {
        $r = $test->getJson('/api/v1/crm/contacts-hub?per_page=7&' . $suite . ($curseur === null ? '' : '&cursor=' . $curseur))->assertOk();
        $lue = ['ids' => array_column($r->json('data'), 'id'), 'suivant' => $r->json('meta.next_cursor'), 'precedent' => $r->json('meta.prev_cursor')];
        $lues[] = $lue;
        $curseur = count($lues) < 3 ? $lue['suivant'] : $lue['precedent'];
        if ($curseur === null) {
            break;
        }
    }

    return $lues;
}

function rmfBudget(int $ms): void
{
    config()->set('crm.recherche_contacts.budget_parcours_ms', $ms);
}

it('mot fréquent chez les fiches anciennes seulement : la page part des fiches choisies, pas de l’ordre des dates', function () {
    rmfCompte($this->espace);
    rmfFiches($this->espace, 100000000, 20000, 'Atelier', 0);
    rmfFiches($this->espace, 200000000, 6000, 'Zorglub', 400);
    DB::statement('ANALYZE companies');
    rmfBudget(0);

    $requetes = rmfRequetes(fn () => $this->getJson('/api/v1/crm/contacts-hub?temperature=tous&q=zorglub')->assertOk()->assertJsonCount(25, 'data'));

    expect(rmfAppels($requetes))->toBe(2);
    $plan = rmfPlan(rmfPage($requetes));
    expect($plan)->not->toContain('idx_companies_ws_updated_id');
});

it('vue « actifs » étroite : le mot est cherché sur les seules fiches de la vue, sans second appel', function () {
    rmfCompte($this->espace);
    rmfFiches($this->espace, 100000000, 20000, 'Atelier', 0);
    rmfFiches($this->espace, 200000000, 6000, 'Zorglub', 0);
    rmfFiches($this->espace, 300000000, 2, 'Zorglub actif', 400);
    rmfFiches($this->espace, 400000000, 5, 'Atelier actif', 400);
    DB::update("UPDATE companies SET lifecycle_stage = 'qualifie' WHERE workspace_id = ? AND siren >= '300000000'", [$this->espace]);
    DB::statement('ANALYZE companies');
    $attendus = DB::table('companies')->where('workspace_id', $this->espace)->where('siren', 'like', '3%')->orderByDesc('updated_at')->orderByDesc('id')->pluck('id')->all();

    $requetes = rmfRequetes(function () use ($attendus): void {
        expect(array_column($this->getJson('/api/v1/crm/contacts-hub?q=zorglub')->assertOk()->json('data'), 'id'))->toBe($attendus);
    });

    expect(rmfAppels($requetes))->toBe(1);
    $page = rmfPage($requetes);
    expect($page['sql'])->toContain('companies.id = ANY(');
    expect(rmfPlan($page))->not->toContain('idx_companies_ws_updated_id')->not->toContain('Seq Scan on companies');
});

it('mêmes fiches, même ordre, mêmes curseurs qu’avant : tris, fermées, type, étiquette, nom, personne et adresse', function () {
    rmfCompte($this->espace);
    rmfFiches($this->espace, 100000000, 6000, 'Zorglub', 3);
    rmfFiches($this->espace, 200000000, 300, 'Atelier', 0);
    // Les 6 000 portent le mot par leur nom ; 5 500 d'entre elles (et les 300 autres) ont une personne et une adresse qui se cherchent.
    DB::insert(<<<'SQL'
        INSERT INTO contacts (workspace_id, company_id, first_name, last_name, email)
        SELECT c.workspace_id, c.id, 'Zoé', 'Quiblat', 'vexor.' || c.siren || '@exemple.test'
          FROM companies c WHERE c.workspace_id = ? AND (c.siren < '100005501' OR c.siren >= '200000000')
    SQL, [$this->espace]);
    $ids = DB::table('companies')->where('workspace_id', $this->espace)->orderBy('siren')->pluck('id')->all();
    foreach (array_chunk(array_values(array_filter($ids, static fn (int $k): bool => $k % 11 === 0, ARRAY_FILTER_USE_KEY)), 500) as $lot) {
        DB::table('companies')->whereIn('id', $lot)->update(['insee_ferme_le' => '2026-02-01']);
    }
    DB::update("UPDATE companies SET relation_type = 'client', updated_at = updated_at WHERE workspace_id = ? AND id % 5 = 0", [$this->espace]);
    $tag = DB::table('tags')->insertGetId(['workspace_id' => $this->espace, 'slug' => 'zz-suivi', 'name' => 'zz', 'category' => 'custom', 'kind' => 'manual', 'rules' => '{}']);
    DB::insert('INSERT INTO company_tag (company_id, tag_id, workspace_id) SELECT id, ?, workspace_id FROM companies WHERE workspace_id = ? AND id % 7 = 0', [$tag, $this->espace]);
    DB::statement('ANALYZE companies');
    DB::statement('ANALYZE contacts');

    $variantes = ['q=zorglub&sort=recent', 'q=zorglub&sort=created', 'q=zorglub&sort=quality', 'q=zorglub&sort=denomination', 'q=zorglub&fermees=inclure', 'q=zorglub&fermees=seules', 'q=zorglub&relation_type=client', 'q=zorglub&tags[]=zz-suivi', 'q=quiblat', 'q=vexor', 'q=zorglub&temperature=froids'];

    foreach ($variantes as $variante) {
        $variante .= str_contains($variante, 'temperature=') ? '' : '&temperature=tous';
        rmfBudget(60000);
        $avant = rmfParcours($this, $variante);
        rmfBudget(0);
        $apres = [];
        $requetes = rmfRequetes(function () use (&$apres, $variante): void {
            $apres = rmfParcours($this, $variante);
        });

        expect($apres)->toBe($avant, $variante);
        expect(count($avant))->toBe(5, $variante);
        expect(implode("\n", array_column($requetes, 'sql')))->toContain('offset 0) as "companies"');
    }
});

it('vue étroite : mêmes pages et mêmes curseurs qu’avant', function () {
    rmfCompte($this->espace);
    rmfFiches($this->espace, 100000000, 6000, 'Zorglub', 3);
    DB::update("UPDATE companies SET lifecycle_stage = 'qualifie' WHERE workspace_id = ? AND siren <= '100000040'", [$this->espace]);
    rmfBudget(60000);
    config()->set('crm.recherche_contacts.vue_etroite', 0);
    $avant = rmfParcours($this, 'q=zorglub');
    config()->set('crm.recherche_contacts.vue_etroite', 5000);

    expect(rmfParcours($this, 'q=zorglub'))->toBe($avant)->toHaveCount(5);
});

it('parcours hors délai : le second chemin répond, la transaction reste utilisable et le délai d’avant est rendu', function () {
    rmfCompte($this->espace);
    rmfFiches($this->espace, 100000000, 20000, 'Atelier', 0);
    rmfFiches($this->espace, 200000000, 6000, 'Zorglub', 400);
    DB::statement('ANALYZE companies');
    rmfBudget(1);
    // Le délai en cours à chaque choix de fiches : avant le parcours (premier appel), puis sous le délai propre au second.
    $delais = [];
    DB::listen(function ($r) use (&$delais): void {
        if (str_contains($r->sql, 'FROM public.fiches_recherche_ids(')) {
            $delais[] = DB::selectOne("SELECT current_setting('statement_timeout') AS v")->v;
        }
    });

    $requetes = rmfRequetes(fn () => $this->getJson('/api/v1/crm/contacts-hub?temperature=tous&q=zorglub')->assertOk()->assertJsonCount(25, 'data'));

    expect(rmfAppels($requetes))->toBe(2)->and(rmfPage($requetes)['sql'])->toContain('offset 0) as "companies"')
        ->and($delais)->toHaveCount(2)->and($delais[1])->toBe('6s')->and($delais[0])->not->toBe('6s')->not->toBe('1ms');
    // La dernière remise du délai : sa valeur a été lue juste après l'abandon du parcours. Celle du premier appel, donc il l'a bien rendu.
    $remises = array_values(array_filter($requetes, static fn (array $r): bool => str_contains($r['sql'], "set_config('statement_timeout'")));
    expect(end($remises)['bindings'])->toBe([$delais[0]]);
});

it('plafond large dépassé : la réponse d’avant, sans liste coupée', function () {
    rmfCompte($this->espace);
    rmfFiches($this->espace, 100000000, 6000, 'Zorglub', 3);
    rmfBudget(60000);
    $avant = rmfParcours($this, 'temperature=tous&q=zorglub');
    rmfBudget(0);
    config()->set('crm.recherche_contacts.plafond_large', 5500);

    $apres = [];
    $requetes = rmfRequetes(function () use (&$apres): void {
        $apres = rmfParcours($this, 'temperature=tous&q=zorglub');
    });

    expect($apres)->toBe($avant)->and(implode("\n", array_column($requetes, 'sql')))->not->toContain('offset 0) as "companies"');
});

it('mot rare : un seul appel, et la requête d’avant ; deux lettres très fréquentes : le milieu d’un mot reste trouvé', function () {
    rmfCompte($this->espace);
    rmfFiches($this->espace, 100000000, 6000, 'Zq', 3);
    rmfFiches($this->espace, 200000000, 1, 'Bazqui', 0);
    rmfFiches($this->espace, 300000000, 3, 'Zorglub', 3);
    rmfBudget(0);

    $requetes = rmfRequetes(fn () => $this->getJson('/api/v1/crm/contacts-hub?temperature=tous&q=zorglub')->assertOk()->assertJsonCount(3, 'data'));
    expect(rmfAppels($requetes))->toBe(1)->and(rmfPage($requetes)['sql'])->toStartWith('select "companies"."id"')->not->toContain('offset 0) as "companies"');

    $bazqui = (int) DB::table('companies')->where('workspace_id', $this->espace)->where('siren', '200000001')->value('id');
    expect($this->getJson('/api/v1/crm/contacts-hub?temperature=tous&q=zq')->assertOk()->json('data.0.id'))->toBe($bazqui);
});

it('sous axion_app : aucune fiche d’un autre espace, et sans contacts.view_pii aucune recherche par adresse', function (string $role, int $trouvees) {
    foreach ([$this->espace, $this->autre] as $i => $espace) {
        rmfFiches($espace, ($i + 1) * 100000000, 5200, 'Zorglub', 3);
        DB::insert("INSERT INTO contacts (workspace_id, company_id, first_name, last_name, email) SELECT workspace_id, id, 'Zoé', 'Autre', 'vexor.' || siren || '@exemple.test' FROM companies WHERE workspace_id = ?", [$espace]);
    }
    rmfCompte($this->espace, $role);
    rmfBudget(0);
    DB::select("SELECT set_config('app.current_workspace_id', ?, false)", [$this->espace]);
    DB::statement('SET LOCAL ROLE axion_app');

    $lire = fn (string $q): array => array_column($this->getJson('/api/v1/crm/contacts-hub?per_page=50&temperature=tous&q=' . $q)->assertOk()->json('data'), 'siren');
    $requetes = rmfRequetes(function () use ($lire, $trouvees): void {
        expect($lire('zorglub'))->toHaveCount(50)->each->toStartWith('1');
        expect($lire('vexor'))->toHaveCount($trouvees)->each->toStartWith('1');
    });

    expect(implode("\n", array_column($requetes, 'sql')))->toContain('offset 0) as "companies"');
})->with([['viewer', 0], ['operator', 50]]);
