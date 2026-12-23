<?php

/**
 * LE DEPLOIEMENT POSE LA CLE DES TELEPHONES OPPOSES, SANS JAMAIS L'ECRASER NI L'AFFICHER.
 *
 * Meme modele que `DeploiementPoseLesInterrupteursDesOriginesTest`. Le bloc du workflow est ici JOUE pour de vrai, hors serveur : un `.env`
 * fictif dans un dossier jetable, et un faux `docker` qui rend le nombre d'empreintes voulu (ou echoue).
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

const DCT_CLE = 'CRM_OPT_OUT_PHONE_HMAC_KEY';

function dctScript(): string
{
    foreach (Yaml::parseFile(dirname(__DIR__, 4) . '/.github/workflows/deploy-direct-ssh.yml')['jobs']['deploy']['steps'] as $etape) {
        if (str_contains($etape['run'] ?? '', "'bash -s'")) {
            return $etape['run'];
        }
    }
    test()->fail('Etape SSH introuvable.');
}

function dctBloc(): string
{
    $debut = strpos(dctScript(), 'echo "::group::cle ' . DCT_CLE);
    expect($debut)->not->toBeFalse('Le bloc de la cle des telephones a disparu.');

    return substr(dctScript(), $debut, strpos(dctScript(), '::endgroup::', $debut) - $debut) . '::endgroup::"';
}

/** @return array{sortie: string, env: ?string, docker: string} */
function dctJouer(?string $env, string $docker = 'echo 0'): array
{
    $dossier = sys_get_temp_dir() . '/dct-' . bin2hex(random_bytes(6));
    mkdir($dossier . '/bin', 0700, true);
    file_put_contents($dossier . '/bin/docker', "#!/bin/bash\nprintf '%s\\n' \"\$*\" >> \"{$dossier}/appels\"\n{$docker}\n");
    chmod($dossier . '/bin/docker', 0700);
    if ($env !== null) {
        file_put_contents($dossier . '/.env', $env);
    }
    $p = new Process(['bash', '-s'], $dossier, ['PATH' => $dossier . '/bin:' . getenv('PATH')], "set -euo pipefail\n" . dctBloc() . "\necho FIN\n");
    $p->run();
    $rendu = ['sortie' => $p->getOutput() . $p->getErrorOutput(), 'env' => $env === null ? null : (string) file_get_contents($dossier . '/.env'), 'docker' => is_file($dossier . '/appels') ? (string) file_get_contents($dossier . '/appels') : ''];
    array_map(unlink(...), array_filter([$dossier . '/bin/docker', $dossier . '/.env', $dossier . '/appels'], is_file(...)));
    rmdir($dossier . '/bin');
    rmdir($dossier);
    expect($p->getExitCode())->toBe(0)->and($rendu['sortie'])->toContain('FIN'); // jamais un deploiement en echec

    return $rendu;
}

test('cle absente ou vide, aucune empreinte en base : creee, sans etre affichee ni toucher au reste', function (string $ligne, string $dit) {
    $r = dctJouer("APP_NAME=Fictif\n{$ligne}AUTRE=valeur");
    expect(preg_match('/^' . DCT_CLE . '=([0-9a-f]{64})$/m', (string) $r['env'], $m))->toBe(1)
        ->and(substr_count((string) $r['env'], DCT_CLE))->toBe(1)->and($r['env'])->toStartWith("APP_NAME=Fictif\n")->toContain("AUTRE=valeur\n")
        ->and($r['sortie'])->toContain(DCT_CLE . " : {$dit}")->toContain('créée (64')->not->toContain($m[1])->not->toContain(substr($m[1], 0, 8));
})->with([
    'absente' => ['', 'absente'], 'en commentaire' => ['# ' . "\n", 'absente'], 'vide' => [DCT_CLE . "=\n", 'vide'], 'guillemets vides' => [DCT_CLE . "=\"\"\n", 'vide'],
    'apostrophes vides, export' => ['export ' . DCT_CLE . " = ''\n", 'vide'], 'espaces et commentaire' => [DCT_CLE . "=   # à poser\r\n", 'vide'], 'deux lignes vides' => [DCT_CLE . "=\n" . DCT_CLE . "=\n", 'vide'],
]);

test('cle deja la : le .env ne bouge pas d’un octet, la base n’est pas lue, la valeur n’est pas affichee', function (string $lignes, string $dit) {
    $r = dctJouer($env = "APP_NAME=Fictif\n{$lignes}");
    expect($r['env'])->toBe($env)->and($r['docker'])->toBe('')->and($r['sortie'])->toContain(DCT_CLE . " : {$dit}")->not->toContain(' : créée')->not->toContain('fictive');
})->with([
    'presente' => [DCT_CLE . '=fictive-0123456789-0123456789-abcdef', 'présente'], 'entre guillemets' => ['export ' . DCT_CLE . "=\"fictive-0123456789-0123456789-abcdef\"\r\n", 'présente'],
    'trop courte' => [DCT_CLE . "=fictive-courte\n", 'trop courte'], 'courte avec commentaire' => [DCT_CLE . "=fictive-courte # une note assez longue pour tromper\n", 'trop courte'],
    'presente puis vide' => [DCT_CLE . "=fictive-0123456789-0123456789-abcdef\n" . DCT_CLE . "=\n", 'présente, mais une ligne vide'],
]);

test('empreintes deja en base, ou lecture en echec : rien n’est cree, et c’est dit', function (string $docker, string $dit) {
    foreach (["A=1\n", "A=1\n" . DCT_CLE . "=\n"] as $env) {
        $r = dctJouer($env, $docker);
        expect($r['env'])->toBe($env)->and($r['sortie'])->toContain('::warning::')->toContain($dit)->toContain('rien créé')->not->toContain(' : créée')->not->toContain('secret-du-serveur');
    }
})->with([
    'empreintes' => ['echo 12', '12 empreinte(s)'], 'echec' => ['echo secret-du-serveur >&2; exit 1', 'illisibles'], 'reponse vide (role cloisonne)' => ['echo', 'illisibles'],
    'zero puis echec' => ['echo 0; exit 1', 'illisibles'], 'texte' => ['echo secret-du-serveur', 'illisibles'],
]);

test('sans .env, ou sans openssl : rien n’est ecrit', function () {
    expect(dctJouer(null)['sortie'])->toContain('.env absent, rien fait');
    $bloc = dctBloc();
    expect($bloc)->toContain('génération échouée, .env non touché')->toContain('[ "${#CLE_TEL}" -ne 64 ]');
});

test('la base n’est que lue, et un seul nombre en sort', function () {
    $docker = dctJouer("A=1\n")['docker'];
    expect($docker)->toContain('default_transaction_read_only=on')->toContain('statement_timeout')->toContain('opt_out WHERE phone_hash IS NOT NULL')->toContain("envoi_oppositions_registre WHERE portee = 'telephone'")
        ->not->toMatch('/\b(insert|update|delete|alter|drop)\b/i')->not->toContain(DCT_CLE);
});

test('aucune fuite possible, et la cle est lue par les conteneurs recrees dans le meme deploiement', function () {
    $bloc = dctBloc();
    expect($bloc)->not->toMatch('/\becho\b[^\n]*\$\{?CLE_TEL/')->not->toMatch('/\bcat\b|\btee\b|\bxtrace\b|set\s+-[a-z]*x/')->toContain('>> .env')
        ->and(dctScript())->not->toContain('secrets.' . DCT_CLE)->not->toContain('vars.' . DCT_CLE)
        ->and(strpos(dctScript(), '::group::cle ' . DCT_CLE))->toBeLessThan(strpos(dctScript(), '::group::docker compose build + up'))
        ->and(dctScript())->toContain('docker compose up -d --build --force-recreate --no-deps api app horizon scheduler');
    $services = Yaml::parseFile(dirname(__DIR__, 4) . '/docker-compose.yml')['services'];
    foreach (['api', 'horizon', 'scheduler'] as $service) {
        expect((array) $services[$service]['env_file'])->toContain('.env')->and(json_encode($services[$service]['environment'] ?? []))->not->toContain(DCT_CLE);
    }
});
