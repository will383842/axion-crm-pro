<?php

use App\Envoi\Chiffrement\CleDetruite;
use App\Envoi\Chiffrement\CoffreClesPersonnes;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/* Envoi M0 PR-4 — clé de chiffrement par personne. Données fictives (*.example), aucun envoi réel. */
uses(TestCase::class, RefreshDatabase::class);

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
    $coffre->detruire($ws, 'a@example.test', 'DECISION-TEST-1', 'test');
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
