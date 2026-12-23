<?php

/**
 * V4-12 — table `reseau_apporteur_historique` (migration seule : ni route ni écran).
 * Données fictives seulement. Nécessite la base de test (comme tout le dossier Feature).
 */

use App\Http\Controllers\Internal\ReseauApporteurSynchroController;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RAH_REF = 'site:apporteur:00000000-0000-4000-8000-000000000001';

const RAH_MIGRATION = 'migrations/2026_12_22_000820_reseau_apporteur_historique.php';

function rahEspace(): string
{
    return (string) DB::table('workspaces')->where('slug', ReseauApporteurSynchroController::ESPACE_SLUG)->value('id');
}

/**
 * @param  array<string, mixed>  $plus
 * @return array<string, mixed>
 */
function rahLigne(array $plus = []): array
{
    return $plus + [
        'workspace_id' => rahEspace(),
        'event_id' => 'presentation-' . Str::uuid() . ':declaree',
        'apporteur_ref' => RAH_REF,
        'siren' => '123456782',
        'siret' => '12345678200010',
        'etat' => 'declaree',
        'survenu_le' => '2026-12-20T10:00:00Z',
    ];
}

/** L'ordre doit être refusé par la base ; le point de sauvegarde garde la transaction du test utilisable. */
function rahRefuse(Closure $ordre, string $motif): void
{
    expect(fn () => DB::transaction($ordre))->toThrow(QueryException::class, $motif);
}

test('V4-12 la table n’a que les colonnes prévues : ni nom, ni IBAN, ni pièce, ni montant', function () {
    $colonnes = DB::table('information_schema.columns')->where('table_name', 'reseau_apporteur_historique')
        ->orderBy('ordinal_position')->pluck('column_name')->all();

    expect($colonnes)->toBe(['id', 'workspace_id', 'event_id', 'apporteur_ref', 'siren', 'siret', 'etat', 'survenu_le', 'recu_le']);
});

test('V4-12 un événement rejoué n’ajoute aucune ligne', function () {
    $ligne = rahLigne();

    expect(DB::table('reseau_apporteur_historique')->insertOrIgnore($ligne))->toBe(1)
        ->and(DB::table('reseau_apporteur_historique')->insertOrIgnore($ligne))->toBe(0)
        ->and(DB::table('reseau_apporteur_historique')->count())->toBe(1);
    rahRefuse(fn () => DB::table('reseau_apporteur_historique')->insert($ligne), 'reseau_apporteur_historique_evenement_unique');
});

test('V4-12 une entreprise connue par son seul SIREN est admise', function () {
    expect(DB::table('reseau_apporteur_historique')->insert(rahLigne(['siret' => null])))->toBeTrue();
});

test('V4-12 les 8 états convenus avec le site sont admis', function (string $etat) {
    expect(DB::table('reseau_apporteur_historique')->insert(rahLigne(['etat' => $etat])))->toBeTrue();
})->with(['declaree', 'reservee', 'validee', 'echue', 'reprise', 'etendue', 'affectee', 'forcee']);

test('V4-12 une ligne reçue avant la fiche de l’apporteur est gardée : aucune clé étrangère vers reseau_apporteurs', function () {
    expect(DB::table('reseau_apporteurs')->where('reference_externe', RAH_REF)->exists())->toBeFalse()
        ->and(DB::table('reseau_apporteur_historique')->insert(rahLigne()))->toBeTrue();

    $cibles = DB::table('pg_constraint')->whereRaw("conrelid = 'reseau_apporteur_historique'::regclass AND contype = 'f'")
        ->selectRaw('confrelid::regclass::text AS cible')->pluck('cible')->all();
    expect($cibles)->toBe(['workspaces']);
});

test('V4-12 les valeurs hors contrat sont refusées par la base', function (array $plus, string $motif) {
    rahRefuse(fn () => DB::table('reseau_apporteur_historique')->insert(rahLigne($plus)), $motif);
})->with([
    'état hors liste' => [['etat' => 'commission_versee'], 'reseau_apporteur_historique_etat_check'],
    'ancien type abandonné' => [['etat' => 'transmission_recue'], 'reseau_apporteur_historique_etat_check'],
    'SIREN trop court' => [['siren' => '1234', 'siret' => null], 'reseau_apporteur_historique_siren_check'],
    'SIREN avec lettres' => [['siren' => '12345678A', 'siret' => null], 'reseau_apporteur_historique_siren_check'],
    'SIREN absent' => [['siren' => null, 'siret' => null], '"siren"'],
    'SIRET mal formé' => [['siret' => '12345678200'], 'reseau_apporteur_historique_siret_check'],
    'SIRET d’une autre entreprise' => [['siret' => '98765432100010'], 'reseau_apporteur_historique_siret_check'],
    'référence hors format' => [['apporteur_ref' => 'Prénom Nom'], 'reseau_apporteur_historique_apporteur_ref_check'],
    'référence sans le préfixe du site' => [['apporteur_ref' => 'ref-fixture-inconnue'], 'reseau_apporteur_historique_apporteur_ref_check'],
    'date absente' => [['survenu_le' => null], '"survenu_le"'],
    'date infinie' => [['survenu_le' => 'infinity'], 'reseau_apporteur_historique_survenu_le_check'],
    'identifiant hors format' => [['event_id' => 'une présentation'], 'reseau_apporteur_historique_event_id_check'],
]);

test('V4-12 ajout seul : ni modification, ni suppression, ni vidage', function (string $ordre) {
    DB::table('reseau_apporteur_historique')->insert(rahLigne());

    rahRefuse(fn () => DB::statement($ordre), 'ajout seul');
    expect(DB::table('reseau_apporteur_historique')->count())->toBe(1);
})->with([
    'UPDATE reseau_apporteur_historique SET etat = \'echue\'',
    'DELETE FROM reseau_apporteur_historique',
    'TRUNCATE reseau_apporteur_historique',
]);

test('V4-12 le rôle applicatif ne voit et n’écrit que dans son espace, et ne peut que lire et ajouter', function () {
    $drapeaux = DB::selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = 'reseau_apporteur_historique'::regclass");
    expect($drapeaux->relrowsecurity)->toBeTrue()->and($drapeaux->relforcerowsecurity)->toBeTrue();

    $espace = rahEspace();
    $droit = fn (string $d): bool => (bool) DB::selectOne(
        "SELECT has_table_privilege('axion_app', 'reseau_apporteur_historique', ?) AS d",
        [$d],
    )->d;
    expect([$droit('SELECT'), $droit('INSERT'), $droit('UPDATE'), $droit('DELETE'), $droit('TRUNCATE')])
        ->toBe([true, true, false, false, false]);

    DB::table('reseau_apporteur_historique')->insert(rahLigne());
    DB::statement('SET LOCAL ROLE axion_app');
    try {
        $autre = (string) Str::uuid();
        expect(WorkspaceContext::run($espace, fn (): int => DB::table('reseau_apporteur_historique')->count()))->toBe(1)
            ->and(WorkspaceContext::run($autre, fn (): int => DB::table('reseau_apporteur_historique')->count()))->toBe(0)
            ->and(DB::table('reseau_apporteur_historique')->count())->toBe(0);
        $ligne = rahLigne(['workspace_id' => $espace]);
        WorkspaceContext::run($autre, fn () => rahRefuse(fn () => DB::table('reseau_apporteur_historique')->insert($ligne), 'row-level security'));
    } finally {
        DB::statement('RESET ROLE');
    }
});

test('V4-12 retour arrière : refusé dès qu’un événement existe, réel et rejouable sur table vide', function () {
    $migration = require database_path(RAH_MIGRATION);

    DB::table('reseau_apporteur_historique')->insert(rahLigne());
    expect(fn () => DB::transaction(fn () => $migration->down()))->toThrow(RuntimeException::class, 'Retour arrière refusé');
    expect(DB::table('reseau_apporteur_historique')->count())->toBe(1);

    // Table vide, le temps de ce test seulement (tout est annulé avec la transaction).
    DB::statement('ALTER TABLE reseau_apporteur_historique DISABLE TRIGGER USER');
    DB::table('reseau_apporteur_historique')->delete();
    DB::statement('ALTER TABLE reseau_apporteur_historique ENABLE TRIGGER USER');

    $migration->down();
    expect(DB::selectOne("SELECT to_regclass('public.reseau_apporteur_historique') AS t")->t)->toBeNull();
    $migration->up();
    $migration->up();
    expect(DB::table('reseau_apporteur_historique')->insert(rahLigne()))->toBeTrue();
});
