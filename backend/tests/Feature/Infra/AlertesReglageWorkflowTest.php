<?php

/**
 * GARDE DU WORKFLOW `alertes-reglage.yml`. Les scripts sont JOUÉS : un faux `ssh`, un faux `docker`, un faux `.env` ; la lecture
 * PHP démarre la VRAIE application avec ce faux `.env` et une base SQLite jetable. Aucun courriel, valeurs inventées.
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const ARW_SERVEUR = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
const ARW_DEST = 'resp.fictif@example.test';
const ARW_SECONDE = 'secours.fictif@example.invalid';
const ARW_HOTE = 'courrier.example.test';
const ARW_USER = 'identifiant-fictif';
const ARW_JETON = 'jetonFictif+abc/123=$xyz';
const ARW_FROM = 'crm@expediteur.example.test';
const ARW_SECRETS = ['V_DEST' => ARW_DEST, 'V_SECONDE' => ARW_SECONDE, 'V_HOTE' => ARW_HOTE, 'V_PORT' => '587', 'V_SCHEME' => '', 'V_IDENTIFIANT' => ARW_USER, 'V_JETON' => ARW_JETON, 'V_EXPEDITEUR' => ARW_FROM];
const ARW_VIDES = ['V_DEST' => '', 'V_SECONDE' => '', 'V_HOTE' => '', 'V_PORT' => '', 'V_SCHEME' => '', 'V_IDENTIFIANT' => '', 'V_JETON' => '', 'V_EXPEDITEUR' => ''];
const ARW_BASE = "APP_NAME=essai\nMAIL_MAILER=log\nMAIL_MAILER_AUTH=log\n";
// Un serveur de courriel déjà en place, emprunté par le lien magique.
const ARW_LIEN = "MAIL_MAILER=log\nMAIL_MAILER_AUTH=smtp\nMAIL_HOST=ancien.example.test\nMAIL_PORT=587\nMAIL_USERNAME=ancien\nMAIL_PASSWORD='ancien-jeton-fictif'\nMAIL_FROM_ADDRESS=ancien@example.test\n";
const ARW_PRET = "MAIL_MAILER=smtp\nMAIL_MAILER_AUTH=log\nMAIL_HOST=" . ARW_HOTE . "\nMAIL_PORT=587\nMAIL_USERNAME=u\nMAIL_PASSWORD='p-fictif-1234'\nMAIL_FROM_ADDRESS=" . ARW_FROM . "\nALERTES_EMAIL_DESTINATAIRE=" . ARW_DEST . "\n";

function arwSource(): string
{
    return (string) file_get_contents(base_path('../.github/workflows/alertes-reglage.yml'));
}

/** @return array<mixed> */
function arwJob(): array
{
    return ((array) Yaml::parse(arwSource()))['jobs']['alertes'];
}

/**
 * Faux serveur : chaque service garde l'environnement de sa dernière création (`charge`).
 *
 * @param  string  $panne  '' ; « monte » : `compose up` échoue tant que le fichier diffère du départ ; « toujours » ; « illisible »
 */
function arwServeur(string $env, string $panne = '', string $essai = '', ?string $compte = ARW_DEST): string
{
    $d = sys_get_temp_dir() . '/arw-' . bin2hex(random_bytes(4));
    mkdir($d . '/infra/scripts', 0755, true);
    mkdir($d . '/vide');
    foreach (['/.env', '/charge', '/depart'] as $f) {
        file_put_contents($d . $f, $env);
    }
    file_put_contents($d . '/essai-sortie', $essai);
    $base = new PDO('sqlite:' . $d . '/base.sqlite');
    $base->exec('create table users (email text, deleted_at text, current_workspace_id text)');
    if ($compte !== null) {
        $base->prepare('insert into users values (?, null, ?)')->execute([$compte, 'espace']);
    }
    file_put_contents($d . '/infra/scripts/arret-propre-files.sh', "verrouiller_mise_en_ligne() { echo verrou >> appels; }\narreter_files_avant_maj() { echo \"arret \$*\" >> appels; }\ndesarmer_relance_files() { echo desarme >> appels; }\n");
    file_put_contents($d . '/infra/scripts/verifier-ports-publies.sh', "echo \"ports \$1\" >> appels\n");
    file_put_contents($d . '/ssh', "#!/bin/bash\necho 'Warning: added hote.example.invalid' >&2\nwhile [ \"\$1\" != bash ]; do shift; done\nprintf '%s\\n' \"\$@\" > arguments\nexec \"\$@\"\n");
    [$php, $app] = [PHP_BINARY, base_path()];
    // Comme `env_file` : les guillemets simples qui entourent une valeur sont retirés. Le `.env` du dépôt n'est pas lu.
    file_put_contents($d . '/docker', <<<SH
        #!/bin/bash
        echo 'progression' >&2
        echo "docker \$*" >> '{$d}/appels'
        case "\$*" in
          *"compose up"*"api horizon scheduler") [ '{$panne}' != toujours ] && { [ '{$panne}' != monte ] || cmp -s '{$d}/.env' '{$d}/depart'; } || { echo 'erreur /opt/chemin'; exit 1; }; cp '{$d}/.env' '{$d}/charge' ;;
          *"artisan envoi:alerte-essai") cat '{$d}/essai-sortie' ;;
          *" php")
            [ '{$panne}' != illisible ] || exit 1
            cd '{$app}'; mapfile -t reglages < <(grep '^[A-Z]' '{$d}/charge' | sed -E "s/^([A-Z_]+)='(.*)'\$/\\1=\\2/")
            sed "s#^\\\$app = require 'bootstrap/app.php';#&\\\$app->useEnvironmentPath('{$d}/vide');#" | env -i PATH=/usr/bin:/bin APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= DB_CONNECTION=sqlite DB_DATABASE='{$d}/base.sqlite' "\${reglages[@]}" '{$php}' ;;
        esac
        SH);
    chmod($d . '/ssh', 0755);
    chmod($d . '/docker', 0755);

    return $d;
}

/** @param array<string, string> $env */
function arwJouer(int $etape, array $env, string $d): Process
{
    $p = new Process(['bash', '-e', '-c', arwJob()['steps'][$etape]['run']], $d, $env + ['PATH' => $d . ':/usr/bin:/bin', 'HOST' => 'hote.example.invalid', 'USER' => 'compte', 'CLE_SERVEUR' => ARW_SERVEUR, 'RUNNER_TEMP' => $d]);
    $p->setTimeout(120);
    $p->run();

    return $p;
}

/** @param array<string, string> $secrets */
function arwDistant(string $d, string $action, array $secrets = ARW_VIDES): Process
{
    return arwJouer(2, ['ACTION' => $action, 'PROJET' => $d, 'PAUSE' => '0'] + $secrets, $d);
}

/** Ni adresse, ni identifiant, ni jeton, ni texte brut au journal ou en argument ; aucune copie laissée. */
function arwPropre(Process $p, string $d): void
{
    $motif = '~example\.(test|invalid)|' . implode('|', array_map(fn (string $s) => preg_quote($s, '~'), [ARW_USER, 'jetonFictif', 'p-fictif', 'ancien-jeton', '/opt', 'progression', $d])) . '~';
    expect($p->getErrorOutput())->toBe('')->and($p->getOutput())->not->toMatch($motif)
        ->and((string) @file_get_contents($d . '/arguments'))->not->toMatch('~jetonFictif|example\.(test|invalid)~')
        ->and(glob($d . '/.env.*'))->toBe([]);
}

function arwSans(string $d): void
{
    expect((string) @file_get_contents($d . '/appels'))->not->toMatch('/verrou|arret|compose up/')
        ->and(file_get_contents($d . '/.env'))->toBe(file_get_contents($d . '/depart'));
}

it('à la main, état par défaut, actions fermées, verrou partagé, rien d’inséré dans un script', function () {
    $wf = (array) Yaml::parse(arwSource());
    $on = $wf['on'] ?? $wf[1];
    $modele = (array) Yaml::parse((string) file_get_contents(base_path('../.github/workflows/liaison-pose.yml')));

    expect(array_keys($on))->toBe(['workflow_dispatch'])->and(array_keys($on['workflow_dispatch']['inputs']))->toBe(['action', 'confirmation'])
        ->and($on['workflow_dispatch']['inputs']['action']['options'])->toBe(['etat', 'a-blanc', 'poser', 'essai', 'allumer', 'eteindre'])
        ->and($on['workflow_dispatch']['inputs']['action']['default'])->toBe('etat')
        ->and($wf['permissions'])->toBe(['contents' => 'read'])
        ->and($wf['concurrency'])->toBe(['group' => 'liaison-reglages', 'cancel-in-progress' => false])
        ->and(arwJob()['steps'])->toHaveCount(3)->and(arwJob()['steps'][1])->toBe($modele['jobs']['pose']['steps'][1]);
    foreach (arwJob()['steps'] as $etape) {
        expect($etape['run'] ?? '')->not->toContain('${{');
    }
    // Les secrets ne sont lus que pour `a-blanc` et `poser`, sous des noms propres aux alertes.
    preg_match_all('/secrets\.([A-Z_]+)/', arwSource(), $m);
    expect(array_values(array_unique($m[1])))->toBe(['HETZNER_HOST_KEY', 'HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER', 'ALERTES_MAIL_DESTINATAIRE', 'ALERTES_MAIL_SECONDE_ADRESSE', 'ALERTES_MAIL_HOTE', 'ALERTES_MAIL_PORT', 'ALERTES_MAIL_SCHEME', 'ALERTES_MAIL_IDENTIFIANT', 'ALERTES_MAIL_JETON', 'ALERTES_MAIL_EXPEDITEUR']);
    foreach (array_keys(ARW_SECRETS) as $nom) {
        expect(arwJob()['steps'][2]['env'][$nom])->toStartWith("\${{ (inputs.action == 'a-blanc' || inputs.action == 'poser') && secrets.ALERTES_MAIL_");
    }
    expect(arwSource())->not->toMatch('/ENVOI_REEL_ACTIF=|StrictHostKeyChecking=(no|accept-new)|UserKnownHostsFile=\/dev\/null|ssh-keyscan/')
        ->and(substr_count(arwSource(), 'ssh -o '))->toBe(1)
        ->and(arwSource())->toContain('ssh -o StrictHostKeyChecking=yes -o HostKeyAlias=serveur -o HostKeyAlgorithms=ssh-ed25519 -o GlobalKnownHostsFile=/dev/null -o UserKnownHostsFile="$RUNNER_TEMP/serveur-connu"');
});

it('refuse avant la connexion : hors de main, action hors liste, sans OUI pour écrire ou envoyer', function (string $action, string $oui, int $code, string $ref = 'refs/heads/main') {
    $d = arwServeur(ARW_BASE);
    $p = arwJouer(0, ['ACTION' => $action, 'CONFIRMATION' => $oui, 'REF' => $ref], $d);

    expect($p->getExitCode())->toBe($code, $p->getOutput())->and(file_exists($d . '/appels'))->toBeFalse();
})->with([
    ['etat', '', 0], ['a-blanc', '', 0], ['eteindre', '', 0], ['poser', 'OUI', 0], ['essai', 'OUI', 0], ['allumer', 'OUI', 0],
    ['poser', '', 1], ['essai', '', 1], ['allumer', 'oui', 1], ['detruire', 'OUI', 1], ['etat; id', '', 1],
    ['etat', '', 1, 'refs/heads/autre'], ['eteindre', '', 1, 'refs/heads/autre'],
]);

it('identité du serveur absente ou mal formée : refus', function (string $cle, int $code) {
    $d = arwServeur(ARW_BASE);
    $p = arwJouer(0, ['ACTION' => 'etat', 'CONFIRMATION' => '', 'REF' => 'refs/heads/main', 'CLE_SERVEUR' => $cle], $d);

    expect($p->getExitCode())->toBe($code)->and(is_file($d . '/serveur-connu'))->toBe($code === 0);
})->with([[ARW_SERVEUR, 0], ['', 1], ['ssh-rsa AAAAB3NzaC1yc2E', 1], [ARW_SERVEUR . "\n* " . ARW_SERVEUR, 1]]);

it('connexion refusée : dite sans détail', function () {
    $d = arwServeur(ARW_BASE);
    file_put_contents($d . '/ssh', "#!/bin/bash\ncat > /dev/null\necho 'Host key verification failed hote.example.invalid' >&2\nexit 255\n");
    $p = arwDistant($d, 'etat');

    expect($p->getExitCode())->toBe(255)->and($p->getOutput())->toBe("connexion refusée : serveur injoignable, ou identité différente de celle attendue\n");
});

it('secret GitHub mal formé : refusé avant la connexion, le nom seul est dit', function (string $variable, string $valeur, string $nom) {
    $d = arwServeur(ARW_BASE);
    $p = arwDistant($d, 'poser', [$variable => $valeur] + ARW_SECRETS);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toBe("refusé : secret GitHub mal formé : {$nom}\n")->and(file_exists($d . '/appels'))->toBeFalse();
})->with([
    ['V_DEST', 'pas-une-adresse', 'ALERTES_MAIL_DESTINATAIRE'], ['V_SECONDE', "a@b.test\nintrus", 'ALERTES_MAIL_SECONDE_ADRESSE'],
    ['V_HOTE', 'hote;id', 'ALERTES_MAIL_HOTE'], ['V_PORT', '80', 'ALERTES_MAIL_PORT'], ['V_SCHEME', 'tls', 'ALERTES_MAIL_SCHEME'],
    ['V_IDENTIFIANT', "a'b", 'ALERTES_MAIL_IDENTIFIANT'], ['V_JETON', "jeton'; id #", 'ALERTES_MAIL_JETON'], ['V_JETON', 'jeton\\abcdefgh', 'ALERTES_MAIL_JETON'],
    ['V_JETON', '"entre-guillemets"', 'ALERTES_MAIL_JETON'], ['V_JETON', "jetonfictif\nENVOI_REEL_ACTIF=true", 'ALERTES_MAIL_JETON'], ['V_EXPEDITEUR', 'x@y', 'ALERTES_MAIL_EXPEDITEUR'],
]);

it('un jeton long, comme en délivrent les services de courriel, est admis', function () {
    $d = arwServeur(ARW_BASE);
    $p = arwDistant($d, 'a-blanc', ['V_JETON' => str_repeat('Ab3+/=', 100)] + ARW_SECRETS);

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->toContain("à blanc : MAIL_PASSWORD : changerait\n")->not->toContain('Ab3+');
});

it('état : des mots d’une liste fermée, le compte oui ou non, rien d’écrit', function () {
    $d = arwServeur(ARW_PRET . "ALERTES_CONSOLE_EMAIL_ACTIVES=true\n");
    $p = arwDistant($d, 'etat');
    arwPropre($p, $d);
    arwSans($d);

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->toBe(implode("\n", [
        'ALERTES_CONSOLE_EMAIL_ACTIVES : vrai', 'ALERTES_EMAIL_DESTINATAIRE : présent', 'ALERTES_EMAIL_SECONDE_ADRESSE : absent',
        'MAIL_MAILER : smtp', 'MAIL_MAILER_AUTH : log', 'MAIL_HOST : présent', 'MAIL_PORT : 587', 'MAIL_SCHEME : absent',
        'MAIL_USERNAME : présent', 'MAIL_PASSWORD : présent', 'MAIL_FROM_ADDRESS : présent', 'GARDES_DEMARRAGE_AUTH : faux',
        'ENVOI_REEL_ACTIF : faux', 'compte du CRM à l\'adresse du destinataire : oui', 'services d\'accord : oui',
    ]) . "\n");

    $d = arwServeur(ARW_PRET, '', '', null);
    expect(arwDistant($d, 'etat')->getOutput())->toContain("compte du CRM à l'adresse du destinataire : non\n");
});

it('à blanc : dit ce qui changerait et ce qui manque, n’écrit rien', function () {
    $d = arwServeur(ARW_BASE);
    $p = arwDistant($d, 'a-blanc', ['V_DEST' => ARW_DEST] + ARW_VIDES);
    arwPropre($p, $d);
    arwSans($d);

    expect($p->getExitCode())->toBe(0, $p->getOutput())
        ->and($p->getOutput())->toContain("à blanc : ALERTES_EMAIL_DESTINATAIRE : changerait\n")->toContain("à blanc : MAIL_MAILER -> smtp\n")
        ->toContain("manque : MAIL_HOST\n")->toContain("manque : MAIL_PASSWORD\n")->toEndWith("à blanc : rien n'est écrit ni redémarré\n");
});

it('poser : tout est écrit sous le verrou, relu par les services, le lien magique garde son transport', function () {
    $d = arwServeur(ARW_BASE . 'AUTRE=1'); // sans retour à la ligne final
    $p = arwDistant($d, 'poser', ARW_SECRETS);
    arwPropre($p, $d);
    $env = (string) file_get_contents($d . '/.env');

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->toEndWith("réglages : posés\n")
        ->and($env)->toContain("AUTRE=1\n")->toContain("MAIL_MAILER=smtp\n")->toContain("MAIL_MAILER_AUTH=log\n")->not->toContain('MAIL_MAILER=log')
        ->toContain("MAIL_PASSWORD='" . ARW_JETON . "'\n")->toContain("ALERTES_EMAIL_DESTINATAIRE='" . ARW_DEST . "'\n")
        ->not->toContain('ALERTES_CONSOLE_EMAIL_ACTIVES')->not->toContain('MAIL_SCHEME')
        ->and(file_get_contents($d . '/charge'))->toBe($env)
        ->and((string) file_get_contents($d . '/appels'))->toMatch('/verrou\n.*arret axion-crm-horizon axion-crm-scheduler\n.*compose up -d --no-build --no-deps api horizon scheduler\ndesarme\n.*compose restart caddy\n.*ports axion-crm-pro\n$/s');

    // Rejoué : rien à changer, rien de redémarré.
    unlink($d . '/appels');
    $p = arwDistant($d, 'poser', ARW_SECRETS);
    expect($p->getExitCode())->toBe(0)->and($p->getOutput())->toEndWith("rien à changer\n")->and((string) file_get_contents($d . '/appels'))->not->toMatch('/verrou|compose up/');
});

it('poser : un secret absent laisse la valeur du serveur', function () {
    $d = arwServeur(ARW_PRET);
    $p = arwDistant($d, 'poser', ['V_SECONDE' => ARW_SECONDE] + ARW_VIDES);
    arwPropre($p, $d);

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and(file_get_contents($d . '/.env'))->toBe(ARW_PRET . "ALERTES_EMAIL_SECONDE_ADRESSE='" . ARW_SECONDE . "'\n");
});

it('lien magique sans réglage propre (ligne absente ou vide) : son transport est figé à sa valeur', function (string $env) {
    $d = arwServeur($env);
    $p = arwDistant($d, 'poser', ARW_SECRETS);

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->toContain("lien magique et invitation : transport inchangé\n")
        ->and(preg_match_all('/^MAIL_MAILER_AUTH=.*$/m', (string) file_get_contents($d . '/.env'), $m))->toBe(1)->and($m[0][0])->toBe('MAIL_MAILER_AUTH=log');
})->with([["MAIL_MAILER=log\n"], ["MAIL_MAILER=log\nMAIL_MAILER_AUTH=\n"], ["APP_NAME=essai\n"]]);

it('règle failover : garde de démarrage allumée et lien magique en smtp', function () {
    $d = arwServeur("GARDES_DEMARRAGE_AUTH=true\nMAIL_MAILER=log\nMAIL_MAILER_AUTH=smtp\n");
    $p = arwDistant($d, 'poser', ARW_SECRETS);

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and(file_get_contents($d . '/.env'))->toContain("MAIL_MAILER=failover\n")->toContain("MAIL_MAILER_AUTH=smtp\n");

    // Sans la garde aussi : l'allumer plus tard ne doit pas empêcher le CRM de démarrer.
    $d = arwServeur("MAIL_MAILER=log\nMAIL_MAILER_AUTH=smtp\n");
    arwDistant($d, 'poser', ARW_SECRETS);
    expect(file_get_contents($d . '/.env'))->toContain("MAIL_MAILER=failover\n");

    // Lien magique au journal : smtp.
    $d = arwServeur("GARDES_DEMARRAGE_AUTH=true\nMAIL_MAILER=log\nMAIL_MAILER_AUTH=log\n");
    arwDistant($d, 'poser', ARW_SECRETS);
    expect(file_get_contents($d . '/.env'))->toContain("MAIL_MAILER=smtp\n");
});

it('poser : chaque refus laisse le fichier intact', function (string $env, array $secrets, string $dit) {
    $d = arwServeur($env);
    $p = arwDistant($d, 'poser', $secrets);
    arwPropre($p, $d);
    arwSans($d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toContain($dit);
})->with([
    'envoi réel allumé' => [ARW_BASE . "ENVOI_REEL_ACTIF=true\n", ARW_SECRETS, "refusé : envoi réel allumé\n"],
    'rien nulle part' => [ARW_BASE, ARW_VIDES, "manque : ALERTES_EMAIL_DESTINATAIRE\n"],
    'jeton manquant' => [ARW_BASE, ['V_JETON' => ''] + ARW_SECRETS, "manque : MAIL_PASSWORD\nrefusé : ensemble incomplet\n"],
    'expéditeur manquant' => [ARW_BASE, ['V_EXPEDITEUR' => ''] + ARW_SECRETS, "manque : MAIL_FROM_ADDRESS\n"],
    'port 465 sans smtps' => [ARW_BASE, ['V_PORT' => '465'] + ARW_SECRETS, "manque : MAIL_SCHEME\n"],
    'MAIL_URL posé' => [ARW_BASE . "MAIL_URL=smtp://autre.example.test\n", ARW_SECRETS, "refusé : MAIL_URL présent\n"],
    'serveur du lien magique remplacé' => [ARW_LIEN, ['V_DEST' => ARW_DEST, 'V_HOTE' => ARW_HOTE] + ARW_VIDES, "à garder : MAIL_HOST\nrefusé : le lien magique passe par le même serveur de courriel\n"],
    'jeton du lien magique remplacé' => [ARW_LIEN, ['V_DEST' => ARW_DEST, 'V_JETON' => ARW_JETON] + ARW_VIDES, "à garder : MAIL_PASSWORD\n"],
    'expéditeur du lien magique remplacé' => [ARW_LIEN, ['V_DEST' => ARW_DEST, 'V_EXPEDITEUR' => ARW_FROM] + ARW_VIDES, "à garder : MAIL_FROM_ADDRESS\n"],
    'chiffrement ajouté au lien magique' => [ARW_LIEN, ['V_DEST' => ARW_DEST, 'V_SCHEME' => 'smtps'] + ARW_VIDES, "à garder : MAIL_SCHEME\n"],
]);

it('envoi réel allumé au fichier seulement, pas encore relu : refusé, la pose l’activerait', function () {
    $d = arwServeur(ARW_BASE);
    file_put_contents($d . '/.env', ARW_BASE . "ENVOI_REEL_ACTIF=true\n");
    $p = arwDistant($d, 'poser', ARW_SECRETS);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toContain("refusé : envoi réel allumé\n")
        ->and((string) file_get_contents($d . '/appels'))->not->toMatch('/verrou|compose up/');
});

it('réglage écrit au fichier mais pas encore chargé : poser et allumer refusés, rien de relancé', function (string $action, string $ligne, string $nom) {
    $d = arwServeur(ARW_PRET);
    file_put_contents($d . '/.env', ARW_PRET . $ligne . "\n");
    $p = arwDistant($d, $action, $action === 'poser' ? ['V_SECONDE' => ARW_SECONDE] + ARW_VIDES : ARW_VIDES);
    arwPropre($p, $d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toContain("pas encore chargé : {$nom}\n")->toContain("refusé : fichier de réglages en avance sur les services\n")
        ->and(file_get_contents($d . '/.env'))->toBe(ARW_PRET . $ligne . "\n")->and((string) file_get_contents($d . '/appels'))->not->toMatch('/verrou|compose up/');
})->with([
    ['allumer', 'ENVOI_REEL_ACTIF=true', 'ENVOI_REEL_ACTIF'], ['allumer', 'ENVOI_REEL_ACTIF: "yes" # note', 'ENVOI_REEL_ACTIF'],
    ['allumer', 'GARDES_DEMARRAGE_AUTH=true', 'GARDES_DEMARRAGE_AUTH'], ['poser', 'GARDES_DEMARRAGE_AUTH=1', 'GARDES_DEMARRAGE_AUTH'],
    ['poser', "MAIL_MAILER_AUTH='smtp'", 'MAIL_MAILER_AUTH'], ['allumer', 'MAIL_MAILER=log', 'MAIL_MAILER'],
]);

it('réglages écrits autrement mais déjà chargés : rien ne bloque', function () {
    $d = arwServeur(ARW_PRET . "GARDES_DEMARRAGE_AUTH=false\nENVOI_REEL_ACTIF=false\n");
    file_put_contents($d . '/.env', str_replace(['MAIL_MAILER=smtp', 'AUTH=false', 'ACTIF=false'], ["MAIL_MAILER='smtp'", 'AUTH="0"', 'ACTIF=off # coupé'], (string) file_get_contents($d . '/.env')));

    expect(arwDistant($d, 'allumer')->getOutput())->toBe("alertes : allumées\n");
});

it('éteindre ne charge jamais au passage un réglage en attente : écrit, services non relancés', function (string $ligne, string $nom) {
    $d = arwServeur(ARW_PRET . "ALERTES_CONSOLE_EMAIL_ACTIVES=true\n");
    file_put_contents($d . '/.env', $ligne . "\n", FILE_APPEND);
    $p = arwDistant($d, 'eteindre');
    arwPropre($p, $d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toBe("pas encore chargé : {$nom}\nfermeture écrite, services À VÉRIFIER\n")
        ->and(file_get_contents($d . '/.env'))->toContain("ALERTES_CONSOLE_EMAIL_ACTIVES=false\n")
        ->and((string) file_get_contents($d . '/appels'))->not->toMatch('/arret|compose up/');
})->with([['ENVOI_REEL_ACTIF=true', 'ENVOI_REEL_ACTIF'], ['GARDES_DEMARRAGE_AUTH=true', 'GARDES_DEMARRAGE_AUTH']]);

it('lien magique en smtp sans serveur posé : la pose le ferait partir, c’est dit', function (string $action) {
    $d = arwServeur("MAIL_MAILER=log\nMAIL_MAILER_AUTH=smtp\n");
    $dit = "lien magique et invitation : partiront par ce serveur de courriel\n";

    expect(arwDistant($d, $action, ARW_SECRETS)->getOutput())->toContain($dit);
    expect(arwDistant(arwServeur(ARW_BASE), $action, ARW_SECRETS)->getOutput())->not->toContain($dit);
})->with(['a-blanc', 'poser']);

it('service illisible : poser et allumer refusés', function (string $action) {
    $d = arwServeur(ARW_PRET, 'illisible');
    $p = arwDistant($d, $action, $action === 'poser' ? ARW_SECRETS : ARW_VIDES);
    arwSans($d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toContain("refusé : un service est illisible\n");
})->with(['poser', 'allumer', 'etat']);

it('services qui ne relisent pas : le fichier revient à l’identique', function (string $panne, string $fin) {
    $d = arwServeur(ARW_BASE . 'AUTRE=1', $panne);
    chmod($d . '/.env', 0640);
    $p = arwDistant($d, 'poser', ARW_SECRETS);
    arwPropre($p, $d);
    clearstatcache();

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith("retour arrière : {$fin}\n")
        ->and(file_get_contents($d . '/.env'))->toBe(ARW_BASE . 'AUTRE=1')->and(fileperms($d . '/.env') & 0777)->toBe(0640);
})->with([['monte', 'fait'], ['toujours', 'À VÉRIFIER']]);

it('allumer : refusé tant que les alertes ne peuvent pas partir ; sinon écrit vrai', function () {
    $d = arwServeur(ARW_BASE . 'ALERTES_EMAIL_DESTINATAIRE=' . ARW_DEST . "\n");
    $p = arwDistant($d, 'allumer');
    arwSans($d);
    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toContain("manque : MAIL_MAILER\n")->toContain("refusé : ensemble incomplet\n");

    $d = arwServeur(ARW_PRET);
    $p = arwDistant($d, 'allumer');
    arwPropre($p, $d);
    expect($p->getExitCode())->toBe(0, $p->getOutput())->and(file_get_contents($d . '/.env'))->toBe(ARW_PRET . "ALERTES_CONSOLE_EMAIL_ACTIVES=true\n")
        ->and($p->getOutput())->toBe("alertes : allumées\n")
        ->and(arwDistant($d, 'eteindre')->getOutput())->toBe("alertes : éteintes\n");
});

it('éteindre marche toujours, même services illisibles, et ne se défait jamais', function (string $panne, int $code) {
    $d = arwServeur(ARW_BASE . "ENVOI_REEL_ACTIF=true\nALERTES_CONSOLE_EMAIL_ACTIVES=true\n", $panne);
    file_put_contents($d . '/infra/scripts/arret-propre-files.sh', "verrouiller_mise_en_ligne() { return 1; }\narreter_files_avant_maj() { return 1; }\ndesarmer_relance_files() { :; }\n");
    $p = arwDistant($d, 'eteindre');
    arwPropre($p, $d);

    expect($p->getExitCode())->toBe($code, $p->getOutput())->and(file_get_contents($d . '/.env'))->toContain("ALERTES_CONSOLE_EMAIL_ACTIVES=false\n")->not->toContain('ACTIVES=true');
})->with([['', 0], ['illisible', 1], ['toujours', 1]]);

it('essai : un seul lancement, résultat en mots fermés, réglage manquant nommé', function (string $env, string $sortie, int $code, string $attendu, ?string $compte = ARW_DEST) {
    $d = arwServeur($env, '', $sortie, $compte);
    $p = arwDistant($d, 'essai');
    arwPropre($p, $d);

    expect($p->getExitCode())->toBe($code, $p->getOutput())->and($p->getOutput())->toBe($attendu)
        ->and(substr_count((string) file_get_contents($d . '/appels'), 'artisan envoi:alerte-essai'))->toBe(1)
        ->and(file_get_contents($d . '/.env'))->toBe($env);
})->with([
    'tout arrive' => [ARW_PRET, "Cloche : écrite.\nCourriel : remis au serveur de courriel. Vérifiez.\n", 0, "cloche : écrite\ncourriel : remis\n"],
    'éteintes' => [ARW_PRET, "Alertes éteintes : posez.\n", 1, "cloche : non écrite\ncourriel : non remis\nmanque : ALERTES_CONSOLE_EMAIL_ACTIVES\n"],
    'sans destinataire' => [ARW_BASE, "Aucun destinataire : posez.\n", 1, "cloche : non écrite\ncourriel : non remis\nmanque : ALERTES_EMAIL_DESTINATAIRE\n"],
    'sans compte' => [ARW_PRET, "Cloche : RIEN d’écrit (…).\nCourriel : remis au serveur de courriel.\n", 1, "cloche : non écrite\ncourriel : remis\nmanque : compte du CRM à l'adresse du destinataire\n", null],
    'transport au journal' => [ARW_BASE . 'ALERTES_EMAIL_DESTINATAIRE=' . ARW_DEST . "\n", "Cloche : écrite.\nCourriel : NON PARTI, " . ARW_DEST . "\n", 1, "cloche : écrite\ncourriel : non remis\nmanque : MAIL_MAILER\nmanque : MAIL_HOST\nmanque : MAIL_PORT\nmanque : MAIL_USERNAME\nmanque : MAIL_PASSWORD\nmanque : MAIL_FROM_ADDRESS\n"],
    'refus du serveur de courriel' => [ARW_PRET, "Cloche : écrite.\nCourriel : NON PARTI, x\n", 1, "cloche : écrite\ncourriel : non remis\nà vérifier : identifiant, jeton et expéditeur chez le service de courriel\n"],
]);

it('essai : les phrases reconnues sont celles de la commande', function () {
    $commande = (string) file_get_contents(app_path('Console/Commands/EnvoiAlerteEssai.php'));
    foreach (['Alertes éteintes', 'Aucun destinataire', 'Cloche : écrite', 'Cloche : RIEN', 'Courriel : remis', 'Courriel : NON PARTI'] as $phrase) {
        expect($commande)->toContain($phrase)->and(arwSource())->toContain($phrase);
    }
});

it('aucun courriel de prospection ne passe par ces réglages : seuls ces fichiers envoient par le courriel de l’application', function () {
    $trouves = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $f) {
        if (preg_match('/\bMail::(to|mailer|send|raw|queue|later|html|plain|bcc|cc)\b|->notify\(|Notification::send|MailMessage/', (string) file_get_contents($f->getPathname())) === 1) {
            $trouves[] = str_replace(app_path() . '/', '', $f->getPathname());
        }
    }
    sort($trouves);

    expect($trouves)->toBe([
        'Http/Controllers/Api/Auth/PasswordResetController.php', 'Http/Controllers/Api/UsersController.php',
        'Services/Auth/CodeCourriel/CanalCodeConnexionCourriel.php', 'Services/Auth/CourrielsAuthentification.php', 'Services/Auth/MagicLinkService.php', 'Socle/Alertes/CanalEmail.php',
    ]);
});
