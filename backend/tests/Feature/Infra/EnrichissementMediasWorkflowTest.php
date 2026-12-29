<?php

/**
 * GARDE DU BOUTON « médias par région » : à la main seulement, à blanc par défaut, journal public en nombres.
 *
 * Le dernier groupe EXÉCUTE l'étape (ssh et docker remplacés par des simulacres locaux, valeurs inventées).
 * Aucun serveur, aucun lancement.
 */

use App\Crm\Referentiels\Classement;
use App\Crm\Sites\DemandeContinue;
use App\Crm\Taxonomy;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function emWorkflow(): array
{
    return (array) Yaml::parseFile((realpath(base_path('..')) ?: base_path('..')) . '/.github/workflows/enrichissement-medias.yml');
}

function emEntrees(): array
{
    $w = emWorkflow();

    return ((array) ($w['on'] ?? $w[true]))['workflow_dispatch']['inputs'];
}

function emEtape(): string
{
    foreach ((array) emWorkflow()['jobs']['enrichissement']['steps'] as $etape) {
        if (($etape['name'] ?? '') === 'Lancer sur le serveur (nombres uniquement)') {
            return (string) $etape['run'];
        }
    }
    throw new RuntimeException('Étape introuvable.');
}

/** @return array{journal: string, code: int, appels: string} */
function emLancer(array $entrees = [], string $docker = ''): array
{
    $dossier = sys_get_temp_dir() . '/enrich-medias-' . bin2hex(random_bytes(4));
    mkdir($dossier);
    file_put_contents($dossier . '/etape.sh', emEtape());
    file_put_contents($dossier . '/simu.sh', 'ssh(){ while [ "$1" = -o ]; do shift 2; done; shift; eval "$*"; }' . "\n"
        // Ce que l'essai ne simule pas : un espace connu, et aucun traitement des sites en cours (« 0 »).
        . 'docker(){ echo "$*" >> "' . $dossier . '/appels"; local dit rc=0; dit=$(' . ($docker !== '' ? $docker : ':') . ') || rc=$?;' . "\n"
        . 'if [ -n "$dit" ]; then printf "%s\n" "$dit"; elif [ "$rc" = 0 ]; then case "$*" in *business_workspace*) echo zz-espace;; *psql*) echo 0;; esac; fi; return $rc; }' . "\n"
        . "cd(){ :; }\nsleep(){ :; }\nexport -f ssh docker cd sleep\n");
    $env = array_merge(
        ['COMMANDE' => 'a-blanc', 'REGION' => 'auvergne-rhone-alpes', 'PLAFOND' => '200', 'LIMITE' => '200', 'CONFIRMATION' => ''],
        $entrees,
        ['HOST' => 'h', 'USER' => 'u', 'PASSAGE' => '42', 'GITHUB_STEP_SUMMARY' => $dossier . '/resume'],
    );
    $prefixe = implode(' ', array_map(static fn (string $k, string $v): string => $k . '=' . escapeshellarg($v), array_keys($env), $env));
    $sortie = [];
    $code = 0;
    exec('cd ' . escapeshellarg($dossier) . ' && env ' . $prefixe . ' bash -c ' . escapeshellarg('source ./simu.sh; bash -e ./etape.sh') . ' 2>&1', $sortie, $code);
    $appels = is_file($dossier . '/appels') ? (string) file_get_contents($dossier . '/appels') : '';
    array_map('unlink', glob($dossier . '/*') ?: []);
    rmdir($dossier);

    return ['journal' => implode("\n", $sortie), 'code' => $code, 'appels' => $appels];
}

it('se lance à la main seulement, à blanc par défaut, listes fermées, plafond 200', function (): void {
    $w = emWorkflow();
    $e = emEntrees();

    expect(array_keys((array) ($w['on'] ?? $w[true])))->toBe(['workflow_dispatch'])
        ->and($e['commande']['type'])->toBe('choice')
        ->and($e['commande']['options'])->toBe(['a-blanc', 'reel', 'etat', 'arreter'])
        ->and($e['commande']['default'])->toBe('a-blanc')
        ->and($e['region']['type'])->toBe('choice')
        ->and($e['region']['default'])->toBe('auvergne-rhone-alpes')
        ->and($e['plafond']['default'])->toBe('200')
        ->and($e['confirmation']['default'])->toBe('')
        ->and($w['permissions'])->toBe(['contents' => 'read'])
        ->and($w['concurrency']['cancel-in-progress'])->toBeFalse()
        ->and($w['jobs']['enrichissement']['timeout-minutes'])->toBeLessThanOrEqual(360);
});

it('n\'insère jamais une entrée dans un script', function (): void {
    foreach ((array) emWorkflow()['jobs']['enrichissement']['steps'] as $etape) {
        expect((string) ($etape['run'] ?? ''))->not->toContain('${{');
    }
});

it('propose les 18 régions, chacune traduite dans son code', function (): void {
    $codes = [];
    foreach (emEntrees()['region']['options'] as $region) {
        $r = emLancer(['REGION' => $region]);
        preg_match('/--region=(\d\d)/', $r['appels'], $m);
        expect($m[1] ?? null)->toBe(Classement::region($region), $region);
        $codes[] = $m[1];
    }

    expect($codes)->toHaveCount(count(Taxonomy::REGIONS))->and(array_unique($codes))->toHaveCount(count(Taxonomy::REGIONS));
});

it('refuse une entrée hors motif avant toute connexion', function (array $entrees): void {
    $r = emLancer($entrees);

    expect($r['code'])->not->toBe(0)->and($r['appels'])->toBe('');
})->with([
    'commande' => [['COMMANDE' => 'migrate']], 'région' => [['REGION' => '84']], 'région injectée' => [['REGION' => 'bretagne;id']],
    'plafond nul' => [['PLAFOND' => '0']], 'plafond 501' => [['PLAFOND' => '501']], 'plafond vide' => [['PLAFOND' => '']],
    'plafond injecté' => [['PLAFOND' => "5\nid"]], 'limite injectée' => [['LIMITE' => '$(id)']],
    'à blanc sans limite' => [['LIMITE' => '0']], 'à blanc trop grand' => [['LIMITE' => '501']],
    'réel sans OUI' => [['COMMANDE' => 'reel']], 'réel avec oui minuscule' => [['COMMANDE' => 'reel', 'CONFIRMATION' => 'oui']],
]);

it('à blanc : premier plan, marqué, --dry-run, plafond et limite transmis, jamais --forcer ni root', function (): void {
    $r = emLancer(['CONFIRMATION' => 'OUI']);

    expect($r['code'])->toBe(0)
        ->and($r['appels'])->toContain('exec -u www-data -T -e LANCEMENT_ATELIER=medias api php artisan crm:medias:enrichir-region --region=84 --plafond-usd=200 --limite=200 --dry-run')
        ->and($r['appels'])->not->toContain('exec -d')
        ->and($r['appels'])->not->toContain('--forcer')
        ->and($r['journal'])->toContain('dépense : 0 dollar')
        ->and(emEtape())->not->toContain('-u root')
        ->and(emEtape())->toContain('umask 077; exec php artisan');
});

it('en réel avec OUI : détaché, sans --dry-run ; limite 0 = toute la région', function (): void {
    $r = emLancer(['COMMANDE' => 'reel', 'CONFIRMATION' => 'OUI', 'LIMITE' => '0', 'PLAFOND' => '500'], 'case "$*" in *"kill -0"*) echo 1;; esac');
    $essai = emLancer(['COMMANDE' => 'reel', 'CONFIRMATION' => 'OUI', 'LIMITE' => '5'], 'case "$*" in *"kill -0"*) echo 1;; esac');

    expect($r['code'])->toBe(0)
        ->and($r['appels'])->toContain('exec -d -u www-data -e LANCEMENT_ATELIER=medias -e LANCEMENT_PASSAGE=42 api')
        ->and($r['appels'])->toContain('crm:medias:enrichir-region --region=84 --plafond-usd=500 >')
        ->and($r['appels'])->not->toContain('--dry-run')
        ->and($r['journal'])->toContain('passage lancé')
        ->and($essai['appels'])->toContain('--limite=5');
});

it('passe à la commande des options qu\'elle connaît', function (): void {
    $connues = array_keys(Artisan::all()['crm:medias:enrichir-region']->getDefinition()->getOptions());

    expect($connues)->toContain('region', 'plafond-usd', 'limite', 'dry-run');
});

it('refuse un second passage lancé d\'ici', function (): void {
    $r = emLancer(['COMMANDE' => 'reel', 'CONFIRMATION' => 'OUI'], 'case "$*" in *"environ"*) echo "medias 12";; esac');

    expect($r['code'])->not->toBe(0)->and($r['appels'])->not->toContain('exec -d')->and($r['journal'])->toContain('tourne déjà');
});

it('en réel, refuse tant que la vérification des sites tourne ou doit reprendre, ou qu\'un recalcul tourne', function (string $docker, string $attendu): void {
    $r = emLancer(['COMMANDE' => 'reel', 'CONFIRMATION' => 'OUI'], 'case "$*" in ' . $docker . ';; esac');

    expect($r['code'])->not->toBe(0)
        ->and($r['appels'])->not->toContain('exec -d')
        ->and($r['journal'])->toContain($attendu);
})->with([
    'vérification' => ['*psql*) echo 1', 'REFUS : la vérification des sites tourne ou doit reprendre'],
    'recalcul' => ['*environ*) echo "joignabilite 12"', 'REFUS : un recalcul tourne déjà'],
    'base illisible' => ['*psql*) return 1', 'état inconnu : relancer etat'],
    'réponse illisible' => ['*psql*) echo zz', 'état inconnu : relancer etat'],
    'espace illisible' => ['*business_workspace*) return 1', 'état inconnu : relancer etat'],
]);

it('la question posée à la base voit le verrou tenu et la demande continue, dans le seul espace demandé', function (): void {
    expect(preg_match("/<<'OCCUPE'[^\n]*\n(.*?)\nOCCUPE\n/s", emEtape(), $m))->toBe(1)
        ->and($m[1])->not->toMatch('/\b(insert|update|delete|drop|alter|truncate)\b/i');
    $espace = (string) Str::uuid();
    $autre = (string) Str::uuid();
    foreach ([$espace => 'zz-occupe', $autre => 'zz-libre'] as $id => $slug) {
        DB::table('workspaces')->insert(['id' => $id, 'slug' => $slug, 'name' => 'Essai', 'created_at' => now(), 'updated_at' => now()]);
    }
    $compte = static fn (string $slug): int => (int) current((array) DB::selectOne(str_replace(":'slug'", "'{$slug}'", $m[1])));
    expect($compte('zz-occupe'))->toBe(0);

    WorkspaceContext::run($espace, static fn (): string => DemandeContinue::enregistrer($espace, []));
    expect($compte('zz-occupe'))->toBe(1)->and($compte('zz-libre'))->toBe(0);
    WorkspaceContext::run($espace, static fn (): bool => DemandeContinue::clore($espace, 'arrete'));
    expect($compte('zz-occupe'))->toBe(0);

    DB::select('SELECT pg_advisory_lock(hashtext(?))', [DemandeContinue::verrou($espace)]);
    try {
        expect($compte('zz-occupe'))->toBe(1)->and($compte('zz-libre'))->toBe(0);
    } finally {
        DB::select('SELECT pg_advisory_unlock(hashtext(?))', [DemandeContinue::verrou($espace)]);
    }
});

it('dit le motif d\'un refus, sans montrer le message brut', function (string $message, string $attendu): void {
    $r = emLancer(['COMMANDE' => 'reel', 'CONFIRMATION' => 'OUI'], 'case "$*" in *"cat /tmp/"*) echo "' . $message . '";; esac');

    expect($r['code'])->not->toBe(0)->and($r['journal'])->toContain($attendu);
})->with([
    ['Refus d\'écrire : interrupteur éteint (CRM_MEDIAS_ENRICHIR_ACTIF=false).', 'REFUS : interrupteur éteint'],
    ['Un autre traitement des sites est en cours : refus.', 'REFUS : un autre traitement des sites'],
    ['Refus de démarrer : hors fenêtre (soir).', 'REFUS : hors de la fenêtre'],
    ['Arrêt : 10 médias de suite sans aucune réponse du réseau.', 'ARRÊT : le réseau ne répond pas'],
]);

it('ne montre jamais un nom, une adresse, un chemin ni un identifiant de lot', function (bool $echec): void {
    $bruit = 'printf "%s\n" "| médias lus | 20 |" "| vivants | 9 | 9 |" "| ZZ SECRET | zz-secret.test |" "Lot : 0f0f0f0f-secret."'
        . ' "/opt/zz/secret.php" "SQLSTATE[1] mail=inventee@example.test"' . ($echec ? '; return 7' : '');
    $r = emLancer([], 'case "$*" in *artisan*) ' . $bruit . ';; esac');

    expect($r['code'])->toBe($echec ? 7 : 0)
        ->and($r['journal'])->not->toMatch('/secret|SQLSTATE|example|\/opt|Lot :/i')
        ->and($r['journal'])->toContain('| médias lus | 20 |', '| vivants | 9 | 9 |');
})->with([false, true]);

it('arreter envoie SIGTERM au seul passage lancé d\'ici', function (): void {
    $rien = emLancer(['COMMANDE' => 'arreter']);
    $un = emLancer(['COMMANDE' => 'arreter'], 'case "$*" in *"environ"*) echo "medias 12";; esac');

    expect($rien['appels'])->not->toContain('kill -TERM')->and($rien['journal'])->toContain('Aucun passage')
        ->and($un['appels'])->toContain('kill -TERM 12')->not->toContain('kill -9')
        ->and($un['journal'])->toContain('Arrêt demandé');
});

it('dit « état inconnu » quand la lecture échoue', function (array $entrees, string $panne): void {
    $r = emLancer($entrees, 'case "$*" in ' . $panne . ') return 1;; esac');

    expect($r['code'])->not->toBe(0)->and($r['journal'])->toContain('état inconnu : relancer etat');
})->with([
    'liste avant arrêt' => [['COMMANDE' => 'arreter'], '*"environ"*'],
    'liste avant lancement' => [['COMMANDE' => 'reel', 'CONFIRMATION' => 'OUI'], '*"environ"*'],
    'contrôle du processus' => [['COMMANDE' => 'reel', 'CONFIRMATION' => 'OUI'], '*"kill -0"*'],
]);

it('ne fait pas attendre « etat » et « arreter » derrière un long passage', function (): void {
    expect((string) emWorkflow()['concurrency']['group'])
        ->toContain("inputs.commande == 'etat'", "inputs.commande == 'arreter'", "'enrichissement-medias-suivi'", "|| 'enrichissement-medias'");
});

it('emploie dans le conteneur api les mêmes lectures BusyBox que la vérification des sites', function (): void {
    preg_match_all('/dans_api [\'"].*$/m', emEtape(), $m);

    expect($m[0])->not->toBeEmpty();
    foreach ($m[0] as $ligne) {
        expect($ligne)->not->toMatch('/\bgrep\b[^|;&]*?\s-[a-zA-Z]*[zPZ]|\[\[|<<<|<\(/');
    }
});

it('etat : lecture seule, des nombres, et son SQL tient sur le vrai schéma', function (): void {
    $r = emLancer(['COMMANDE' => 'etat'], 'case "$*" in *medias_region_actif*) echo 0;; *business_workspace*) echo zz-espace;; *psql*) cat >/dev/null; echo "reprise possible : non";; esac');
    expect($r['code'])->toBe(0)->and($r['journal'])->toContain('interrupteur_allume : 0', 'reprise possible : non')
        ->and(preg_match("/<<'SQL'[^\n]*\n(.*?)\nSQL\n/s", emEtape(), $m))->toBe(1)
        ->and(emEtape())->toContain('default_transaction_read_only=on')
        ->and($m[1])->not->toMatch('/\b(insert|update|delete|drop|alter|truncate)\b/i');

    $lignes = DB::select(str_replace([":'curseur'", ":'slug'", ":'region'"], ["'medias:enrichir-region:84'", "'zz-absent'", "'84'"], $m[1]));

    expect(implode(' ', array_map(static fn (object $l): string => (string) current((array) $l), $lignes)))
        ->toContain('reprise possible : non', 'medias_region_passes : 0');
});

it('la recette dit comment lancer, suivre, arrêter, et ce que cela coûte', function (): void {
    $racine = realpath(base_path('..')) ?: base_path('..');

    expect((string) file_get_contents($racine . '/docs/recettes/ENRICHIR-LES-MEDIAS.md'))
        ->toContain('enrichissement-medias', 'a-blanc', 'reel', 'etat', 'arreter', 'OUI', '0 dollar', 'CRM_MEDIAS_ENRICHIR_ACTIF');
});
