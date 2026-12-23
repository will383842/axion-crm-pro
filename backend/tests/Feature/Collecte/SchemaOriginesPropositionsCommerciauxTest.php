<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-04 (reste) — tables `commerciaux_collectes_valeurs` (origine de chaque information) et
 * `commerciaux_collectes_propositions` (désaccords et doublons à décider). Données fictives seulement.
 */
uses(TestCase::class, RefreshDatabase::class);

/** @return array{0: string, 1: string} [espace, site] */
function sopEspace(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Sop', 'slug' => 'sop-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 'site-' . substr($site, 0, 8) . '.exemple.test']);

    return [$ws, $site];
}

/** @return array{0: string, 1: string} [fiche, source] */
function sopFiche(string $ws, string $site, ?string $telephone = null): array
{
    [$id, $source, $url] = [(string) Str::uuid(), (string) Str::uuid(), 'https://exemple.test/' . Str::lower(Str::random(10))];
    DB::table('commerciaux_collectes')->insert(['id' => $id, 'workspace_id' => $ws, 'site_id' => $site, 'url' => $url, 'moteur' => 'http', 'nom' => 'Agent Fictif', 'telephone' => $telephone]);
    DB::table('commerciaux_collectes_sources')->insert(['id' => $source, 'workspace_id' => $ws, 'commercial_id' => $id, 'site_id' => $site, 'url' => $url]);

    return [$id, $source];
}

function sopValeur(string $ws, string $fiche, ?string $source, string $champ = 'nom', string $valeur = 'Autre Fictif'): int
{
    return (int) DB::table('commerciaux_collectes_valeurs')->insertGetId(['workspace_id' => $ws, 'commercial_id' => $fiche, 'champ' => $champ, 'valeur' => $valeur,
        'origine' => $source === null ? 'manuelle' : 'collecte', 'source_id' => $source]);
}

function sopRefuse(Closure $geste): void
{
    expect(fn () => DB::transaction($geste))->toThrow(QueryException::class);
}

it('garde l\'origine de chaque information : une seule ligne par valeur et par page, date de dernière vue qui avance seulement', function () {
    [$ws, $site] = sopEspace();
    [$f, $s] = sopFiche($ws, $site);
    $v = sopValeur($ws, $f, $s);
    sopValeur($ws, $f, null); // même valeur, saisie à la main : autre origine

    sopRefuse(fn () => sopValeur($ws, $f, $s));
    sopRefuse(fn () => DB::table('commerciaux_collectes_valeurs')->where('id', $v)->update(['valeur' => 'Remplacée']));
    sopRefuse(fn () => DB::table('commerciaux_collectes_valeurs')->where('id', $v)->update(['valeur' => null]));
    sopRefuse(fn () => DB::table('commerciaux_collectes_valeurs')->where('id', $v)->update(['revu_le' => now()->subYear()]));
    sopRefuse(fn () => DB::table('commerciaux_collectes_valeurs')->where('id', $v)->delete());
    // Une collecte sans page, ou une saisie avec une page, n'a pas de sens.
    sopRefuse(fn () => DB::table('commerciaux_collectes_valeurs')->insert(['workspace_id' => $ws, 'commercial_id' => $f, 'champ' => 'nom', 'valeur' => 'X', 'origine' => 'collecte']));

    expect(DB::table('commerciaux_collectes_valeurs')->where('id', $v)->update(['revu_le' => now()->addDay()]))->toBe(1);
});

it('un effacement décidé vide les valeurs vues, inscrit les numéros au registre et n\'en accepte plus', function () {
    [$ws, $site] = sopEspace();
    [$f, $s] = sopFiche($ws, $site, '+33612345678');
    sopFiche($ws, $site, '+33611111111'); // numéro d'une AUTRE fiche vivante : il ne doit pas être bloqué
    sopValeur($ws, $f, $s, 'telephone', '+33687654321');
    sopValeur($ws, $f, $s, 'telephone', '+33611111111');
    sopValeur($ws, $f, $s);

    DB::table('commerciaux_collectes')->where('id', $f)->update(['efface_le' => now()]);

    $oppose = fn (string $t): bool => (bool) DB::selectOne('SELECT commerciaux_collectes_opposee(?, ?, NULL) AS o', [$ws, $t])->o;
    expect(DB::table('commerciaux_collectes_valeurs')->where('commercial_id', $f)->whereNotNull('valeur')->count())->toBe(0)
        ->and(DB::table('commerciaux_collectes_valeurs')->where('commercial_id', $f)->count())->toBe(3)
        ->and($oppose('+33687654321'))->toBeTrue()->and($oppose('+33612345678'))->toBeTrue()->and($oppose('+33611111111'))->toBeFalse();
    sopRefuse(fn () => sopValeur($ws, $f, $s, 'nom', 'Encore'));
});

it('une opposition inscrit aussi les numéros vus mais garde les valeurs', function () {
    [$ws, $site] = sopEspace();
    [$f, $s] = sopFiche($ws, $site);
    sopValeur($ws, $f, $s, 'telephone', '+33687654321');
    DB::table('commerciaux_collectes')->where('id', $f)->update(['oppose_le' => now()]);

    expect(DB::table('commerciaux_collectes_valeurs')->value('valeur'))->toBe('+33687654321')
        ->and(DB::selectOne('SELECT commerciaux_collectes_opposee(?, ?, NULL) AS o', [$ws, '+33687654321'])->o)->toBeTrue();
    sopRefuse(fn () => sopValeur($ws, $f, $s, 'nom', 'Encore'));
});

it('une proposition se décide une seule fois, ne se supprime pas, et ne se double pas', function () {
    [$ws, $site] = sopEspace();
    [$a, $s] = sopFiche($ws, $site);
    [$b] = sopFiche($ws, $site);
    $t = fn () => DB::table('commerciaux_collectes_propositions');
    $conflit = ['workspace_id' => $ws, 'type' => 'conflit', 'commercial_id' => $a, 'champ' => 'nom', 'valeur_id' => sopValeur($ws, $a, $s)];
    $fusion = ['workspace_id' => $ws, 'type' => 'fusion', 'commercial_id' => $a, 'autre_id' => $b, 'motif' => 'meme_telephone'];
    $id = $t()->insertGetId($conflit);
    $t()->insert($fusion);

    sopRefuse(fn () => $t()->insert($conflit));
    sopRefuse(fn () => $t()->insert(['commercial_id' => $b, 'autre_id' => $a] + $fusion)); // même paire, dans l'autre sens
    sopRefuse(fn () => $t()->insert(['autre_id' => $a] + $fusion));
    sopRefuse(fn () => $t()->insert(['champ' => null] + $conflit));
    sopRefuse(fn () => $t()->where('id', $id)->update(['statut' => 'remplacee'])); // sans date de décision
    sopRefuse(fn () => $t()->where('id', $id)->update(['statut' => 'fusionnee', 'decide_le' => now()])); // réponse d'un autre type
    sopRefuse(fn () => $t()->where('id', $id)->update(['commercial_id' => $b]));

    expect($t()->where('id', $id)->update(['reporte_le' => now()]))->toBe(1)
        ->and($t()->where('id', $id)->update(['statut' => 'gardee', 'decide_le' => now()]))->toBe(1);
    sopRefuse(fn () => $t()->where('id', $id)->update(['statut' => 'remplacee']));
    sopRefuse(fn () => $t()->where('id', $id)->delete());
    sopRefuse(fn () => DB::statement('TRUNCATE commerciaux_collectes_propositions'));
});

it('cloisonne les espaces : clés composites et RLS forcée sous le rôle applicatif', function () {
    [$ws, $site] = sopEspace();
    [$ws2, $site2] = sopEspace();
    [$a, $s] = sopFiche($ws, $site);
    [$b] = sopFiche($ws2, $site2);
    $v = sopValeur($ws, $a, $s);
    sopRefuse(fn () => sopValeur($ws2, $a, null));
    sopRefuse(fn () => DB::table('commerciaux_collectes_propositions')->insert(['workspace_id' => $ws, 'type' => 'fusion', 'commercial_id' => $a, 'autre_id' => $b, 'motif' => 'meme_telephone']));
    DB::table('commerciaux_collectes_propositions')->insert(['workspace_id' => $ws, 'type' => 'conflit', 'commercial_id' => $a, 'champ' => 'nom', 'valeur_id' => $v]);

    foreach (['commerciaux_collectes_valeurs', 'commerciaux_collectes_propositions'] as $table) {
        $c = DB::selectOne('SELECT relrowsecurity AS r, relforcerowsecurity AS f FROM pg_class WHERE oid = ?::regclass', [$table]);
        expect($c->r)->toBeTrue()->and($c->f)->toBeTrue();
        DB::statement('SET LOCAL ROLE axion_app');
        WorkspaceContext::set($ws2);
        expect(DB::table($table)->count())->toBe(0);
        WorkspaceContext::set($ws);
        expect(DB::table($table)->count())->toBe(1)
            ->and(DB::selectOne('SELECT has_table_privilege(current_user, ?, \'DELETE\') AS d', [$table])->d)->toBeFalse();
        DB::statement('RESET ROLE');
    }
});
