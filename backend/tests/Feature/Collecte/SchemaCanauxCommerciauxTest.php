<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-46 (canaux_disponibles dérivé), V2-48 (base légale et consentement par canal), V2-47 (opposition par canal).
 * Schéma et déclencheurs seulement. Données fictives (exemple.test, numéros fictifs).
 */
uses(TestCase::class, RefreshDatabase::class);

function cnxCommercial(array $plus = []): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Cnx', 'slug' => 'cnx-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $site = (string) Str::uuid();
    DB::table('collecte_sites')->insert(['id' => $site, 'workspace_id' => $ws, 'domaine' => 's-' . substr($site, 0, 8) . '.exemple.test']);
    $c = $plus + ['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $site, 'url' => 'https://exemple.test/a/' . Str::lower(Str::random(8)), 'moteur' => 'http'];
    DB::table('commerciaux_collectes')->insert($c);

    return $c;
}

function cnxCanaux(string $id): array
{
    $v = (string) DB::table('commerciaux_collectes')->where('id', $id)->value('canaux_disponibles');
    $liste = $v === '{}' ? [] : explode(',', trim($v, '{}'));
    sort($liste);

    return $liste;
}

function cnxRefuse(Closure $f): ?string
{
    DB::beginTransaction();
    try {
        $f();

        return null;
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } finally {
        DB::rollBack();
    }
}

test('V2-46 canaux_disponibles est dérivé des coordonnées : aucune, mobile, fixe, e-mail', function () {
    expect(cnxCanaux(cnxCommercial()['id']))->toBe([])
        ->and(cnxCanaux(cnxCommercial(['telephone' => '+33612345678'])['id']))->toBe(['appel', 'sms'])
        ->and(cnxCanaux(cnxCommercial(['telephone' => '+33142000000'])['id']))->toBe(['appel'])
        ->and(cnxCanaux(cnxCommercial(['email_empreinte' => hash('sha256', 'a@exemple.test')])['id']))->toBe(['email'])
        ->and(cnxCanaux(cnxCommercial(['telephone' => '+33712345678', 'email_empreinte' => hash('sha256', 'b@exemple.test')])['id']))->toBe(['appel', 'email', 'sms']);
});

test('V2-46 la valeur est recalculée quand la coordonnée arrive plus tard, et ne se pose pas à la main', function () {
    // Le téléphone ne peut plus arriver après coup (garde V2-01 : il ne fait que passer à NULL) : c'est l'empreinte d'e-mail qui arrive.
    $c = cnxCommercial(['telephone' => '+33612345679']);
    DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['email_empreinte' => hash('sha256', 'tard@exemple.test')]);
    expect(cnxCanaux($c['id']))->toBe(['appel', 'email', 'sms']);
    DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['canaux_disponibles' => '{sms}']);
    expect(cnxCanaux($c['id']))->toBe(['appel', 'email', 'sms']);
    expect(cnxRefuse(fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['email_empreinte' => 'pas-une-empreinte'])))->toBe('23514');
});

test('V2-47 une opposition par canal retire ce canal sans rien supprimer', function () {
    $c = cnxCommercial(['telephone' => '+33612345680', 'email_empreinte' => hash('sha256', 'c@exemple.test')]);
    DB::table('commerciaux_collectes_oppositions_canaux')->insert(['workspace_id' => $c['workspace_id'], 'commercial_id' => $c['id'], 'canal' => 'sms', 'source' => 'test']);
    expect(cnxCanaux($c['id']))->toBe(['appel', 'email']);
    DB::table('commerciaux_collectes_oppositions_canaux')->insert(['workspace_id' => $c['workspace_id'], 'commercial_id' => $c['id'], 'canal' => 'appel', 'source' => 'test']);
    expect(cnxCanaux($c['id']))->toBe(['email'])
        ->and(DB::table('commerciaux_collectes')->where('id', $c['id'])->value('telephone'))->toBe('+33612345680');
    expect(cnxRefuse(fn () => DB::table('commerciaux_collectes_oppositions_canaux')->insert(['workspace_id' => $c['workspace_id'], 'commercial_id' => $c['id'], 'canal' => 'sms', 'source' => 'test'])))->toBe('23505')
        ->and(cnxRefuse(fn () => DB::table('commerciaux_collectes_oppositions_canaux')->insert(['workspace_id' => $c['workspace_id'], 'commercial_id' => $c['id'], 'canal' => 'fax', 'source' => 'test'])))->toBe('23514');
});

test('V2-47 et V2-48 : tables en ajout seul, RLS forcée, droits du rôle applicatif', function () {
    $c = cnxCommercial(['telephone' => '+33612345681']);
    DB::table('commerciaux_collectes_oppositions_canaux')->insert(['workspace_id' => $c['workspace_id'], 'commercial_id' => $c['id'], 'canal' => 'email', 'source' => 'test']);
    DB::table('commerciaux_collectes_bases')->insert(['workspace_id' => $c['workspace_id'], 'commercial_id' => $c['id'], 'canal' => 'appel', 'base_legale' => 'interet_legitime_b2b']);
    $app = (string) config('database.connections.pgsql_app.username');
    foreach (['commerciaux_collectes_oppositions_canaux', 'commerciaux_collectes_bases'] as $t) {
        $r = DB::selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = to_regclass(?)', ['public.' . $t]);
        expect((bool) $r->relrowsecurity)->toBeTrue($t)->and((bool) $r->relforcerowsecurity)->toBeTrue($t);
        foreach (['INSERT' => true, 'SELECT' => true, 'UPDATE' => false, 'DELETE' => false, 'TRUNCATE' => false] as $droit => $ok) {
            expect((bool) DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS ok', [$app, 'public.' . $t, $droit])->ok)->toBe($ok, "{$t} {$droit}");
        }
        expect(cnxRefuse(fn () => DB::table($t)->where('commercial_id', $c['id'])->update(['canal' => 'sms'])))->toBe('P0001', "{$t} update")
            ->and(cnxRefuse(fn () => DB::table($t)->where('commercial_id', $c['id'])->delete()))->toBe('P0001', "{$t} delete")
            ->and(cnxRefuse(fn () => DB::statement("TRUNCATE {$t}")))->toBe('P0001', "{$t} truncate");
    }
});

test('V2-48 base légale : liste fermée, consentement daté obligatoire, historique conservé', function () {
    $c = cnxCommercial(['telephone' => '+33612345682']);
    $base = ['workspace_id' => $c['workspace_id'], 'commercial_id' => $c['id'], 'canal' => 'sms'];
    expect(cnxRefuse(fn () => DB::table('commerciaux_collectes_bases')->insert($base + ['base_legale' => 'au_hasard'])))->toBe('23514')
        ->and(cnxRefuse(fn () => DB::table('commerciaux_collectes_bases')->insert($base + ['base_legale' => 'consentement'])))->toBe('23514')
        ->and(cnxRefuse(fn () => DB::table('commerciaux_collectes_bases')->insert($base + ['base_legale' => 'interet_legitime_b2b', 'consentement_le' => now()])))->toBe('23514');
    DB::table('commerciaux_collectes_bases')->insert($base + ['base_legale' => 'interet_legitime_b2b']);
    DB::table('commerciaux_collectes_bases')->insert($base + ['base_legale' => 'consentement', 'consentement_le' => now(), 'preuve' => 'formulaire fictif']);
    expect(DB::table('commerciaux_collectes_bases')->where('commercial_id', $c['id'])->count())->toBe(2);
});

test('rôle applicatif : une opposition insérée sous RLS recalcule le commercial de son espace', function () {
    $c = cnxCommercial(['telephone' => '+33612345683']);
    DB::beginTransaction();
    try {
        WorkspaceContext::set($c['workspace_id']);
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
        DB::table('commerciaux_collectes_oppositions_canaux')->insert(['workspace_id' => $c['workspace_id'], 'commercial_id' => $c['id'], 'canal' => 'sms', 'source' => 'test']);
        expect(cnxCanaux($c['id']))->toBe(['appel']);
    } finally {
        DB::rollBack();
    }
});

test('V2-46 SMS aussi pour les mobiles d\'outre-mer, pas pour leurs fixes', function () {
    foreach (['+262692123456', '+262639123456', '+590690123456', '+590691123456', '+594694123456', '+596696123456', '+596697123456'] as $tel) {
        expect(cnxCanaux(cnxCommercial(['telephone' => $tel])['id']))->toBe(['appel', 'sms'], $tel);
    }
    foreach (['+262262123456', '+590590123456', '+594594123456', '+596596123456', '+590692123456'] as $tel) {
        expect(cnxCanaux(cnxCommercial(['telephone' => $tel])['id']))->toBe(['appel'], $tel);
    }
});

test('effacement : vide email_empreinte et canaux_disponibles, garde l\'opposition durable (e-mail et téléphone), rien d\'autre ne bouge', function () {
    $empreinte = hash('sha256', 'efface@exemple.test');
    $c = cnxCommercial(['telephone' => '+33612345690', 'email_empreinte' => $empreinte, 'nom' => 'Nom Fictif']);
    expect(cnxCanaux($c['id']))->toBe(['appel', 'email', 'sms']);
    DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['efface_le' => now(), 'telephone' => null, 'nom' => null, 'email_empreinte' => null]);
    $l = DB::table('commerciaux_collectes')->where('id', $c['id'])->first();
    expect($l->email_empreinte)->toBeNull()->and($l->canaux_disponibles)->toBe('{}')->and($l->telephone)->toBeNull();
    expect(DB::table('commerciaux_collectes_oppositions')->where('workspace_id', $c['workspace_id'])->where('nature', 'email')->where('empreinte', $empreinte)->count())->toBe(1)
        ->and((bool) DB::selectOne('SELECT commerciaux_collectes_opposee(?::uuid, NULL, NULL, ?) AS o', [$c['workspace_id'], $empreinte])->o)->toBeTrue()
        ->and((bool) DB::selectOne('SELECT commerciaux_collectes_opposee(?::uuid, ?, NULL, NULL) AS o', [$c['workspace_id'], '+33612345690'])->o)->toBeTrue();
    // une fiche effacée ne peut pas retrouver d'empreinte, ni voir un autre champ bouger
    expect(cnxRefuse(fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['email_empreinte' => $empreinte])))->not->toBeNull()
        ->and(cnxRefuse(fn () => DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['departement' => '75'])))->not->toBeNull();
    // l'e-mail effacé ne peut pas être recollecté (SQLSTATE CC001)
    $autre = ['id' => (string) Str::uuid(), 'workspace_id' => $c['workspace_id'], 'site_id' => $c['site_id'], 'url' => 'https://exemple.test/autre', 'moteur' => 'http', 'email_empreinte' => $empreinte];
    expect(cnxRefuse(fn () => DB::table('commerciaux_collectes')->insert($autre)))->toBe('CC001');
});

test('effacer sans opposition préalable ne supprime ni ne bloque : canaux_disponibles passe à {}', function () {
    $c = cnxCommercial(['telephone' => '+33612345691', 'email_empreinte' => hash('sha256', 'x@exemple.test')]);
    DB::table('commerciaux_collectes')->where('id', $c['id'])->update(['efface_le' => now()]);
    expect(cnxCanaux($c['id']))->toBe([]);
});

test('rattrapage sous RLS : la migration recalcule les fiches existantes espace par espace', function () {
    $src = file_get_contents(database_path('migrations/2026_12_17_040200_commerciaux_collectes_canaux.php'));
    expect($src)->toContain("set_config('app.current_workspace_id'");
});
