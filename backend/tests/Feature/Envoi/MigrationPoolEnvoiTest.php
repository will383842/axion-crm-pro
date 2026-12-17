<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Lot ENV-POOL-A (ADR-K0 §10) — `envoi_pools`, `envoi_pool_membres`, `envoi_affectations`. Migration seule.
 * Chaque test est joué SOUS LE RÔLE APPLICATIF (SET LOCAL ROLE + WorkspaceContext) ET SOUS LE PROPRIÉTAIRE.
 * Données fictives : domaines *.example.test, IP en 192.0.2.0/24 (RFC 5737).
 */
uses(TestCase::class, RefreshDatabase::class);

const MPE_MODES = ['app', 'proprio'];

function mpeEspace(): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert(['id' => $id, 'name' => 'Mpe', 'slug' => 'mpe-' . substr($id, 0, 8), 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @return array{ws:string,pool:string,ip:string,dom:string,boite:string} */
function mpeBase(string $ref = '192.0.2.50', string $dom = 'a.example.test'): array
{
    $ws = mpeEspace();
    $ip = (string) Str::uuid();
    $pool = (string) Str::uuid();
    $boite = (string) Str::uuid();
    DB::table('envoi_ips')->insert(['id' => $ip, 'workspace_id' => $ws, 'ref' => $ref, 'flux' => 'prospection', 'auteur' => 'test']);
    DB::table('envoi_domaines')->insert(['workspace_id' => $ws, 'nom' => $dom, 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
    DB::table('envoi_boites')->insert([
        'id' => $boite, 'workspace_id' => $ws, 'adresse' => 'b@' . $dom, 'hote' => 'smtp.example.test', 'port' => 587,
        'chiffrement' => 'starttls', 'identifiants_chiffres' => 'x',
    ]);
    DB::table('envoi_pools')->insert(['id' => $pool, 'workspace_id' => $ws, 'nom' => 'pool-' . substr($ws, 0, 6), 'flux' => 'prospection', 'auteur' => 'test']);

    return ['ws' => $ws, 'pool' => $pool, 'ip' => $ip, 'dom' => $dom, 'boite' => $boite];
}

function mpeMembre(array $b, string $type, array $extra = []): string
{
    $id = (string) Str::uuid();
    $cle = ['ip' => ['ip_id' => $b['ip']], 'domaine' => ['domaine_nom' => $b['dom']], 'boite' => ['boite_id' => $b['boite']]][$type];
    DB::table('envoi_pool_membres')->insert(array_merge(
        ['id' => $id, 'workspace_id' => $b['ws'], 'pool_id' => $b['pool'], 'type' => $type, 'auteur' => 'test'],
        $cle,
        $extra,
    ));

    return $id;
}

function mpeInscription(string $ws): string
{
    $seq = (string) Str::uuid();
    $ins = (string) Str::uuid();
    DB::table('envoi_sequences')->insert(['id' => $seq, 'workspace_id' => $ws, 'nom' => 'S ' . $seq]);
    DB::table('envoi_inscriptions')->insert([
        'id' => $ins, 'workspace_id' => $ws, 'sequence_id' => $seq, 'contact_id' => 1, 'entreprise_id' => 1,
        'empreinte_adresse' => hash('sha256', $ins), 'prochaine_echeance' => '2026-12-01 10:00:00+01', 'version_figee' => '{}',
    ]);

    return $ins;
}

function mpeSous(string $mode, string $ws, Closure $f): mixed
{
    WorkspaceContext::set($ws);
    if ($mode === 'proprio') {
        return $f();
    }
    DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
    $r = $f();
    DB::statement('RESET ROLE');

    return $r;
}

/** SQLSTATE de l'échec ; null = accepté (puis annulé). */
function mpeCode(string $mode, string $ws, Closure $f, ?string &$msg = null): ?string
{
    try {
        DB::transaction(function () use ($mode, $ws, $f) {
            mpeSous($mode, $ws, $f);
            throw new RuntimeException('__annule__');
        });
    } catch (QueryException $e) {
        $msg = $e->getMessage();

        return (string) $e->getCode();
    } catch (RuntimeException $e) {
        return $e->getMessage() === '__annule__' ? null : 'autre:' . $e->getMessage();
    }

    return 'inattendu';
}

test('POOL-A 1 trois tables présentes, RLS activée ET forcée', function () {
    foreach (['envoi_pools', 'envoi_pool_membres', 'envoi_affectations'] as $t) {
        expect(DB::selectOne('SELECT to_regclass(?) AS t', ['public.' . $t])->t)->not->toBeNull();
        $c = DB::selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ?', [$t]);
        expect($c->relrowsecurity)->toBeTrue()->and($c->relforcerowsecurity)->toBeTrue();
        expect(DB::selectOne("SELECT 1 AS e FROM pg_policies WHERE tablename = ? AND policyname = ? || '_workspace_isolation'", [$t, $t]))->not->toBeNull();
    }
});

test('POOL-A 2 schéma : colonnes attendues et ADR §10 (type, état, plafond, date d’entrée, triplet)', function () {
    $cols = fn (string $t) => collect(DB::select('SELECT column_name FROM information_schema.columns WHERE table_name = ?', [$t]))->pluck('column_name')->all();
    expect($cols('envoi_pools'))->toContain('workspace_id', 'nom', 'flux', 'ferme_le');
    expect($cols('envoi_pool_membres'))->toContain('pool_id', 'type', 'etat', 'plafond_jour', 'entre_le', 'ip_id', 'domaine_nom', 'boite_id');
    expect($cols('envoi_affectations'))->toContain('inscription_id', 'pool_id', 'ip_id', 'domaine_nom', 'boite_id');
});

test('POOL-A 3 membres : types, états, plafond, un seul identifiant par type, pas de doublon', function (string $mode) {
    $b = mpeBase();
    $ins = fn (array $v) => fn () => DB::table('envoi_pool_membres')->insert(array_merge(
        ['id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'pool_id' => $b['pool'], 'auteur' => 'test'],
        $v,
    ));
    expect(mpeCode($mode, $b['ws'], $ins(['type' => 'ip', 'ip_id' => $b['ip']])))->toBeNull();
    expect(mpeCode($mode, $b['ws'], $ins(['type' => 'domaine', 'domaine_nom' => $b['dom'], 'plafond_jour' => 100])))->toBeNull();
    expect(mpeCode($mode, $b['ws'], $ins(['type' => 'boite', 'boite_id' => $b['boite'], 'etat' => 'pause'])))->toBeNull();
    expect(mpeCode($mode, $b['ws'], $ins(['type' => 'autre', 'ip_id' => $b['ip']])))->toBe('23514');
    expect(mpeCode($mode, $b['ws'], $ins(['type' => 'ip', 'ip_id' => $b['ip'], 'etat' => 'inconnu'])))->toBe('23514');
    expect(mpeCode($mode, $b['ws'], $ins(['type' => 'ip', 'ip_id' => $b['ip'], 'plafond_jour' => -1])))->toBe('23514');
    expect(mpeCode($mode, $b['ws'], $ins(['type' => 'ip'])))->toBe('23514');
    expect(mpeCode($mode, $b['ws'], $ins(['type' => 'ip', 'ip_id' => $b['ip'], 'boite_id' => $b['boite']])))->toBe('23514');
    mpeMembre($b, 'ip');
    expect(mpeCode($mode, $b['ws'], $ins(['type' => 'ip', 'ip_id' => $b['ip']])))->toBe('23505');
})->with(MPE_MODES);

test('POOL-A 4 membres : seuls état et plafond changent, retiré est définitif, jamais de suppression', function (string $mode) {
    $b = mpeBase();
    $id = mpeMembre($b, 'ip');
    $retire = mpeMembre($b, 'domaine', ['etat' => 'retire']);

    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_pool_membres SET etat = 'pause' WHERE id = ?", [$id])))->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::update('UPDATE envoi_pool_membres SET plafond_jour = 50 WHERE id = ?', [$id])))->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_pool_membres SET etat = 'retire' WHERE id = ?", [$id])))->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_pool_membres SET etat = 'actif' WHERE id = ?", [$retire])))->not->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_pool_membres SET type = 'boite' WHERE id = ?", [$id])))->not->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_pool_membres SET entre_le = '2020-01-01' WHERE id = ?", [$id])))->not->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::delete('DELETE FROM envoi_pool_membres WHERE id = ?', [$id])))->not->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::statement('TRUNCATE envoi_pool_membres')))->not->toBeNull();
})->with(MPE_MODES);

test('POOL-A 5 pools : ajout seul, fermeture à sens unique, nom unique par espace', function (string $mode) {
    $b = mpeBase();
    expect(mpeCode($mode, $b['ws'], fn () => DB::update('UPDATE envoi_pools SET ferme_le = now() WHERE id = ?', [$b['pool']])))->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_pools SET nom = 'autre' WHERE id = ?", [$b['pool']])))->not->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_pools SET flux = 'lettre' WHERE id = ?", [$b['pool']])))->not->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::delete('DELETE FROM envoi_pools WHERE id = ?', [$b['pool']])))->not->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::statement('TRUNCATE envoi_pools')))->not->toBeNull();
    $nom = DB::table('envoi_pools')->where('id', $b['pool'])->value('nom');
    $dup = fn (string $n, string $flux) => fn () => DB::table('envoi_pools')->insert(
        ['id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'nom' => $n, 'flux' => $flux, 'auteur' => 'test'],
    );
    expect(mpeCode($mode, $b['ws'], $dup($nom, 'prospection')))->toBe('23505');
    expect(mpeCode($mode, $b['ws'], $dup('autre-pool', 'prospection')))->toBeNull();
    expect(mpeCode($mode, $b['ws'], $dup('autre-pool', 'inconnu')))->toBe('23514');
    expect(mpeCode($mode, $b['ws'], $dup('  ', 'prospection')))->toBe('23514');
})->with(MPE_MODES);

test('POOL-A 6 affectations : un triplet par inscription, jamais modifié ni supprimé', function (string $mode) {
    $b = mpeBase();
    foreach (['ip', 'domaine', 'boite'] as $type) {
        mpeMembre($b, $type);
    }
    $ins = mpeInscription($b['ws']);
    $aff = fn (string $inscription) => fn () => DB::table('envoi_affectations')->insert([
        'id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'inscription_id' => $inscription, 'pool_id' => $b['pool'],
        'ip_id' => $b['ip'], 'domaine_nom' => $b['dom'], 'boite_id' => $b['boite'], 'auteur' => 'test',
    ]);
    expect(mpeCode($mode, $b['ws'], $aff($ins)))->toBeNull();
    $id = (string) Str::uuid();
    DB::table('envoi_affectations')->insert([
        'id' => $id, 'workspace_id' => $b['ws'], 'inscription_id' => $ins, 'pool_id' => $b['pool'],
        'ip_id' => $b['ip'], 'domaine_nom' => $b['dom'], 'boite_id' => $b['boite'], 'auteur' => 'test',
    ]);
    expect(mpeCode($mode, $b['ws'], $aff($ins)))->toBe('23505'); // un seul triplet par inscription
    expect(mpeCode($mode, $b['ws'], $aff((string) Str::uuid())))->toBe('23503'); // inscription inconnue
    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_affectations SET auteur = 'x' WHERE id = ?", [$id])))->not->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::delete('DELETE FROM envoi_affectations WHERE id = ?', [$id])))->not->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::statement('TRUNCATE envoi_affectations')))->not->toBeNull();
})->with(MPE_MODES);

test('POOL-A 7 cloisonnement : un espace ne voit, n’écrit ni ne référence rien d’un autre', function (string $mode) {
    $a = mpeBase('192.0.2.60', 'a.example.test');
    $b = mpeBase('192.0.2.61', 'b.example.test');
    mpeMembre($a, 'ip');
    mpeMembre($b, 'ip');
    if ($mode === 'app') {
        foreach (['envoi_pools', 'envoi_pool_membres'] as $t) {
            expect(mpeSous($mode, $b['ws'], fn () => DB::select("SELECT 1 FROM {$t} WHERE workspace_id = ?", [$a['ws']])))->toBe([]);
            expect(mpeSous($mode, $b['ws'], fn () => count(DB::select("SELECT 1 FROM {$t}"))))->toBe(1);
        }
        // Écriture dans l'espace A depuis le contexte B : refusée par la RLS.
        expect(mpeCode($mode, $b['ws'], fn () => DB::table('envoi_pools')->insert(
            ['id' => (string) Str::uuid(), 'workspace_id' => $a['ws'], 'nom' => 'intrus', 'flux' => 'lettre', 'auteur' => 'test'],
        )))->toBe('42501');
        expect(mpeCode($mode, $b['ws'], fn () => DB::table('envoi_pool_membres')->insert(
            ['id' => (string) Str::uuid(), 'workspace_id' => $a['ws'], 'pool_id' => $a['pool'], 'type' => 'boite', 'boite_id' => $a['boite'], 'auteur' => 'test'],
        )))->toBe('42501');
        // Sans contexte d'espace : rien de visible.
        DB::statement('SET LOCAL ROLE "' . str_replace('"', '""', (string) config('database.connections.pgsql_app.username')) . '"');
        DB::statement("SELECT set_config('app.current_workspace_id', '', true)");
        expect(DB::select('SELECT 1 FROM envoi_pools'))->toBe([]);
        DB::statement('RESET ROLE');
    }
    // Clé étrangère composite : un membre ne peut pointer ni l'IP, ni la boîte, ni le pool d'un autre espace (même propriétaire).
    // Le déclencheur de cohérence (BEFORE) refuse d'abord (23514, « flux non défini ») : on le vérifie, puis on le
    // désactive DANS la transaction annulée pour que la clé étrangère (23503) soit réellement exercée.
    $croise = fn (array $v, bool $sansDeclencheur) => fn () => DB::transaction(function () use ($b, $v, $sansDeclencheur) {
        if ($sansDeclencheur) {
            DB::statement('ALTER TABLE envoi_pool_membres DISABLE TRIGGER envoi_pool_membres_coherence_ins');
        }
        DB::table('envoi_pool_membres')->insert(array_merge(
            ['id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'pool_id' => $b['pool'], 'auteur' => 'test'],
            $v,
        ));
    });
    $cas = [
        ['type' => 'ip', 'ip_id' => $a['ip']],
        ['type' => 'boite', 'boite_id' => $a['boite']],
        ['type' => 'domaine', 'domaine_nom' => $a['dom']],
    ];
    expect(mpeCode('proprio', $b['ws'], $croise($cas[0], false)))->toBe('23514');
    foreach ($cas as $v) {
        expect(mpeCode('proprio', $b['ws'], $croise($v, true)))->toBe('23503');
    }
    expect(mpeCode('proprio', $b['ws'], function () use ($a, $b) {
        DB::statement('ALTER TABLE envoi_pool_membres DISABLE TRIGGER envoi_pool_membres_coherence_ins');
        DB::table('envoi_pool_membres')->insert(
            ['id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'pool_id' => $a['pool'], 'type' => 'ip', 'ip_id' => $b['ip'], 'auteur' => 'test'],
        );
    }))->toBe('23503');
})->with(MPE_MODES);

test('POOL-A 8 rôle applicatif : droits limités (pas de DELETE/TRUNCATE, UPDATE par colonnes)', function () {
    $role = (string) config('database.connections.pgsql_app.username');
    $a = fn (string $t, string $p) => DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS ok', [$role, 'public.' . $t, $p])->ok;
    foreach (['envoi_pools', 'envoi_pool_membres', 'envoi_affectations'] as $t) {
        expect($a($t, 'SELECT'))->toBeTrue()->and($a($t, 'INSERT'))->toBeTrue();
        expect($a($t, 'DELETE'))->toBeFalse()->and($a($t, 'TRUNCATE'))->toBeFalse()->and($a($t, 'UPDATE'))->toBeFalse();
    }
    expect(DB::selectOne('SELECT has_column_privilege(?, ?, ?, ?) AS ok', [$role, 'public.envoi_pool_membres', 'etat', 'UPDATE'])->ok)->toBeTrue();
    expect(DB::selectOne('SELECT has_column_privilege(?, ?, ?, ?) AS ok', [$role, 'public.envoi_pool_membres', 'ip_id', 'UPDATE'])->ok)->toBeFalse();
    expect(DB::selectOne('SELECT has_column_privilege(?, ?, ?, ?) AS ok', [$role, 'public.envoi_affectations', 'ip_id', 'UPDATE'])->ok)->toBeFalse();
});

/** Insère une affectation pour le triplet donné (le test attend le refus du trigger, SQLSTATE 23514). */
function mpeAffecte(array $b, string $ip, string $dom, string $boite): Closure
{
    $ins = mpeInscription($b['ws']);

    return fn () => DB::table('envoi_affectations')->insert([
        'id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'inscription_id' => $ins, 'pool_id' => $b['pool'],
        'ip_id' => $ip, 'domaine_nom' => $dom, 'boite_id' => $boite, 'auteur' => 'test',
    ]);
}

test('POOL-A 9 affectation : triplet complet et cohérent accepté ; ip_id du domaine respecté', function (string $mode) {
    $b = mpeBase();
    foreach (['ip', 'domaine', 'boite'] as $type) {
        mpeMembre($b, $type);
    }
    expect(mpeCode($mode, $b['ws'], mpeAffecte($b, $b['ip'], $b['dom'], $b['boite'])))->toBeNull();
    // Le domaine pointe une autre IP : l'affectation doit égaler cette IP.
    $autre = (string) Str::uuid();
    DB::table('envoi_ips')->insert(['id' => $autre, 'workspace_id' => $b['ws'], 'ref' => '192.0.2.99', 'flux' => 'prospection', 'auteur' => 'test']);
    DB::table('envoi_pool_membres')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'pool_id' => $b['pool'], 'type' => 'ip', 'ip_id' => $autre, 'auteur' => 'test']);
    WorkspaceContext::set($b['ws']);
    DB::selectOne('SELECT envoi_domaine_ip_poser(?, ?, ?, ?) AS ok', [$b['ws'], $b['dom'], '192.0.2.50', 'test']);
    expect(mpeCode($mode, $b['ws'], mpeAffecte($b, $autre, $b['dom'], $b['boite'])))->toBe('23514');
    expect(mpeCode($mode, $b['ws'], mpeAffecte($b, $b['ip'], $b['dom'], $b['boite'])))->toBeNull();
})->with(MPE_MODES);

test('POOL-A 10 affectation refusée : IP, domaine ou boîte retiré du pool', function (string $mode, string $type) {
    $b = mpeBase();
    foreach (['ip', 'domaine', 'boite'] as $t) {
        mpeMembre($b, $t, $t === $type ? ['etat' => 'retire'] : []);
    }
    expect(mpeCode($mode, $b['ws'], mpeAffecte($b, $b['ip'], $b['dom'], $b['boite']), $msg))->toBe('23514');
})->with(MPE_MODES)->with(['ip', 'domaine', 'boite']);

test('POOL-A 11 affectation refusée : IP, domaine ou boîte hors du pool', function (string $mode, string $manquant) {
    $b = mpeBase();
    foreach (['ip', 'domaine', 'boite'] as $t) {
        if ($t !== $manquant) {
            mpeMembre($b, $t);
        }
    }
    expect(mpeCode($mode, $b['ws'], mpeAffecte($b, $b['ip'], $b['dom'], $b['boite'])))->toBe('23514');
})->with(MPE_MODES)->with(['ip', 'domaine', 'boite']);

test('POOL-A 12 flux croisé refusé : membres (IP, domaine) et affectation', function (string $mode) {
    $b = mpeBase();
    $ipLettre = (string) Str::uuid();
    DB::table('envoi_ips')->insert(['id' => $ipLettre, 'workspace_id' => $b['ws'], 'ref' => '192.0.2.77', 'flux' => 'lettre', 'auteur' => 'test']);
    DB::table('envoi_domaines')->insert(['workspace_id' => $b['ws'], 'nom' => 'l.example.test', 'achete_le' => '2026-01-01', 'flux' => 'lettre']);
    DB::table('envoi_domaines')->insert(['workspace_id' => $b['ws'], 'nom' => 'n.example.test', 'achete_le' => '2026-01-01']);
    $membre = fn (array $v) => fn () => DB::table('envoi_pool_membres')->insert(array_merge(
        ['id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'pool_id' => $b['pool'], 'auteur' => 'test'],
        $v,
    ));
    expect(mpeCode($mode, $b['ws'], $membre(['type' => 'ip', 'ip_id' => $ipLettre])))->toBe('23514');
    expect(mpeCode($mode, $b['ws'], $membre(['type' => 'domaine', 'domaine_nom' => 'l.example.test'])))->toBe('23514');
    expect(mpeCode($mode, $b['ws'], $membre(['type' => 'domaine', 'domaine_nom' => 'n.example.test'])))->toBe('23514'); // flux non défini
    // Affectation : le flux de l'IP change APRÈS l'entrée (cas d'un membre posé par le propriétaire avant la règle) : le triplet reste refusé.
    foreach (['ip', 'domaine', 'boite'] as $t) {
        mpeMembre($b, $t);
    }
    DB::statement('ALTER TABLE envoi_ips DISABLE TRIGGER USER');
    DB::update("UPDATE envoi_ips SET flux = 'lettre' WHERE id = ?", [$b['ip']]);
    DB::statement('ALTER TABLE envoi_ips ENABLE TRIGGER USER');
    expect(mpeCode($mode, $b['ws'], mpeAffecte($b, $b['ip'], $b['dom'], $b['boite'])))->toBe('23514');
})->with(MPE_MODES);

test('POOL-A 13 pool fermé : INSERT d’un membre refusé, passage vers actif refusé, autres changements permis', function (string $mode) {
    $b = mpeBase();
    $pause = mpeMembre($b, 'ip', ['etat' => 'pause']);
    $actif = mpeMembre($b, 'domaine');
    DB::update('UPDATE envoi_pools SET ferme_le = now() WHERE id = ?', [$b['pool']]);
    expect(mpeCode($mode, $b['ws'], fn () => DB::table('envoi_pool_membres')->insert(
        ['id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'pool_id' => $b['pool'], 'type' => 'boite', 'boite_id' => $b['boite'], 'auteur' => 'test'],
    )))->toBe('23514');
    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_pool_membres SET etat = 'actif' WHERE id = ?", [$pause])))->toBe('23514');
    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_pool_membres SET etat = 'pause' WHERE id = ?", [$actif])))->toBeNull();
    expect(mpeCode($mode, $b['ws'], fn () => DB::update("UPDATE envoi_pool_membres SET etat = 'retire' WHERE id = ?", [$actif])))->toBeNull();
    expect(mpeCode($mode, $b['ws'], mpeAffecte($b, $b['ip'], $b['dom'], $b['boite'])))->toBe('23514');
})->with(MPE_MODES);

test('POOL-A 14 affectation refusée : boîte d’un autre domaine que celui du triplet', function (string $mode) {
    $b = mpeBase();
    DB::table('envoi_domaines')->insert(['workspace_id' => $b['ws'], 'nom' => 'z.example.test', 'achete_le' => '2026-01-01', 'flux' => 'prospection']);
    $boiteZ = (string) Str::uuid();
    DB::table('envoi_boites')->insert([
        'id' => $boiteZ, 'workspace_id' => $b['ws'], 'adresse' => 'c@z.example.test', 'hote' => 'smtp.example.test', 'port' => 587,
        'chiffrement' => 'starttls', 'identifiants_chiffres' => 'x',
    ]);
    mpeMembre($b, 'ip');
    mpeMembre($b, 'domaine');
    mpeMembre($b, 'boite');
    DB::table('envoi_pool_membres')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'pool_id' => $b['pool'], 'type' => 'boite', 'boite_id' => $boiteZ, 'auteur' => 'test']);
    expect(mpeCode($mode, $b['ws'], mpeAffecte($b, $b['ip'], $b['dom'], $boiteZ)))->toBe('23514');
    // Un suffixe qui ressemble : « b@xa.example.test » ne vaut pas « @a.example.test ».
    $boiteX = (string) Str::uuid();
    DB::table('envoi_boites')->insert([
        'id' => $boiteX, 'workspace_id' => $b['ws'], 'adresse' => 'b@xa.example.test', 'hote' => 'smtp.example.test', 'port' => 587,
        'chiffrement' => 'starttls', 'identifiants_chiffres' => 'x',
    ]);
    DB::table('envoi_pool_membres')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $b['ws'], 'pool_id' => $b['pool'], 'type' => 'boite', 'boite_id' => $boiteX, 'auteur' => 'test']);
    expect(mpeCode($mode, $b['ws'], mpeAffecte($b, $b['ip'], $b['dom'], $boiteX)))->toBe('23514');
})->with(MPE_MODES);
