<?php

/*
 * `crm:collecte:verifier-avant-allumage` : dit ce qui manque à chaque interrupteur de collecte, en LECTURE SEULE.
 * Espaces, sites et collectes fictifs ; aucun appel externe.
 */

use App\Crm\Collecte\PreparationAllumage;
use App\Models\User;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Http::fake();
    config(['queue.default' => 'redis', 'crm.provenance_tiers.cle_empreinte_telephone' => str_repeat('k', 40)]); // comme en production
});

afterEach(function () {
    Http::assertNothingSent();
    config(['database.default' => 'pgsql']);
    WorkspaceContext::clear();
});

function vaaEspace(string $slug, array $plus = []): string
{
    $id = (string) Str::uuid();
    DB::table('workspaces')->insert($plus + ['id' => $id, 'name' => 'Vaa', 'slug' => $slug, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function vaaSite(string $ws, array $plus = [], bool $recette = true): void
{
    WorkspaceContext::set($ws);
    $id = (string) Str::uuid();
    DB::table('collecte_sites')->insert($plus + ['id' => $id, 'workspace_id' => $ws, 'domaine' => 'exemple.test', 'statut' => 'actif', 'plafond_passage' => 100, 'plafond_jour' => 200]);
    $recette && DB::table('collecte_recettes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $ws, 'site_id' => $id, 'version' => 1, 'format' => 'recette.v2',
        'moteur' => 'http', 'origine' => 'developpeur', 'auteur' => 'test', 'empreinte' => str_repeat('a', 64), 'definition' => '{}']);
}

function vaaPlanifiee(string $ws, mixed $quand, array $plus = []): void
{
    WorkspaceContext::set($ws);
    $auteur = User::query()->firstOrCreate(['email' => 'vaa@crm.example'], ['id' => (string) Str::uuid(), 'name' => 'Compte Exemple', 'password_hash' => 'x', 'current_workspace_id' => $ws]);
    DB::table('scraping_campaigns')->insert($plus + ['workspace_id' => $ws, 'created_by' => $auteur->id, 'name' => 'Collecte Exemple', 'status' => 'scheduled', 'sources' => '["insee"]',
        'zones' => '[{"type":"department","code":"01"}]', 'max_companies' => 50, 'scheduled_at' => $quand, 'created_at' => now(), 'updated_at' => now()]);
}

/** @return array{0: int, 1: string} code de sortie, sortie */
function vaaLancer(?string $seul = null): array
{
    $code = Artisan::call('crm:collecte:verifier-avant-allumage', $seul === null ? [] : ['--interrupteur' => $seul]);

    return [$code, Artisan::output()];
}

test('chaque interrupteur de collecte de la configuration est contrôlé, et la clé lue existe', function () {
    preg_match_all("/\(bool\) env\('(COLLECTE_\w+)'/", (string) file_get_contents(config_path('collecte.php')), $m);
    expect($m[1])->not->toBe([])->and(array_diff($m[1], array_keys(PreparationAllumage::INTERRUPTEURS)))->toBe([]);
    foreach (PreparationAllumage::INTERRUPTEURS as $cle) {
        expect(config()->has($cle))->toBeTrue($cle);
    }
    [$code, $sortie] = vaaLancer();
    expect($code)->toBe(0)->and($sortie)->not->toContain('ALLUMÉ')->not->toContain('lecture impossible')->not->toContain('sans contrôle')
        ->toContain('horizon')->toContain('scheduler');
    foreach (array_keys(PreparationAllumage::INTERRUPTEURS) as $variable) {
        expect($sortie)->toContain("{$variable} : éteint, ");
    }
});

test('ce qui manque à tout le service est dit pour chaque interrupteur, sans valeur secrète', function (array $config, string $attendu) {
    $temoin = vaaLancer('COLLECTE_SITES_REEL_ENABLED');
    expect($temoin[0])->toBe(0, $temoin[1])->and($temoin[1])->toContain('COLLECTE_SITES_REEL_ENABLED : éteint, PRÊT');

    config($config);
    [$code, $sortie] = vaaLancer('COLLECTE_SITES_REEL_ENABLED');
    expect($code)->toBe(1)->and($sortie)->toContain('PAS PRÊT')->toContain($attendu)->not->toContain('kkkk');
})->with([
    'fuseau absent' => [['database.connections.pgsql.timezone' => null], 'DB_TIMEZONE absent de ce service'],
    'fuseau différent' => [['app.timezone' => 'Asia/Tokyo'], 'la base répond au fuseau Europe/Paris'],
    'file trop courte' => [['queue.connections.redis.retry_after' => 600], 'retry_after doit dépasser 1800 s'],
    'file synchrone' => [['queue.default' => 'sync'], 'QUEUE_CONNECTION=sync'],
    'clé des oppositions' => [['crm.provenance_tiers.cle_empreinte_telephone' => 'kkkk'], 'CRM_OPT_OUT_PHONE_HMAC_KEY'],
]);

test('sites : recette absente, plage jamais servie et interrupteur réel éteint sont dits, espace par espace', function () {
    vaaSite(vaaEspace('vaa-a'));
    $b = vaaEspace('vaa-b');
    vaaSite($b, ['plage_horaire' => '09:15-09:45', 'plafond_jour' => null]);
    vaaSite($b, ['domaine' => 'autre.test'], false);
    vaaSite(vaaEspace('vaa-ferme', ['is_active' => false]), [], false);

    [$code, $sortie] = vaaLancer('COLLECTE_SITES_PLANIFIEE');
    expect($code)->toBe(1)->and($sortie)->toContain('COLLECTE_SITES_REEL_ENABLED éteint')
        ->toContain('espace vaa-b : 1 site(s) actif(s) sans recette')->toContain('espace vaa-b : 1 site(s) dont la plage')
        ->toContain('espace vaa-a : 1 site(s) actif(s), au plus 100 pages par passage')
        ->toContain('espace vaa-b : 2 site(s) actif(s), au plus 200 pages par passage, 1 sans plafond du jour')
        ->not->toContain('vaa-ferme');
    expect(vaaLancer('COLLECTE_REPASSAGE_PLANIFIE')[1])->toContain('espace vaa-b : 0 site(s) déjà collecté(s)');
});

test('collectes programmées : les planifications en attente sont comptées par espace, avec celles qui partiraient tout de suite', function () {
    $a = vaaEspace('vaa-a');
    vaaPlanifiee($a, now()->subHours(2));
    vaaPlanifiee($a, now()->subHours(3), ['expires_at' => now()->subHour()]);
    vaaPlanifiee($a, now()->subDays(3));
    vaaPlanifiee($a, now()->addDay());
    vaaPlanifiee($a, now()->addDay(), ['status' => 'cancelled']);
    vaaEspace('vaa-b');
    config(['services.insee' => ['api_key' => '', 'client_id' => '', 'client_secret' => '']]);

    [$code, $sortie] = vaaLancer('COLLECTE_PROGRAMMEES_DEMARRAGE');
    expect($code)->toBe(1)->and($sortie)->toContain('ni INSEE_API_KEY')
        ->toContain('espace vaa-a : 4 planification(s) en attente, dont 1 qui partirai(en)t tout de suite, 1 à venir, 1 dépassée(s)')
        ->toContain('plafond total 150 entreprises')->toContain('espace vaa-b : 0 planification(s)');

    config(['services.insee.api_key' => 'cle-fictive']);
    [$code, $sortie] = vaaLancer('COLLECTE_PROGRAMMEES_DEMARRAGE');
    expect($code)->toBe(0)->and($sortie)->toContain('PRÊT')->not->toContain('cle-fictive');
});

test('sans option : échec seulement si un interrupteur déjà allumé n\'est pas prêt ; nom inconnu refusé', function () {
    config(['collecte.sites_planifiee' => true]);
    [$code, $sortie] = vaaLancer();
    expect($code)->toBe(1)->and($sortie)->toContain('COLLECTE_SITES_PLANIFIEE : ALLUMÉ, PAS PRÊT');

    config(['collecte.sites_reel_enabled' => true]);
    expect(vaaLancer()[0])->toBe(0)->and(vaaLancer('AUTRE')[0])->toBe(2);
});

test('sous le rôle applicatif : tout est lu, et rien n\'est écrit', function () {
    $a = vaaEspace('vaa-a');
    vaaSite($a);
    vaaPlanifiee($a, now()->addDay());
    WorkspaceContext::clear();
    DB::commit(); // l'autre connexion doit voir les données
    try {
        config(['database.default' => 'pgsql_app', 'cache.default' => 'array']);
        $requetes = [];
        DB::listen(function ($q) use (&$requetes): void {
            $requetes[] = strtolower(ltrim($q->sql));
        });
        [$code, $sortie] = vaaLancer();
        $ecritures = array_filter($requetes, static fn (string $q): bool => preg_match('/^(insert|update|delete|truncate|alter|create|drop)\b/', $q) === 1);
        $lectures = array_filter($requetes, static fn (string $q): bool => str_starts_with($q, 'set transaction read only'));

        expect($code)->toBe(0)->and($sortie)->not->toContain('lecture impossible')
            ->toContain('espace vaa-a : 1 site(s) actif(s)')->toContain('espace vaa-a : 1 planification(s) en attente')
            ->and($ecritures)->toBe([])->and($lectures)->not->toBe([]);
    } finally {
        config(['database.default' => 'pgsql']);
        DB::purge('pgsql_app');
        // Base jetable : les journaux refusent tout DELETE, on lève leurs déclencheurs le temps de rendre la base vide.
        DB::transaction(static function () use ($a): void {
            DB::statement('SET LOCAL session_replication_role = replica');
            foreach (['scraping_campaigns', 'collecte_recettes', 'collecte_sites'] as $table) {
                DB::table($table)->where('workspace_id', $a)->delete();
            }
            DB::table('users')->where('email', 'vaa@crm.example')->delete();
            DB::table('workspaces')->where('id', $a)->delete();
        });
        DB::beginTransaction();
    }
});
