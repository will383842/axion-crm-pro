<?php

/**
 * GARDE DU BOUTON « vérifier les sites » : à la main seulement, à blanc par défaut, journal public en nombres.
 *
 * Le dernier groupe EXÉCUTE l'étape (ssh et docker remplacés par des simulacres locaux, valeurs inventées).
 * Aucun serveur, aucun lancement.
 */

use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

function vsWorkflow(): array
{
    return (array) Yaml::parseFile((realpath(base_path('..')) ?: base_path('..')) . '/.github/workflows/entreprises-verifier-sites.yml');
}

function vsEtape(): string
{
    foreach ((array) vsWorkflow()['jobs']['verification']['steps'] as $etape) {
        if (($etape['name'] ?? '') === 'Lancer sur le serveur (nombres uniquement)') {
            return (string) $etape['run'];
        }
    }
    throw new RuntimeException('Étape introuvable.');
}

/** @return array{journal: string, code: int, appels: string} */
function vsLancer(array $entrees, string $docker = ''): array
{
    $dossier = sys_get_temp_dir() . '/verif-sites-' . bin2hex(random_bytes(4));
    mkdir($dossier);
    file_put_contents($dossier . '/etape.sh', vsEtape());
    file_put_contents($dossier . '/simu.sh', 'ssh(){ while [ "$1" = -o ]; do shift 2; done; shift; eval "$*"; }' . "\n"
        . 'docker(){ echo "$*" >> "' . $dossier . '/appels"; ' . ($docker !== '' ? $docker : ':') . "; }\n"
        . "cd(){ :; }\nsleep(){ :; }\nexport -f ssh docker cd sleep\n");
    $env = array_merge(
        ['COMMANDE' => 'verifier-sites', 'SEGMENT' => '', 'LIMITE' => '200', 'HEURE' => '', 'CONFIRMATION' => ''],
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

it('se lance à la main seulement, à blanc par défaut, liste fermée', function (): void {
    $w = vsWorkflow();
    $declencheurs = (array) ($w['on'] ?? $w[true]);
    $entrees = $declencheurs['workflow_dispatch']['inputs'];

    expect(array_keys($declencheurs))->toBe(['workflow_dispatch'])
        ->and($entrees['commande']['type'])->toBe('choice')
        ->and($entrees['commande']['options'])->toBe(['verifier-sites', 'joignabilite', 'etat', 'arreter'])
        ->and($entrees['confirmation']['default'])->toBe('')
        ->and($w['concurrency']['cancel-in-progress'])->toBeFalse();
});

it('n\'insère jamais une entrée dans un script', function (): void {
    foreach ((array) vsWorkflow()['jobs']['verification']['steps'] as $etape) {
        expect((string) ($etape['run'] ?? ''))->not->toContain('${{');
    }
});

it('refuse une entrée hors motif avant toute connexion', function (string $nom, string $valeur): void {
    $r = vsLancer([$nom => $valeur]);

    expect($r['code'])->not->toBe(0)->and($r['appels'])->toBe('');
})->with([
    ['COMMANDE', 'migrate'], ['SEGMENT', '1;id'], ['SEGMENT', "1\nid"], ['LIMITE', '$(id)'], ['LIMITE', ''],
    ['HEURE', '25:00'], ['HEURE', '18:00 --forcer'], ['LIMITE', '0'], ['LIMITE', '2001'],
]);

it('est à blanc sans le OUI exact, avec 3 requêtes à la fois et au premier plan', function (string $confirmation): void {
    $r = vsLancer(['CONFIRMATION' => $confirmation, 'SEGMENT' => '7', 'HEURE' => '18:30']);

    expect($r['code'])->toBe(0)
        ->and($r['appels'])->toContain('crm:entreprises:verifier-sites --concurrence=3 --dry-run --audience=7 --limite=200 --jusqua=18:30')
        ->and($r['appels'])->not->toContain('exec -d')
        ->and($r['appels'])->not->toContain('--forcer');
})->with(['', 'oui', 'OUI ']);

it('avec OUI, lance détaché, marqué, sans --dry-run, et dit qu\'un déploiement coupe le passage', function (): void {
    $r = vsLancer(['CONFIRMATION' => 'OUI', 'LIMITE' => '0'], 'case "$*" in *"kill -0"*) echo 1;; esac');

    expect($r['code'])->toBe(0)
        ->and($r['appels'])->toContain('exec -d -u root -e LANCEMENT_ATELIER=verifier-sites -e LANCEMENT_PASSAGE=42 api')
        ->and($r['appels'])->toContain('crm:entreprises:verifier-sites --concurrence=3')
        ->and($r['appels'])->not->toContain('--dry-run')
        ->and($r['appels'])->not->toContain('--limite')
        ->and($r['journal'])->toContain('passage lancé');
});

it('dit clairement qu\'un passage tourne déjà quand le verrou refuse', function (): void {
    $r = vsLancer(['CONFIRMATION' => 'OUI'], 'case "$*" in *"cat /tmp/"*) echo "Une autre exécution est en cours : refus.";; esac');

    expect($r['code'])->not->toBe(0)->and($r['journal'])->toContain('REFUS : un passage tourne déjà');
});

it('ne prend pas le premier passage pour le second, refusé par le verrou', function (): void {
    // Le premier vit toujours (même commande) ; le second, lui, n'a pas de processus.
    $r = vsLancer(['CONFIRMATION' => 'OUI'], 'case "$*" in *"LANCEMENT_PASSAGE=42\$"*) ;; *"kill -0"*) echo 1;; *"cat /tmp/"*) echo "Une autre exécution est en cours : refus.";; esac');

    expect($r['code'])->not->toBe(0)->and($r['journal'])->toContain('REFUS : un passage tourne déjà');
});

it('refuse le recalcul pendant une vérification lancée d\'ici', function (): void {
    $r = vsLancer(['COMMANDE' => 'joignabilite', 'CONFIRMATION' => 'OUI'], 'case "$*" in *"environ"*) echo "verifier-sites 12";; esac');

    expect($r['code'])->not->toBe(0)->and($r['appels'])->not->toContain('exec -d');
});

it('ne montre jamais un nom, une adresse, un chemin ni un message brut', function (bool $echec): void {
    $bruit = 'printf "%s\n" "| fiches lues | 200 |" "| ZZ SECRET SARL | zz-secret.test |" "Curseur : fiche 5 → fiche 9." "/opt/zz/secret.php"'
        . ' "SQLSTATE[1] mail=inventee@example.test"' . ($echec ? '; return 7' : '');
    $r = vsLancer([], 'case "$*" in *artisan*) ' . $bruit . ';; esac');

    expect($r['code'])->toBe($echec ? 7 : 0)
        ->and($r['journal'])->not->toMatch('/secret|SQLSTATE|example|\/opt/i');
    expect($r['journal'])->toContain($echec ? 'échec, code 7' : '| fiches lues | 200 |');
})->with([false, true]);

it('arreter envoie SIGTERM au seul passage lancé d\'ici', function (): void {
    $rien = vsLancer(['COMMANDE' => 'arreter']);
    $un = vsLancer(['COMMANDE' => 'arreter'], 'case "$*" in *"environ"*) echo "verifier-sites 12";; esac');

    expect($rien['appels'])->not->toContain('kill -TERM')
        ->and($un['appels'])->toContain('kill -TERM 12')
        ->and($un['appels'])->not->toContain('kill -9');
});

it('etat : lecture seule, et son SQL tient sur le vrai schéma', function (): void {
    expect(preg_match("/<<'SQL'[^\n]*\n(.*?)\nSQL\n/s", vsEtape(), $m))->toBe(1)
        ->and(vsEtape())->toContain('default_transaction_read_only=on')
        ->and($m[1])->not->toMatch('/\b(insert|update|delete|drop|alter|truncate)\b/i');

    $lignes = DB::select(str_replace(":'curseur'", "'entreprises:verifier-sites'", $m[1]));

    expect($lignes)->not->toBeEmpty();
});
