<?php

use App\Crm\Referentiels\Classement;
use App\Crm\Referentiels\ReferentielSecteurs;
use App\Models\User;
use App\Models\Workspace;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PermissionsAndRolesSeeder::class);
    ReferentielSecteurs::reinitialiser();
});

afterEach(function () {
    // La mémoire par processus ne doit pas fuir d'un test à l'autre.
    ReferentielSecteurs::reinitialiser();
});

/** Un compte du rôle donné (`owner` gère le référentiel, `admin` et `viewer` non). */
function compteSecteursV205b(string $role): User
{
    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'sect-' . Str::random(8), 'name' => 'Espace secteurs']);
    $compte = User::create([
        'id' => (string) Str::uuid(),
        'email' => $role . '-' . Str::random(6) . '@secteurs.test',
        'name' => 'Compte ' . $role,
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace->id,
        'first_login_completed_at' => now(),
    ]);
    setPermissionsTeamId($espace->id);
    $compte->assignRole($role);

    return $compte;
}

it('sans droit : 403 en lecture comme en écriture, et rien ne change', function () {
    $avant = DB::table('referentiel_secteurs')->count();
    $viewer = compteSecteursV205b('viewer');

    $this->actingAs($viewer)->getJson('/api/v1/reglages/secteurs')->assertForbidden();
    $this->actingAs($viewer)->postJson('/api/v1/reglages/secteurs', ['libelle' => 'Spatial'])->assertForbidden();
    $this->actingAs($viewer)->putJson('/api/v1/reglages/secteurs/btp', ['actif' => false])->assertForbidden();

    expect(DB::table('referentiel_secteurs')->count())->toBe($avant);
    expect((bool) DB::table('referentiel_secteurs')->where('code', 'btp')->value('actif'))->toBeTrue();
});

it('ajoute un secteur SANS code saisi : le code vient du libellé, l ordre suit', function () {
    $owner = compteSecteursV205b('owner');
    $dernier = (int) DB::table('referentiel_secteurs')->max('ordre');

    $this->actingAs($owner)->postJson('/api/v1/reglages/secteurs', ['libelle' => 'Spatial et défense'])
        ->assertCreated()->assertJsonPath('code', 'spatial_et_defense')->assertJsonPath('actif', true);

    expect((int) DB::table('referentiel_secteurs')->where('code', 'spatial_et_defense')->value('ordre'))->toBe($dernier + 1);
    expect(ReferentielSecteurs::liste())->toHaveKey('spatial_et_defense');
});

it('refuse un libellé vide ou un doublon (422), sans rien écrire', function () {
    $owner = compteSecteursV205b('owner');
    $avant = DB::table('referentiel_secteurs')->count();

    $this->actingAs($owner)->postJson('/api/v1/reglages/secteurs', ['libelle' => ' '])->assertUnprocessable();
    $this->actingAs($owner)->postJson('/api/v1/reglages/secteurs', ['libelle' => 'Industrie'])->assertUnprocessable();

    expect(DB::table('referentiel_secteurs')->count())->toBe($avant);
});

it('renomme sans changer le code, désactive sans supprimer', function () {
    $owner = compteSecteursV205b('owner');

    $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/btp', ['libelle' => 'Construction'])
        ->assertOk()->assertJsonPath('code', 'btp')->assertJsonPath('libelle', 'Construction');
    $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/btp', ['actif' => false])->assertOk();

    expect(DB::table('referentiel_secteurs')->where('code', 'btp')->exists())->toBeTrue();
    expect(ReferentielSecteurs::liste(true))->not->toHaveKey('btp');
    expect(ReferentielSecteurs::liste())->toHaveKey('btp');
});

it('« non classé » ne se désactive pas ; un code inconnu donne 404 ; aucune route de suppression', function () {
    $owner = compteSecteursV205b('owner');

    $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/non_classe', ['actif' => false])->assertUnprocessable();
    $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/nexiste_pas', ['actif' => false])->assertNotFound();
    $this->actingAs($owner)->deleteJson('/api/v1/reglages/secteurs/btp')->assertStatus(405);
});

it('les filtres lisent la table : GET /secteurs ne rend que les actifs', function () {
    DB::table('referentiel_secteurs')->where('code', 'droit')->update(['actif' => false]);
    $viewer = compteSecteursV205b('viewer');

    $codes = collect($this->actingAs($viewer)->getJson('/api/v1/secteurs')->assertOk()->json())->pluck('code')->all();

    expect($codes)->not->toContain('droit')->and($codes)->toContain('btp');
});

it('le classement lit la table : libellé renommé ; un secteur DÉSACTIVÉ reste conservé sur la fiche', function () {
    DB::table('referentiel_secteurs')->where('code', 'btp')->update(['libelle' => 'Construction']);
    DB::table('referentiel_secteurs')->where('code', 'droit')->update(['actif' => false]);
    ReferentielSecteurs::reinitialiser();

    expect(Classement::libelleSecteur('btp'))->toBe('Construction');
    // Désactiver n'efface JAMAIS le secteur d'une fiche : tous les codes comptent, actifs ou non.
    expect(Classement::secteurRetenu('non_classe', 'droit'))->toBe('droit');
    expect(Classement::secteurRetenu('non_classe', 'btp'))->toBe('btp');
    expect(Classement::secteurRetenu('non_classe', 'inconnu_du_referentiel'))->toBe('non_classe');
    expect(Classement::secteursConservables())->toContain("'droit'")->and(Classement::secteursConservables())->toContain("'btp'");
    // 'actif' ne sert qu'aux filtres et aux nouvelles saisies.
    expect(ReferentielSecteurs::liste(true))->not->toHaveKey('droit');
});

it('table illisible : repli sur la constante, jamais une liste vide, et la transaction reste saine', function () {
    // Panne simulée sans toucher au schéma : la table sort du chemin de recherche (transaction du test conservée).
    $chemin = (string) DB::selectOne('SHOW search_path')->search_path;
    DB::statement('SET LOCAL search_path TO pg_catalog');
    ReferentielSecteurs::reinitialiser();

    try {
        expect(ReferentielSecteurs::liste())->toHaveKey('btp');
    } finally {
        DB::statement("SET LOCAL search_path TO {$chemin}");
    }

    // Pas de 25P02 : la transaction est toujours utilisable, et la table revient dès qu'elle est lisible.
    expect(DB::table('referentiel_secteurs')->count())->toBeGreaterThan(0);
    ReferentielSecteurs::reinitialiser();
    expect(ReferentielSecteurs::liste())->toHaveKey('btp');
});

it('actif: null est refusé (422) et ne désactive rien', function () {
    $owner = compteSecteursV205b('owner');

    $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/btp', ['actif' => null])->assertUnprocessable();

    expect((bool) DB::table('referentiel_secteurs')->where('code', 'btp')->value('actif'))->toBeTrue();
});

it('un ajout simultané (conflit d unicité à l insertion) rend 422 et non 500', function () {
    $owner = compteSecteursV205b('owner');
    $avant = DB::table('referentiel_secteurs')->count();
    // Simule le concurrent qui a pris le code ou l'ordre entre notre lecture et notre insertion.
    DB::unprepared(<<<'SQL'
        CREATE FUNCTION secteurs_test_conflit() RETURNS trigger AS $f$
        BEGIN RAISE EXCEPTION 'conflit simulé' USING ERRCODE = '23505'; END $f$ LANGUAGE plpgsql;
        CREATE TRIGGER secteurs_test_conflit BEFORE INSERT ON referentiel_secteurs FOR EACH ROW EXECUTE FUNCTION secteurs_test_conflit();
        SQL);

    $this->actingAs($owner)->postJson('/api/v1/reglages/secteurs', ['libelle' => 'Spatial'])->assertUnprocessable();

    expect(DB::table('referentiel_secteurs')->count())->toBe($avant);
});

it('la base refuse de changer un code ou de désactiver non_classe, même hors de l écran', function () {
    expect(fn () => DB::table('referentiel_secteurs')->where('code', 'btp')->update(['code' => 'batiment']))->toThrow(QueryException::class);
});

it('la base refuse de désactiver non_classe', function () {
    expect(fn () => DB::table('referentiel_secteurs')->where('code', 'non_classe')->update(['actif' => false]))->toThrow(QueryException::class);
});

it('le rôle applicatif peut lire, ajouter et modifier, mais jamais supprimer', function () {
    $droits = fn (string $d) => (bool) DB::selectOne("SELECT has_table_privilege('axion_app', 'public.referentiel_secteurs', ?) AS ok", [$d])->ok;

    // L'UPDATE est accordé PAR COLONNE (jamais `code`) : `has_table_privilege` ne voit que le droit sur toute la table.
    $colonne = fn (string $c) => (bool) DB::selectOne("SELECT has_column_privilege('axion_app', 'public.referentiel_secteurs', ?, 'UPDATE') AS ok", [$c])->ok;

    expect($droits('SELECT'))->toBeTrue()->and($droits('INSERT'))->toBeTrue();
    expect($colonne('libelle'))->toBeTrue()->and($colonne('actif'))->toBeTrue()->and($colonne('ordre'))->toBeTrue();
    expect($colonne('code'))->toBeFalse();
    expect($droits('UPDATE'))->toBeFalse();
    expect($droits('DELETE'))->toBeFalse()->and($droits('TRUNCATE'))->toBeFalse();
    expect(DB::table('pg_policies')->where('tablename', 'referentiel_secteurs')->whereIn('cmd', ['INSERT', 'UPDATE'])->count())->toBe(2);
});

it('verrou optimiste : un If-Match périmé donne 409 et ne change rien ; un jeton à jour passe', function () {
    $owner = compteSecteursV205b('owner');

    $jeton = $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/btp', ['libelle' => 'Construction'])->assertOk()->headers->get('ETag');
    expect($jeton)->not->toBeNull();

    $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/btp', ['libelle' => 'Bâtiment'])->assertOk();

    $this->actingAs($owner)->withHeaders(['If-Match' => $jeton])
        ->putJson('/api/v1/reglages/secteurs/btp', ['libelle' => 'Saisie périmée'])->assertStatus(409);
    expect((string) DB::table('referentiel_secteurs')->where('code', 'btp')->value('libelle'))->toBe('Bâtiment');

    $this->flushHeaders(); // `withHeaders` reste actif : sans cela, le jeton périmé repartirait avec la requête suivante.
    $frais = $this->actingAs($owner)->putJson('/api/v1/reglages/secteurs/btp', ['actif' => true])->assertOk()->headers->get('ETag');
    $this->actingAs($owner)->withHeaders(['If-Match' => $frais])
        ->putJson('/api/v1/reglages/secteurs/btp', ['libelle' => 'Construction'])->assertOk();
});
