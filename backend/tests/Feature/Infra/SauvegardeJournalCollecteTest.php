<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * V1-21 — CONTRÔLE DE RESTAURATION : le journal `collecte_passages` doit être sauvegardé ET revenir protégé.
 *
 * Une restauration rejoue le dump : ce que le catalogue décrit ici (déclencheurs, RLS forcée, politique, droits du rôle
 * applicatif) est ce que le dump emporte. Si l'une de ces protections disparaît du catalogue, une base restaurée
 * laisserait purger le journal ou lirait d'un espace à l'autre. Aucune donnée : catalogue seulement.
 */
uses(TestCase::class, RefreshDatabase::class);

function sjcScript(string $nom): string
{
    $chemin = (realpath(base_path('..')) ?: base_path('..')) . '/infra/scripts/' . $nom;
    expect(is_file($chemin))->toBeTrue("Script introuvable : {$chemin}");

    return (string) file_get_contents($chemin);
}

/** La commande `pg_dump` du script : de « pg_dump \\ » jusqu'au nom de la base. */
function sjcCommandeDump(): string
{
    expect(preg_match('/docker exec "\$DB_CONTAINER" pg_dump \\\\\n(?:\s+[^\n]*\\\\\n)*\s+"\$DB_NAME"/', sjcScript('backup-postgres.sh'), $m))->toBe(1, 'commande pg_dump introuvable');

    return $m[0];
}

test('la sauvegarde n exclut aucune table : le journal des passages est dans le dump', function () {
    expect(sjcCommandeDump())->not->toMatch('/--exclude-table|--exclude-schema|--schema-only|--table=|\s-[tTnN]\s/');
});

test('la restauration garde les protections du journal : déclencheurs, RLS forcée, politique, droits', function () {
    $c = DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = to_regclass('public.collecte_passages')");
    expect($c)->not->toBeNull()->and((bool) $c->relrowsecurity)->toBeTrue()->and((bool) $c->relforcerowsecurity)->toBeTrue();

    $declencheurs = collect(DB::select("SELECT tgname FROM pg_trigger WHERE tgrelid = to_regclass('public.collecte_passages') AND NOT tgisinternal"))->pluck('tgname')->all();
    expect($declencheurs)->toContain('collecte_passages_pas_de_suppression')->toContain('collecte_passages_pas_de_truncate');

    expect(DB::selectOne("SELECT 1 AS e FROM pg_policies WHERE tablename = 'collecte_passages' AND policyname = 'collecte_passages_workspace_isolation'"))->not->toBeNull();

    $app = (string) config('database.connections.pgsql_app.username');
    foreach (['SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => false, 'TRUNCATE' => false] as $droit => $attendu) {
        expect((bool) DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS ok', [$app, 'public.collecte_passages', $droit])->ok)->toBe($attendu, $droit);
    }
});

test('le dump emporte les droits : la sauvegarde ne retire pas les GRANT, la restauration vérifie ceux du rôle applicatif', function () {
    expect(sjcCommandeDump())->not->toContain('--no-acl');
    expect(sjcScript('restore-postgres.sh'))->toContain('droits-role-applicatif.sql');
});
