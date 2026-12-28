<?php

/**
 * REDIS PENDANT LA MISE EN LIGNE : mesuré avant et après, jamais bloquant ; un échec de Postgres ou de Redis n'empêche pas Caddy de
 * redémarrer ; le cache n'est vidé que s'il est seul dans sa base.
 *
 * La fin du script distant (de la relance des files à la sentinelle) est JOUÉE pour de vrai, avec un faux `docker` qui note chaque appel.
 * Comme sur le serveur, le script arrive par l'entrée standard : un `exec` qui la lirait avalerait la suite.
 */

use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

function radFinDuScript(): string
{
    foreach (Yaml::parseFile(base_path('../.github/workflows/deploy-direct-ssh.yml'))['jobs'] as $job) {
        foreach ($job['steps'] ?? [] as $etape) {
            if (preg_match('/^desarmer_relance_files$\n(.*?^echo "AXION_DEPLOY_SCRIPT_COMPLETE"$)/ms', $etape['run'] ?? '', $m)) {
                return $m[1];
            }
        }
    }
    test()->fail('Fin du script distant introuvable.');
}

/**
 * @param  list<string>  $pannes  `donnees`, `caddy`, `mesure`, `mesure-muette`
 * @return array{sortie: string, code: ?int, appels: list<string>}
 */
function radJouer(array $pannes = []): array
{
    $d = sys_get_temp_dir() . '/rad-' . bin2hex(random_bytes(6));
    mkdir("{$d}/bin", 0700, true);
    mkdir("{$d}/infra/scripts", 0700, true);
    file_put_contents("{$d}/infra/scripts/verifier-ports-publies.sh", "exit 0\n");
    foreach ($pannes as $panne) {
        touch("{$d}/{$panne}");
    }
    file_put_contents("{$d}/bin/docker", <<<'SH'
        #!/bin/bash
        cd "$RAD" || exit 9
        printf '%s\n' "$*" >> appels
        case "$*" in 'compose exec'*) cat > /dev/null ;; esac # comme le vrai : lit toute l'entree standard
        case "$*" in
          'compose up'*'postgres redis') [ ! -f donnees ] || exit 1 ;;
          'compose build caddy') [ ! -f caddy ] || exit 1 ;;
          *redis-cli*)
            [ ! -f mesure-muette ] || exec sleep 60
            if [ -f mesure ]; then echo 'NOAUTH mot-de-passe-fictif'; echo 'erreur mot-de-passe-fictif' >&2; exit 1; fi
            printf '%s\r\n' '# Memory' 'used_memory:13107200' 'used_memory_human:12.50M' 'maxmemory_human:256.00M' 'maxmemory_policy:volatile-lru' \
              'mem_allocator:fictif' 'evicted_keys:7' 'cle-fictive:valeur-fictive' 'db1:keys=12,expires=3,avg_ttl=0' ;;
          'compose ps'*) for s in api app horizon postgres redis caddy; do echo "$s|running|Up (healthy)"; done ;;
        esac
        SH);
    chmod("{$d}/bin/docker", 0700);
    file_put_contents("{$d}/script", "set -euo pipefail\n" . radFinDuScript() . "\n");
    $p = new Process(['bash', '-c', "bash -s < {$d}/script"], $d, [
        'PATH' => "{$d}/bin:" . getenv('PATH'), 'RAD' => $d, 'PROJECT_PATH' => $d, 'SKIP_MIGRATE' => 'false', 'MESURE_REDIS_MAX' => '1',
    ]);
    $p->run();
    $appels = explode("\n", trim((string) file_get_contents("{$d}/appels")));
    (new Process(['rm', '-rf', $d]))->run();

    return ['sortie' => $p->getOutput() . $p->getErrorOutput(), 'code' => $p->getExitCode(), 'appels' => $appels];
}

/** @param list<string> $appels */
function radRang(array $appels, string $motif): int
{
    $rangs = array_keys(preg_grep($motif, $appels) ?: []);
    expect($rangs)->not->toBeEmpty("Appel absent : {$motif}\n" . implode("\n", $appels));

    return $rangs[0];
}

test('Redis est mesure avant et apres la mise a jour de son conteneur, sans rien d’autre que des nombres et la politique', function () {
    $r = radJouer();
    $mesures = array_keys(preg_grep('/redis-cli/', $r['appels']) ?: []);
    $up = radRang($r['appels'], '/^compose up -d --no-deps postgres redis$/');

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['sortie'])->toContain('AXION_DEPLOY_SCRIPT_COMPLETE')
        ->and($mesures)->toHaveCount(2)->and($mesures[0])->toBeLessThan($up)->and($mesures[1])->toBeGreaterThan($up)
        // La seconde mesure ne retarde pas Caddy : sans son redemarrage, l'API rend 502.
        ->and($mesures[1])->toBeGreaterThan(radRang($r['appels'], '/^compose restart caddy$/'))
        ->and($r['sortie'])->toContain('Redis AVANT la mise à jour')->toContain('Redis APRÈS la mise à jour');
    foreach (['used_memory_human:12.50M', 'maxmemory_human:256.00M', 'maxmemory_policy:volatile-lru', 'evicted_keys:7', 'db1:keys=12,expires=3,avg_ttl=0'] as $ligne) {
        expect(substr_count($r['sortie'], $ligne . "\n"))->toBe(2, $ligne);
    }
    expect($r['sortie'])->not->toContain('fictif')->not->toContain('fictive')->not->toContain('used_memory:');
});

test('une mesure refusee ou muette ne bloque pas le deploiement et n’affiche pas l’erreur recue', function (string $panne) {
    $r = radJouer([$panne]);
    expect($r['code'])->toBe(0, $r['sortie'])->and($r['sortie'])->toContain('AXION_DEPLOY_SCRIPT_COMPLETE')->not->toContain('mot-de-passe-fictif')
        ->and(substr_count($r['sortie'], 'mesure illisible'))->toBe(2);
})->with(['mesure', 'mesure-muette']);

test('Postgres ou Redis non recree : Caddy redemarre, la suite joue, et le deploiement echoue a la fin', function () {
    $r = radJouer(['donnees']);
    radRang($r['appels'], '/^compose restart caddy$/');
    radRang($r['appels'], '/artisan migrate --force/');
    expect($r['code'])->toBe(1, $r['sortie'])->and($r['sortie'])->toContain('::error::Postgres ou Redis')->not->toContain('AXION_DEPLOY_SCRIPT_COMPLETE');
});

test('les deux echecs a la fois sont dits tous les deux', function () {
    $r = radJouer(['donnees', 'caddy']);
    expect($r['code'])->toBe(1)->and($r['sortie'])->toContain('::error::Postgres ou Redis')->toContain('::error::Caddy');
});

test('le deploiement vide le cache par la commande qui compare les bases, jamais directement', function () {
    $r = radJouer();
    radRang($r['appels'], '/artisan crm:cache:vider-au-deploiement$/');
    expect(preg_grep('/artisan cache:clear/', $r['appels']))->toBe([]);
});

/** Joue la commande sur un magasin « redis » tenu en mémoire. @return array{vide: bool, code: int, sortie: string} */
function radVider(array $config): array
{
    $base = ['host' => 'redis-fictif', 'port' => '6379', 'password' => 'mot-de-passe-fictif'];
    config([
        'cache.default' => 'redis',
        'cache.stores.redis.connection' => 'cache',
        'queue.connections.redis.connection' => 'queue',
        'horizon.use' => 'default',
        'database.redis.default' => $base + ['database' => '0'],
        'database.redis.queue' => $base + ['database' => '1'],
        'database.redis.cache' => $base + ['database' => '2'],
    ]);
    config($config);
    $magasin = Cache::repository(new ArrayStore);
    Cache::extend(config('cache.stores.redis.driver'), fn () => $magasin);
    Cache::forgetDriver('redis');
    $magasin->forever('temoin', 'oui');
    $code = Artisan::call('crm:cache:vider-au-deploiement');

    return ['vide' => $magasin->get('temoin') === null, 'code' => $code, 'sortie' => Artisan::output()];
}

test('bases separees : le cache est vide, comme avant', function (array $config) {
    $r = radVider($config);
    expect($r['vide'])->toBeTrue($r['sortie'])->and($r['code'])->toBe(0)->and($r['sortie'])->not->toContain('::warning::')->not->toContain('fictif');
})->with([
    'reglage du depot' => [[]],
    'meme numero, autre serveur' => [['database.redis.cache.database' => '1', 'database.redis.cache.host' => 'autre-redis-fictif']],
    'cache hors de Redis' => [['cache.stores.redis.driver' => 'array', 'database.redis.cache.database' => '1']],
]);

test('base partagee : le cache n’est PAS vide, et c’est dit avec les seuls numeros de base', function (array $config, string $dit) {
    $r = radVider($config);
    expect($r['vide'])->toBeFalse($r['sortie'])->and($r['code'])->toBe(0)
        ->and($r['sortie'])->toContain('::warning::Cache NON vidé')->toContain($dit)->not->toContain('fictif');
})->with([
    'avec les files' => [['database.redis.cache.database' => 1], 'files : base 1'],
    'meme connexion que les files' => [['cache.stores.redis.connection' => 'queue'], 'files : base 1'],
    'avec le suivi Horizon' => [['database.redis.cache.database' => '0'], 'suivi Horizon : base 0'],
    'l’URL impose la base' => [['database.redis.cache.url' => 'redis://:mot-de-passe-fictif@redis-fictif:6379/1'], 'files : base 1'],
    'connexion des files inconnue' => [['queue.connections.redis.connection' => 'absente'], 'files : base inconnue'],
]);
