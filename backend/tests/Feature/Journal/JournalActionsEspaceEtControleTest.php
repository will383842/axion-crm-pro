<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditHashChain;
use App\Services\Audit\EchecsJournal;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AuditLogsSansGarde;
use Tests\TestCase;

/*
 * Journal des actions : espace de rattachement, auteur, contrôle qui ne confond pas « je n'ai pas pu lire » et
 * « quelqu'un a modifié », échec d'écriture visible. Joué sous `axion_app` (`SET LOCAL ROLE`), le rôle applicatif.
 * Données fictives.
 */
uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['services.audit.hash_chain_secret' => 'valeur-factice-' . str_repeat('j4', 10)]);
    $this->seed(PermissionsAndRolesSeeder::class);
});

/** @return array{0: Workspace, 1: User} */
function jaeCompte(string $nom): array
{
    $espace = Workspace::create(['id' => (string) Str::uuid(), 'slug' => 'jae-' . $nom . '-' . Str::random(6), 'name' => 'Espace ' . $nom]);
    $compte = User::create([
        'id' => (string) Str::uuid(), 'email' => $nom . '-' . Str::random(6) . '@jae.test', 'name' => 'Compte ' . $nom,
        'password_hash' => password_hash('MotDePasseDeTest2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        'current_workspace_id' => $espace->id, 'first_login_completed_at' => now(),
    ]);
    DB::table('user_workspaces')->insert(['user_id' => $compte->id, 'workspace_id' => $espace->id, 'role_slug' => 'admin']);
    setPermissionsTeamId($espace->id);
    $compte->assignRole('admin');

    return [$espace, $compte];
}

function jaeRoleApplicatif(): void
{
    DB::statement('SET LOCAL ROLE axion_app');
    expect(DB::scalar('SELECT current_user'))->toBe('axion_app');
}

function jaeEcrire(int $n, array $plus = []): array
{
    return array_map(fn (int $i): int => (new AuditHashChain)->record($plus + [
        'method' => 'POST', 'path' => "jae/{$i}", 'status' => 200, 'ip' => "203.0.113.{$i}",
    ]), range(1, $n));
}

function jaeVieillir(int $jours): void
{
    AuditLogsSansGarde::executer(fn () => DB::statement("UPDATE audit_logs SET created_at = created_at - make_interval(days => {$jours})"));
}

/** Une ligne telle qu'écrite avant ce lot : adresse entière dans le condensé. */
function jaeLigneAncienneForme(string $ip): int
{
    $prev = DB::table('audit_logs')->orderByDesc('id')->value('current_hash') ?? AuditHashChain::GENESIS_PREV_HASH;
    $c = ['ip' => $ip, 'method' => 'POST', 'path' => 'jae/ancienne', 'payload_hash' => null, 'status' => 200, 'user_id' => null, 'workspace_id' => null];

    return (int) DB::table('audit_logs')->insertGetId([
        'event_type' => 'POST', 'path' => 'jae/ancienne', 'status_code' => 200, 'ip' => $ip, 'prev_hash' => $prev, 'created_at' => now(),
        'current_hash' => hash('sha256', $prev . json_encode($c, JSON_UNESCAPED_SLASHES) . config('services.audit.hash_chain_secret')),
    ]);
}

test('la connexion est rattachée à l espace du compte, visible avec son auteur, et pas par le voisin', function () {
    [$a, $compteA] = jaeCompte('a');
    [, $compteB] = jaeCompte('b');
    jaeRoleApplicatif();

    $this->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/auth/login', ['email' => $compteA->email, 'password' => 'MotDePasseDeTest2026!'])->assertOk();

    $ligne = AuditLog::query()->where('path', 'api/v1/auth/login')->sole();
    expect($ligne->workspace_id)->toBe($a->id)->and($ligne->user_id)->toBe($compteA->id);

    $vue = $this->actingAs($compteA)->getJson('/api/v1/audit-logs')->assertOk()->json('data');
    expect(array_column($vue, 'path'))->toContain('api/v1/auth/login')
        ->and(array_column($vue, 'actor'))->toBe(['Compte a']);
    $this->flushSession();
    app('auth')->forgetGuards();
    expect($this->actingAs($compteB)->getJson('/api/v1/audit-logs')->assertOk()->json('data'))->toBe([]);
});

test('une connexion refusée reste sans espace et n est montrée à personne', function () {
    [, $compte] = jaeCompte('a');
    $this->withHeader('Origin', 'http://localhost')->postJson('/api/v1/auth/login', ['email' => $compte->email, 'password' => 'mauvais']);

    expect(AuditLog::query()->where('path', 'api/v1/auth/login')->sole()->workspace_id)->toBeNull()
        ->and($this->actingAs($compte)->getJson('/api/v1/audit-logs')->json('data'))->toBe([]);
});

test('une ancienne connexion sans espace se montre au seul espace de son auteur, jamais si l auteur a deux espaces', function () {
    [, $seul] = jaeCompte('seul');
    [, $double] = jaeCompte('double');
    [$autre, $voisin] = jaeCompte('voisin');
    DB::table('user_workspaces')->insert(['user_id' => $double->id, 'workspace_id' => $autre->id, 'role_slug' => 'admin']);
    foreach ([$seul, $double] as $u) {
        jaeEcrire(1, ['user_id' => $u->id, 'path' => 'api/v1/auth/login']);
        jaeEcrire(1, ['user_id' => $u->id, 'path' => 'api/v1/autre-chose']);
    }

    $chemins = fn (User $u): array => array_column($this->actingAs($u)->getJson('/api/v1/audit-logs')->json('data'), 'path');
    expect($chemins($seul))->toBe(['api/v1/auth/login'])
        ->and($chemins($double))->toBe([])
        ->and($chemins($voisin))->toBe([]);
});

test('la réduction des adresses de plus de 30 jours ne rompt plus la chaîne', function () {
    jaeEcrire(3);
    jaeEcrire(1, ['ip' => '2001:DB8:0:0::1']);
    jaeVieillir(31);
    expect((new AuditHashChain)->controler()['etat'])->toBe('intacte');

    Artisan::call('rgpd:anonymize-ips');
    expect(DB::table('audit_logs')->where('path', 'jae/1')->value('ip'))->toBe('203.0.113.0')
        ->and((new AuditHashChain)->controler()['etat'])->toBe('intacte');
});

test('une ligne d ancienne forme : vérifiée telle quelle, « partielle » une fois l adresse réduite, jamais « rompue »', function () {
    jaeLigneAncienneForme('203.0.113.77');
    jaeEcrire(2);
    expect((new AuditHashChain)->controler()['etat'])->toBe('intacte');

    jaeVieillir(31);
    Artisan::call('rgpd:anonymize-ips');
    $bilan = (new AuditHashChain)->controler();
    expect($bilan['etat'])->toBe('partielle')->and($bilan['non_verifiables'])->toBe(1)->and($bilan['premier_maillon'])->toBeNull()
        ->and(Artisan::call('audit:verify-chain'))->toBe(0)
        ->and(Artisan::output())->toContain('partiel');

    // TÉMOIN : l'état partiel ne couvre pas une vraie altération ailleurs dans la chaîne.
    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('path', 'jae/2')->update(['status_code' => 500]));
    expect((new AuditHashChain)->controler()['etat'])->toBe('rompue');
});

test('une adresse réduite trop tôt (moins de 30 jours) n est pas excusée', function () {
    jaeLigneAncienneForme('203.0.113.77');
    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->update(['ip' => '203.0.113.0']));
    expect((new AuditHashChain)->controler()['etat'])->toBe('rompue');
});

test('une rupture donne le numéro et la date du premier maillon en cause, sans volume global', function () {
    [, $compte] = jaeCompte('a');
    $ids = jaeEcrire(5);
    AuditLogsSansGarde::executer(function () use ($ids) {
        DB::table('audit_logs')->where('id', $ids[2])->delete();
        DB::table('audit_logs')->where('id', $ids[4])->update(['path' => 'jae/falsifie']);
    });

    $rep = $this->actingAs($compte)->getJson('/api/v1/audit-logs/verify-chain')->assertOk();
    expect($rep->json('etat'))->toBe('rompue')->and($rep->json('valid'))->toBeFalse()
        ->and($rep->json('premier_maillon.id'))->toBe($ids[3])
        ->and($rep->json('premier_maillon.nature'))->toBe('lien')
        ->and($rep->json('premier_maillon.date'))->not->toBeNull()
        ->and($rep->json('verifie_le'))->not->toBeNull()
        ->and($rep->json())->not->toHaveKeys(['lignes', 'non_verifiables']);
});

test('quand une règle de la base cache des lignes, le contrôle se dit impossible, jamais rompu', function () {
    [, $compte] = jaeCompte('a');
    jaeEcrire(3);
    DB::statement('ALTER TABLE audit_logs ENABLE ROW LEVEL SECURITY');
    jaeRoleApplicatif();

    expect((new AuditHashChain)->controler()['etat'])->toBe('impossible')
        ->and($this->actingAs($compte)->getJson('/api/v1/audit-logs/verify-chain')->json('etat'))->toBe('impossible')
        ->and(Artisan::call('audit:verify-chain'))->toBe(1)
        ->and(Artisan::output())->not->toContain('falsification');
});

test('un échec d écriture ne casse pas la requête, se compte sans donnée personnelle et se voit sur la page Technique', function () {
    [, $compte] = jaeCompte('a');
    DB::unprepared("CREATE FUNCTION jae_refus() RETURNS trigger AS 'BEGIN RAISE EXCEPTION ''refus''; END' LANGUAGE plpgsql;
        CREATE TRIGGER jae_refus BEFORE INSERT ON audit_logs FOR EACH ROW EXECUTE FUNCTION jae_refus()");

    $this->actingAs($compte)->postJson('/api/v1/auth/onboarding/complete')->assertOk();

    $bilan = EchecsJournal::bilan();
    expect($bilan['echecs_7j'])->toBe(1)->and($bilan['dernier_echec_le'])->not->toBeNull()->and($bilan['cause'])->toBe('SQLSTATE P0001')
        ->and($this->actingAs($compte)->getJson('/api/v1/observability/summary')->json('data.journal_actions'))->toBe($bilan);
});

test('le diagnostic est en lecture seule, complet, et ne cite ni adresse ni nom', function () {
    [$a, $compte] = jaeCompte('a');
    jaeEcrire(2, ['workspace_id' => $a->id, 'user_id' => $compte->id]);
    $ids = jaeEcrire(2);
    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('id', $ids[1])->update(['path' => 'jae/falsifie']));
    $avant = DB::table('audit_logs')->orderBy('id')->get()->toJson();
    jaeRoleApplicatif();

    expect(Artisan::call('audit:diagnostic'))->toBe(0);
    $sortie = Artisan::output();
    expect($sortie)->toContain('ROLE=axion_app')->toContain('LIGNES=4')->toContain('LIGNES_SANS_ESPACE=2')
        ->toContain('DERNIERE_ECRITURE[POST]=')->toContain('ETAT=rompue')->toContain("PREMIER_MAILLON=n° {$ids[1]}")->toContain('CAUSE_PROBABLE=')
        ->not->toContain('203.0.113')->not->toContain('Compte a')->not->toContain('@')->not->toContain($a->id)->not->toContain($compte->id)
        ->and(DB::table('audit_logs')->orderBy('id')->get()->toJson())->toBe($avant);
});
