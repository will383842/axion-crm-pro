<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Migration `2026_12_28_000900` : jeton « se souvenir » vidé une fois pour les comptes déjà déconnectés partout. Comptes fictifs. */
uses(TestCase::class, RefreshDatabase::class);

/** @param  array<string, mixed>  $plus */
function jssvCompte(array $plus = []): string
{
    $id = (string) Str::uuid();
    DB::table('users')->insert($plus + [
        'id' => $id, 'email' => $id . '@exemple.test', 'name' => 'Personne factice',
        'remember_token' => 'jeton-fictif', 'updated_at' => '2026-01-02 03:04:05+00',
    ]);

    return $id;
}

/** @return array<string, mixed> */
function jssvLigne(string $id): array
{
    return (array) DB::table('users')->where('id', $id)->first();
}

function jssvMigration(): object
{
    return require database_path('migrations/2026_12_28_000900_users_jetons_se_souvenir_vides.php');
}

test('compte déconnecté partout : jeton vidé, aucune autre colonne écrite, corbeille comprise', function () {
    $ids = [
        jssvCompte(['sessions_valides_depuis' => '2026-12-23 10:00:00+00']),
        jssvCompte(['sessions_valides_depuis' => '2026-12-23 10:00:00+00', 'deleted_at' => '2026-12-24 10:00:00+00']),
    ];
    $avant = array_map(jssvLigne(...), $ids);
    $nombre = DB::table('users')->count();

    jssvMigration()->up();

    foreach ($ids as $i => $id) {
        expect($avant[$i]['remember_token'])->toBe('jeton-fictif')
            ->and(jssvLigne($id))->toBe(array_replace($avant[$i], ['remember_token' => null]));
    }
    expect(DB::table('users')->count())->toBe($nombre);
});

test('autre compte : ligne inchangée', function () {
    $id = jssvCompte();
    $avant = jssvLigne($id);

    jssvMigration()->up();

    expect($avant['remember_token'])->toBe('jeton-fictif')->and(jssvLigne($id))->toBe($avant);
});

test('rejouée ou annulée : plus aucun effet, et la date de modification suit de nouveau les écritures', function () {
    $id = jssvCompte(['sessions_valides_depuis' => '2026-12-23 10:00:00+00']);
    jssvMigration()->up();
    $apres = jssvLigne($id);

    jssvMigration()->up();
    jssvMigration()->down();
    expect(jssvLigne($id))->toBe($apres);

    DB::table('users')->where('id', $id)->update(['name' => 'Autre personne factice']);
    expect(jssvLigne($id)['updated_at'])->not->toBe($apres['updated_at']);
});
