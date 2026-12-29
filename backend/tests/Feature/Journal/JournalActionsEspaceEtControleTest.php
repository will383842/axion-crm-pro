<?php

use App\Models\AuditLog;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Audit\AuditHashChain;
use App\Services\Audit\EchecsJournal;
use Database\Seeders\PermissionsAndRolesSeeder;
use Illuminate\Console\Scheduling\Schedule;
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
function jaeLigneAncienneForme(string $ip, string $chemin = 'jae/ancienne'): int
{
    $prev = DB::table('audit_logs')->orderByDesc('id')->value('current_hash') ?? AuditHashChain::GENESIS_PREV_HASH;
    $c = ['ip' => $ip, 'method' => 'POST', 'path' => $chemin, 'payload_hash' => null, 'status' => 200, 'user_id' => null, 'workspace_id' => null];

    return (int) DB::table('audit_logs')->insertGetId([
        'event_type' => 'POST', 'path' => $chemin, 'status_code' => 200, 'ip' => $ip, 'prev_hash' => $prev, 'created_at' => now(),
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
    jaeEcrire(1, ['ip' => '2001:DB8:0:0::1', 'path' => 'jae/ipv6']); // un chemin à elle : deux lignes « jae/1 » se liraient sans ordre
    jaeVieillir(31);
    expect((new AuditHashChain)->controler()['etat'])->toBe('intacte');

    Artisan::call('rgpd:anonymize-ips');
    expect(DB::table('audit_logs')->where('path', 'jae/1')->sole()->ip)->toBe('203.0.113.0')
        ->and(DB::table('audit_logs')->where('path', 'jae/ipv6')->sole()->ip)->toBe('2001:db8::')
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
        ->and(Artisan::output())->toContain('Non prouvé')->not->toContain('Aucune rupture');

    // TÉMOIN : l'état partiel ne couvre pas une vraie altération ailleurs dans la chaîne.
    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('path', 'jae/2')->update(['status_code' => 500]));
    expect((new AuditHashChain)->controler()['etat'])->toBe('rompue');
});

test('une adresse réduite trop tôt (moins de 30 jours) n est pas excusée', function () {
    jaeLigneAncienneForme('203.0.113.77');
    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->update(['ip' => '203.0.113.0']));
    expect((new AuditHashChain)->controler()['etat'])->toBe('rompue');
});

test('une rupture donne le numéro et la date du premier maillon en cause, sans volume global, au seul espace de la ligne', function () {
    [$espace, $compte] = jaeCompte('a');
    [, $voisin] = jaeCompte('b');
    $ids = jaeEcrire(5, ['workspace_id' => $espace->id]);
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
        ->and(array_keys($rep->json('premier_maillon')))->toBe(['id', 'date', 'nature'])
        ->and($rep->json())->not->toHaveKeys(['lignes', 'non_verifiables']);

    $chezLeVoisin = $this->actingAs($voisin)->getJson('/api/v1/audit-logs/verify-chain');
    expect($chezLeVoisin->json('etat'))->toBe('rompue')->and($chezLeVoisin->json('premier_maillon'))->toBeNull();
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

    // La page « Technique » demande `workspaces.manage`, que seul le propriétaire porte.
    $compte->assignRole('owner');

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

test('connexion pendant qu une autre session est ouverte : la ligne va à l espace du nouvel auteur', function () {
    [, $compteA] = jaeCompte('a');
    [$b, $compteB] = jaeCompte('b');
    $entrer = fn (User $u) => $this->withHeader('Origin', 'http://localhost')
        ->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'MotDePasseDeTest2026!'])->assertOk();
    $entrer($compteA);
    $entrer($compteB);

    $ligne = AuditLog::query()->orderByDesc('id')->first();
    expect($ligne->user_id)->toBe($compteB->id)->and($ligne->workspace_id)->toBe($b->id);
});

test('une ligne déjà écrite dans un espace étranger à son auteur se montre sans le nom', function () {
    [$a, $compteA] = jaeCompte('a');
    [, $compteB] = jaeCompte('b');
    jaeEcrire(1, ['workspace_id' => $a->id, 'user_id' => $compteB->id]);
    expect($this->actingAs($compteA)->getJson('/api/v1/audit-logs')->json('data.0.actor'))->toBeNull();
});

/** Six lignes d'ancienne forme, âgées, à l'adresse réduite. @return list<int> */
function jaeTronconAncien(): array
{
    $ids = array_map(fn (int $i): int => jaeLigneAncienneForme("203.0.113.{$i}", "jae/v{$i}"), range(1, 6));
    jaeVieillir(31);
    Artisan::call('rgpd:anonymize-ips');

    return $ids;
}

/** @return array<string, Closure(list<int>): mixed> Altérations qui recousent les liens : le chaînage seul ne les voit pas. */
function jaeAlterations(): array
{
    return [
        'contenu changé' => fn (array $ids) => DB::table('audit_logs')->where('id', $ids[2])->update(['path' => 'jae/falsifie']),
        'ligne retirée' => function (array $ids) {
            $prev = DB::table('audit_logs')->where('id', $ids[2])->value('prev_hash');
            DB::table('audit_logs')->where('id', $ids[2])->delete();
            DB::table('audit_logs')->where('id', $ids[3])->update(['prev_hash' => $prev]);
        },
        'ligne insérée' => function (array $ids) {
            $modele = (array) DB::table('audit_logs')->where('id', $ids[2])->first();
            DB::table('audit_logs')->where('id', $ids[3])->update(['id' => $ids[3] + 1000]);
            DB::table('audit_logs')->insert(['id' => $ids[3], 'path' => 'jae/inseree', 'prev_hash' => $modele['current_hash'], 'current_hash' => str_repeat('a', 64)] + $modele);
            foreach (array_slice($ids, 4) as $id) {
                DB::table('audit_logs')->where('id', $id)->update(['id' => $id + 1000]);
            }
            DB::table('audit_logs')->where('id', $ids[3] + 1000)->update(['prev_hash' => str_repeat('a', 64)]);
        },
        'date changée' => fn (array $ids) => DB::statement("UPDATE audit_logs SET created_at = created_at - interval '1 day' WHERE id = ?", [$ids[2]]),
    ];
}

function jaePoserRepere(): void
{
    expect(Artisan::call('audit:poser-repere', ['--confirmer' => true]))->toBe(0);
}

test('sans repère, une altération du tronçon ancien est dite « non prouvée » partout, jamais rassurante', function (string $cas) {
    $ids = jaeTronconAncien();
    AuditLogsSansGarde::executer(fn () => jaeAlterations()[$cas]($ids));
    [, $compte] = jaeCompte('a');

    $rep = $this->actingAs($compte)->getJson('/api/v1/audit-logs/verify-chain');
    Artisan::call('audit:verify-chain');
    $commande = Artisan::output();
    Artisan::call('app:pentest-self-check');
    expect($rep->json('etat'))->toBe('partielle')->and($rep->json('valid'))->toBeFalse()
        ->and($rep->json('raison'))->toContain('Non prouvé')->toContain('aucun repère')
        ->and($commande)->toContain('Non prouvé')
        ->and(Artisan::output())->toContain('Non prouvé');
})->with(['contenu changé', 'ligne retirée', 'ligne insérée', 'date changée']);

test('avec un repère, la même altération AVANT lui est une rupture', function (string $cas) {
    $ids = jaeTronconAncien();
    jaePoserRepere();
    expect((new AuditHashChain)->controler()['etat'])->toBe('partielle');
    if ($cas === 'ligne insérée') {
        // Le repère garde sa place en fin de chaîne : les lignes décalées restent avant lui.
        AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('event_type', 'audit.repere')->update(['id' => $ids[5] + 5000]));
        expect((new AuditHashChain)->controler()['etat'])->toBe('partielle');
    }
    AuditLogsSansGarde::executer(fn () => jaeAlterations()[$cas]($ids));

    $bilan = (new AuditHashChain)->controler();
    expect($bilan['etat'])->toBe('rompue')->and($bilan['premier_maillon']['nature'])->toBe('repere');
})->with(['contenu changé', 'ligne retirée', 'ligne insérée', 'date changée']);

test('APRÈS le repère, contenu changé, ligne retirée ou insérée sont des ruptures, même âgées et à l adresse réduite', function (string $cas) {
    jaeTronconAncien();
    jaePoserRepere();
    $ids = jaeEcrire(6);
    $this->travel(31)->days();
    Artisan::call('rgpd:anonymize-ips');
    expect((new AuditHashChain)->controler()['etat'])->toBe('partielle');

    AuditLogsSansGarde::executer(fn () => jaeAlterations()[$cas]($ids));
    expect((new AuditHashChain)->controler()['etat'])->toBe('rompue');
})->with(['contenu changé', 'ligne retirée', 'ligne insérée']);

test('le repère ajoute UNE ligne, n en touche aucune autre, et dit ce qui reste non prouvé', function () {
    jaeTronconAncien();
    $avant = DB::table('audit_logs')->orderBy('id')->get()->toJson();
    expect(Artisan::call('audit:poser-repere'))->toBe(0) // sans --confirmer : rien n'est écrit
        ->and(DB::table('audit_logs')->orderBy('id')->get()->toJson())->toBe($avant);

    jaePoserRepere();
    $repere = AuditLog::query()->orderByDesc('id')->first();
    expect($repere->event_type)->toBe('audit.repere')->and($repere->workspace_id)->toBeNull()
        ->and(DB::table('audit_logs')->where('id', '<', $repere->id)->orderBy('id')->get()->toJson())->toBe($avant);

    $bilan = (new AuditHashChain)->controler();
    expect($bilan['non_verifiables'])->toBe(6)->and($bilan['reperes'])->toBe(1)
        ->and($bilan['raison'])->toContain('Non prouvé')->toContain('repère du');
});

test('une ligne ancienne encore vérifiable quand le repère est posé reste prouvée après la réduction des 30 jours', function () {
    jaeLigneAncienneForme('203.0.113.77');
    jaePoserRepere();
    $this->travel(31)->days(); // les dates sont scellées : le temps passe, on ne les réécrit pas
    Artisan::call('rgpd:anonymize-ips');
    expect(DB::table('audit_logs')->where('path', 'jae/ancienne')->value('ip'))->toBe('203.0.113.0')
        ->and((new AuditHashChain)->controler()['etat'])->toBe('intacte');
});

test('deuxième repère : les deux sont contrôlés, et il couvre les lignes d un retour arrière', function () {
    $ids = jaeTronconAncien();
    jaePoserRepere();
    jaeEcrire(2);
    jaeLigneAncienneForme('203.0.113.88', 'jae/retour-arriere'); // écrite par l'ancienne version, après des lignes nouvelles
    jaePoserRepere();
    $this->travel(31)->days();
    Artisan::call('rgpd:anonymize-ips');

    $bilan = (new AuditHashChain)->controler();
    expect($bilan['etat'])->toBe('partielle')->and($bilan['reperes'])->toBe(2)->and($bilan['non_verifiables'])->toBe(6);

    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('path', 'jae/retour-arriere')->update(['status_code' => 500]));
    $bilan = (new AuditHashChain)->controler();
    expect($bilan['etat'])->toBe('rompue');
    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('path', 'jae/retour-arriere')->update(['status_code' => 200]));

    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('id', $ids[0])->update(['path' => 'jae/falsifie']));
    $premier = AuditLog::query()->where('event_type', 'audit.repere')->orderBy('id')->value('id');
    expect((new AuditHashChain)->controler()['premier_maillon']['id'])->toBe($premier);
});

test('le repère est refusé sur une chaîne rompue, vide ou sans secret', function () {
    expect(Artisan::call('audit:poser-repere', ['--confirmer' => true]))->toBe(1);
    $ids = jaeEcrire(2);
    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('id', $ids[0])->update(['path' => 'jae/falsifie']));
    expect(Artisan::call('audit:poser-repere', ['--confirmer' => true]))->toBe(1);
    config(['services.audit.hash_chain_secret' => '']);
    expect(Artisan::call('audit:poser-repere', ['--confirmer' => true]))->toBe(1)
        ->and(DB::table('audit_logs')->count())->toBe(2);
});

test('le repère ne se pose qu à la main : ni planifié, ni lancé par la mise en ligne', function () {
    Artisan::call('list');
    $planifiees = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command);
    expect($planifiees->filter(fn ($c) => str_contains($c, 'audit:verify-chain')))->toHaveCount(1) // témoin
        ->and($planifiees->filter(fn ($c) => str_contains($c, 'poser-repere')))->toHaveCount(0);

    $racine = dirname(base_path());
    $fichiers = [...glob($racine . '/.github/workflows/*.yml'), ...glob($racine . '/Dockerfile*'), ...glob($racine . '/docker-compose*.yml'), ...glob($racine . '/infra/scripts/*.sh')];
    expect(count($fichiers))->toBeGreaterThan(10);
    foreach ($fichiers as $f) {
        expect(str_contains((string) file_get_contents($f), 'poser-repere'))->toBeFalse($f);
    }
});

test('--max qui s arrête avant le repère n annonce pas une rupture ; sans repère à la suite, la rupture reste annoncée', function () {
    jaeTronconAncien();
    jaeEcrire(1);
    jaeLigneAncienneForme('203.0.113.88', 'jae/retour-arriere'); // 8e ligne : écrite par l'ancienne version après une ligne nouvelle
    jaePoserRepere();
    $this->travel(31)->days();
    Artisan::call('rgpd:anonymize-ips');

    foreach ([6, 8] as $max) { // le tronçon ancien seul, puis avec la ligne du retour arrière
        expect(Artisan::call('audit:verify-chain', ['--max' => $max]))->toBe(0, "max={$max}")
            ->and(Artisan::output())->toContain('Lecture arrêtée')->not->toContain('rompue')->not->toContain('aucun repère');
    }
    expect(Artisan::call('audit:verify-chain'))->toBe(0)->and((new AuditHashChain)->controler(9)['reperes'])->toBe(1);

    // Une vraie rupture dans la partie lue reste une rupture, même avec un repère à la suite.
    $lien = DB::table('audit_logs')->where('path', 'jae/1')->value('prev_hash');
    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('path', 'jae/1')->update(['prev_hash' => str_repeat('b', 64)]));
    expect((new AuditHashChain)->controler(8)['etat'])->toBe('rompue');
    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('path', 'jae/1')->update(['prev_hash' => $lien]));

    AuditLogsSansGarde::executer(fn () => DB::table('audit_logs')->where('event_type', AuditHashChain::REPERE)->delete());
    jaeEcrire(2);
    expect(Artisan::call('audit:verify-chain', ['--max' => 8]))->toBe(1)->and(Artisan::output())->toContain('rompue');
})->after(fn () => $this->travelBack());
