<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/* Envoi M1 PR-5 — registre des départs et anti-doublon. Données fictives (*.example), aucun envoi réel. */
uses(TestCase::class, RefreshDatabase::class);

/** Contrat PC 3 : noms de colonnes figés de `envoi_registre_envois` (+ workspace_id ajouté). */
const REGSCH_COLONNES_REGISTRE = [
    'id', 'workspace_id', 'depart_id', 'empreinte_destinataire', 'parti_le', 'contenu_id', 'origine', 'fournisseur',
    'contact_id', 'entreprise_id', 'journaliste_id', 'media_id', 'campagne_id', 'sequence_id', 'inscription_id', 'etape',
];

function regschRoleApp(Closure $f): mixed
{
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** @return array{0: string, 1: string} [espace, utilisateur] */
function regschEspace(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Srg', 'slug' => 'srg-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $user = (string) Str::uuid();
    DB::table('users')->insert(['id' => $user, 'name' => 'Srg', 'email' => 'srg-' . substr($user, 0, 8) . '@example.test', 'created_at' => now(), 'updated_at' => now()]);

    return [$ws, $user];
}

/** @param array<string, mixed> $surcharge */
function regschDepart(string $ws, string $user, array $surcharge = []): string
{
    $id = (string) Str::uuid();
    DB::table('envoi_departs')->insert($surcharge + [
        'id' => $id, 'workspace_id' => $ws, 'user_id' => $user, 'cle_depart' => 'cle-' . $id,
        'empreinte_destinataire' => hash('sha256', 'dest-' . $id), 'empreinte_message' => hash('sha256', 'msg-' . $id),
    ]);

    return $id;
}

function regschRefuse(Closure $f, ?string $fragment = null): void
{
    DB::statement('SAVEPOINT srg');
    try {
        $f();
        DB::statement('RELEASE SAVEPOINT srg');
        throw new RuntimeException('la base aurait dû refuser');
    } catch (QueryException $e) {
        DB::statement('ROLLBACK TO SAVEPOINT srg');
        if ($fragment !== null) {
            expect($e->getMessage())->toContain($fragment);
        }
    }
}

test('les noms de colonnes du registre sont figés (contrat PC 3)', function () {
    $colonnes = DB::table('information_schema.columns')->where('table_name', 'envoi_registre_envois')->orderBy('ordinal_position')->pluck('column_name')->all();
    expect($colonnes)->toBe(REGSCH_COLONNES_REGISTRE);
});

test('chaque transition interdite de envoi_departs est refusée par la base', function () {
    [$ws, $user] = regschEspace();
    $en = regschDepart($ws, $user);
    $parti = regschDepart($ws, $user);
    $aband = regschDepart($ws, $user);
    DB::table('envoi_departs')->where('id', $parti)->update(['issue' => 'parti']);
    DB::table('envoi_departs')->where('id', $aband)->update(['issue' => 'abandonne', 'motif_abandon' => 'test']);

    foreach ([$parti, $aband] as $fige) {
        foreach (['en_cours', 'parti', 'abandonne'] as $vers) {
            regschRefuse(fn () => DB::table('envoi_departs')->where('id', $fige)->update(['issue' => $vers, 'motif_abandon' => 'x']));
        }
    }
    regschRefuse(fn () => DB::table('envoi_departs')->where('id', $en)->update(['cle_depart' => 'autre']));
    regschRefuse(fn () => DB::table('envoi_departs')->where('id', $en)->update(['empreinte_message' => hash('sha256', 'autre')]));
    regschRefuse(fn () => DB::table('envoi_departs')->where('id', $en)->update(['issue' => 'abandonne']), 'motif');
    regschRefuse(fn () => DB::table('envoi_departs')->where('id', $en)->update(['issue' => 'inconnue']));
    expect(DB::table('envoi_departs')->where('id', $en)->value('issue'))->toBe('en_cours');
});

test('en_cours vers parti et vers abandonne sont permis', function () {
    [$ws, $user] = regschEspace();
    $a = regschDepart($ws, $user);
    $b = regschDepart($ws, $user);
    expect(DB::table('envoi_departs')->where('id', $a)->update(['issue' => 'parti', 'etape' => 1]))->toBe(1)
        ->and(DB::table('envoi_departs')->where('id', $b)->update(['issue' => 'abandonne', 'motif_abandon' => 'adresse écartée']))->toBe(1);
});

test('DELETE et TRUNCATE sont refusés sur les 3 tables', function () {
    [$ws, $user] = regschEspace();
    $depart = regschDepart($ws, $user);
    $contenu = (string) Str::uuid();
    DB::table('envoi_contenus_envoyes')->insert(['id' => $contenu, 'workspace_id' => $ws, 'depart_id' => $depart, 'objet_chiffre' => 'zz', 'texte_chiffre' => 'zz']);
    DB::table('envoi_registre_envois')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'depart_id' => $depart, 'empreinte_destinataire' => hash('sha256', 'd'), 'contenu_id' => $contenu, 'origine' => 'individuel']);

    foreach (['envoi_registre_envois', 'envoi_contenus_envoyes', 'envoi_departs'] as $table) {
        regschRefuse(fn () => DB::table($table)->delete(), 'refus');
        regschRefuse(fn () => DB::statement("TRUNCATE {$table} CASCADE"), 'refus');
        expect(DB::table($table)->count())->toBe(1);
    }
});

test('le doublon (destinataire, message) est refusé sauf si l\'issue est abandonne', function () {
    [$ws, $user] = regschEspace();
    $emp = ['empreinte_destinataire' => hash('sha256', 'dest'), 'empreinte_message' => hash('sha256', 'msg')];
    $premier = regschDepart($ws, $user, $emp);
    regschRefuse(fn () => regschDepart($ws, $user, $emp));
    DB::table('envoi_departs')->where('id', $premier)->update(['issue' => 'abandonne', 'motif_abandon' => 'repris']);
    regschDepart($ws, $user, $emp);
    $deuxieme = DB::table('envoi_departs')->where('workspace_id', $ws)->where('issue', 'en_cours')->value('id');
    DB::table('envoi_departs')->where('id', $deuxieme)->update(['issue' => 'parti']);
    regschRefuse(fn () => regschDepart($ws, $user, $emp));
    regschRefuse(fn () => regschDepart($ws, $user, ['cle_depart' => DB::table('envoi_departs')->where('id', $deuxieme)->value('cle_depart')]));
    // Un autre espace peut porter les mêmes empreintes.
    [$ws2, $user2] = regschEspace();
    regschDepart($ws2, $user2, $emp);
    expect(DB::table('envoi_departs')->count())->toBe(3);
});

test('les contraintes du registre : origine, fournisseur, départ du même espace', function () {
    [$ws, $user] = regschEspace();
    [$ws2] = regschEspace();
    $depart = regschDepart($ws, $user);
    $ligne = fn (array $s = []) => $s + ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'depart_id' => $depart, 'empreinte_destinataire' => hash('sha256', 'd'), 'origine' => 'campagne'];
    regschRefuse(fn () => DB::table('envoi_registre_envois')->insert($ligne(['origine' => 'autre'])));
    regschRefuse(fn () => DB::table('envoi_registre_envois')->insert($ligne(['fournisseur' => 'ovh'])));
    regschRefuse(fn () => DB::table('envoi_registre_envois')->insert($ligne(['workspace_id' => $ws2])));
    DB::table('envoi_registre_envois')->insert($ligne(['fournisseur' => 'gmail']));
    DB::table('envoi_registre_envois')->insert($ligne(['origine' => 'boite_externe', 'fournisseur' => null]));
    expect(DB::table('envoi_registre_envois')->count())->toBe(2);
});

test('isolement entre espaces et droits par colonne sous le rôle applicatif', function () {
    [$ws1, $u1] = regschEspace();
    [$ws2, $u2] = regschEspace();
    $d1 = regschDepart($ws1, $u1);
    regschDepart($ws2, $u2);
    DB::table('envoi_contenus_envoyes')->insert(['workspace_id' => $ws1, 'depart_id' => $d1, 'objet_chiffre' => 'zz', 'texte_chiffre' => 'zz']);

    $vus = regschRoleApp(function () use ($ws1) {
        DB::statement("SELECT set_config('app.current_workspace_id', ?, true)", [$ws1]);

        return [DB::table('envoi_departs')->count(), DB::table('envoi_contenus_envoyes')->count()];
    });
    expect($vus)->toBe([1, 1]);
    expect(regschRoleApp(function () {
        DB::statement("SELECT set_config('app.current_workspace_id', '', true)");

        return DB::table('envoi_departs')->count();
    }))->toBe(0);

    foreach (['envoi_departs', 'envoi_contenus_envoyes', 'envoi_registre_envois'] as $t) {
        expect(DB::selectOne('SELECT relrowsecurity AS a, relforcerowsecurity AS f FROM pg_class WHERE relname = ?', [$t]))->toHaveProperty('f', true);
        $role = (string) config('database.connections.pgsql_app.username');
        expect(DB::selectOne("SELECT has_table_privilege(?, ?, 'DELETE') AS d", [$role, $t])->d)->toBeFalse();
    }
    $role = (string) config('database.connections.pgsql_app.username');
    expect(DB::selectOne("SELECT has_column_privilege(?, 'envoi_departs', 'cle_depart', 'UPDATE') AS u", [$role])->u)->toBeFalse()
        ->and(DB::selectOne("SELECT has_column_privilege(?, 'envoi_departs', 'issue', 'UPDATE') AS u", [$role])->u)->toBeTrue()
        ->and(DB::selectOne("SELECT has_table_privilege(?, 'envoi_registre_envois', 'UPDATE') AS u", [$role])->u)->toBeFalse();
});
