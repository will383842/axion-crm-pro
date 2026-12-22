<?php

use App\Envoi\Chiffrement\CleDetruite;
use App\Envoi\Chiffrement\CoffreClesPersonnes;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/* Envoi M0 PR-4 — clé de chiffrement par personne. Données fictives (*.example), aucun envoi réel. */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(fn () => config(['envoi.cle_empreinte_personnes' => 'cle-fictive-de-test-0123456789-abcdef']));

/** Exécute $f sous le rôle applicatif (RLS réellement appliquée), sans contexte d'espace sauf celui que $f pose. */
function ccpSousRoleApp(Closure $f): mixed
{
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    try {
        return $f();
    } finally {
        DB::statement('RESET ROLE');
    }
}

function ccpEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Ccp', 'slug' => 'ccp-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

test('aller-retour : ce qui est chiffré se relit', function () {
    $ws = ccpEspace();
    $coffre = new CoffreClesPersonnes;
    $chiffre = $coffre->chiffrer($ws, 'a@example.test', 'texte fictif');
    expect($chiffre)->not->toContain('texte fictif')
        ->and($coffre->dechiffrer($ws, 'A@Example.test ', $chiffre))->toBe('texte fictif');
});

test('deux personnes ne partagent jamais leur texte chiffré ni leur clé', function () {
    $ws = ccpEspace();
    $coffre = new CoffreClesPersonnes;
    $a = $coffre->chiffrer($ws, 'a@example.test', 'meme texte');
    $b = $coffre->chiffrer($ws, 'b@example.test', 'meme texte');
    expect($a)->not->toBe($b)
        ->and(DB::table('envoi_cles_personnes')->where('workspace_id', $ws)->distinct()->count('cle_enveloppee'))->toBe(2)
        ->and(fn () => $coffre->dechiffrer($ws, 'b@example.test', $a))->toThrow(RuntimeException::class);
});

test('après destruction sur décision écrite, la lecture lève une exception typée', function () {
    $ws = ccpEspace();
    $coffre = new CoffreClesPersonnes;
    $chiffre = $coffre->chiffrer($ws, 'a@example.test', 'secret fictif');
    expect(fn () => $coffre->detruire($ws, 'a@example.test', '  ', 'test'))->toThrow(RuntimeException::class);
    expect($coffre->detruire($ws, 'a@example.test', 'DECISION-TEST-1', 'test'))->toBe(1);
    expect(fn () => $coffre->dechiffrer($ws, 'a@example.test', $chiffre))->toThrow(CleDetruite::class)
        ->and(DB::table('envoi_cles_personnes')->where('workspace_id', $ws)->value('cle_enveloppee'))->toBe('');
});

test('la base refuse DELETE, TRUNCATE et toute modification autre que la destruction décidée', function () {
    $ws = ccpEspace();
    (new CoffreClesPersonnes)->chiffrer($ws, 'a@example.test', 'x');
    $refus = function (Closure $f): bool {
        try {
            DB::transaction($f);
        } catch (QueryException) {
            return true;
        }

        return false;
    };
    expect($refus(fn () => DB::statement('DELETE FROM envoi_cles_personnes WHERE workspace_id = ?', [$ws])))->toBeTrue()
        ->and($refus(fn () => DB::statement('TRUNCATE envoi_cles_personnes')))->toBeTrue()
        ->and($refus(fn () => DB::statement("UPDATE envoi_cles_personnes SET detruite_le = now(), cle_enveloppee = '' WHERE workspace_id = ?", [$ws])))->toBeTrue()
        ->and($refus(fn () => DB::statement("UPDATE envoi_cles_personnes SET cle_enveloppee = 'autre' WHERE workspace_id = ?", [$ws])))->toBeTrue();
});

test('isolement entre espaces : même personne, clés et lignes distinctes', function () {
    $a = ccpEspace();
    $b = ccpEspace();
    $coffre = new CoffreClesPersonnes;
    $chiffre = $coffre->chiffrer($a, 'a@example.test', 'texte A');
    $coffre->chiffrer($b, 'a@example.test', 'texte B');
    expect(DB::table('envoi_cles_personnes')->whereIn('workspace_id', [$a, $b])->distinct()->count('empreinte_personne'))->toBe(2)
        ->and(fn () => $coffre->dechiffrer($b, 'a@example.test', $chiffre))->toThrow(RuntimeException::class);
});

test('cle_enveloppee ne contient jamais la clé en clair', function () {
    $ws = ccpEspace();
    (new CoffreClesPersonnes)->chiffrer($ws, 'a@example.test', 'x');
    $env = (string) DB::table('envoi_cles_personnes')->where('workspace_id', $ws)->value('cle_enveloppee');
    $cle = base64_decode(Crypt::decryptString($env), true);
    expect(strlen((string) $cle))->toBe(32)
        ->and($env)->not->toContain(base64_encode((string) $cle))
        ->and($env)->not->toContain(bin2hex((string) $cle));
});

test('le coffre écrit et lit sous le rôle applicatif : le contexte d\'espace est posé par le coffre lui-même', function () {
    $ws = ccpEspace();
    WorkspaceContext::clear();
    $coffre = new CoffreClesPersonnes;
    $clair = ccpSousRoleApp(function () use ($ws, $coffre) {
        $chiffre = $coffre->chiffrer($ws, 'a@example.test', 'texte fictif');

        return $coffre->dechiffrer($ws, 'a@example.test', $chiffre);
    });
    expect($clair)->toBe('texte fictif');
});

test('RLS : sous le contexte de l\'espace B, la ligne de A est invisible et un INSERT pour A est refusé', function () {
    $a = ccpEspace();
    $b = ccpEspace();
    (new CoffreClesPersonnes)->chiffrer($a, 'a@example.test', 'x');
    $vues = ccpSousRoleApp(fn () => WorkspaceContext::run($b, fn () => DB::table('envoi_cles_personnes')->count()));
    expect($vues)->toBe(0);
    $refuse = ccpSousRoleApp(function () use ($a, $b) {
        try {
            DB::transaction(fn () => WorkspaceContext::run($b, fn () => DB::table('envoi_cles_personnes')->insert([
                'workspace_id' => $a, 'empreinte_personne' => str_repeat('a', 64), 'cle_enveloppee' => 'x',
            ])));
        } catch (QueryException) {
            return true;
        }

        return false;
    });
    expect($refuse)->toBeTrue();
    WorkspaceContext::clear();
    expect(ccpSousRoleApp(fn () => DB::table('envoi_cles_personnes')->count()))->toBe(0);
});

test('une destruction conforme en SQL brut passe ; la réactiver ou réécrire la clé est refusé par le déclencheur', function () {
    $ws = ccpEspace();
    (new CoffreClesPersonnes)->chiffrer($ws, 'a@example.test', 'x');
    DB::statement("UPDATE envoi_cles_personnes SET detruite_le = now(), cle_enveloppee = '', decision_ref = 'DECISION-SQL' WHERE workspace_id = ?", [$ws]);
    expect(DB::table('envoi_cles_personnes')->where('workspace_id', $ws)->value('decision_ref'))->toBe('DECISION-SQL');
    $message = function (string $sql) use ($ws): string {
        try {
            DB::transaction(fn () => DB::statement($sql, [$ws]));
        } catch (QueryException $e) {
            return $e->getMessage();
        }

        return '';
    };
    expect($message('UPDATE envoi_cles_personnes SET detruite_le = NULL WHERE workspace_id = ?'))->toContain('seule la destruction décidée')
        ->and($message("UPDATE envoi_cles_personnes SET cle_enveloppee = 'autre' WHERE workspace_id = ?"))->toContain('seule la destruction décidée');
});

test('rotation de APP_KEY : les empreintes ne changent pas, la même clé est retrouvée', function () {
    $ws = ccpEspace();
    $coffre = new CoffreClesPersonnes;
    $chiffre = $coffre->chiffrer($ws, 'a@example.test', 'texte fictif');
    $ancienne = (string) config('app.key');
    config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'app.previous_keys' => [$ancienne]]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstances();
    expect($coffre->dechiffrer($ws, 'a@example.test', $chiffre))->toBe('texte fictif')
        ->and(DB::table('envoi_cles_personnes')->where('workspace_id', $ws)->count())->toBe(1);
    $coffre->chiffrer($ws, 'a@example.test', 'autre texte');
    expect(DB::table('envoi_cles_personnes')->where('workspace_id', $ws)->count())->toBe(1);
});

test('sans clé d\'empreinte dédiée (vide ou trop courte), le coffre refuse : aucune clé créée', function (string $cle) {
    $ws = ccpEspace();
    config(['envoi.cle_empreinte_personnes' => $cle]);
    $coffre = new CoffreClesPersonnes;
    expect(fn () => $coffre->chiffrer($ws, 'a@example.test', 'x'))->toThrow(RuntimeException::class, 'ENVOI_CLE_EMPREINTE_PERSONNES')
        ->and(fn () => $coffre->detruire($ws, 'a@example.test', 'DECISION', 'test'))->toThrow(RuntimeException::class)
        ->and(DB::table('envoi_cles_personnes')->count())->toBe(0);
})->with(['vide' => [''], 'trop courte' => ['court']]);

test('changer la clé d\'empreinte dédiée rend la clé introuvable : documenté, l\'ancien chiffré ne se relit plus', function () {
    $ws = ccpEspace();
    $coffre = new CoffreClesPersonnes;
    $chiffre = $coffre->chiffrer($ws, 'a@example.test', 'texte fictif');
    config(['envoi.cle_empreinte_personnes' => 'une-autre-cle-fictive-0123456789-abcdef']);
    expect(fn () => $coffre->dechiffrer($ws, 'a@example.test', $chiffre))->toThrow(RuntimeException::class);
});

test('destruction : idempotente, renvoie le nombre de clés détruites, journalise sans adresse, borne decision_ref', function () {
    $ws = ccpEspace();
    $coffre = new CoffreClesPersonnes;
    $coffre->chiffrer($ws, 'a@example.test', 'x');
    expect($coffre->detruire($ws, 'inconnue@example.test', 'DECISION-1', 'resp'))->toBe(0)
        ->and($coffre->detruire($ws, 'a@example.test', 'DECISION-1', 'resp'))->toBe(1)
        ->and($coffre->detruire($ws, 'a@example.test', 'DECISION-2', 'resp'))->toBe(0)
        ->and(DB::table('envoi_cles_personnes')->where('workspace_id', $ws)->value('decision_ref'))->toBe('DECISION-1');
    $lignes = DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->where('commande', 'destruction_cle_personne')->get();
    expect($lignes)->toHaveCount(1)
        ->and($lignes[0]->auteur)->toBe('resp')
        ->and((string) $lignes[0]->details)->toContain('DECISION-1')->not->toContain('example.test');
    expect(fn () => $coffre->detruire($ws, 'a@example.test', str_repeat('x', 201), 'resp'))->toThrow(RuntimeException::class);
});

test('CleDetruite se charge seule (PSR-4) : un fichier par classe', function () {
    expect(file_exists(app_path('Envoi/Chiffrement/CleDetruite.php')))->toBeTrue()
        ->and(class_exists(CleDetruite::class))->toBeTrue();
});
