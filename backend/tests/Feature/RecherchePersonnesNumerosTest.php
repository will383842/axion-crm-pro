<?php

use App\Crm\Referentiels\ReferentielSecteurs;
use App\Models\User;
use App\Models\Workspace;
use App\Support\RechercheNumero;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/*
 * Recette V1-V2, F3, F4, F5 et F8 : une personne se trouve comme on l'écrit, un numéro aussi, et la recherche ne montre jamais plus que
 * les droits du compte. Données inventées.
 */
const RPN_MIGRATION = 'migrations/2026_12_27_000895_recherche_personnes_par_nom.php';

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    config()->set('crm.console_v2', true);
    $this->espace = rpnEspace();
    $this->autre = rpnEspace();
    foreach ([$this->espace, $this->autre] as $i => $espace) {
        $media = DB::table('media')->insertGetId(['workspace_id' => $espace, 'name' => 'Écho Zébré', 'media_type' => 'presse_quotidien', 'email' => 'redaction@exemple.test']);
        DB::table('journalists')->insert(['workspace_id' => $espace, 'media_id' => $media, 'first_name' => 'Hélène', 'last_name' => 'Zépion-Brûlé', 'email' => 'helene@exemple.test', 'phone' => '+33199000001']);
        rpnContact($espace, '90000000' . $i, 'Hélène', 'Zépion-Brûlé', 'boite.privee@exemple.test');
        rpnContact($espace, '90000001' . $i, 'Hélène', 'Autre');
    }
});

function rpnEspace(): string
{
    return (string) Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'rpn-' . Str::random(8), 'name' => 'Rpn'])->id;
}

function rpnContact(string $espace, string $siren, string $prenom, string $nom, ?string $email = null, string $etape = 'nouveau'): int
{
    $fiche = DB::table('companies')->insertGetId(['workspace_id' => $espace, 'siren' => $siren, 'denomination' => 'Société ' . $siren, 'signals' => '{}', 'metadata' => '{}', 'lifecycle_stage' => $etape]);

    return (int) DB::table('contacts')->insertGetId(['workspace_id' => $espace, 'company_id' => $fiche, 'first_name' => $prenom, 'last_name' => $nom, 'email' => $email]);
}

function rpnCompte(string $espace, string $role = 'admin'): void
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

dataset('écritures du nom', ['Hélène Zépion-Brûlé', 'Zépion-Brûlé Hélène', 'helene zepion brule', 'ZEPION', 'brulé', 'hél zép', "He\u{301}le\u{300}ne Zépion"]);

it('F3 : trouve la personne dans Contacts, Journalistes et Ctrl K, et elle seule', function (string $saisie) {
    rpnCompte($this->espace, 'viewer');
    $q = urlencode($saisie);
    $noms = fn (string $url, string $cle): array => array_column($this->getJson('/api/v1' . $url)->assertOk()->json($cle), 'last_name');

    expect($noms("/contacts?filter[nom]={$q}", 'data'))->toBe(['Zépion-Brûlé'])
        ->and($noms("/journalists?filter[nom]={$q}", 'data'))->toBe(['Zépion-Brûlé'])
        ->and($noms("/search?q={$q}", 'contacts'))->toBe(['Zépion-Brûlé'])
        ->and($noms("/search?q={$q}", 'journalistes'))->toBe(['Zépion-Brûlé']);
    $hub = $this->getJson("/api/v1/crm/contacts-hub?temperature=tous&q={$q}")->assertOk()->json('data');
    expect(array_column($hub, 'siren'))->toBe(['900000000']);
})->with('écritures du nom');

it('F3 : le prénom seul rend toutes ses personnes ; dans une liste, un mot se cherche par son début ; un joker n’en est pas un', function () {
    rpnCompte($this->espace);
    $total = fn (string $q): int => count($this->getJson('/api/v1/contacts?filter[nom]=' . urlencode($q))->assertOk()->json('data'));

    expect($total('helene'))->toBe(2)->and($total('elene'))->toBe(0)->and($total('%'))->toBe(0)->and($total('h_l'))->toBe(0)->and($total('-'))->toBe(0)
        ->and(count($this->getJson('/api/v1/search?q=elene')->json('contacts')))->toBe(2);
});

it('F3 : Ctrl K trouve un média sans accent, et ne rend aucune coordonnée d’un journaliste ni d’un média', function () {
    rpnCompte($this->espace);
    $r = $this->getJson('/api/v1/search?q=echo%20zebre')->assertOk();
    expect($r->json('medias'))->toHaveCount(1)->and(array_keys($r->json('medias.0')))->toBe(['id', 'name']);

    $j = $this->getJson('/api/v1/search?q=zepion')->assertOk()->json('journalistes.0');
    expect(array_keys($j))->toBe(['id', 'first_name', 'last_name', 'media'])->and($j['media'])->toBe('Écho Zébré');
});

it('sans contacts.view_pii, une adresse ne se devine pas par la recherche', function (string $role, int $trouves) {
    rpnCompte($this->espace, $role);
    expect($this->getJson('/api/v1/search?q=boite.privee')->assertOk()->json('contacts'))->toHaveCount($trouves)
        ->and($this->getJson('/api/v1/crm/contacts-hub?temperature=tous&q=boite.privee')->assertOk()->json('data'))->toHaveCount($trouves);
})->with([['viewer', 0], ['operator', 1]]);

it('F4 : dit combien de fiches répondent hors de la vue, avec les mêmes filtres', function () {
    rpnCompte($this->espace);
    rpnContact($this->espace, '900000020', 'Zoé', 'Zépion', etape: 'qualifie');
    $lire = fn (string $suite) => $this->getJson('/api/v1/crm/contacts-hub?' . $suite)->assertOk();

    $actifs = $lire('q=zepion');
    expect(array_column($actifs->json('data'), 'siren'))->toBe(['900000020'])->and($actifs->json('meta.hors_vue.nombre'))->toBe(1)
        ->and($lire('q=zepion&temperature=froids')->json('meta.hors_vue.nombre'))->toBe(1)
        ->and($lire('q=zepion&relation_type=client')->json('meta.hors_vue.nombre'))->toBe(0)
        ->and($lire('q=introuvable')->json('meta.hors_vue.nombre'))->toBe(0)
        // Une seule lettre, trop court pour l'index : la liste répond, le nombre n'est pas inventé.
        ->and($lire('q=z')->json('meta.hors_vue'))->toBe(['nombre' => null])
        ->and($lire('q=z&temperature=tous')->json('data'))->toHaveCount(2)
        ->and($lire('q=zo&temperature=froids')->json('meta.hors_vue'))->toBe(['nombre' => 1])
        ->and($lire('q=zo&temperature=tous')->json('data'))->toHaveCount(1)
        ->and($lire('q=zepion&temperature=tous')->json('meta'))->not->toHaveKey('hors_vue')
        ->and($lire('')->json('meta'))->not->toHaveKey('hors_vue');
});

it('Contacts choisit les fiches par les index : nom, SIREN, personne et adresse, comme la condition écrite', function () {
    rpnCompte($this->espace);
    $sirens = fn (string $q): array => array_column($this->getJson('/api/v1/crm/contacts-hub?temperature=tous&q=' . urlencode($q))->assertOk()->json('data'), 'siren');
    $sql = [];
    DB::listen(function ($r) use (&$sql): void {
        $sql[] = $r->sql;
    });

    expect($sirens('société 900000010'))->toBe(['900000010'])->and($sirens('9000000'))->toHaveCount(2)
        ->and($sirens('BOITE.PRIVEE@'))->toBe(['900000000'])->and($sirens('autre'))->toBe(['900000010']);
    expect(implode("\n", $sql))->toContain('fiches_recherche_ids')->toContain('companies.id = ANY(');
});

it('sous axion_app, les deux fonctions ne rendent rien hors de l’espace du contexte, et sont refusées à PUBLIC', function () {
    $contexte = fn (?string $e) => DB::select("SELECT set_config('app.current_workspace_id', ?, false)", [$e ?? '']);
    $trouves = fn (string $e): array => [
        count(DB::select("SELECT * FROM public.personnes_recherche_ids(?::uuid, '{zepion}', true, NULL)", [$e])),
        count(DB::select("SELECT * FROM public.fiches_recherche_ids(?::uuid, 'zepion', '{zepion}', true, 50)", [$e])),
    ];
    DB::statement('SET LOCAL ROLE axion_app');
    $contexte($this->espace);
    expect($trouves($this->espace))->toBe([1, 1])->and($trouves($this->autre))->toBe([0, 0]);
    $contexte(null);
    expect($trouves($this->espace))->toBe([0, 0]);
    DB::statement('RESET ROLE');

    $fonctions = DB::select(<<<'SQL'
        SELECT p.prosecdef AS definer, array_to_string(p.proconfig, ',') AS config,
               EXISTS (SELECT 1 FROM aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) a WHERE a.grantee = 0) AS a_tous
          FROM pg_proc p WHERE p.proname IN ('personnes_recherche_ids', 'fiches_recherche_ids')
    SQL);
    expect($fonctions)->toHaveCount(2);
    foreach ($fonctions as $f) {
        expect($f->definer)->toBeTrue()->and($f->a_tous)->toBeFalse()->and($f->config)->toContain('search_path=pg_catalog, public, pg_temp');
    }
});

it('au-delà du plafond, les fiches trop nombreuses se disent par une ligne nulle, jamais par une liste coupée', function () {
    DB::select("SELECT set_config('app.current_workspace_id', ?, false)", [$this->espace]);
    $lire = fn (int $plafond): array => array_column(DB::select("SELECT id FROM public.fiches_recherche_ids(?::uuid, 'societe', '{societe}', false, ?) t(id)", [$this->espace, $plafond]), 'id');
    expect($lire(1))->toBe([null])->and($lire(2))->toHaveCount(2)->not->toContain(null);
});

it('une fiche qui répond par trois contacts ne cache pas la suivante : la liste coupée se dit « trop large »', function (string $terme, bool $adresses) {
    $premier = rpnContact($this->espace, '900000030', 'Un', 'Xénaki', 'xenaki1@exemple.test');
    $fiche = DB::table('contacts')->where('id', $premier)->value('company_id');
    foreach ([2, 3] as $i) {
        DB::table('contacts')->insert(['workspace_id' => $this->espace, 'company_id' => $fiche, 'first_name' => 'Un' . $i, 'last_name' => 'Xénaki', 'email' => "xenaki{$i}@exemple.test"]);
    }
    rpnContact($this->espace, '900000031', 'Autre', 'Xénaki', 'xenaki4@exemple.test');
    DB::select("SELECT set_config('app.current_workspace_id', ?, false)", [$this->espace]);
    $lire = fn (int $plafond): array => array_column(DB::select('SELECT id FROM public.fiches_recherche_ids(?::uuid, ?, ?::text[], ?, ?) t(id)', [$this->espace, $terme, $adresses ? '{}' : '{xenaki}', $adresses, $plafond]), 'id');

    expect($lire(2))->toBe([null])->and($lire(4))->toHaveCount(2)->toContain($fiche);
})->with(['par nom' => ['xenaki', false], 'par adresse' => ['xenaki', true]]);

it('un nom court (« Li », « Wu Li ») est choisi par les index, et rien n’est perdu', function () {
    rpnCompte($this->espace);
    rpnContact($this->espace, '900000040', 'Wu', 'Li');
    rpnContact($this->espace, '900000041', 'Anne', 'Li-Durand');
    DB::table('companies')->insert([
        ['workspace_id' => $this->espace, 'siren' => '900000042', 'denomination' => 'Hôtel-Wu', 'signals' => '{}', 'metadata' => '{}'],
        ['workspace_id' => $this->espace, 'siren' => '900000043', 'denomination' => 'Wu & Fils', 'signals' => '{}', 'metadata' => '{}'],
    ]);
    $sql = [];
    DB::listen(function ($r) use (&$sql): void {
        $sql[] = $r->sql;
    });
    $sirens = function (string $q) use (&$sql): array {
        $sql = [];
        $trouves = array_column($this->getJson('/api/v1/crm/contacts-hub?temperature=tous&q=' . urlencode($q))->assertOk()->json('data'), 'siren');
        expect(implode("\n", $sql))->toContain('companies.id = ANY(');
        sort($trouves);

        return $trouves;
    };

    expect($sirens('Li'))->toBe(['900000040', '900000041'])->and($sirens('Wu Li'))->toBe(['900000040'])
        ->and($sirens('wu'))->toBe(['900000040', '900000042', '900000043'])->and($sirens('Wu &'))->toContain('900000043');
});

it('ancienne liste : une lettre ne ramène pas tous ses identifiants, ne perd personne, et un nom court se trouve', function () {
    rpnCompte($this->espace);
    $fiche = rpnContact($this->espace, '900000050', 'Wu', 'Li');
    DB::insert("INSERT INTO contacts (workspace_id, company_id, first_name, last_name) SELECT ?, company_id, 'Inventé', 'Nom' || g FROM contacts, generate_series(1, 5001) g WHERE id = ?", [$this->espace, $fiche]);
    $liaisons = [];
    DB::listen(function ($r) use (&$liaisons): void {
        $liaisons = [...$liaisons, ...array_map(static fn ($l): int => is_string($l) ? strlen($l) : 0, $r->bindings)];
    });
    $lire = fn (string $q) => $this->getJson('/api/v1/contacts?per_page=10&' . $q)->assertOk();

    expect($lire('filter[nom]=n')->json('data'))->toHaveCount(10)
        ->and($lire('filter[nom]=n&page=501')->json('data'))->toHaveCount(1)
        ->and(max($liaisons))->toBeLessThan(5000)
        ->and(array_column($lire('filter[nom]=li')->json('data'), 'last_name'))->toBe(['Li'])
        ->and(array_column($lire('filter[nom]=li%20wu')->json('data'), 'last_name'))->toBe(['Li']);
});

it('déploiement : tant que les fonctions de 000895 n’existent pas, ou sont refusées, chaque recherche répond', function (string $avant) {
    rpnCompte($this->espace, 'viewer');
    DB::unprepared($avant);
    $noms = fn (string $url, string $cle): array => array_column($this->getJson('/api/v1' . $url)->assertOk()->assertJsonMissingPath('meta.degraded')->json($cle), 'last_name');

    expect($noms('/contacts?filter[nom]=zepion%20helene', 'data'))->toBe(['Zépion-Brûlé'])
        ->and($noms('/journalists?filter[nom]=zepion%20helene', 'data'))->toBe(['Zépion-Brûlé'])
        ->and($noms('/search?q=zepion%20helene', 'contacts'))->toBe(['Zépion-Brûlé'])
        ->and($noms('/search?q=zepion', 'journalistes'))->toBe(['Zépion-Brûlé'])
        ->and($this->getJson('/api/v1/search?q=boite.privee')->assertOk()->json('contacts'))->toBe([]);
    $hub = $this->getJson('/api/v1/crm/contacts-hub?temperature=tous&q=zepion%20helene')->assertOk();
    expect(array_column($hub->json('data'), 'siren'))->toBe(['900000000'])
        ->and($this->getJson('/api/v1/crm/contacts-hub?q=zepion')->assertOk()->json('meta.hors_vue'))->toBe(['nombre' => null]);
})->with([
    'absentes' => ['DROP INDEX idx_contacts_nom_personne_trgm; DROP FUNCTION public.fiches_recherche_ids, public.personnes_recherche_ids, public.cle_nom_personne'],
    'pas encore accordées' => ['REVOKE EXECUTE ON FUNCTION public.fiches_recherche_ids, public.personnes_recherche_ids FROM axion_app; SET LOCAL ROLE axion_app'],
]);

it('l’index des noms sert la recherche, et sa pose se rejoue', function () {
    (require database_path(RPN_MIGRATION))->up();
    expect(DB::scalar("SELECT indisvalid FROM pg_index WHERE indexrelid = to_regclass('idx_contacts_nom_personne_trgm')"))->toBeTrue();
    $fiche = DB::table('companies')->where('workspace_id', $this->espace)->value('id');
    DB::insert("INSERT INTO contacts (workspace_id, company_id, first_name, last_name) SELECT ?, ?, 'Inventé', 'Nom' || g FROM generate_series(1, 3000) g", [$this->espace, $fiche]);
    DB::statement('ANALYZE contacts');
    // Les entrées en attente, y compris celles des essais précédents annulés, gonflent le coût estimé de l'index : rangées d'abord.
    DB::select("SELECT gin_clean_pending_list('idx_contacts_nom_personne_trgm')");
    $plan = implode("\n", array_map(static fn ($l): string => (string) current((array) $l), DB::select(
        "EXPLAIN SELECT id FROM contacts WHERE deleted_at IS NULL AND public.cle_nom_personne(first_name, last_name) LIKE '% zepion%'",
    )));
    expect($plan)->toContain('idx_contacts_nom_personne_trgm');
});

it('F8 : un numéro se trouve sous toutes ses écritures, dans Prospects et Ctrl K, sauf sans le droit de le voir', function (string $saisie) {
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $this->espace, 'domaine' => 'site.exemple.test']);
    foreach (['Agent Cherché' => '+33639980012', 'Agent Témoin' => '+33700000000'] as $nom => $numero) {
        DB::table('commerciaux_collectes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $this->espace, 'site_id' => $site, 'url' => 'https://exemple.test/' . Str::random(8), 'moteur' => 'http', 'nom' => $nom, 'telephone' => $numero]);
    }
    $q = urlencode($saisie);

    rpnCompte($this->espace, 'operator');
    expect(array_column($this->getJson("/api/v1/prospects-apporteurs?q={$q}")->assertOk()->json('data'), 'nom'))->toBe(['Agent Cherché'])
        ->and(array_column($this->getJson("/api/v1/search?q={$q}")->assertOk()->json('prospects_apporteurs'), 'nom'))->toBe(['Agent Cherché']);
    rpnCompte($this->espace, 'viewer');
    expect($this->getJson("/api/v1/prospects-apporteurs?q={$q}")->assertOk()->json('data'))->toBe([])
        ->and($this->getJson("/api/v1/search?q={$q}")->assertOk()->json('prospects_apporteurs'))->toBe([]);
})->with(['0639980012', '06 39 98 00 12', '06.39.98.00.12', '+33639980012', '+33 6 39 98 00 12', '+33 (0)6 39 98 00 12', '0033639980012', '00 33 6 39 98', '06 39', '+33 06 39', '39 98 00']);

it('F8 : ce qui n’est pas un numéro n’en devient pas un ; l’outre-mer se trouve par son numéro national', function () {
    expect(RechercheNumero::motifs('Agent 06'))->toBe([])->and(RechercheNumero::motifs(' + '))->toBe([])
        ->and(RechercheNumero::motifs('0692 12'))->toContain('+26269212%')->and(RechercheNumero::motifs('00'))->toBe(['%00%']);
});

it('F5 : la liste des filtres porte les secteurs ajoutés et renommés, et les fédérations acceptent un secteur ajouté', function () {
    DB::table('referentiel_secteurs')->insert(['code' => 'essai_zz', 'libelle' => 'Essai ZZ', 'actif' => true, 'ordre' => 900]);
    DB::table('referentiel_secteurs')->where('code', 'automobile')->update(['libelle' => 'Automobile ZZ', 'actif' => false]);
    ReferentielSecteurs::reinitialiser();
    rpnCompte($this->espace, 'viewer');

    $tous = collect($this->getJson('/api/v1/secteurs?tous=1')->assertOk()->json())->keyBy('code');
    expect($tous['essai_zz'])->toBe(['code' => 'essai_zz', 'libelle' => 'Essai ZZ', 'actif' => true])
        ->and($tous['automobile'])->toBe(['code' => 'automobile', 'libelle' => 'Automobile ZZ', 'actif' => false])
        ->and(array_column($this->getJson('/api/v1/secteurs')->json(), 'code'))->toContain('essai_zz')->not->toContain('automobile');
    $this->getJson('/api/v1/federations?secteur=essai_zz')->assertOk();
    $this->getJson('/api/v1/federations?secteur=inconnu')->assertStatus(422);
    ReferentielSecteurs::reinitialiser();
});

it('F3 : dans Contacts, un mot se cherche fiche par fiche, sans relire d’abord tous les contacts', function () {
    rpnCompte($this->espace);
    $sql = [];
    DB::listen(function ($q) use (&$sql): void {
        $sql[] = $q->sql;
    });
    $trouves = array_column($this->getJson('/api/v1/crm/contacts-hub?temperature=tous&q=zepion')->assertOk()->json('data'), 'siren');

    expect($trouves)->toBe(['900000000'])
        ->and(implode("\n", $sql))->toMatch('/exists \(select \* from "contacts" .* offset 0\)/');
});
