<?php

/**
 * Relations LinkedIn (lot A) — la table d'attente, la clé d'un profil et la règle de doublon à huit classes.
 * Le contrôle n'écrit RIEN. Personnes et profils entièrement fictifs.
 */

use App\Crm\RelationsLinkedin\ControleRelations;
use App\Crm\RelationsLinkedin\ImportRelations;
use App\Crm\RelationsLinkedin\ProfilRelation;
use App\Envoi\Conformite\RegistreOppositionLinkedin;
use App\Models\Workspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->ws = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-rl-a', 'name' => 'Espace RL', 'settings' => []])->id;
    $this->user = rlUtilisateur($this->ws);
    $this->entreprise = rlEntreprise($this->ws);
});

function rlUtilisateur(string $ws): string
{
    $id = (string) Str::uuid();
    DB::table('users')->insert(['id' => $id, 'email' => $id . '@example.test', 'name' => 'Personne factice', 'password_hash' => Hash::make('MotDePasseDeTest12345!'), 'current_workspace_id' => $ws]);

    return $id;
}

function rlEntreprise(string $ws): int
{
    return (int) DB::table('companies')->insertGetId([
        'workspace_id' => $ws, 'siren' => (string) random_int(100000000, 999999999), 'denomination' => 'ZZ Atelier',
        'discovery_source' => 'site', 'quality_score' => 0, 'signals' => '{}', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b',
        'field_origins' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @param array<string, mixed> $plus */
function rlContact(string $ws, int $entreprise, string $prenom, string $nom, ?string $lien = null, array $plus = []): int
{
    return (int) DB::table('contacts')->insertGetId($plus + [
        'workspace_id' => $ws, 'company_id' => $entreprise, 'first_name' => $prenom, 'last_name' => $nom, 'linkedin_url' => $lien,
        'discovery_source' => 'site', 'sources' => '["site"]', 'metadata' => '{}', 'legal_basis' => 'legitimate_interest_b2b',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function rlLigne(int $n, string $prenom, string $nom, string $url = '', string $date = '30 Dec 2025'): array
{
    return ['ligne' => $n, 'prenom' => $prenom, 'nom' => $nom, 'url' => $url, 'date' => $date];
}

function rlProfil(string $slug): string
{
    return 'https://www.linkedin.com/in/' . $slug;
}

/** @return array<int, string> numéro de ligne => classe */
function rlClasses(string $ws, string $user, array $lignes): array
{
    $r = (new ControleRelations)->controler($ws, $user, $lignes);

    return array_column($r['classes'], 'classe', 'ligne');
}

test('la clé d’un profil ne dépend ni de la forme du lien, ni de l’écriture des accents', function () {
    $compose = "h\u{00E9}l\u{00E8}ne-zz";
    $decompose = "he\u{0301}le\u{0300}ne-zz";
    foreach ([
        rlProfil($compose), 'fr.linkedin.com/in/' . $decompose . '/', 'https://linkedin.com/in/H%C3%A9l%C3%A8ne-ZZ?trk=x#y',
        rlProfil('he%CC%81le%CC%80ne-zz') . '/en',
    ] as $forme) {
        expect(ProfilRelation::cle($forme))->toBe($compose);
    }
    foreach (['', 'https://www.linkedin.com/company/zz', 'https://www.linkedin.com/pub/zz/1', 'https://lnkd.in/abc', 'zz-nu', rlProfil('ACoAABcDeFgHiJkLmNoPqRs')] as $sans) {
        expect(ProfilRelation::cle($sans))->toBeNull();
    }
});

test('les dates anglaises, françaises et ISO sont lues ; le reste n’est jamais deviné', function () {
    expect(ProfilRelation::date('30 Dec 2025'))->toBe('2025-12-30')
        ->and(ProfilRelation::date('3 févr. 2024'))->toBe('2024-02-03')
        ->and(ProfilRelation::date('14 juillet 2023'))->toBe('2023-07-14')
        ->and(ProfilRelation::date('1 juin 2023'))->toBe('2023-06-01')
        ->and(ProfilRelation::date('12 août 2022'))->toBe('2022-08-12')
        ->and(ProfilRelation::date('2021-05-09'))->toBe('2021-05-09')
        ->and(ProfilRelation::date('31 Feb 2024'))->toBeNull()
        ->and(ProfilRelation::date('09/05/2021'))->toBeNull()
        ->and(ProfilRelation::date(''))->toBeNull();
});

test('les huit classes, une par une', function () {
    rlContact($this->ws, $this->entreprise, 'Ines', 'Connue', rlProfil('ines-connue'));
    rlContact($this->ws, $this->entreprise, 'Paul', 'Sanslien');
    rlContact($this->ws, $this->entreprise, 'Rémy', 'Homonyme', rlProfil('remy-autre'));
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'first_name' => 'Lea', 'last_name' => 'Plume', 'linkedin_slug' => 'lea-plume']);
    (new RegistreOppositionLinkedin)->inscrire($this->ws, rlProfil('olga-refus'), 'essai fictif', 'test', 'manuel');
    DB::table('relations_linkedin')->insert(rlRelation($this->ws, $this->user, 'deja-la', 'Dora', 'Ancienne'));

    $classes = rlClasses($this->ws, $this->user, [
        rlLigne(2, '', ''),
        rlLigne(3, 'Olga', 'Refus', rlProfil('olga-refus')),
        rlLigne(4, 'Nadia', 'Neuve', rlProfil('nadia-neuve')),
        rlLigne(5, 'Nadia', 'Neuve', 'fr.linkedin.com/in/Nadia-Neuve/'),
        rlLigne(6, 'Dora', 'Ancienne', rlProfil('deja-la')),
        rlLigne(7, 'Ines', 'Connue', rlProfil('ines-connue')),
        rlLigne(8, 'Lea', 'Plume', rlProfil('lea-plume')),
        rlLigne(9, 'PAUL', 'SANSLIEN', rlProfil('paul-s')),
        rlLigne(10, 'Remy', 'Homonyme', rlProfil('remy-nouveau')),
    ]);

    expect($classes)->toBe([
        2 => 'illisible', 3 => 'refusee', 4 => 'nouvelle', 5 => 'repetee', 6 => 'deja_la', 7 => 'deja_crm', 8 => 'deja_presse',
        9 => 'douteuse', 10 => 'nouvelle',
    ]);
    $r = (new ControleRelations)->controler($this->ws, $this->user, [rlLigne(10, 'Remy', 'Homonyme', rlProfil('remy-nouveau'))]);
    expect($r['comptes']['homonymes'])->toBe(1);
});

/** @return array<string, mixed> */
function rlRelation(string $ws, string $user, string $profil, string $prenom, string $nom, string $le = '2025-12-30'): array
{
    return [
        'workspace_id' => $ws, 'utilisateur_id' => $user, 'profil' => $profil, 'profil_empreinte' => RegistreOppositionLinkedin::empreinte($profil),
        'prenom' => $prenom, 'nom' => $nom, 'relation_le' => $le, 'etat' => 'a_rattacher', 'lot' => (string) Str::uuid(), 'vue_le' => now(),
    ];
}

test('nom : emojis, parenthèses, virgule et inversion sont écartés avant comparaison', function () {
    rlContact($this->ws, $this->entreprise, 'Marc', 'Dupontel');
    expect(rlClasses($this->ws, $this->user, [
        rlLigne(2, 'Marc 🚀', 'Dupontel, PhD', rlProfil('m1-zz')),
        rlLigne(3, 'Dupontel', 'Marc (ZZ)', rlProfil('m2-zz')),
        rlLigne(4, 'Marc', 'Du Pontel', rlProfil('m3-zz')),
    ]))->toBe([2 => 'douteuse', 3 => 'douteuse', 4 => 'nouvelle']);
});

test('même nom et même date qu’une relation en attente, autre lien : à vérifier ; autre propriétaire : non', function () {
    DB::table('relations_linkedin')->insert(rlRelation($this->ws, $this->user, 'ancien-lien', 'Zoe', 'Changee'));
    expect(rlClasses($this->ws, $this->user, [rlLigne(2, 'Zoe', 'Changee', rlProfil('nouveau-lien'))]))->toBe([2 => 'douteuse'])
        ->and(rlClasses($this->ws, $this->user, [rlLigne(2, 'Zoe', 'Changee', rlProfil('nouveau-lien'), '1 Jan 2020')]))->toBe([2 => 'nouvelle'])
        ->and(rlClasses($this->ws, rlUtilisateur($this->ws), [rlLigne(2, 'Zoe', 'Changee', rlProfil('nouveau-lien'))]))->toBe([2 => 'nouvelle']);
});

test('un profil porté par un contact retiré ou mis à l’écart, ou refusé sous l’autre écriture, est refusé', function () {
    rlContact($this->ws, $this->entreprise, 'Ana', 'Retiree', rlProfil('ana-retiree'), ['deleted_at' => now()]);
    rlContact($this->ws, $this->entreprise, 'Bea', 'Ecartee', rlProfil('b%C3%A9a-zz'), ['metadata' => json_encode(['mis_a_l_ecart_le' => '2026-01-01'])]);
    (new RegistreOppositionLinkedin)->inscrire($this->ws, rlProfil("ce\u{0301}cile-zz"), 'essai fictif', 'test', 'manuel');

    expect(rlClasses($this->ws, $this->user, [
        rlLigne(2, 'Ana', 'Retiree', rlProfil('ana-retiree')),
        rlLigne(3, 'Bea', 'Ecartee', rlProfil("be\u{0301}a-zz")),
        rlLigne(4, 'Cecile', 'Refus', rlProfil("c\u{00E9}cile-zz")),
    ]))->toBe([2 => 'refusee', 3 => 'refusee', 4 => 'refusee']);
});

test('sans lien sûr : un nom connu est à vérifier, sinon la personne est nouvelle', function () {
    rlContact($this->ws, $this->entreprise, 'Hugo', 'Lie', rlProfil('hugo-lie'));
    expect(rlClasses($this->ws, $this->user, [
        rlLigne(2, 'Hugo', 'Lie'),
        rlLigne(3, 'Inconnu', 'Total', rlProfil('ACoAABcDeFgHiJkLmNoPqRs')),
        rlLigne(4, 'Inconnu', 'Total'),
    ]))->toBe([2 => 'douteuse', 3 => 'nouvelle', 4 => 'repetee']);
});

test('un autre espace ne voit ni les contacts, ni les refus, ni la table d’attente du premier', function () {
    rlContact($this->ws, $this->entreprise, 'Ines', 'Connue', rlProfil('ines-connue'));
    (new RegistreOppositionLinkedin)->inscrire($this->ws, rlProfil('olga-refus'), 'essai fictif', 'test', 'manuel');
    DB::table('relations_linkedin')->insert(rlRelation($this->ws, $this->user, 'deja-la', 'Dora', 'Ancienne'));
    $autre = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-rl-b', 'name' => 'Espace RL B', 'settings' => []])->id;

    expect(rlClasses($autre, $this->user, [
        rlLigne(2, 'Ines', 'Connue', rlProfil('ines-connue')), rlLigne(3, 'Olga', 'Refus', rlProfil('olga-refus')), rlLigne(4, 'Dora', 'Ancienne', rlProfil('deja-la')),
    ]))->toBe([2 => 'nouvelle', 3 => 'nouvelle', 4 => 'nouvelle']);
});

test('le contrôle n’écrit rien', function () {
    rlContact($this->ws, $this->entreprise, 'Paul', 'Sanslien');
    $avant = [DB::table('relations_linkedin')->count(), DB::table('contacts')->count(), DB::table('business_events')->count()];
    (new ControleRelations)->controler($this->ws, $this->user, [rlLigne(2, 'Nadia', 'Neuve', rlProfil('nadia-neuve')), rlLigne(3, 'Paul', 'Sanslien')]);
    expect([DB::table('relations_linkedin')->count(), DB::table('contacts')->count(), DB::table('business_events')->count()])->toBe($avant);
});

test('registre des refus illisible : tout le contrôle s’arrête', function () {
    DB::statement('ALTER TABLE envoi_oppositions_linkedin RENAME TO zz_cachee');
    expect(fn () => (new ControleRelations)->controler($this->ws, $this->user, [rlLigne(2, 'Nadia', 'Neuve', rlProfil('nadia-neuve'))]))->toThrow(RuntimeException::class);
});

test('la base refuse l’effacement, et une ligne retirée ne garde ni nom ni profil', function () {
    DB::table('relations_linkedin')->insert(rlRelation($this->ws, $this->user, 'deja-la', 'Dora', 'Ancienne'));
    foreach (['DELETE FROM relations_linkedin', 'TRUNCATE relations_linkedin', "UPDATE relations_linkedin SET etat = 'retiree'"] as $sql) {
        expect(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class);
    }
    DB::table('relations_linkedin')->update(['etat' => 'retiree', 'prenom' => null, 'nom' => null, 'profil' => null]);
    expect((bool) DB::selectOne("SELECT has_table_privilege('axion_app', 'relations_linkedin', 'DELETE') AS oui")->oui)->toBeFalse()
        ->and((bool) DB::selectOne("SELECT relforcerowsecurity AS oui FROM pg_class WHERE relname = 'relations_linkedin'")->oui)->toBeTrue();
});

test('sous le rôle applicatif, soumis à l’isolement par espace : contrôle puis import passent', function () {
    rlContact($this->ws, $this->entreprise, 'Ines', 'Connue', rlProfil('ines-connue'));
    $lignes = [rlLigne(2, 'Nadia', 'Neuve', rlProfil('nadia-neuve')), rlLigne(3, 'Ines', 'Connue', rlProfil('ines-connue'))];
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
        $c = (new ControleRelations)->controler($this->ws, $this->user, $lignes);
        $r = (new ImportRelations)->importer($this->ws, $this->user, $lignes, $c['comptes']);
        expect($r['etat'])->toBe('fait')->and($r['ajoutees'] ?? null)->toBe(1)->and($r['reliees'] ?? null)->toBe(1);
    } finally {
        DB::rollBack();
    }
});

test('liens piégés : page de société, caractère invisible, double encodage, version mobile, lien vide', function () {
    foreach (['https://www.linkedin.com/company/in/zz-societe', 'https://www.linkedin.com/school/zz/in/zz-ecole', rlProfil('zz%00nul'), rlProfil('zz%07son'),
        rlProfil(''), 'https://exemple.test/in/zz-autre-site', 'https://www.linkedin.com/feed?u=/in/zz-param', rlProfil(str_repeat('z', 101))] as $sans) {
        expect(ProfilRelation::cle($sans))->toBeNull($sans);
    }
    foreach (['HTTPS://WWW.LINKEDIN.COM/IN/ZZ-MARC/', 'https://de.linkedin.com/in/zz-marc/details/experience?locale=de_DE', 'https://www.linkedin.com/mwlite/in/zz-marc',
        ' linkedin.com/in/zz-marc# '] as $avec) {
        expect(ProfilRelation::cle($avec))->toBe('zz-marc', $avec);
    }
    expect(ProfilRelation::cle(rlProfil('h%25C3%25A9l-zz')))->toBe("h\u{00E9}l-zz");
    // Un tel lien traverse le contrôle entier sans panne.
    expect(rlClasses($this->ws, $this->user, [rlLigne(2, 'Nadia', 'Neuve', rlProfil('zz%00nul')), rlLigne(3, '', '', rlProfil('zz%00nul'))]))->toBe([2 => 'nouvelle', 3 => 'illisible']);
});

test('un identifiant interne refusé ou porté par une fiche retirée est reconnu, même sans nom', function () {
    (new RegistreOppositionLinkedin)->inscrire($this->ws, rlProfil('ACoAAOpposeeFgHiJkLmNoPqRs'), 'essai fictif', 'test', 'manuel');
    rlContact($this->ws, $this->entreprise, 'Ana', 'Retiree', rlProfil('ACoAARetireeFgHiJkLmNoPqRs'), ['deleted_at' => now()]);
    expect(rlClasses($this->ws, $this->user, [
        rlLigne(2, 'Olga', 'Refus', rlProfil('ACoAAOpposeeFgHiJkLmNoPqRs')), rlLigne(3, 'Autre', 'Nom', rlProfil('ACoAARetireeFgHiJkLmNoPqRs')), rlLigne(4, '', '', rlProfil('ACoAAInconnueGhIjKlMnOpQrSt')),
    ]))->toBe([2 => 'refusee', 3 => 'refusee', 4 => 'illisible']);
});

test('une fiche du même nom dont le lien n’est pas comparable vaut « sans lien » : à vérifier', function () {
    rlContact($this->ws, $this->entreprise, 'Paul', 'Interne', rlProfil('ACoAABcDeFgHiJkLmNoPqRs'));
    rlContact($this->ws, $this->entreprise, 'Lise', 'Societe', 'https://www.linkedin.com/company/zz');
    DB::table('journalists')->insert(['workspace_id' => $this->ws, 'first_name' => 'Lea', 'last_name' => 'Plume', 'linkedin_slug' => 'acoaabcdefghijklmnopqrs']);
    expect(rlClasses($this->ws, $this->user, [
        rlLigne(2, 'Paul', 'Interne', rlProfil('paul-interne')), rlLigne(3, 'Lise', 'Societe', rlProfil('lise-societe')), rlLigne(4, 'Lea', 'Plume', rlProfil('lea-plume')),
    ]))->toBe([2 => 'douteuse', 3 => 'douteuse', 4 => 'douteuse']);
});

test('une relation retirée ne revient jamais, même sous une autre forme du lien ; un nom non latin reste distinct', function () {
    DB::table('relations_linkedin')->insert(['etat' => 'retiree', 'prenom' => null, 'nom' => null, 'profil' => null] + rlRelation($this->ws, $this->user, 'zoe-retiree', 'x', 'x'));
    $lignes = [rlLigne(2, 'Zoe', 'Retiree', 'https://fr.linkedin.com/in/Zoe-Retiree/?trk=a'), rlLigne(3, '伟', '王'), rlLigne(4, '娜', '李'), rlLigne(5, "He\u{0301}le\u{0300}ne", 'Zz'), rlLigne(6, 'Hélène', 'Zz')];
    $r = (new ControleRelations)->controler($this->ws, $this->user, $lignes);
    expect(array_column($r['classes'], 'classe', 'ligne'))->toBe([2 => 'deja_la', 3 => 'nouvelle', 4 => 'nouvelle', 5 => 'nouvelle', 6 => 'repetee']);
    (new ImportRelations)->importer($this->ws, $this->user, $lignes, $r['comptes']);
    expect(DB::table('relations_linkedin')->where('etat', 'retiree')->whereNull('nom')->count())->toBe(1)->and(DB::table('relations_linkedin')->count())->toBe(4);
});

test('deux espaces étanches sous le rôle applicatif : ni lecture, ni écriture chez l’autre', function () {
    DB::table('relations_linkedin')->insert(rlRelation($this->ws, $this->user, 'deja-la', 'Dora', 'Ancienne'));
    $autre = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'ws-rl-c', 'name' => 'Espace RL C', 'settings' => []])->id;
    DB::beginTransaction();
    try {
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
        $vues = fn (string $ws): int => WorkspaceContext::run($ws, fn () => DB::table('relations_linkedin')->count());
        expect($vues($this->ws))->toBe(1)->and($vues($autre))->toBe(0)
            ->and(WorkspaceContext::run($autre, fn () => DB::table('relations_linkedin')->update(['nom' => 'Pris'])))->toBe(0)
            ->and(fn () => WorkspaceContext::run($autre, fn () => DB::transaction(fn () => DB::table('relations_linkedin')->insert(rlRelation($this->ws, $this->user, 'intrus', 'A', 'B')))))
            ->toThrow(QueryException::class);
    } finally {
        DB::rollBack();
    }
});
