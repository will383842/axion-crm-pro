<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Lot R1-A — migration SEULE (000890) : un apporteur au plus une fois par séquence, lien validation -> séquence,
 * objet de la validation. Les refus sont rejoués SOUS LE RÔLE APPLICATIF ET SOUS LE PROPRIÉTAIRE. Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

const R1A_MIGRATION = 'migrations/2026_12_26_000890_reseau_sequence_apporteur_unique.php';
const R1A_INDEX = [
    'envoi_inscriptions_reseau_apporteur_unique',
    'envoi_sequences_reseau_validation_unique',
    'reseau_campagnes_validations_espace_id_unique',
];
const R1A_MODES = ['app', 'proprio'];

function r1aEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'R1a', 'slug' => 'r1a-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @param array<string, mixed> $plus */
function r1aSequence(string $ws, array $plus = []): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::set($ws);
    DB::table('envoi_sequences')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'nom' => 'Séquence fictive']);

    return $id;
}

function r1aApporteur(string $ws): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::set($ws);
    DB::table('reseau_apporteurs')->insert(['id' => $id, 'workspace_id' => $ws, 'reference_externe' => 'ref-' . $id, 'type' => 'societe']);

    return $id;
}

/** @param array<string, mixed> $plus */
function r1aValidation(string $ws, array $plus = []): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::set($ws);
    DB::table('reseau_campagnes_validations')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'nom' => 'Lettre fictive',
        'texte' => 'Texte fictif', 'criteres' => '{}', 'destinataires' => 1, 'valide_par' => (string) Str::uuid()]);

    return $id;
}

/**
 * @param  array<string, mixed>  $plus
 * @return array<string, mixed>
 */
function r1aInscription(string $ws, string $seq, string $apporteur, array $plus = []): array
{
    return $plus + ['workspace_id' => $ws, 'sequence_id' => $seq, 'population' => 'reseau', 'reseau_apporteur_id' => $apporteur,
        'contact_id' => null, 'entreprise_id' => null, 'empreinte_adresse' => hash('sha256', Str::uuid()->toString()),
        'prochaine_echeance' => now(), 'version_figee' => '{}'];
}

/** SQLSTATE de $f, joué dans un point de sauvegarde annulé ensuite (null = accepté). */
function r1aCode(string $mode, string $ws, Closure $f): ?string
{
    try {
        DB::transaction(function () use ($mode, $ws, $f) {
            WorkspaceContext::set($ws);
            if ($mode === 'app') {
                DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
            }
            $f();
            throw new RuntimeException('__annule__');
        });
    } catch (QueryException $e) {
        return (string) $e->getCode();
    } catch (RuntimeException $e) {
        return $e->getMessage() === '__annule__' ? null : 'autre:' . $e->getMessage();
    }

    return 'inattendu';
}

function r1aMigration(): object
{
    return require database_path(R1A_MIGRATION);
}

/** Définitions posées par la migration, telles que la base les voit. */
function r1aSchema(): array
{
    return [
        'colonnes' => DB::select("SELECT table_name, column_name, data_type, is_nullable, column_default FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name IN ('envoi_inscriptions','envoi_sequences','reseau_campagnes_validations') ORDER BY 1, ordinal_position"),
        'contraintes' => DB::select("SELECT conname, convalidated, pg_get_constraintdef(oid) AS def FROM pg_constraint
            WHERE conrelid IN ('envoi_inscriptions'::regclass,'envoi_sequences'::regclass,'reseau_campagnes_validations'::regclass) ORDER BY 1"),
        'index' => DB::select("SELECT c.relname, i.indisvalid, i.indisunique, pg_get_indexdef(i.indexrelid) AS def FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid
            WHERE i.indrelid IN ('envoi_inscriptions'::regclass,'envoi_sequences'::regclass,'reseau_campagnes_validations'::regclass) ORDER BY 1"),
        'droits' => DB::select("SELECT relname, relacl::text AS acl, relrowsecurity, relforcerowsecurity FROM pg_class
            WHERE oid IN ('envoi_inscriptions'::regclass,'envoi_sequences'::regclass,'reseau_campagnes_validations'::regclass) ORDER BY 1"),
    ];
}

test('apporteur_deux_fois_meme_sequence_refuse_meme_apres_fin', function () {
    foreach (R1A_MODES as $mode) {
        $ws = r1aEspace();
        $seq = r1aSequence($ws);
        $autre = r1aSequence($ws);
        $apporteur = r1aApporteur($ws);
        DB::table('envoi_inscriptions')->insert(r1aInscription($ws, $seq, $apporteur, ['statut' => 'terminee']));
        $inscrire = fn (string $s, string $a) => r1aCode($mode, $ws, fn () => DB::table('envoi_inscriptions')->insert(r1aInscription($ws, $s, $a)));

        expect($inscrire($seq, $apporteur))->toBe('23505', "$mode / même séquence, après la fin")
            ->and($inscrire($autre, $apporteur))->toBeNull("$mode / autre séquence")
            ->and($inscrire($seq, r1aApporteur($ws)))->toBeNull("$mode / autre apporteur");
    }
});

test('une_validation_une_sequence', function () {
    foreach (R1A_MODES as $mode) {
        $ws = r1aEspace();
        $validation = r1aValidation($ws);
        r1aSequence($ws, ['reseau_validation_id' => $validation]);
        $autre = r1aSequence($ws);
        r1aSequence($ws); // Les séquences sans validation restent libres.

        expect(r1aCode($mode, $ws, fn () => DB::table('envoi_sequences')->where('id', $autre)->update(['reseau_validation_id' => $validation])))
            ->toBe('23505', $mode)
            ->and(r1aCode($mode, $ws, fn () => DB::table('envoi_sequences')->where('id', $autre)->update(['reseau_validation_id' => (string) Str::uuid()])))
            ->toBe('23503', "$mode / validation inconnue");
    }
});

test('validation_d_un_autre_espace_refusee', function () {
    foreach (R1A_MODES as $mode) {
        $ws = r1aEspace();
        $autre = r1aEspace();
        $validation = r1aValidation($autre);
        $seq = r1aSequence($ws);

        expect(r1aCode($mode, $ws, fn () => DB::table('envoi_sequences')->where('id', $seq)->update(['reseau_validation_id' => $validation])))
            ->toBe('23503', "$mode / mise à jour")
            ->and(r1aCode($mode, $ws, fn () => DB::table('envoi_sequences')->insert(['workspace_id' => $ws, 'nom' => 'x', 'reseau_validation_id' => $validation])))
            ->toBe('23503', "$mode / insertion");
    }
    expect(DB::selectOne("SELECT convalidated FROM pg_constraint WHERE conname = 'envoi_sequences_reseau_validation_fk'")->convalidated)->toBeTrue();
});

test('migration_rejouable_sans_ligne_changee', function () {
    $ws = r1aEspace();
    $validation = r1aValidation($ws, ['objet' => 'Objet fictif']);
    $seq = r1aSequence($ws, ['reseau_validation_id' => $validation]);
    DB::table('envoi_inscriptions')->insert(r1aInscription($ws, $seq, r1aApporteur($ws)));
    // xmin change à toute réécriture de ligne.
    $lignes = fn () => array_map(
        fn (string $t) => DB::select("SELECT xmin::text AS x, to_jsonb(t)::text AS l FROM {$t} t ORDER BY id"),
        ['envoi_inscriptions', 'envoi_sequences', 'reseau_campagnes_validations'],
    );
    $avant = [$lignes(), r1aSchema()];

    r1aMigration()->up();
    r1aMigration()->up();
    r1aMigration()->down();

    expect([$lignes(), r1aSchema()])->toEqual($avant);
});

test('index_invalide_repris_au_rejeu', function () {
    // Coupé avant la pose de la clé étrangère : elle s'appuie sur l'un de ces index et ne peut pas exister s'il est invalide.
    foreach (R1A_INDEX as $index) {
        DB::statement('ALTER TABLE envoi_sequences DROP CONSTRAINT IF EXISTS envoi_sequences_reseau_validation_fk');
        DB::statement('UPDATE pg_index SET indisvalid = false WHERE indexrelid = ?::regclass', ['public.' . $index]); // création coupée
        $ancien = DB::selectOne('SELECT ?::regclass::oid AS o', ['public.' . $index])->o;

        r1aMigration()->up();

        $repris = DB::selectOne('SELECT indexrelid AS o, indisvalid, indisunique FROM pg_index WHERE indexrelid = ?::regclass', ['public.' . $index]);
        expect($repris->indisvalid)->toBeTrue($index)->and($repris->indisunique)->toBeTrue($index)->and($repris->o)->not->toBe($ancien, $index);
    }
    expect(DB::selectOne("SELECT convalidated FROM pg_constraint WHERE conname = 'envoi_sequences_reseau_validation_fk'")->convalidated)->toBeTrue();
});

test('doublon existant : la migration s’arrête, rien n’est supprimé', function () {
    $ws = r1aEspace();
    $seq = r1aSequence($ws);
    $apporteur = r1aApporteur($ws);
    DB::statement('DROP INDEX envoi_inscriptions_reseau_apporteur_unique'); // état d'avant la migration
    DB::table('envoi_inscriptions')->insert(r1aInscription($ws, $seq, $apporteur, ['statut' => 'terminee']));
    DB::table('envoi_inscriptions')->insert(r1aInscription($ws, $seq, $apporteur));

    expect(fn () => r1aMigration()->up())->toThrow(RuntimeException::class, "rien n'est modifié")
        ->and(DB::table('envoi_inscriptions')->where('reseau_apporteur_id', $apporteur)->count())->toBe(2)
        ->and(DB::selectOne("SELECT to_regclass('public.envoi_inscriptions_reseau_apporteur_unique') AS i")->i)->toBeNull();
});

test('validation_toujours_en_ajout_seul', function () {
    $ws = r1aEspace();
    $validation = r1aValidation($ws, ['objet' => 'Objet fictif']);
    $ligne = fn () => DB::table('reseau_campagnes_validations')->where('id', $validation);

    expect($ligne()->value('objet'))->toBe('Objet fictif')
        ->and(r1aCode('proprio', $ws, fn () => $ligne()->update(['objet' => 'Autre'])))->toBe('P0001')
        ->and(r1aCode('proprio', $ws, fn () => $ligne()->delete()))->toBeIn(['P0001', '23503'])
        ->and(r1aCode('app', $ws, fn () => $ligne()->update(['objet' => 'Autre'])))->toBe('42501')
        ->and(r1aCode('app', $ws, fn () => $ligne()->delete()))->toBe('42501')
        ->and(r1aCode('app', $ws, fn () => r1aValidation($ws)))->toBeNull('objet facultatif');
});
