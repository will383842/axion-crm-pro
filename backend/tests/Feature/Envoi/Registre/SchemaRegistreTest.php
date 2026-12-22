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
    // Pas de `finally` : si $f() échoue, la transaction est interrompue et RESET ROLE masquerait l'erreur réelle.
    // Le ROLLBACK TO SAVEPOINT de regschRefuse annule le SET LOCAL ROLE.
    $r = $f();
    DB::statement('RESET ROLE');

    return $r;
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
    $d2 = regschDepart($ws2, $u2);
    DB::table('envoi_contenus_envoyes')->insert(['workspace_id' => $ws1, 'depart_id' => $d1, 'objet_chiffre' => 'zz', 'texte_chiffre' => 'zz']);
    DB::table('envoi_registre_envois')->insert(['workspace_id' => $ws1, 'depart_id' => $d1, 'empreinte_destinataire' => hash('sha256', 'd1'), 'origine' => 'individuel']);
    DB::table('envoi_registre_envois')->insert(['workspace_id' => $ws2, 'depart_id' => $d2, 'empreinte_destinataire' => hash('sha256', 'd2'), 'origine' => 'individuel']);

    $vus = regschRoleApp(function () use ($ws1) {
        DB::statement("SELECT set_config('app.current_workspace_id', ?, true)", [$ws1]);

        return [DB::table('envoi_departs')->count(), DB::table('envoi_contenus_envoyes')->count(), DB::table('envoi_registre_envois')->count()];
    });
    expect($vus)->toBe([1, 1, 1]);
    expect(regschRoleApp(function () {
        DB::statement("SELECT set_config('app.current_workspace_id', '', true)");

        return [DB::table('envoi_departs')->count(), DB::table('envoi_contenus_envoyes')->count(), DB::table('envoi_registre_envois')->count()];
    }))->toBe([0, 0, 0]);

    // INSERT vers un autre espace que celui de la session : refusé par WITH CHECK, sur les 3 tables.
    $contenu2 = (string) Str::uuid();
    $inserts = [
        'envoi_departs' => ['id' => (string) Str::uuid(), 'workspace_id' => $ws2, 'user_id' => $u2, 'cle_depart' => 'x-' . $contenu2, 'empreinte_destinataire' => hash('sha256', 'x'), 'empreinte_message' => hash('sha256', 'y')],
        'envoi_contenus_envoyes' => ['id' => $contenu2, 'workspace_id' => $ws2, 'depart_id' => $d2, 'objet_chiffre' => 'zz', 'texte_chiffre' => 'zz'],
        'envoi_registre_envois' => ['id' => (string) Str::uuid(), 'workspace_id' => $ws2, 'depart_id' => $d2, 'empreinte_destinataire' => hash('sha256', 'z'), 'origine' => 'individuel'],
    ];
    foreach ($inserts as $table => $ligne) {
        regschRefuse(fn () => regschRoleApp(function () use ($table, $ligne, $ws1) {
            DB::statement("SELECT set_config('app.current_workspace_id', ?, true)", [$ws1]);
            DB::table($table)->insert($ligne);
        }), 'row-level security');
    }

    foreach (['envoi_departs', 'envoi_contenus_envoyes', 'envoi_registre_envois'] as $t) {
        expect(DB::selectOne('SELECT relrowsecurity AS a, relforcerowsecurity AS f FROM pg_class WHERE relname = ?', [$t]))->toHaveProperty('f', true)->toHaveProperty('a', true);
        $role = (string) config('database.connections.pgsql_app.username');
        expect(DB::selectOne("SELECT has_table_privilege(?, ?, 'DELETE') AS d", [$role, $t])->d)->toBeFalse();
    }
    $role = (string) config('database.connections.pgsql_app.username');
    expect(DB::selectOne("SELECT has_column_privilege(?, 'envoi_departs', 'cle_depart', 'UPDATE') AS u", [$role])->u)->toBeFalse()
        ->and(DB::selectOne("SELECT has_column_privilege(?, 'envoi_departs', 'issue', 'UPDATE') AS u", [$role])->u)->toBeTrue()
        ->and(DB::selectOne("SELECT has_table_privilege(?, 'envoi_registre_envois', 'UPDATE') AS u", [$role])->u)->toBeFalse();
});

test('le registre des envois est en ajout seul, y compris pour le propriétaire (UPDATE refusé)', function () {
    [$ws, $user] = regschEspace();
    $depart = regschDepart($ws, $user);
    $id = (string) Str::uuid();
    DB::table('envoi_registre_envois')->insert(['id' => $id, 'workspace_id' => $ws, 'depart_id' => $depart, 'empreinte_destinataire' => hash('sha256', 'd'), 'origine' => 'individuel']);
    expect(DB::selectOne("SELECT pg_get_triggerdef(t.oid) AS d FROM pg_trigger t WHERE t.tgname = 'envoi_registre_envois_garde'")->d)->toContain('UPDATE');

    regschRefuse(fn () => DB::table('envoi_registre_envois')->where('id', $id)->update(['origine' => 'presse']), 'ajout seul');
    regschRefuse(fn () => DB::table('envoi_registre_envois')->where('id', $id)->update(['empreinte_destinataire' => hash('sha256', 'autre')]), 'ajout seul');
    expect(DB::table('envoi_registre_envois')->where('id', $id)->value('origine'))->toBe('individuel');
});

test('un contenu ne peut être rattaché au registre que par le départ qui le porte (clé composite)', function () {
    [$ws, $user] = regschEspace();
    $a = regschDepart($ws, $user);
    $b = regschDepart($ws, $user);
    $contenuA = (string) Str::uuid();
    DB::table('envoi_contenus_envoyes')->insert(['id' => $contenuA, 'workspace_id' => $ws, 'depart_id' => $a, 'objet_chiffre' => 'zz', 'texte_chiffre' => 'zz']);
    $ligne = fn (string $depart, ?string $contenu) => ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'depart_id' => $depart, 'contenu_id' => $contenu, 'empreinte_destinataire' => hash('sha256', 'd'), 'origine' => 'campagne'];

    regschRefuse(fn () => DB::table('envoi_registre_envois')->insert($ligne($b, $contenuA)), 'foreign key');
    DB::table('envoi_registre_envois')->insert($ligne($a, $contenuA));
    DB::table('envoi_registre_envois')->insert($ligne($b, null));
    expect(DB::table('envoi_registre_envois')->count())->toBe(2);
});

test('maj_le est tenu par la base à chaque transition de envoi_departs', function () {
    [$ws, $user] = regschEspace();
    $a = regschDepart($ws, $user, ['cree_le' => '2020-01-01 00:00:00+00', 'maj_le' => '2020-01-01 00:00:00+00']);
    $b = regschDepart($ws, $user, ['cree_le' => '2020-01-01 00:00:00+00', 'maj_le' => '2020-01-01 00:00:00+00']);
    DB::table('envoi_departs')->where('id', $a)->update(['issue' => 'parti']);
    DB::table('envoi_departs')->where('id', $b)->update(['issue' => 'abandonne', 'motif_abandon' => 'test', 'maj_le' => '2001-01-01 00:00:00+00']);

    foreach ([$a, $b] as $id) {
        $ligne = DB::selectOne('SELECT maj_le > cree_le AS apres, maj_le > now() - interval \'1 minute\' AS recent FROM envoi_departs WHERE id = ?', [$id]);
        expect($ligne->apres)->toBeTrue()->and($ligne->recent)->toBeTrue();
    }
});

test('rejouer up() ne retire pas les droits UPDATE posés après coup sur les colonnes ajoutées de envoi_contenus_envoyes (000600)', function () {
    $role = (string) config('database.connections.pgsql_app.username');
    $q = '"' . str_replace('"', '""', $role) . '"';
    // Ce que fait une migration ultérieure (000600 : masque_par, masque_motif) : une colonne ajoutée et son droit UPDATE.
    DB::statement('ALTER TABLE envoi_contenus_envoyes ADD COLUMN IF NOT EXISTS regsch_ajoutee TEXT NULL');
    DB::statement("GRANT UPDATE (regsch_ajoutee) ON public.envoi_contenus_envoyes TO {$q}");

    (require database_path('migrations/2026_12_22_000500_envoi_registre.php'))->up();

    $droit = fn (string $col) => DB::selectOne("SELECT has_column_privilege(?, 'envoi_contenus_envoyes', ?, 'UPDATE') AS u", [$role, $col])->u;
    expect($droit('regsch_ajoutee'))->toBeTrue()
        ->and($droit('masque_le'))->toBeTrue()
        ->and($droit('objet_chiffre'))->toBeFalse()
        ->and($droit('texte_chiffre'))->toBeFalse();
});
