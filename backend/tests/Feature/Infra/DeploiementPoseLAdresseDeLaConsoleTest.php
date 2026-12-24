<?php

/**
 * LE DEPLOIEMENT POSE L'ADRESSE DE LA CONSOLE DU SITE, SANS JAMAIS L'AFFICHER.
 *
 * Meme modele que `DeploiementPoseLaCleDesTelephonesOpposesTest`. L'etape est ici JOUEE pour de vrai, hors serveur : le vrai debut du script
 * (controle de la valeur, envoi), un faux `ssh` qui joue le vrai bloc distant sur un `.env` fictif, et note ce qu'il recoit en ligne de commande.
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

const DAC_CLE = 'CONSOLE_SITE_URL';
const DAC_ADRESSE = 'https://console-fictive.example.test/base';

/** @return array<string, mixed> l'etape qui ouvre la connexion SSH */
function dacEtape(): array
{
    foreach (Yaml::parseFile(dirname(__DIR__, 4) . '/.github/workflows/deploy-direct-ssh.yml')['jobs']['deploy']['steps'] as $etape) {
        if (str_contains($etape['run'] ?? '', "'bash -s'")) {
            return $etape;
        }
    }
    test()->fail('Etape SSH introuvable.');
}

function dacExtrait(string $debut, string $fin): string
{
    $script = dacEtape()['run'];
    $d = strpos($script, $debut);
    expect($d)->not->toBeFalse("Extrait disparu du deploiement : {$debut}");

    return substr($script, $d, strpos($script, $fin, $d) - $d) . $fin;
}

function dacControle(): string
{
    return dacExtrait('# Adresse de la console du site', "| ssh \"\$@\"; }\n");
}

function dacBloc(): string
{
    return dacExtrait('echo "::group::adresse ' . DAC_CLE, '::endgroup::"');
}

/** @return array{sortie: string, env: ?string, args: string, droits: ?int, fichiers: list<string>} */
function dacJouer(?string $env, ?string $secret, string $avant = '', int $droits = 0640): array
{
    $dossier = sys_get_temp_dir() . '/dac-' . bin2hex(random_bytes(6));
    mkdir($dossier . '/bin', 0700, true);
    mkdir($dossier . '/serveur', 0700);
    // Comme sshd : la ligne de commande est visible de tous, l'entree standard non ; aucune variable du poste n'arrive au serveur.
    file_put_contents($dossier . '/bin/ssh', "#!/bin/bash\nprintf '%s\\n' \"\$*\" > '{$dossier}/args'\ncd '{$dossier}/serveur' && exec env -u " . DAC_CLE . " bash -s\n");
    chmod($dossier . '/bin/ssh', 0700);
    if ($env !== null) {
        file_put_contents($dossier . '/serveur/.env', $env);
        chmod($dossier . '/serveur/.env', $droits);
    }
    $script = "set -euo pipefail\n" . dacControle() . "envoyer_script hote 'bash -s' <<'REMOTE'\nset -euo pipefail\n{$avant}\n" . dacBloc() . "\necho FIN\nREMOTE\n";
    $p = new Process(['bash', '-c', $script], $dossier, ['PATH' => $dossier . '/bin:' . getenv('PATH'), DAC_CLE => $secret ?? '']);
    $p->run();
    clearstatcache();
    $rendu = [
        'sortie' => $p->getOutput() . $p->getErrorOutput(),
        'env' => $env === null ? null : (string) file_get_contents($dossier . '/serveur/.env'),
        'args' => (string) file_get_contents($dossier . '/args'),
        'droits' => $env === null ? null : fileperms($dossier . '/serveur/.env') & 0777,
        'fichiers' => array_values(array_diff((array) scandir($dossier . '/serveur'), ['.', '..'])),
    ];
    (new Process(['rm', '-rf', $dossier]))->mustRun();
    expect($p->getExitCode())->toBe(0)->and($rendu['sortie'])->toContain('FIN'); // jamais un deploiement en echec

    return $rendu;
}

test('secret present : la ligne est posee ou mise a jour, le reste du .env, ses droits et le silence sont gardes', function (string $avant, string $apres) {
    foreach ([0600, 0640] as $droits) {
        $r = dacJouer($avant, DAC_ADRESSE, droits: $droits);
        expect($r['env'])->toBe($apres)->and($r['droits'])->toBe($droits)->and($r['fichiers'])->toBe(['.env'])
            ->and($r['sortie'])->toContain(DAC_CLE . ' : posée ou mise à jour')->not->toContain('fictive')
            ->and($r['args'])->not->toContain('fictive');
    }
})->with([
    'absente' => ["A=1\nB=\"x y\"\n", "A=1\nB=\"x y\"\n" . DAC_CLE . '=' . DAC_ADRESSE . "\n"],
    'absente, sans saut de ligne final' => ['A=1', "A=1\n" . DAC_CLE . '=' . DAC_ADRESSE . "\n"],
    'vide' => ["A=1\n" . DAC_CLE . "=\nB=\$x\\n|&\n", "A=1\n" . DAC_CLE . '=' . DAC_ADRESSE . "\nB=\$x\\n|&\n"],
    'ancienne valeur, forme export' => ['export ' . DAC_CLE . " = \"https://ancienne-fictive.example.test\"\nB=2\r\n", DAC_CLE . '=' . DAC_ADRESSE . "\nB=2\r\n"],
    'commentaire et nom voisin intacts' => ['#' . DAC_CLE . "=x\nAUTRE_" . DAC_CLE . "=y\n", '#' . DAC_CLE . "=x\nAUTRE_" . DAC_CLE . "=y\n" . DAC_CLE . '=' . DAC_ADRESSE . "\n"],
    '.env vide' => ['', DAC_CLE . '=' . DAC_ADRESSE . "\n"],
]);

test('deja a jour : rien n’est ecrit', function () {
    $r = dacJouer($env = 'A=1' . "\n" . DAC_CLE . '=' . DAC_ADRESSE . "\n", DAC_ADRESSE);
    expect($r['env'])->toBe($env)->and($r['sortie'])->toContain('déjà à jour')->not->toContain('fictive')->and($r['fichiers'])->toBe(['.env']);
});

test('secret absent : le .env n’est pas touche, et le journal le dit', function () {
    $r = dacJouer($env = "A=1\n" . DAC_CLE . "=https://ancienne-fictive.example.test\n", null);
    expect($r['env'])->toBe($env)->and($r['sortie'])->toContain('secret GitHub absent')->toContain('aucune valeur reçue, .env non touché')->not->toContain('::warning::')->not->toContain('fictive');
});

test('secret invalide : refuse avant ssh, sans etre affiche, le .env ne bouge pas', function (string $secret) {
    $r = dacJouer($env = "A=1\n" . DAC_CLE . "=https://ancienne-fictive.example.test\n", $secret);
    expect($r['env'])->toBe($env)->and($r['sortie'])->toContain('::warning::')->toContain('refusé')->not->toContain('fictive')->not->toContain('INTRUS')
        ->and($r['args'])->not->toContain('fictive');
})->with([
    'http' => 'http://console-fictive.example.test', 'sans schema' => 'console-fictive.example.test', 'espace' => 'https://console-fictive.example.test/a b', 'espace final' => DAC_ADRESSE . ' ',
    'retour a la ligne' => DAC_ADRESSE . "\nINTRUS=1", 'retour final' => DAC_ADRESSE . "\n", 'retour chariot' => DAC_ADRESSE . "\r", 'identifiants' => 'https://moi-fictive:mot@console.example.test', 'utilisateur seul' => 'https://moi-fictive@console.example.test',
    'parametre' => DAC_ADRESSE . '?cle=fictive', 'fragment' => DAC_ADRESSE . '#x', 'commande' => 'https://fictive.example.test/$(echo INTRUS)', 'apostrophe' => "https://fictive.example.test/'; echo INTRUS; '", 'hote vide' => 'https:///fictive', 'blancs seuls' => " \n",
]);

test('une ecriture ratee laisse le .env intact, sans fuite ni fichier laisse', function (string $panne) {
    $r = dacJouer($env = "A=1\n", DAC_ADRESSE, $panne);
    expect($r['env'])->toBe($env)->and($r['sortie'])->toContain('::warning::')->toContain('.env non touché')->not->toContain('fictive')->and($r['fichiers'])->toBe(['.env']);
})->with([
    'copie impossible' => 'cp() { return 1; }', 'fichier temporaire impossible' => 'mktemp() { return 1; }', 'droits ou proprietaire perdus' => 'stat() { echo "$RANDOM$RANDOM$RANDOM"; }',
    'disque plein' => 'printf() { return 1; }', 'remplacement impossible' => 'mv() { return 1; }',
    'fichier plus court' => 'printf() { [ "$2" != A=1 ] || return 0; builtin printf "$@"; }; wc() { if [ "$(cat)" = A=1 ]; then echo 2; else echo 1; fi; }',
    'interruption' => 'mv() { kill -TERM $BASHPID; sleep 1; }',
]);

test('sans .env : rien n’est cree', function () {
    $r = dacJouer(null, DAC_ADRESSE);
    expect($r['sortie'])->toContain('.env absent, rien fait')->and($r['fichiers'])->toBe([]);
});

test('la valeur vient du secret par l’environnement, jamais en argument, et avant la recreation des conteneurs', function () {
    $etape = dacEtape();
    $script = $etape['run'];
    expect($etape['env'][DAC_CLE] ?? null)->toBe('${{ secrets.' . DAC_CLE . ' }}')
        ->and($script)->not->toContain('secrets.' . DAC_CLE)->not->toContain('set -x')
        ->and(substr($script, (int) strpos($script, "'bash -s' --"), strpos($script, "<<'REMOTE'") - strpos($script, "'bash -s' --")))->not->toContain(DAC_CLE)
        ->and(strpos($script, 'envoyer_script -o'))->toBeLessThan(strpos($script, "'bash -s' --"))
        ->and(strpos($script, '::group::adresse ' . DAC_CLE))->toBeLessThan(strpos($script, '::group::docker compose build + up'));
    foreach ([dacControle(), dacBloc()] as $bloc) {
        expect($bloc)->not->toMatch('/\becho\b[^\n]*\$\{?' . DAC_CLE . '/')->not->toMatch('/\b(sed|awk|tee|xtrace)\b/')->not->toMatch('/\bexport +[A-Z]/');
    }
    $services = Yaml::parseFile(dirname(__DIR__, 4) . '/docker-compose.yml')['services'];
    expect((array) $services['api']['env_file'])->toContain('.env')->and(json_encode($services['api']['environment'] ?? []))->not->toContain(DAC_CLE);
});
