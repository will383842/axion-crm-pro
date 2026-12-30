<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Lot 8b — migration 000911 : une inscription « entreprises » peut ne porter aucun contact, seulement si elle est un repli sur
 * l'adresse générale. Les autres populations gardent leurs règles. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

/** @return array{string, string} espace et séquence */
function iscEspace(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Isc', 'slug' => 'isc-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('envoi_reglages')->insert(['workspace_id' => $ws, 'cle' => 'envoi.repli_generique', 'valeur' => 'true', 'auteur' => 'fondateur']);
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws, 'nom' => 'Séquence fictive']);

    return [$ws, $seq];
}

/** @param array<string, mixed> $plus */
function iscAccepte(string $ws, string $seq, array $plus): bool
{
    try {
        DB::transaction(fn () => DB::table('envoi_inscriptions')->insert($plus + ['workspace_id' => $ws, 'sequence_id' => $seq,
            'empreinte_adresse' => hash('sha256', Str::uuid()->toString()), 'prochaine_echeance' => now(), 'version_figee' => '{"etapes":[{"rang":1}]}']));

        return true;
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514');

        return false;
    }
}

test('8b schéma : sans contact, seul le repli sur adresse générale avec son entreprise est admis', function () {
    [$ws, $seq] = iscEspace();
    expect(iscAccepte($ws, $seq, ['contact_id' => null, 'entreprise_id' => 1, 'repli_generique' => true]))->toBeTrue()
        ->and(iscAccepte($ws, $seq, ['contact_id' => null, 'entreprise_id' => 2, 'repli_generique' => false]))->toBeFalse()
        ->and(iscAccepte($ws, $seq, ['contact_id' => null, 'entreprise_id' => null, 'repli_generique' => true]))->toBeFalse()
        ->and(iscAccepte($ws, $seq, ['contact_id' => 5, 'entreprise_id' => 3, 'repli_generique' => false]))->toBeTrue()
        ->and(iscAccepte($ws, $seq, ['population' => 'reseau', 'contact_id' => null, 'entreprise_id' => null]))->toBeFalse();
});

test('8b schéma : le retour arrière rend la règle d’avant sans effacer de ligne', function () {
    [$ws, $seq] = iscEspace();
    iscAccepte($ws, $seq, ['contact_id' => null, 'entreprise_id' => 1, 'repli_generique' => true]);
    $migration = require database_path('migrations/2026_12_30_000911_envoi_inscription_sans_contact.php');
    $migration->down();
    expect(DB::table('envoi_inscriptions')->where('workspace_id', $ws)->count())->toBe(1)
        ->and(iscAccepte($ws, $seq, ['contact_id' => null, 'entreprise_id' => 2, 'repli_generique' => true]))->toBeFalse();
    $migration->up();
    expect(iscAccepte($ws, $seq, ['contact_id' => null, 'entreprise_id' => 2, 'repli_generique' => true]))->toBeTrue();
});

test('R31 schéma : après le retour arrière, une inscription sans contact ne part plus et ne bloque aucune écriture', function () {
    [$ws, $seq] = iscEspace();
    iscAccepte($ws, $seq, ['contact_id' => null, 'entreprise_id' => 1, 'repli_generique' => true]);
    iscAccepte($ws, $seq, ['contact_id' => 5, 'entreprise_id' => 1, 'repli_generique' => false]);
    (require database_path('migrations/2026_12_30_000911_envoi_inscription_sans_contact.php'))->down();

    // Un refus reçu ensuite arrête toute l'entreprise en UNE écriture : la ligne sans contact ne doit pas la faire échouer.
    DB::table('envoi_inscriptions')->where('workspace_id', $ws)->where('statut', 'active')->update(['statut' => 'arretee', 'motif_arret' => 'opposition', 'arretee_le' => now()]);
    expect(DB::table('envoi_inscriptions')->where('workspace_id', $ws)->orderBy('contact_id')->pluck('motif_arret')->all())->toBe(['opposition', 'repli_generique_caduc']);
});
