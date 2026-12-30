<?php

/**
 * GARDE DU BOUTON « mesure des adresses générales » : à la main seulement, lecture seule, journal public en nombres.
 *
 * Le dernier groupe EXÉCUTE l'étape (ssh et docker remplacés par des simulacres locaux, valeurs inventées).
 * Aucun serveur, aucun lancement.
 */

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

function magwWorkflow(string $fichier = 'mesure-adresses-generales.yml'): array
{
    return (array) Yaml::parseFile((realpath(base_path('..')) ?: base_path('..')) . '/.github/workflows/' . $fichier);
}

function magwEtape(): string
{
    return (string) magwWorkflow()['jobs']['mesure']['steps'][1]['run'];
}

/** @return array{journal: string, code: int, appels: string} */
function magwLancer(string $segment, string $docker = ''): array
{
    $dossier = sys_get_temp_dir() . '/mesure-generales-' . bin2hex(random_bytes(4));
    mkdir($dossier);
    file_put_contents($dossier . '/etape.sh', magwEtape());
    file_put_contents($dossier . '/simu.sh', 'ssh(){ while [ "$1" = -o ]; do shift 2; done; shift; eval "$*"; }' . "\n"
        . 'docker(){ echo "$*" >> "' . $dossier . '/appels"; ' . ($docker !== '' ? $docker : ':') . "; }\n"
        . "cd(){ :; }\nexport -f ssh docker cd\n");
    $env = ['SEGMENT' => $segment, 'HOST' => 'h', 'USER' => 'u'];
    $prefixe = implode(' ', array_map(static fn (string $k, string $v): string => $k . '=' . escapeshellarg($v), array_keys($env), $env));
    $sortie = [];
    $code = 0;
    exec('cd ' . escapeshellarg($dossier) . ' && env ' . $prefixe . ' bash -c ' . escapeshellarg('source ./simu.sh; bash -e ./etape.sh') . ' 2>&1', $sortie, $code);
    $appels = is_file($dossier . '/appels') ? (string) file_get_contents($dossier . '/appels') : '';
    array_map('unlink', glob($dossier . '/*') ?: []);
    rmdir($dossier);

    return ['journal' => implode("\n", $sortie), 'code' => $code, 'appels' => $appels];
}

it('se lance à la main seulement, avec les mêmes protections et les mêmes secrets que « etat » de la vérification des sites', function (): void {
    $w = magwWorkflow();
    $declencheurs = (array) ($w['on'] ?? $w[true]);
    $modele = magwWorkflow('entreprises-verifier-sites.yml');
    $secrets = static function (array $x): array {
        preg_match_all('/secrets\.([A-Z_]+)/', (string) json_encode($x), $m);

        return array_values(array_unique($m[1]));
    };

    expect(array_keys($declencheurs))->toBe(['workflow_dispatch'])
        ->and(array_keys($declencheurs['workflow_dispatch']['inputs']))->toBe(['segment'])
        ->and($w['permissions'])->toBe($modele['permissions'])
        ->and($w['concurrency']['cancel-in-progress'])->toBeFalse()
        ->and($secrets($w))->toBe($secrets($modele))
        ->and($w['jobs']['mesure']['steps'][0])->toBe($modele['jobs']['verification']['steps'][0])
        ->and(magwEtape())->not->toContain('${{');
});

it('refuse un segment hors motif avant toute connexion', function (string $segment): void {
    $r = magwLancer($segment);

    expect($r['code'])->not->toBe(0)->and($r['appels'])->toBe('');
})->with(['0', '1;id', "1\nid", '$(id)', '-1', '1 --force']);

it('lance la seule commande de mesure, en session de lecture seule', function (): void {
    $toutes = magwLancer('');
    $une = magwLancer('7');

    expect($toutes['code'])->toBe(0)
        ->and(trim($toutes['appels']))->toBe('compose exec -u www-data -T -e PGOPTIONS=-cdefault_transaction_read_only=on api php artisan crm:mesure:adresses-generales')
        ->and(trim($une['appels']))->toEndWith('crm:mesure:adresses-generales --segment=7');
});

it('ne montre que des libellés fixes et des nombres, et un motif connu en cas d’échec', function (bool $echec): void {
    $bruit = 'printf "%s\n" "| recevraient le message unique | 12 |" "| écartée : santé | 3 |" "| ZZ SECRET SARL | zz-secret.test |" "| contact@zz-secret.test | 1 |"'
        . ' "/opt/zz/secret.php" "SQLSTATE[1] mail=inventee@example.test"' . ($echec ? ' "Segment introuvable."; return 1' : '');
    $r = magwLancer('', 'case "$*" in *artisan*) ' . $bruit . ';; esac');

    expect($r['code'])->toBe($echec ? 1 : 0)
        ->and($r['journal'])->not->toMatch('/secret|SQLSTATE|example|\/opt|@/i')
        ->and($r['journal'])->toContain('| recevraient le message unique | 12 |')->toContain('| écartée : santé | 3 |')
        ->toContain($echec ? 'REFUS : segment introuvable.' : 'Mesure terminée');
})->with([false, true]);
