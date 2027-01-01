<?php

/**
 * GARDE DU WORKFLOW `liaison-pose.yml` — même modèle que `LiaisonReglagesWorkflowTest` : à la main, depuis main, à blanc par défaut, liste
 * fermée de réglages, refus avant toute connexion, aucune valeur secrète au journal. Les scripts sont JOUÉS : un faux `ssh`, un faux
 * `docker`, un faux `.env` ; la lecture PHP, elle, démarre la VRAIE application avec ce faux `.env`. Valeurs inventées.
 */

use App\Support\Partners\ConfigurationCanalPartners;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const LPW_REGLAGES = ['CRM_NE_PAS_DEMARCHER_ENABLED', 'CRM_ESPACE_APPORTEUR_MODE', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'CRM_ESPACE_APPORTEUR_KID_ESSAI', 'CRM_PARTNERS_SITE_ROUTES', 'CRM_PARTNERS_MODE'];
const LPW_CLES = 'annuaire:q7Rk2mVx9TbL4nZp8WcJ5hYd3FsG6aUe';
const LPW_CLES_2 = LPW_CLES . ',annuaire-essai:Hn6Yt3Rb8Kq2Vw7Mz4Xc9Lp5Dg1Js0Fe';
const LPW_SERVEUR = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
const LPW_HMAC = 'valeur-fictive-jamais-affichee-0123456789';
const LPW_SITE = 'site:Zt4Kp9Wm2Xr7Bn5Vq8Ld3Hs6Jf1Gc0Ya';
// Les trois réglages que cet outil ne doit jamais réécrire : gardés à l'octet près.
const LPW_INTOUCHABLES = "CRM_OPT_OUT_PHONE_HMAC_KEY=fictive-telephone-0123456789abcdefgh\nCRM_PARTNERS_SITE_SECRETS=" . LPW_SITE . "\nCRM_RESEAU_SECRET=fictive-reseau\n";
const LPW_ENV = 'SITE_SYNC_HMAC_SECRET=' . LPW_HMAC . "\n" . LPW_INTOUCHABLES;

function lpwSource(): string
{
    return (string) file_get_contents(base_path('../.github/workflows/liaison-pose.yml'));
}

/** @return array<mixed> */
function lpwJob(): array
{
    return ((array) Yaml::parse(lpwSource()))['jobs']['pose'];
}

/** @param array<string, string> $env */
function lpwJouer(int $etape, array $env, string $dossier = ''): Process
{
    $dossier = $dossier ?: lpwServeur('');
    $p = new Process(['bash', '-e', '-c', lpwJob()['steps'][$etape]['run']], $dossier, $env + lpwJob()['env'] + ['PATH' => $dossier . ':/usr/bin:/bin', 'HOST' => 'hote.example.invalid', 'USER' => 'compte', 'CLE_SERVEUR' => LPW_SERVEUR, 'RUNNER_TEMP' => $dossier]);
    $p->setTimeout(120);
    $p->run();

    return $p;
}

/**
 * Faux serveur : chaque service garde l'environnement de sa dernière création (`charge`), comme un vrai conteneur.
 *
 * @param  string  $panne  '' ; « monte » : `compose up` échoue tant que le fichier diffère de celui du départ ; « toujours » : il échoue ;
 *                         « sourd » : il réussit, mais les services gardent l'ancien fichier tant qu'il diffère de celui du départ
 */
function lpwServeur(string $env, string $panne = ''): string
{
    $d = sys_get_temp_dir() . '/lpw-' . bin2hex(random_bytes(4));
    mkdir($d . '/infra/scripts', 0755, true);
    file_put_contents($d . '/.env', $env);
    file_put_contents($d . '/charge', $env);
    file_put_contents($d . '/depart', $env);
    file_put_contents($d . '/infra/scripts/arret-propre-files.sh', "verrouiller_mise_en_ligne() { echo verrou >> appels; }\narreter_files_avant_maj() { echo \"arret \$*\" >> appels; }\ndesarmer_relance_files() { echo desarme >> appels; }\n");
    file_put_contents($d . '/infra/scripts/verifier-ports-publies.sh', "echo \"ports \$1\" >> appels\n");
    file_put_contents($d . '/ssh', "#!/bin/bash\necho 'Warning: added hote.example.invalid' >&2\nprintf '%s ' \"\$@\" > connexion\nwhile [ \"\$1\" != bash ]; do shift; done\nprintf '%s\\n' \"\$@\" > arguments\nexec \"\$@\"\n");
    [$php, $app] = [PHP_BINARY, base_path()];
    file_put_contents($d . '/docker', <<<SH
        #!/bin/bash
        echo 'progression' >&2
        echo "docker \$*" >> '{$d}/appels'
        case "\$*" in
          *"compose up"*"api horizon scheduler") [ '{$panne}' != toujours ] && { [ '{$panne}' != monte ] || cmp -s '{$d}/.env' '{$d}/depart'; } || { echo 'erreur /opt/chemin'; exit 1; }; [ '{$panne}' = sourd ] && ! cmp -s '{$d}/.env' '{$d}/depart' || cp '{$d}/.env' '{$d}/charge' ;;
          *" php")
            cd '{$app}'; mapfile -t reglages < <(grep '^[A-Z]' '{$d}/charge')
            exec env -i PATH=/usr/bin:/bin APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= "\${reglages[@]}" '{$php}' ;;
        esac
        SH);
    chmod($d . '/ssh', 0755);
    chmod($d . '/docker', 0755);

    return $d;
}

function lpwDistant(string $dossier, string $action, string $reglage, string $valeur = 'aucune', string $cles = ''): Process
{
    return lpwJouer(2, ['ACTION' => $action, 'REGLAGE' => $reglage, 'VALEUR' => $valeur, 'CLES' => $cles, 'PROJET' => $dossier, 'PAUSE' => '0'], $dossier);
}

/** Rien de secret ni de brut au journal ni en argument, les réglages intouchables intacts, aucune copie laissée. */
function lpwPropre(Process $p, string $dossier): void
{
    $secrets = implode('|', array_map(fn (string $s) => preg_quote($s, '/'), [LPW_HMAC, explode(':', LPW_CLES)[1], explode(':', LPW_CLES_2)[2], explode(':', LPW_SITE)[1], 'fictive-']));
    expect($p->getErrorOutput())->toBe('')->and($p->getOutput())->not->toMatch('/' . $secrets . '|123456782|fuite|\/opt|hote\.example/')
        ->and((string) file_get_contents($dossier . '/arguments'))->not->toMatch('/' . $secrets . '/')
        ->and((string) file_get_contents($dossier . '/.env'))->toContain(LPW_INTOUCHABLES)
        ->and(glob($dossier . '/.env.*'))->toBe([]);
}

it('à la main, à blanc par défaut, listes fermées, même verrou d\'exécution que les interrupteurs', function () {
    $wf = (array) Yaml::parse(lpwSource());
    $on = $wf['on'] ?? $wf[1];
    $entrees = $on['workflow_dispatch']['inputs'];
    $modele = (array) Yaml::parse((string) file_get_contents(base_path('../.github/workflows/mesure-adresses-generales.yml')));

    expect(array_keys($on))->toBe(['workflow_dispatch'])->and(array_keys($entrees))->toBe(['action', 'reglage', 'valeur', 'confirmation'])
        ->and($entrees['action']['options'])->toBe(['a-blanc', 'compter', 'poser'])->and($entrees['action']['default'])->toBe('a-blanc')
        ->and($entrees['reglage']['options'])->toBe(['aucun', ...LPW_REGLAGES])->and($entrees['reglage']['default'])->toBe('aucun')
        ->and($entrees['valeur']['options'])->toBe(['aucune', 'true', 'false', 'essai', 'actif', 'off', 'cle-1', 'cle-2', 'retirer', ...ConfigurationCanalPartners::ROUTES])
        ->and(explode(' ', lpwJob()['env']['ROUTES']))->toBe(ConfigurationCanalPartners::ROUTES)
        ->and($wf['permissions'])->toBe(['contents' => 'read'])
        ->and($wf['concurrency'])->toBe(['group' => 'liaison-reglages', 'cancel-in-progress' => false])
        ->and(lpwJob()['steps'][1])->toBe($modele['jobs']['mesure']['steps'][1])
        ->and(lpwJob()['steps'][2]['if'])->toBe("\${{ inputs.action != 'compter' }}");
});

it('n\'insère rien dans un script ; le secret des clés n\'est lu que pour le poser ; aucun envoi réel ni purge', function () {
    foreach (lpwJob()['steps'] as $etape) {
        expect($etape['run'] ?? '')->not->toContain('${{');
    }
    preg_match_all('/secrets\.([A-Z_]+)/', lpwSource(), $m);

    expect(array_values(array_unique($m[1])))->toBe(['HETZNER_HOST_KEY', 'HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS'])
        ->and(lpwJob()['steps'][2]['env']['CLES'])->toBe("\${{ inputs.reglage == 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS' && secrets.CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS || '' }}")
        ->and(lpwSource())->not->toMatch('/ENVOI_REEL_ACTIF|CRM_PURGE_ENABLED|CRM_OPT_OUT_PHONE_HMAC_KEY=|CRM_PARTNERS_SITE_SECRETS=|CRM_RESEAU_SECRET/');
});

it('refuse avant la connexion : hors de main, sans OUI exact, réglage ou valeur hors liste', function (string $action, string $reglage, string $valeur, string $oui, int $code, string $ref = 'refs/heads/main') {
    $p = lpwJouer(0, ['ACTION' => $action, 'REGLAGE' => $reglage, 'VALEUR' => $valeur, 'CONFIRMATION' => $oui, 'REF' => $ref]);

    expect($p->getExitCode())->toBe($code, $p->getOutput())->and($p->getOutput())->not->toContain('intrus');
    if ($code === 1 && $oui === 'OUI' && $ref === 'refs/heads/main') { // l'étape distante refuse aussi, sans appeler ssh
        $d = lpwServeur(LPW_ENV);
        expect(lpwDistant($d, $action, $reglage, $valeur)->getExitCode())->toBe(1)->and(file_exists($d . '/appels'))->toBeFalse()
            ->and(file_get_contents($d . '/.env'))->toBe(LPW_ENV);
    }
})->with([
    ['a-blanc', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', '', 0], ['poser', 'CRM_ESPACE_APPORTEUR_MODE', 'essai', 'OUI', 0], ['compter', 'aucun', 'aucune', '', 0],
    ['poser', 'CRM_ESPACE_APPORTEUR_KID_ESSAI', 'cle-2', 'OUI', 0], ['poser', 'CRM_ESPACE_APPORTEUR_KID_ESSAI', 'retirer', 'OUI', 0],
    ['poser', 'CRM_ESPACE_APPORTEUR_KID_ESSAI', 'aucune', 'OUI', 1], ['poser', 'CRM_ESPACE_APPORTEUR_KID_ESSAI', 'cle-3', 'OUI', 1], ['poser', 'CRM_ESPACE_APPORTEUR_KID_ESSAI', "cle-1\nENVOI_REEL_ACTIF=true", 'OUI', 1],
    ['poser', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'aucune', 'OUI', 0], ['a-blanc', 'CRM_PARTNERS_SITE_ROUTES', 'reseau-complement-entreprise', '', 0],
    ['a-blanc', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', '', 1, 'refs/heads/autre'],
    ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', '', 1], ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', 'oui', 1],
    ['poser', 'ENVOI_REEL_ACTIF', 'true', 'OUI', 1], ['poser', 'CRM_PURGE_ENABLED', 'true', 'OUI', 1], ['poser', 'CRM_PARTNERS_SITE_SECRETS', 'aucune', 'OUI', 1],
    ['poser', 'CRM_OPT_OUT_PHONE_HMAC_KEY', 'aucune', 'OUI', 1], ['poser', 'CRM_RESEAU_SECRET', 'aucune', 'OUI', 1],
    ['poser', 'CRM_PARTNERS_MODE', 'essai', 'OUI', 0], ['poser', 'CRM_PARTNERS_MODE', 'actif', 'OUI', 0], ['poser', 'CRM_PARTNERS_MODE', 'off', 'OUI', 0], ['a-blanc', 'CRM_PARTNERS_MODE', 'essai', '', 0],
    ['poser', 'CRM_PARTNERS_MODE', 'actif', '', 1], ['poser', 'CRM_PARTNERS_MODE', 'true', 'OUI', 1], ['poser', 'CRM_PARTNERS_MODE', 'aucune', 'OUI', 1], ['poser', 'CRM_PARTNERS_MODE', "off\nENVOI_REEL_ACTIF=true", 'OUI', 1],
    ['poser', 'CRM_PARTNERS_ENTRANT_SECRETS', 'aucune', 'OUI', 1], ['poser', 'CRM_PARTNERS_KID_ESSAI', 'cle-1', 'OUI', 1],
    ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'essai', 'OUI', 1], ['poser', 'CRM_ESPACE_APPORTEUR_MODE', 'true', 'OUI', 1],
    ['poser', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'true', 'OUI', 1], ['poser', 'CRM_PARTNERS_SITE_ROUTES', 'intrus', 'OUI', 1],
    ['poser', 'CRM_PARTNERS_SITE_ROUTES', 'ping,ping', 'OUI', 1], ['poser', 'aucun', 'aucune', 'OUI', 1], ['compter', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', 'OUI', 1],
    ['detruire', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', 'OUI', 1], ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED; id', 'true', 'OUI', 1], ['poser', '$(intrus)', 'true', 'OUI', 1],
    ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', "true\nintrus", 'OUI', 1], ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', "true\nENVOI_REEL_ACTIF=true", 'OUI', 1],
    ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true ', 'OUI', 1], ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', '"true"', 'OUI', 1], ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true=1', 'OUI', 1],
    ['poser', 'CRM_ESPACE_APPORTEUR_MODE', '$(touch intrus)', 'OUI', 1], ['poser', 'CRM_ESPACE_APPORTEUR_MODE', 'essai; touch intrus', 'OUI', 1], ['poser', 'CRM_PARTNERS_SITE_ROUTES', '*', 'OUI', 1],
    ['poser', "CRM_ESPACE_APPORTEUR_MODE\nENVOI_REEL_ACTIF", 'essai', 'OUI', 1],
]);

it('identité du serveur : clé publique attendue absente ou mal formée, refus avant toute connexion', function (string $cle, int $code) {
    $d = lpwServeur(LPW_ENV);
    $p = lpwJouer(0, ['ACTION' => 'a-blanc', 'REGLAGE' => 'CRM_NE_PAS_DEMARCHER_ENABLED', 'VALEUR' => 'true', 'CONFIRMATION' => '', 'REF' => 'refs/heads/main', 'CLE_SERVEUR' => $cle], $d);

    expect($p->getExitCode())->toBe($code)->and($p->getOutput())->toBe($code === 0 ? '' : "refusé : clé publique du serveur absente ou mal formée (secret GitHub HETZNER_HOST_KEY).\n")
        ->and(is_file($d . '/serveur-connu') ? file_get_contents($d . '/serveur-connu') : '')->toBe($code === 0 ? 'serveur ' . LPW_SERVEUR . "\n" : '');
})->with([
    [LPW_SERVEUR, 0], [LPW_SERVEUR . " compte@machine\n", 0],
    ['', 1], ['ssh-ed25519', 1], ['* ' . LPW_SERVEUR, 1], ['ssh-rsa AAAAB3NzaC1yc2E', 1], [LPW_SERVEUR . "\n* " . LPW_SERVEUR, 1],
]);

it('identité du serveur : les deux connexions n\'acceptent que la clé attendue', function () {
    preg_match_all('/ssh -o [^"]*"[^"]*"/', lpwSource(), $m);
    expect(lpwSource())->not->toMatch('/StrictHostKeyChecking=(no|accept-new)|UserKnownHostsFile=\/dev\/null|ssh-keyscan/')
        ->and(substr_count(lpwSource(), 'ssh -o '))->toBe(2)->and($m[0])->toHaveCount(2);
    foreach ($m[0] as $connexion) {
        expect($connexion)->toBe('ssh -o StrictHostKeyChecking=yes -o HostKeyAlias=serveur -o HostKeyAlgorithms=ssh-ed25519 -o GlobalKnownHostsFile=/dev/null -o UserKnownHostsFile="$RUNNER_TEMP/serveur-connu"');
    }
    // Connexion refusée (ssh rend 255) : dit sans détail, rien de brut. L'entrée est lue d'abord : sans cela, selon l'instant, le shell dit « Broken pipe ».
    $d = lpwServeur(LPW_ENV);
    file_put_contents($d . '/ssh', "#!/bin/bash\ncat > /dev/null\necho 'Host key verification failed hote.example.invalid' >&2\nexit 255\n");
    $p = lpwDistant($d, 'poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true');
    expect($p->getExitCode())->toBe(255)->and($p->getErrorOutput())->toBe('')
        ->and($p->getOutput())->toBe("connexion refusée : serveur injoignable, ou identité différente de celle attendue\n");
});

it('à blanc : dit ce qui changerait, n\'écrit ni ne redémarre rien', function (string $reglage, string $valeur, string $cles, string $dit, string $avant = '') {
    $d = lpwServeur(LPW_ENV . $avant);
    $p = lpwDistant($d, 'a-blanc', $reglage, $valeur, $cles);
    lpwPropre($p, $d);

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->toEndWith($dit . "à blanc : rien n'est écrit ni redémarré\n")
        ->and(file_get_contents($d . '/.env'))->toBe(LPW_ENV . $avant)->and(file_get_contents($d . '/appels'))->not->toMatch('/verrou|arret|compose up/');
})->with([
    ['CRM_NE_PAS_DEMARCHER_ENABLED', 'true', '', "à blanc : CRM_NE_PAS_DEMARCHER_ENABLED : false -> true\n"],
    ['CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'aucune', LPW_CLES, "à blanc : CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS : absent -> clés du secret GitHub\n"],
    ['CRM_ESPACE_APPORTEUR_KID_ESSAI', 'cle-2', '', "à blanc : CRM_ESPACE_APPORTEUR_KID_ESSAI : absent -> cle-2\n", 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=' . LPW_CLES_2 . "\n"],
    ['CRM_PARTNERS_SITE_ROUTES', 'reseau-complement-entreprise', '', "à blanc : CRM_PARTNERS_SITE_ROUTES : reseau-apporteur-synchro -> reseau-apporteur-synchro,reseau-complement-entreprise\n"],
]);

it('poser : une seule ligne écrite sous le verrou, les trois services la relisent, les autres réglages intacts', function (string $reglage, string $valeur, string $cles, string $ligne, string $avant = '') {
    $env = LPW_ENV . $avant . 'AUTRE=1'; // sans retour à la ligne final
    $d = lpwServeur($env);
    $p = lpwDistant($d, 'poser', $reglage, $valeur, $cles);
    lpwPropre($p, $d);
    $reste = (string) preg_replace("/^{$reglage}=.*\n?/m", '', $env . "\n");

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->toEndWith("réglage : {$reglage} : posé\n")
        ->and(file_get_contents($d . '/.env'))->toBe($reste . $ligne . "\n")->and(file_get_contents($d . '/charge'))->toBe($reste . $ligne . "\n")
        ->and((string) file_get_contents($d . '/appels'))->toMatch('/verrou\n.*arret axion-crm-horizon axion-crm-scheduler\n.*compose up -d --no-build --no-deps api horizon scheduler\ndesarme\n.*compose restart caddy\n.*ports axion-crm-pro\n$/s');
})->with([
    ['CRM_NE_PAS_DEMARCHER_ENABLED', 'true', '', 'CRM_NE_PAS_DEMARCHER_ENABLED=true'],
    ['CRM_NE_PAS_DEMARCHER_ENABLED', 'false', '', 'CRM_NE_PAS_DEMARCHER_ENABLED=false', "CRM_NE_PAS_DEMARCHER_ENABLED=true\n"],
    ['CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'aucune', LPW_CLES, 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=' . LPW_CLES],
    ['CRM_ESPACE_APPORTEUR_KID_ESSAI', 'cle-2', '', 'CRM_ESPACE_APPORTEUR_KID_ESSAI=annuaire-essai', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=' . LPW_CLES_2 . "\n"],
    ['CRM_ESPACE_APPORTEUR_KID_ESSAI', 'retirer', '', 'CRM_ESPACE_APPORTEUR_KID_ESSAI=', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=' . LPW_CLES . "\nCRM_ESPACE_APPORTEUR_KID_ESSAI=annuaire\nCRM_ESPACE_APPORTEUR_MODE=essai\n"],
    ['CRM_ESPACE_APPORTEUR_MODE', 'essai', '', 'CRM_ESPACE_APPORTEUR_MODE=essai', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=' . LPW_CLES . "\n"],
    ['CRM_ESPACE_APPORTEUR_MODE', 'off', '', 'CRM_ESPACE_APPORTEUR_MODE=off', "CRM_ESPACE_APPORTEUR_MODE=essai\n"],
    ['CRM_PARTNERS_SITE_ROUTES', 'reseau-complement-entreprise', '', 'CRM_PARTNERS_SITE_ROUTES=ping,reseau-complement-entreprise', "CRM_PARTNERS_SITE_ROUTES=ping\n"],
]);

it('refuse sans rien écrire quand un préalable manque', function (string $env, string $reglage, string $valeur, string $cles, string $dit) {
    $d = lpwServeur($env);
    $p = lpwDistant($d, 'poser', $reglage, $valeur, $cles);
    lpwPropre($p, $d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith("refusé : {$dit}\n")
        ->and(file_get_contents($d . '/.env'))->toBe($env)->and(file_get_contents($d . '/appels'))->not->toMatch('/arret|compose up/');
})->with([
    'signature du site absente' => [LPW_INTOUCHABLES, 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', '', 'secret du canal du site absent'],
    'mode sans clés' => [LPW_ENV, 'CRM_ESPACE_APPORTEUR_MODE', 'essai', '', 'clés de l\'annuaire absentes ou refusées'],
    'actif avant essai' => [LPW_ENV . 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=' . LPW_CLES . "\n", 'CRM_ESPACE_APPORTEUR_MODE', 'actif', '', 'passer d\'abord par essai'],
    'secret déjà utilisé ailleurs' => [LPW_ENV, 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'aucune', 'annuaire:' . LPW_HMAC, 'clés du secret GitHub refusées par l\'application'],
    'identifiant du site' => [LPW_ENV, 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'aucune', 'site:' . 'q7Rk2mVx9TbL4nZp8WcJ5hYd3FsG6aUe', 'clés du secret GitHub refusées par l\'application'],
    'clés neuves sans la clé d\'essai en place' => [LPW_ENV . 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=' . LPW_CLES_2 . "\nCRM_ESPACE_APPORTEUR_KID_ESSAI=annuaire-essai\n", 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'aucune', LPW_CLES, 'clés du secret GitHub refusées par l\'application'],
    'clé d\'essai sans clés' => [LPW_ENV, 'CRM_ESPACE_APPORTEUR_KID_ESSAI', 'cle-1', '', 'clés de l\'annuaire absentes ou refusées'],
    'clé d\'essai inexistante' => [LPW_ENV . 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=' . LPW_CLES . "\n", 'CRM_ESPACE_APPORTEUR_KID_ESSAI', 'cle-2', '', 'aucune clé à ce rang'],
    'clé d\'essai changée canal actif' => [LPW_ENV . 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=' . LPW_CLES_2 . "\nCRM_ESPACE_APPORTEUR_KID_ESSAI=annuaire-essai\nCRM_ESPACE_APPORTEUR_MODE=actif\n", 'CRM_ESPACE_APPORTEUR_KID_ESSAI', 'retirer', '', 'canal actif, repasser d\'abord par essai ou off'],
    'route inconnue déjà posée' => [LPW_ENV . "CRM_PARTNERS_SITE_ROUTES=ping,autre\n", 'CRM_PARTNERS_SITE_ROUTES', 'ping', '', 'routes actuelles illisibles ou inconnues'],
]);

it('secret GitHub absent ou mal formé : refusé avant la connexion, sans rien montrer', function (string $cles, string $dit) {
    $d = lpwServeur(LPW_ENV);
    $p = lpwDistant($d, 'poser', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'aucune', $cles);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toBe("refusé : {$dit}\n")->and(file_exists($d . '/appels'))->toBeFalse();
})->with([
    ['', 'secret GitHub des clés absent'],
    ['annuaire:trop-court', 'secret GitHub des clés mal formé'],
    ["annuaire:q7Rk2mVx9TbL4nZp8WcJ5hYd3FsG6aUe'; id", 'secret GitHub des clés mal formé'],
    ["annuaire:q7Rk2mVx9TbL4nZp8WcJ5hYd3FsG6aUe\nintrus", 'secret GitHub des clés mal formé'],
]);

it('déjà à la valeur demandée : rien n\'est redémarré', function () {
    $d = lpwServeur(LPW_ENV . "CRM_NE_PAS_DEMARCHER_ENABLED=true\n");
    $p = lpwDistant($d, 'poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true');
    lpwPropre($p, $d);

    expect($p->getExitCode())->toBe(0)->and($p->getOutput())->toEndWith("rien à changer\n")->and(file_get_contents($d . '/appels'))->not->toMatch('/verrou|compose up/');
});

it('ouverture en échec : le fichier revient à l\'identique ; fermeture : elle reste écrite', function () {
    $env = LPW_ENV . "CRM_NE_PAS_DEMARCHER_ENABLED=false\n";
    $d = lpwServeur($env, 'monte');
    $p = lpwDistant($d, 'poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true');
    lpwPropre($p, $d);
    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith("retour arrière : fait\n")
        ->and(file_get_contents($d . '/.env'))->toBe($env)->and(file_get_contents($d . '/charge'))->toBe($env);

    $d = lpwServeur(LPW_ENV . "CRM_NE_PAS_DEMARCHER_ENABLED=true\n", 'toujours');
    $p = lpwDistant($d, 'poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'false');
    lpwPropre($p, $d);
    expect($p->getExitCode())->toBe(1)->and(file_get_contents($d . '/.env'))->toBe(LPW_ENV . "CRM_NE_PAS_DEMARCHER_ENABLED=false\n");
});

it('retour à l\'identique : services restés sur l\'ancien réglage, ou qui ne remontent plus', function (string $panne, string $fin) {
    $env = LPW_ENV . 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=' . LPW_CLES . "\nAUTRE=1"; // sans retour à la ligne final
    $d = lpwServeur($env, $panne);
    chmod($d . '/.env', 0640);
    $p = lpwDistant($d, 'poser', 'CRM_ESPACE_APPORTEUR_MODE', 'essai');
    clearstatcache();

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith("retour arrière : {$fin}\n")->and(glob($d . '/.env.*'))->toBe([])
        ->and(file_get_contents($d . '/.env'))->toBe($env)->and(file_get_contents($d . '/charge'))->toBe($env)->and(fileperms($d . '/.env') & 0777)->toBe(0640);
})->with([['sourd', 'fait'], ['toujours', 'À VÉRIFIER']]);

it('les clés ne passent ni en argument, ni dans un fichier, ni sous `set -x`', function () {
    $d = lpwServeur(LPW_ENV);
    // Une trace demandée au serveur ou à l'atelier (SHELLOPTS=xtrace) ne montre rien de plus.
    $p = lpwJouer(2, ['SHELLOPTS' => 'xtrace', 'ACTION' => 'poser', 'REGLAGE' => 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'VALEUR' => 'aucune', 'CLES' => LPW_CLES, 'PROJET' => $d, 'PAUSE' => '0'], $d);
    $secret = explode(':', LPW_CLES)[1];

    expect($p->getExitCode())->toBe(0)->and($p->getOutput() . $p->getErrorOutput())->not->toContain($secret);
    foreach (array_diff((array) glob($d . '/{,.}*', GLOB_BRACE), [$d . '/.env', $d . '/charge']) as $fichier) {
        expect(is_file((string) $fichier) ? (string) file_get_contents((string) $fichier) : '')->not->toContain($secret);
    }
});

// ── Mode du canal Partners : la clé entrante, si elle manque, est fabriquée PAR LE SERVEUR et n'en sort jamais. ──

const LPW_CANAL = 'partners:Bd4Nf7Gh2Jk9Lm5Qs8Tv3Wx6Yz1Ac0Ep';

/** La clé écrite au fichier de réglages, ou '' ; et la preuve qu'elle n'est sortie nulle part. */
function lpwCleDuCanal(Process $p, string $d): string
{
    preg_match('/^CRM_PARTNERS_ENTRANT_SECRETS=(.+)$/m', (string) file_get_contents($d . '/.env'), $m);
    $secret = explode(':', $m[1] ?? ':', 2)[1] ?? '';
    if ($secret === '') {
        return '';
    }
    expect($p->getOutput() . $p->getErrorOutput())->not->toContain($secret)->not->toContain(substr($secret, 0, 16));
    foreach (array_diff((array) glob($d . '/{,.}*', GLOB_BRACE), [$d . '/.env', $d . '/charge', $d . '/depart']) as $fichier) {
        expect(is_file((string) $fichier) ? (string) file_get_contents((string) $fichier) : '')->not->toContain($secret);
    }

    return $m[1];
}

it('canal : essai sans clé entrante en fabrique une, au hasard, admise par l\'application, jamais montrée', function () {
    $cles = [];
    foreach ([0, 1] as $tour) {
        $d = lpwServeur(LPW_ENV);
        $p = lpwDistant($d, 'poser', 'CRM_PARTNERS_MODE', 'essai');
        lpwPropre($p, $d);
        $cles[$tour] = lpwCleDuCanal($p, $d);

        expect($p->getExitCode())->toBe(0, $p->getOutput())
            ->and($p->getOutput())->toContain("clé du canal : fabriquée sur le serveur\n")->toEndWith("réglage : CRM_PARTNERS_MODE : posé\n")
            ->and($cles[$tour])->toMatch('/^partners-[0-9a-f]{8}:[0-9a-f]{64}$/')
            ->and(file_get_contents($d . '/.env'))->toBe(LPW_ENV . 'CRM_PARTNERS_MODE=essai' . "\nCRM_PARTNERS_ENTRANT_SECRETS={$cles[$tour]}\n")
            ->and(file_get_contents($d . '/charge'))->toBe(file_get_contents($d . '/.env'))
            ->and(ConfigurationCanalPartners::lireListe('x', $cles[$tour], true))->toHaveCount(1);
    }
    expect($cles[0])->not->toBe($cles[1]);
});

it('canal : à blanc, ni clé fabriquée ni écriture', function () {
    $d = lpwServeur(LPW_ENV);
    $p = lpwDistant($d, 'a-blanc', 'CRM_PARTNERS_MODE', 'essai');
    lpwPropre($p, $d);

    expect($p->getExitCode())->toBe(0, $p->getOutput())
        ->and($p->getOutput())->toEndWith("clé du canal : à fabriquer sur le serveur\nà blanc : CRM_PARTNERS_MODE : off -> essai\nà blanc : rien n'est écrit ni redémarré\n")
        ->and(file_get_contents($d . '/.env'))->toBe(LPW_ENV)->and(file_get_contents($d . '/appels'))->not->toMatch('/verrou|arret|compose up/');
});

it('canal : une clé entrante déjà posée est gardée telle quelle ; actif passe après essai ; off toujours', function (string $avant, string $mode) {
    $env = LPW_ENV . 'CRM_PARTNERS_ENTRANT_SECRETS=' . LPW_CANAL . "\n" . $avant;
    $d = lpwServeur($env);
    $p = lpwDistant($d, 'poser', 'CRM_PARTNERS_MODE', $mode);
    lpwPropre($p, $d);
    lpwCleDuCanal($p, $d);

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->not->toContain('clé du canal')->toEndWith("réglage : CRM_PARTNERS_MODE : posé\n")
        ->and(file_get_contents($d . '/.env'))->toBe(preg_replace('/^CRM_PARTNERS_MODE=.*\n/m', '', $env) . "CRM_PARTNERS_MODE={$mode}\n");
})->with([['', 'essai'], ["CRM_PARTNERS_MODE=essai\n", 'actif'], ["CRM_PARTNERS_MODE=actif\n", 'essai'], ["CRM_PARTNERS_MODE=essai\n", 'off'], ["CRM_PARTNERS_MODE=actif\n", 'off']]);

it('canal : refuse sans rien écrire', function (string $env, string $mode, string $dit) {
    $d = lpwServeur($env);
    $p = lpwDistant($d, 'poser', 'CRM_PARTNERS_MODE', $mode);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith("refusé : {$dit}\n")->and($p->getErrorOutput())->toBe('')
        ->and(file_get_contents($d . '/.env'))->toBe($env)->and((string) @file_get_contents($d . '/appels'))->not->toMatch('/arret|compose up/');
})->with([
    'actif sans essai' => [LPW_ENV . 'CRM_PARTNERS_ENTRANT_SECRETS=' . LPW_CANAL . "\n", 'actif', 'passer d\'abord par essai'],
    'actif sans clé' => [LPW_ENV, 'actif', 'passer d\'abord par essai'],
    'clé posée que l\'application refuse' => [LPW_ENV . "CRM_PARTNERS_ENTRANT_SECRETS=partners:trop-court\n", 'essai', 'clés du canal partenaires refusées par l\'application'],
    'clé du canal partagée avec le site' => [LPW_ENV . 'CRM_PARTNERS_ENTRANT_SECRETS=' . LPW_SITE . "\n", 'essai', 'clés du canal partenaires refusées par l\'application'],
]);

it('canal : fichier qui porte une clé que les services ne lisent pas, jamais écrasée, guillemets ou non', function (string $cadre) {
    $d = lpwServeur(LPW_ENV);
    file_put_contents($d . '/.env', $env = LPW_ENV . 'CRM_PARTNERS_ENTRANT_SECRETS=' . $cadre . LPW_CANAL . $cadre . "\n"); // posée, services pas encore recréés
    $p = lpwDistant($d, 'poser', 'CRM_PARTNERS_MODE', 'essai');

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith("refusé : clé au fichier de réglages mais pas dans les services\n")
        ->and(file_get_contents($d . '/.env'))->toBe($env);
})->with(['', '"', "'"]);

it('canal : les routes qu\'un réglage ouvre aussitôt au site sont dites, à blanc comme à la pose', function (string $env, string $action, string $reglage, string $valeur, ?string $dit) {
    $d = lpwServeur(LPW_ENV . 'CRM_PARTNERS_ENTRANT_SECRETS=' . LPW_CANAL . "\n" . $env);
    $p = lpwDistant($d, $action, $reglage, $valeur);
    lpwPropre($p, $d);

    expect($p->getExitCode())->toBe(0, $p->getOutput());
    $dit === null
        ? expect($p->getOutput())->not->toContain('ouvert au site')
        : expect($p->getOutput())->toMatch('/^' . preg_quote($dit, '/') . '$/m');
})->with([
    'interrupteurs éteints' => ['', 'a-blanc', 'CRM_PARTNERS_MODE', 'essai', 'ouvert au site dès ce réglage : aucune'],
    'synchro déjà allumée' => ["CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO=true\n", 'a-blanc', 'CRM_PARTNERS_MODE', 'essai', '::warning::ouvert au site dès ce réglage : reseau-apporteur-synchro'],
    'à la pose aussi' => ["CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO=true\n", 'poser', 'CRM_PARTNERS_MODE', 'essai', '::warning::ouvert au site dès ce réglage : reseau-apporteur-synchro'],
    'allumée sans route' => ["CRM_PARTNERS_RESEAU_COMPLEMENT_ENTREPRISE=true\n", 'a-blanc', 'CRM_PARTNERS_MODE', 'essai', 'ouvert au site dès ce réglage : aucune'],
    'route ajoutée, canal ouvert' => ["CRM_PARTNERS_MODE=essai\nCRM_PARTNERS_RESEAU_COMPLEMENT_ENTREPRISE=true\n", 'a-blanc', 'CRM_PARTNERS_SITE_ROUTES', 'reseau-complement-entreprise', '::warning::ouvert au site dès ce réglage : reseau-complement-entreprise'],
    'route ajoutée, canal fermé' => ["CRM_PARTNERS_RESEAU_COMPLEMENT_ENTREPRISE=true\n", 'a-blanc', 'CRM_PARTNERS_SITE_ROUTES', 'reseau-complement-entreprise', null],
    'fermeture' => ["CRM_PARTNERS_MODE=essai\nCRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO=true\n", 'a-blanc', 'CRM_PARTNERS_MODE', 'off', null],
]);

it('canal : les droits du fichier de réglages restent ceux d\'avant, clé fabriquée ou pose défaite', function (string $panne) {
    $d = lpwServeur(LPW_ENV, $panne);
    chmod($d . '/.env', 0600);
    lpwDistant($d, 'poser', 'CRM_PARTNERS_MODE', 'essai');
    clearstatcache();

    expect(fileperms($d . '/.env') & 0777)->toBe(0600);
})->with(['', 'sourd']);

it('canal : ouverture en échec, le fichier revient à l\'identique, clé fabriquée comprise', function (string $panne) {
    $env = LPW_ENV . 'AUTRE=1'; // sans retour à la ligne final
    $d = lpwServeur($env, $panne);
    $p = lpwDistant($d, 'poser', 'CRM_PARTNERS_MODE', 'essai');
    lpwPropre($p, $d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toMatch('/retour arrière : (fait|À VÉRIFIER)\n$/')
        ->and(file_get_contents($d . '/.env'))->toBe($env);
})->with(['sourd', 'monte', 'toujours']);

it('canal : off s\'écrit même quand aucun service n\'est lisible', function () {
    $d = lpwServeur(LPW_ENV . "CRM_PARTNERS_MODE=actif\n"); // actif sans clé : l'application refuse de démarrer
    $p = lpwDistant($d, 'poser', 'CRM_PARTNERS_MODE', 'off');
    lpwPropre($p, $d);

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->toContain("api : CRM_PARTNERS_MODE : illisible\n")->toEndWith("réglage : CRM_PARTNERS_MODE : posé\n")
        ->and(file_get_contents($d . '/.env'))->toBe(LPW_ENV . "CRM_PARTNERS_MODE=off\n");
});
