<?php

/**
 * V2-36m — `envoi_inscriptions.population` admet « reseau » et `reseau_apporteur_id` (nullable) apparaît.
 * Migration seule : populations existantes inchangées, aucune ligne réécrite.
 */

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function defContrainteInscription(string $nom): string
{
    $ligne = DB::selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = ? AND conrelid = 'envoi_inscriptions'::regclass", [$nom]);
    expect($ligne)->not->toBeNull();

    return (string) $ligne->def;
}

test('population admet reseau en plus de entreprises et personnes', function () {
    $def = defContrainteInscription('envoi_inscriptions_population_valeur');
    preg_match_all("/'([^']*)'::/", $def, $m);
    $valeurs = array_values(array_unique($m[1]));
    sort($valeurs);
    expect($valeurs)->toBe(['entreprises', 'personnes', 'reseau']);
});

test('reseau_apporteur_id existe, nullable, sans défaut', function () {
    $col = DB::selectOne("SELECT is_nullable, column_default, data_type FROM information_schema.columns WHERE table_name = 'envoi_inscriptions' AND column_name = 'reseau_apporteur_id'");
    expect($col)->not->toBeNull();
    expect($col->is_nullable)->toBe('YES');
    expect($col->column_default)->toBeNull();
    expect($col->data_type)->toBe('uuid');
});

test('la cohérence exige un apporteur pour reseau et n\'en tolère aucun ailleurs', function () {
    $def = defContrainteInscription('envoi_inscriptions_population_coherence');
    expect($def)->toContain("'reseau'")->toContain('reseau_apporteur_id IS NOT NULL')->toContain('reseau_apporteur_id IS NULL');
});

test('l\'apporteur référencé est celui du même espace (clé composite)', function () {
    $n = DB::selectOne("SELECT count(*) AS n FROM pg_constraint WHERE conname = 'envoi_inscriptions_reseau_apporteur_fk' AND contype = 'f' AND confrelid = 'reseau_apporteurs'::regclass")->n;
    expect((int) $n)->toBe(1);
});

/* ---- Comportement réel (relecture #918) : lignes « reseau » insérées, refusées, figées. Données fictives. ---- */

function prEspaceApporteur(): array
{
    $ws = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $ws, 'name' => 'Pr', 'slug' => 'pr-' . substr($ws, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $seq = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws, 'nom' => 'Séquence fictive']);
    WorkspaceContext::set($ws);

    return [$ws, $seq, prApporteur($ws), prApporteur($ws)];
}

function prApporteur(string $ws): string
{
    $id = (string) Str::uuid();
    WorkspaceContext::set($ws);
    DB::table('reseau_apporteurs')->insert(['id' => $id, 'workspace_id' => $ws, 'reference_externe' => 'ref-' . substr($id, 0, 12), 'type' => 'particulier']);

    return $id;
}

function prLigne(string $ws, string $seq, ?string $apporteur, array $plus = []): array
{
    return $plus + ['workspace_id' => $ws, 'sequence_id' => $seq, 'population' => 'reseau', 'reseau_apporteur_id' => $apporteur,
        'contact_id' => null, 'entreprise_id' => null, 'personne_id' => null,
        'empreinte_adresse' => hash('sha256', (string) Str::uuid()), 'prochaine_echeance' => now(), 'version_figee' => '{}'];
}

function prCode(Closure $f): ?string
{
    try {
        DB::transaction(function () use ($f) {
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

test('une inscription reseau valide est acceptée ; apporteur d\'un autre espace, contact renseigné ou apporteur absent sont refusés', function () {
    [$ws, $seq, $a] = prEspaceApporteur();
    $autre = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $autre, 'name' => 'Pr2', 'slug' => 'pr2-' . substr($autre, 0, 8), 'created_at' => now(), 'updated_at' => now()]);
    $apporteurAutre = prApporteur($autre);
    WorkspaceContext::set($ws);

    expect(prCode(fn () => DB::table('envoi_inscriptions')->insert(prLigne($ws, $seq, $a))))->toBeNull();
    expect(prCode(fn () => DB::table('envoi_inscriptions')->insert(prLigne($ws, $seq, $apporteurAutre))))->toBe('23503');
    expect(prCode(fn () => DB::table('envoi_inscriptions')->insert(prLigne($ws, $seq, $a, ['contact_id' => 3]))))->toBe('23514');
    expect(prCode(fn () => DB::table('envoi_inscriptions')->insert(prLigne($ws, $seq, null))))->toBe('23514');
});

test('un UPDATE de reseau_apporteur_id est refusé : l\'apporteur destinataire est figé', function () {
    [$ws, $seq, $a, $b] = prEspaceApporteur();
    $ligne = prLigne($ws, $seq, $a);
    $ligne['id'] = (string) Str::uuid();
    DB::table('envoi_inscriptions')->insert($ligne);

    $message = '';
    try {
        DB::transaction(fn () => DB::table('envoi_inscriptions')->where('id', $ligne['id'])->update(['reseau_apporteur_id' => $b]));
    } catch (QueryException $e) {
        $message = $e->getMessage();
    }
    expect($message)->toContain('figés');
    expect(DB::table('envoi_inscriptions')->where('id', $ligne['id'])->value('reseau_apporteur_id'))->toBe($a);
});

test('le déclencheur de garde surveille reseau_apporteur_id et garde la règle « personnes fermée »', function () {
    $def = DB::selectOne("SELECT pg_get_triggerdef(oid) AS d FROM pg_trigger WHERE tgname = 'envoi_inscriptions_population_garde' AND tgrelid = 'envoi_inscriptions'::regclass")->d;
    expect($def)->toContain('reseau_apporteur_id');
    $src = DB::selectOne("SELECT prosrc FROM pg_proc WHERE proname = 'envoi_inscriptions_population_garde'")->prosrc;
    expect($src)->toContain('envoi.population_personnes');
});

test('la clé étrangère est validée et sa migration la pose NOT VALID (pas de balayage sous verrou à l\'ajout)', function () {
    expect((bool) DB::selectOne("SELECT convalidated FROM pg_constraint WHERE conname = 'envoi_inscriptions_reseau_apporteur_fk'")->convalidated)->toBeTrue();
    $source = (string) file_get_contents(database_path('migrations/2026_12_17_120100_envoi_population_reseau.php'));
    expect($source)->toMatch('/REFERENCES reseau_apporteurs \(workspace_id, id\)\s+NOT VALID;\s+ALTER TABLE envoi_inscriptions VALIDATE CONSTRAINT envoi_inscriptions_reseau_apporteur_fk/');
});

test('la migration est rejouable : up() deux fois, le schéma et les lignes reseau restent', function () {
    [$ws, $seq, $a] = prEspaceApporteur();
    DB::table('envoi_inscriptions')->insert(prLigne($ws, $seq, $a));
    $migration = require database_path('migrations/2026_12_17_120100_envoi_population_reseau.php');
    $migration->up();
    $migration->up();
    expect(DB::table('envoi_inscriptions')->where('population', 'reseau')->count())->toBe(1);
    expect((bool) DB::selectOne("SELECT convalidated FROM pg_constraint WHERE conname = 'envoi_inscriptions_reseau_apporteur_fk'")->convalidated)->toBeTrue();
});
