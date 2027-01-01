<?php

use Symfony\Component\Process\Process;

/*
 * La destination de la sauvegarde hors site (`SB_HOST`, `SB_USER`) ne vit que dans
 * le `.env` du serveur. Au déploiement, `conserver-destination-sauvegarde.sh` la
 * recopie depuis l'historique git si elle manque, pour que la sauvegarde de nuit
 * ne s'arrête pas. Il n'affiche jamais une valeur (journal public).
 */

function e7Racine(): string
{
    return dirname(__DIR__, 4);
}

/** @param array<string, string|false> $env @return array{int, string} */
function e7Bash(string $script, array $env = [], ?string $dossier = null): array
{
    // `false` retire la variable de l'environnement hérité.
    $vides = ['SB_HOST' => false, 'SB_USER' => false, 'SB_PASSWORD' => false, 'SRV' => false, 'SAUVEGARDE_ESSAI_LOCAL' => false];
    $p = new Process(['bash', '-c', $script], $dossier, array_merge($vides, $env), null, 60);
    $p->run();

    return [(int) $p->getExitCode(), $p->getOutput() . $p->getErrorOutput()];
}

/** @return string dépôt d'essai dont l'HISTORIQUE porte d'anciennes valeurs par défaut fictives */
function e7DossierServeur(?string $env, bool $avecAncienne = true): string
{
    $dossier = sys_get_temp_dir() . '/e7-' . bin2hex(random_bytes(6));
    mkdir("{$dossier}/infra/scripts", 0700, true);
    $git = 'git -c user.name=essai -c user.email=essai@example.test -c commit.gpgsign=false';
    $script = "{$dossier}/infra/scripts/backup-postgres.sh";
    file_put_contents($script, 'SB_HOST="${SB_HOST:-' . ($avecAncienne ? 'hote-fictif.example' : '') . '}"' . "\n"
        . 'SB_USER="${SB_USER:-' . ($avecAncienne ? 'compte-fictif' : '') . '}"' . "\n");
    e7Bash("git init -q . && {$git} add -A && {$git} commit -qm ancien", [], $dossier);
    file_put_contents($script, 'SB_HOST="${SB_HOST:-}"' . "\n" . 'SB_USER="${SB_USER:-}"' . "\n");
    e7Bash("{$git} commit -qam nouveau --allow-empty", [], $dossier);
    if ($env !== null) {
        file_put_contents("{$dossier}/.env", $env);
    }

    return $dossier;
}

/** @return array{int, string} */
function e7Conserver(string $dossier): array
{
    $script = e7Racine() . '/infra/scripts/conserver-destination-sauvegarde.sh';

    return e7Bash('set -euo pipefail; . ' . escapeshellarg($script) . '; conserver_destination_sauvegarde .env', [], $dossier);
}

test('E7 — la destination de l’ancienne version est recopiée dans le .env, une seule fois, sans être affichée', function () {
    $dossier = e7DossierServeur('SB_PASSWORD=x'); // sans saut de ligne final

    [$code, $sortie] = e7Conserver($dossier);
    [$code2] = e7Conserver($dossier);

    expect([$code, $code2])->toBe([0, 0])
        ->and((string) file_get_contents("{$dossier}/.env"))
        ->toBe("SB_PASSWORD=x\nSB_HOST=hote-fictif.example\nSB_USER=compte-fictif\n")
        ->and($sortie)->not->toContain('hote-fictif')
        ->and($sortie)->not->toContain('compte-fictif');
});

test('E7 — une valeur déjà réglée est gardée, une valeur vide est complétée', function () {
    $dossier = e7DossierServeur("SB_HOST=deja.example\nSB_USER=\n");

    [$code] = e7Conserver($dossier);

    expect($code)->toBe(0)->and((string) file_get_contents("{$dossier}/.env"))
        ->toBe("SB_HOST=deja.example\nSB_USER=\nSB_USER=compte-fictif\n");
});

test('E7 — rien à recopier : on prévient sans arrêter le déploiement ni toucher au .env', function () {
    $dossier = e7DossierServeur("SB_PASSWORD=x\n", avecAncienne: false);
    [$code, $sortie] = e7Conserver($dossier);

    $sansEnv = e7DossierServeur(null);
    [$code2] = e7Conserver($sansEnv);

    expect($code)->toBe(0)->and($sortie)->toContain('::warning::SB_HOST')
        ->and((string) file_get_contents("{$dossier}/.env"))->toBe("SB_PASSWORD=x\n")
        ->and($code2)->toBe(0)->and(is_file("{$sansEnv}/.env"))->toBeFalse();
});

test('E7 — le déploiement recopie la destination juste après avoir posé le nouveau commit', function () {
    $wf = (string) file_get_contents(e7Racine() . '/.github/workflows/deploy-direct-ssh.yml');
    $appel = strpos($wf, 'conserver_destination_sauvegarde .env');

    expect($appel)->toBeInt()
        ->and($appel)->toBeGreaterThan(strpos($wf, 'git reset --hard "$EXPECTED_SHA"'))
        ->and($appel)->toBeLessThan(strpos($wf, 'docker compose build'));
});

test('E7 — sans destination réglée, chaque script de sauvegarde s’arrête en la nommant', function (string $script) {
    $racine = e7DossierServeur(null);

    [$code, $sortie] = e7Bash(
        'bash ' . escapeshellarg(e7Racine() . "/infra/scripts/{$script}"),
        ['SB_PASSWORD' => 'x', 'RACINE' => $racine, 'BACKUP_DIR' => "{$racine}/copies"],
    );

    expect($code)->not->toBe(0)->and($sortie)->toContain('SB_HOST');
})->with(['backup-postgres.sh', 'verifier-sauvegarde.sh']);

test('E7 — l’exercice de restauration exige l’adresse du serveur', function () {
    [$code, $sortie] = e7Bash('bash ' . escapeshellarg(e7Racine() . '/infra/scripts/dr-drill.sh'));

    expect($code)->not->toBe(0)->and($sortie)->toContain('SRV');
});
