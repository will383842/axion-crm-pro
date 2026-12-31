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

const LPW_REGLAGES = ['CRM_NE_PAS_DEMARCHER_ENABLED', 'CRM_ESPACE_APPORTEUR_MODE', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'CRM_PARTNERS_SITE_ROUTES'];
const LPW_CLES = 'annuaire:q7Rk2mVx9TbL4nZp8WcJ5hYd3FsG6aUe';
const LPW_HMAC = 'valeur-fictive-jamais-affichee-0123456789';
const LPW_SITE = 'site:Zt4Kp9Wm2Xr7Bn5Vq8Ld3Hs6Jf1Gc0Ya';
// Les trois réglages que cet outil ne doit jamais réécrire : gardés à l'octet près.
const LPW_INTOUCHABLES = "CRM_OPT_OUT_PHONE_HMAC_KEY=fictive-telephone-0123456789abcdefgh\nCRM_PARTNERS_SITE_SECRETS=" . LPW_SITE . "\nCRM_RESEAU_SECRET=fictive-reseau-0123456789\n";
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
function lpwJouer(int $etape, array $env, string $dossier = '/tmp'): Process
{
    $p = new Process(['bash', '-e', '-c', lpwJob()['steps'][$etape]['run']], $dossier, $env + lpwJob()['env'] + ['PATH' => $dossier . ':/usr/bin:/bin', 'HOST' => 'hote.example.invalid', 'USER' => 'compte']);
    $p->setTimeout(120);
    $p->run();

    return $p;
}

/**
 * Faux serveur : chaque service garde l'environnement de sa dernière création (`charge`), comme un vrai conteneur.
 *
 * @param  string  $panne  '' ; « monte » : `compose up` échoue tant que le fichier diffère de celui du départ ; « toujours » : il échoue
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
    file_put_contents($d . '/ssh', "#!/bin/bash\necho 'Warning: added hote.example.invalid' >&2\nwhile [ \"\$1\" != bash ]; do shift; done\nprintf '%s\\n' \"\$@\" > arguments\nexec \"\$@\"\n");
    [$php, $app] = [PHP_BINARY, base_path()];
    file_put_contents($d . '/docker', <<<SH
        #!/bin/bash
        echo 'progression' >&2
        echo "docker \$*" >> '{$d}/appels'
        case "\$*" in
          *"compose up"*"api horizon scheduler") [ '{$panne}' != toujours ] && { [ '{$panne}' != monte ] || cmp -s '{$d}/.env' '{$d}/depart'; } || { echo 'erreur /opt/chemin'; exit 1; }; cp '{$d}/.env' '{$d}/charge' ;;
          *" php artisan crm:ne-pas-demarcher:compter") printf '%s\\n' 'espace commercial : lignes reçues : 12' 'espace commercial : dernière réception : 2026-03-04' 'autre espace 1 : entreprises distinctes : 0' 'fuite 123456782' ;;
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
    $secrets = implode('|', array_map(fn (string $s) => preg_quote($s, '/'), [LPW_HMAC, explode(':', LPW_CLES)[1], explode(':', LPW_SITE)[1], 'fictive-']));
    expect($p->getErrorOutput())->toBe('')->and($p->getOutput())->not->toMatch('/' . $secrets . '|123456782|fuite|\/opt|hote\.example/')
        ->and((string) file_get_contents($dossier . '/arguments'))->not->toMatch('/' . $secrets . '/')
        ->and((string) file_get_contents($dossier . '/.env'))->toContain(LPW_INTOUCHABLES)
        ->and(glob($dossier . '/.env.*'))->toBe([]);
}

it('à la main, à blanc par défaut, listes fermées, même verrou d\'exécution que les interrupteurs', function () {
    $wf = (array) Yaml::parse(lpwSource());
    $on = $wf['on'] ?? $wf[1];
    $entrees = $on['workflow_dispatch']['inputs'];
    $modele = (array) Yaml::parse((string) file_get_contents(base_path('../.github/workflows/collecte-reglages.yml')));

    expect(array_keys($on))->toBe(['workflow_dispatch'])->and(array_keys($entrees))->toBe(['action', 'reglage', 'valeur', 'confirmation'])
        ->and($entrees['action']['options'])->toBe(['a-blanc', 'compter', 'poser'])->and($entrees['action']['default'])->toBe('a-blanc')
        ->and($entrees['reglage']['options'])->toBe(['aucun', ...LPW_REGLAGES])->and($entrees['reglage']['default'])->toBe('aucun')
        ->and($entrees['valeur']['options'])->toBe(['aucune', 'true', 'false', 'essai', 'actif', 'off', ...ConfigurationCanalPartners::ROUTES])
        ->and(explode(' ', lpwJob()['env']['ROUTES']))->toBe(ConfigurationCanalPartners::ROUTES)
        ->and($wf['permissions'])->toBe(['contents' => 'read'])
        ->and($wf['concurrency'])->toBe(['group' => 'liaison-reglages', 'cancel-in-progress' => false])
        ->and(lpwJob()['steps'][1])->toBe($modele['jobs']['reglages']['steps'][1]);
});

it('n\'insère rien dans un script ; le secret des clés n\'est lu que pour le poser ; aucun envoi réel ni purge', function () {
    foreach (lpwJob()['steps'] as $etape) {
        expect($etape['run'] ?? '')->not->toContain('${{');
    }
    preg_match_all('/secrets\.([A-Z_]+)/', lpwSource(), $m);

    expect(array_values(array_unique($m[1])))->toBe(['HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS'])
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
    ['poser', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'aucune', 'OUI', 0], ['a-blanc', 'CRM_PARTNERS_SITE_ROUTES', 'reseau-complement-entreprise', '', 0],
    ['a-blanc', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', '', 1, 'refs/heads/autre'],
    ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', '', 1], ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', 'oui', 1],
    ['poser', 'ENVOI_REEL_ACTIF', 'true', 'OUI', 1], ['poser', 'CRM_PURGE_ENABLED', 'true', 'OUI', 1], ['poser', 'CRM_PARTNERS_SITE_SECRETS', 'aucune', 'OUI', 1],
    ['poser', 'CRM_OPT_OUT_PHONE_HMAC_KEY', 'aucune', 'OUI', 1], ['poser', 'CRM_RESEAU_SECRET', 'aucune', 'OUI', 1], ['poser', 'CRM_PARTNERS_MODE', 'actif', 'OUI', 1],
    ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'essai', 'OUI', 1], ['poser', 'CRM_ESPACE_APPORTEUR_MODE', 'true', 'OUI', 1],
    ['poser', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'true', 'OUI', 1], ['poser', 'CRM_PARTNERS_SITE_ROUTES', 'intrus', 'OUI', 1],
    ['poser', 'CRM_PARTNERS_SITE_ROUTES', 'ping,ping', 'OUI', 1], ['poser', 'aucun', 'aucune', 'OUI', 1], ['compter', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', 'OUI', 1],
    ['detruire', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'true', 'OUI', 1], ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED; id', 'true', 'OUI', 1], ['poser', '$(intrus)', 'true', 'OUI', 1],
    ['poser', 'CRM_NE_PAS_DEMARCHER_ENABLED', "true\nintrus", 'OUI', 1],
]);

it('compter : seuls les nombres et les dates passent, rien n\'est changé', function () {
    $d = lpwServeur(LPW_ENV);
    $p = lpwDistant($d, 'compter', 'aucun');
    lpwPropre($p, $d);

    expect($p->getExitCode())->toBe(0)->and($p->getOutput())->toBe("espace commercial : lignes reçues : 12\nespace commercial : dernière réception : 2026-03-04\nautre espace 1 : entreprises distinctes : 0\n")
        ->and(file_get_contents($d . '/appels'))->not->toContain('compose up');
});

it('à blanc : dit ce qui changerait, n\'écrit ni ne redémarre rien', function (string $reglage, string $valeur, string $cles, string $dit) {
    $d = lpwServeur(LPW_ENV);
    $p = lpwDistant($d, 'a-blanc', $reglage, $valeur, $cles);
    lpwPropre($p, $d);

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->toEndWith($dit . "à blanc : rien n'est écrit ni redémarré\n")
        ->and(file_get_contents($d . '/.env'))->toBe(LPW_ENV)->and(file_get_contents($d . '/appels'))->not->toMatch('/verrou|arret|compose up/');
})->with([
    ['CRM_NE_PAS_DEMARCHER_ENABLED', 'true', '', "à blanc : CRM_NE_PAS_DEMARCHER_ENABLED : false -> true\n"],
    ['CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS', 'aucune', LPW_CLES, "à blanc : CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS : absent -> clés du secret GitHub\n"],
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
