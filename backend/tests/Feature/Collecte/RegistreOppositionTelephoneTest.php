<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * V2-10 — le registre d'opposition accepte la portée « telephone » (empreinte + valeur chiffrée, comme « adresse »).
 * Migration seule : rien ne l'écrit encore. Numéros fictifs.
 */
uses(TestCase::class, RefreshDatabase::class);

function ortLigne(string $ws, array $plus = []): array
{
    return $plus + ['workspace_id' => $ws, 'portee' => 'telephone', 'empreinte' => hash('sha256', 'tel-' . Str::random(8)),
        'valeur' => null, 'valeur_chiffree' => 'chiffre-fictif', 'motif' => 'opposition au démarchage téléphonique', 'auteur' => 'test'];
}

function ortEspace(): string
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Ort', 'slug' => 'ort-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $ws;
}

function ortRefuse(Closure $f): bool
{
    DB::beginTransaction();
    try {
        $f();

        return false;
    } catch (QueryException) {
        return true;
    } finally {
        DB::rollBack();
    }
}

test('la portée telephone est acceptée avec empreinte et valeur chiffrée', function () {
    $ws = ortEspace();
    DB::table('envoi_oppositions_registre')->insert(ortLigne($ws));
    expect(DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->where('portee', 'telephone')->count())->toBe(1);
});

test('telephone : jamais de valeur en clair, valeur chiffrée obligatoire', function () {
    $ws = ortEspace();
    expect(ortRefuse(fn () => DB::table('envoi_oppositions_registre')->insert(ortLigne($ws, ['valeur' => '+33100000000', 'valeur_chiffree' => null]))))->toBeTrue()
        ->and(ortRefuse(fn () => DB::table('envoi_oppositions_registre')->insert(ortLigne($ws, ['valeur_chiffree' => null]))))->toBeTrue()
        ->and(ortRefuse(fn () => DB::table('envoi_oppositions_registre')->insert(ortLigne($ws, ['valeur' => '+33100000000']))))->toBeTrue();
});

test('une portée inconnue reste refusée et les trois portées existantes restent acceptées', function () {
    $ws = ortEspace();
    expect(ortRefuse(fn () => DB::table('envoi_oppositions_registre')->insert(ortLigne($ws, ['portee' => 'sms']))))->toBeTrue();
    foreach (['domaine' => 'societe.exemple.test', 'organisation' => '552100554'] as $portee => $valeur) {
        DB::table('envoi_oppositions_registre')->insert(ortLigne($ws, ['portee' => $portee, 'valeur' => $valeur, 'valeur_chiffree' => null]));
    }
    DB::table('envoi_oppositions_registre')->insert(ortLigne($ws, ['portee' => 'adresse']));
    expect(DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->count())->toBe(3);
});

test('le registre reste en ajout seul pour le téléphone', function () {
    $ws = ortEspace();
    DB::table('envoi_oppositions_registre')->insert(ortLigne($ws));
    expect(ortRefuse(fn () => DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->update(['motif' => 'autre'])))->toBeTrue()
        ->and(ortRefuse(fn () => DB::table('envoi_oppositions_registre')->where('workspace_id', $ws)->delete()))->toBeTrue();
});
