<?php

/**
 * GARDE DU WORKFLOW `liaison-reglages.yml` — même modèle que `CollecteReglagesWorkflowTest` : à la main, depuis main, `etat` par défaut,
 * un SEUL interrupteur d'une liste fermée, refus avant toute connexion, secrets « présent » ou « absent » seulement. Les scripts sont
 * JOUÉS : un faux `ssh`, un faux `docker`, un faux `.env` ; la lecture PHP, elle, démarre la VRAIE application avec ce faux `.env`.
 */

use App\Support\Partners\ConfigurationCanalPartners;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const LRW_MODIFIABLES = [
    'CRM_INGEST_CANDIDATES_ENABLED', 'CRM_INGEST_PERSONNES_ENABLED', 'CRM_INGEST_DEMANDES_PERSONNE_ENABLED', 'CRM_INGEST_DOSSIER_ENABLED',
    'CRM_INGEST_RESEAU_ENABLED', 'CRM_INGEST_RESEAU_ENRICHISSEMENTS_ENABLED', 'CRM_NE_PAS_DEMARCHER_ENABLED', 'CRM_OUTBOUND_TRANSMISSIONS_ENABLED',
    'CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO', 'CRM_PARTNERS_RESEAU_APPORTEUR_DECLARATION', 'CRM_PARTNERS_RESEAU_APPORTEUR_INDICATEURS',
    'CRM_PARTNERS_RESEAU_APPORTEUR_DEMENTI', 'CRM_PARTNERS_RESEAU_COMPLEMENT_ENTREPRISE', 'CRM_LISTE_TROIS_ANS_ENABLED',
];
const LRW_SECRETS = ['SITE_SYNC_HMAC_SECRET', 'SITE_CRM_WEBHOOK_URL', 'CRM_PARTNERS_ENTRANT_SECRETS', 'CRM_PARTNERS_SORTANT_SECRETS', 'CRM_PARTNERS_SITE_SECRETS', 'CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS'];
const LRW_SECRET = 'valeur-fictive-jamais-affichee';
const LRW_ENV = 'SITE_SYNC_HMAC_SECRET=' . LRW_SECRET . "\nCRM_PARTNERS_SITE_SECRETS=site:" . LRW_SECRET . "\n";
const LRW_CLE = 'CRM_INGEST_RESEAU_ENABLED';

function lrwSource(): string
{
    return (string) file_get_contents(base_path('../.github/workflows/liaison-reglages.yml'));
}

/** @return array<mixed> */
function lrwJob(): array
{
    return ((array) Yaml::parse(lrwSource()))['jobs']['reglages'];
}

/** @param array<string, string> $env */
function lrwJouer(int $etape, array $env, string $dossier = '/tmp'): Process
{
    $p = new Process(['bash', '-e', '-c', lrwJob()['steps'][$etape]['run']], $dossier, $env + lrwJob()['env'] + ['PATH' => $dossier . ':/usr/bin:/bin', 'HOST' => 'hote.example.invalid', 'USER' => 'compte']);
    $p->setTimeout(120);
    $p->run();

    return $p;
}

/**
 * Faux serveur. Chaque service garde l'environnement de sa dernière création (`charge`), comme un vrai conteneur.
 *
 * @param  string  $panne  '' ; « monte » : `compose up` échoue tant que l'interrupteur est écrit allumé ; « toujours » : il échoue ; « sourd » : les services recréés ne sont plus lisibles tant que l'interrupteur est allumé ;
 *                         « verrou » : le secret disparaît pendant l'attente ; « coupure » : la connexion tombe après le premier `compose up` ; « copie » : la remise du fichier échoue
 */
function lrwServeur(string $env, string $panne = ''): string
{
    $d = sys_get_temp_dir() . '/lrw-' . bin2hex(random_bytes(4));
    mkdir($d . '/infra/scripts', 0755, true);
    file_put_contents($d . '/.env', $env);
    copy($d . '/.env', $d . '/charge');
    file_put_contents($d . '/infra/scripts/arret-propre-files.sh', "verrouiller_mise_en_ligne() { echo verrou >> appels; [ '{$panne}' != verrou ] || : > charge; }\narreter_files_avant_maj() { echo \"arret \$*\" >> appels; cp .env env-a-l-arret; }\ndesarmer_relance_files() { echo desarme >> appels; }\n");
    file_put_contents($d . '/infra/scripts/verifier-ports-publies.sh', "echo \"ports \$1\" >> appels\n[ ! -e ports-ouverts ] || { echo 'port interdit 0.0.0.0'; exit 1; }\n");
    file_put_contents($d . '/ssh', "#!/bin/bash\necho 'Warning: added hote.example.invalid' >&2\nwhile [ \"\$1\" != bash ]; do shift; done\nexec \"\$@\"\n");
    if ($panne === 'coupure') { // un lecteur que le faux docker tue : ensuite, toute écriture vers le journal échoue
        file_put_contents($d . '/ssh', "#!/bin/bash\nwhile [ \"\$1\" != bash ]; do shift; done\nmkfifo tuyau\nsleep 60 < tuyau > /dev/null 2>&1 &\necho \$! > lecteur\n\"\$@\" > tuyau 2>&1\n");
    }
    if ($panne === 'copie') {
        file_put_contents($d . '/cat', "#!/bin/bash\ncase \"\$1\" in *.env.liaison-*) exit 1 ;; esac\nexec /usr/bin/cat \"\$@\"\n");
        chmod($d . '/cat', 0755);
    }
    [$php, $app] = [PHP_BINARY, base_path()];
    file_put_contents($d . '/docker', <<<SH
        #!/bin/bash
        echo 'progression' >&2 || exit 141
        echo "docker \$*" >> '{$d}/appels'
        case "\$*" in
          *"compose up"*"api horizon scheduler") [ '{$panne}' != toujours ] && { [[ '{$panne}' != monte && '{$panne}' != copie ]] || ! grep -q '=true' '{$d}/.env'; } || { echo 'erreur /opt/chemin'; exit 1; }; cp '{$d}/.env' '{$d}/charge'
            if [ '{$panne}' = coupure ] && [ ! -e '{$d}/coupe' ]; then touch '{$d}/coupe'; kill "\$(cat '{$d}/lecteur')"; while kill -0 "\$(cat '{$d}/lecteur')" 2> /dev/null; do sleep 0.02; done; fi ;;
          *" php")
            [ '{$panne}' != sourd ] || ! grep -q '=true' '{$d}/charge' || { echo 'fuite '; cat '{$d}/charge'; exit 1; }
            cd '{$app}'; mapfile -t reglages < <(grep '^[A-Z]' '{$d}/charge')
            exec env -i PATH=/usr/bin:/bin APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= "\${reglages[@]}" '{$php}' ;;
        esac
        SH);
    chmod($d . '/ssh', 0755);
    chmod($d . '/docker', 0755);

    return $d;
}

function lrwDistant(string $dossier, string $action, string $interrupteur = LRW_CLE): Process
{
    return lrwJouer(2, ['ACTION' => $action, 'INTERRUPTEUR' => $interrupteur, 'PROJET' => $dossier, 'PAUSE' => '0'], $dossier);
}

/** Rien de secret ni de brut au journal, et aucune copie du fichier de réglages laissée derrière. */
function lrwPropre(Process $p, string $dossier): void
{
    expect($p->getErrorOutput())->toBe('')->and($p->getOutput())->not->toMatch('/' . LRW_SECRET . '|fuite|\/opt|hote\.example|0\.0\.0\.0/')
        ->and(glob($dossier . '/.env.*'))->toBe([]);
}

it('à la main, etat par défaut, liste fermée, une seule exécution à la fois, action figée comme le modèle', function () {
    $wf = (array) Yaml::parse(lrwSource());
    $on = $wf['on'] ?? $wf[1];
    $entrees = $on['workflow_dispatch']['inputs'];
    $modele = (array) Yaml::parse((string) file_get_contents(base_path('../.github/workflows/collecte-reglages.yml')));

    expect(array_keys($on))->toBe(['workflow_dispatch'])->and(array_keys($entrees))->toBe(['action', 'interrupteur', 'confirmation'])
        ->and($entrees['action']['options'])->toBe(['etat', 'allumer', 'eteindre'])->and($entrees['action']['default'])->toBe('etat')
        ->and($entrees['interrupteur']['type'])->toBe('choice')->and($entrees['interrupteur']['default'])->toBe('aucun')
        ->and($entrees['interrupteur']['options'])->toBe(['aucun', ...LRW_MODIFIABLES])
        ->and(explode(' ', lrwJob()['env']['MODIFIABLES']))->toBe(LRW_MODIFIABLES)
        ->and($wf['permissions'])->toBe(['contents' => 'read'])
        ->and($wf['concurrency'])->toBe(['group' => 'liaison-reglages', 'cancel-in-progress' => false])
        ->and(lrwJob()['steps'][1])->toBe($modele['jobs']['reglages']['steps'][1]);
});

it('n\'insère rien dans un script et ne lit que les secrets de connexion', function () {
    foreach (lrwJob()['steps'] as $etape) {
        expect($etape['run'] ?? '')->not->toContain('${{');
    }
    preg_match_all('/secrets\.([A-Z_]+)/', lrwSource(), $m);

    expect(array_values(array_unique($m[1])))->toBe(['HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER'])
        ->and(lrwSource())->not->toMatch('/ENVOI_REEL_ACTIF|CRM_PURGE_ENABLED/');
});

it('refuse avant la connexion : hors de main, sans OUI exact, interrupteur hors liste ou interdit', function (string $action, string $cle, string $confirmation, int $code, string $ref = 'refs/heads/main') {
    $env = ['ACTION' => $action, 'INTERRUPTEUR' => $cle, 'CONFIRMATION' => $confirmation, 'REF' => $ref];
    $p = lrwJouer(0, $env);

    expect($p->getExitCode())->toBe($code)->and($p->getOutput())->not->toContain('intrus');
    if ($code === 1 && $confirmation === 'OUI' && $ref === 'refs/heads/main') { // l'étape distante refuse aussi, sans appeler ssh
        $d = lrwServeur(LRW_ENV);
        expect(lrwDistant($d, $action, $cle)->getExitCode())->toBe(1)->and(file_exists($d . '/appels'))->toBeFalse()
            ->and(file_get_contents($d . '/.env'))->toBe(LRW_ENV);
    }
})->with([
    ['etat', 'aucun', '', 0], ['allumer', LRW_CLE, 'OUI', 0], ['eteindre', LRW_CLE, 'OUI', 0],
    ['etat', 'aucun', '', 1, 'refs/heads/autre'], ['allumer', LRW_CLE, 'OUI', 1, 'refs/tags/main'],
    ['allumer', LRW_CLE, '', 1], ['allumer', LRW_CLE, 'oui', 1], ['eteindre', LRW_CLE, 'OUI ', 1], ['detruire', LRW_CLE, 'OUI', 1],
    ['allumer', 'aucun', 'OUI', 1], ['allumer', '', 'OUI', 1], ['allumer', 'INTRUS', 'OUI', 1], ['allumer', LRW_CLE . '; id', 'OUI', 1], ['etat', '$(intrus)', '', 1], ['etat:;id', LRW_CLE, '', 1], ['etat:;id', LRW_CLE, 'OUI', 1],
    ['allumer', LRW_MODIFIABLES[0] . ' ' . LRW_MODIFIABLES[1], 'OUI', 1], ['allumer', LRW_CLE . "\nintrus", 'OUI', 1],
    ...array_map(fn (string $cle) => ['allumer', $cle, 'OUI', 1], ['ENVOI_REEL_ACTIF', 'CRM_PURGE_ENABLED', 'CRM_INGEST_ENABLED', 'CRM_OUTBOUND_ENABLED',
        'CRM_PARTNERS_MODE', 'CRM_ESPACE_APPORTEUR_MODE', 'CRM_PARTNERS_SITE_ROUTES', 'CRM_PARTNERS_SITE_SECRETS']),
]);

it('etat : chaque nom lit SON réglage dans l\'application, un secret n\'est que présent ou absent, rien n\'est changé', function () {
    $eteint = lrwServeur('');
    $lignes = explode("\n", trim(lrwDistant($eteint, 'etat', 'aucun')->getOutput()));
    $bascules = [...LRW_MODIFIABLES, 'CRM_INGEST_ENABLED', 'CRM_OUTBOUND_ENABLED'];
    $attendu = fn (string $etat, string $mode, string $routes, string $secret) => array_merge(...array_map(fn (string $s) => [
        ...array_map(fn (string $n) => "{$s} : {$n} : {$etat}", $bascules),
        "{$s} : CRM_PARTNERS_MODE : {$mode}", "{$s} : CRM_ESPACE_APPORTEUR_MODE : {$mode}", "{$s} : CRM_PARTNERS_SITE_ROUTES : {$routes}",
        ...array_map(fn (string $n) => "{$s} : {$n} : {$secret}", LRW_SECRETS),
    ], ['api', 'horizon', 'scheduler']));
    expect($lignes)->toBe($attendu('éteint', 'off', 'reseau-apporteur-synchro', 'absent'));

    // Quatre lectures : chaque nom y est allumé selon SA combinaison (son rang en binaire), donc deux noms échangés se voient.
    foreach ([1, 2, 4, 8] as $bit) {
        $allumes = array_filter($bascules, fn (int $rang) => (($rang + 1) & $bit) !== 0, ARRAY_FILTER_USE_KEY);
        $sortie = lrwDistant(lrwServeur(implode('', array_map(fn (string $n) => "{$n}=true\n", $allumes))), 'etat', 'aucun')->getOutput();
        $attendues = array_map(fn (string $l) => in_array(explode(' : ', $l)[1], $allumes, true) ? str_replace('éteint', 'ALLUMÉ', $l) : $l, $lignes);
        expect(array_values(array_filter(explode("\n", trim($sortie)), fn (string $l) => ! str_contains($l, 'SANS EFFET'))))->toBe($attendues);
    }

    $env = implode("\n", array_map(fn (string $n) => $n . '=' . LRW_SECRET, LRW_SECRETS)) . "\nCRM_ESPACE_APPORTEUR_MODE=" . LRW_SECRET . "\nCRM_PARTNERS_SITE_ROUTES=ping," . LRW_SECRET . "\nCRM_INGEST_ENABLED=1\n";
    $d = lrwServeur($env);
    $p = lrwDistant($d, 'etat', 'aucun');
    lrwPropre($p, $d);
    expect($p->getExitCode())->toBe(0)->and($p->getOutput())->toContain('api : CRM_PARTNERS_SITE_ROUTES : ping, inconnue')
        ->toContain('api : CRM_ESPACE_APPORTEUR_MODE : inconnu')->toContain('api : CRM_INGEST_ENABLED : DOUTEUX')
        ->and(substr_count($p->getOutput(), ' : présent'))->toBe(18)
        ->and(file_get_contents($d . '/.env'))->toBe($env)->and(file_get_contents($d . '/appels'))->not->toContain('compose up');
});

it('toutes les routes connues peuvent être affichées', function () {
    $p = lrwDistant(lrwServeur('CRM_PARTNERS_SITE_ROUTES=' . implode(',', ConfigurationCanalPartners::ROUTES) . "\n"), 'etat', 'aucun');

    expect($p->getOutput())->toContain('api : CRM_PARTNERS_SITE_ROUTES : ' . implode(', ', ConfigurationCanalPartners::ROUTES) . "\n");
});

it('allumer puis eteindre : lignes en double ou absente, une seule écrite, sous le verrou, les trois services relisent', function (string $lignes) {
    $note = '# ' . LRW_CLE . "=ancien\n#" . LRW_CLE . "=ancien\n"; // lignes commentées : gardées
    $d = lrwServeur(LRW_ENV . $note . $lignes . 'AUTRE=1'); // sans retour à la ligne final
    $p = lrwDistant($d, 'allumer');
    lrwPropre($p, $d);
    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->toEndWith('réglage : ' . LRW_CLE . " : ALLUMÉ\n")
        ->and(file_get_contents($d . '/.env'))->toBe(LRW_ENV . $note . "AUTRE=1\n" . LRW_CLE . "=true\n")
        ->and(file_get_contents($d . '/env-a-l-arret'))->toBe(LRW_ENV . $note . $lignes . 'AUTRE=1') // allumé : écrit après l'arrêt des files
        ->and((string) file_get_contents($d . '/appels'))->toMatch('/verrou\n.*arret axion-crm-horizon axion-crm-scheduler\n.*compose up -d --no-build --no-deps api horizon scheduler\ndesarme\n.*compose up -d --no-deps postgres redis\n.*compose restart caddy\n.*ports axion-crm-pro\n$/s');

    $p = lrwDistant($d, 'eteindre');
    lrwPropre($p, $d);
    expect($p->getExitCode())->toBe(0)->and($p->getOutput())->toEndWith('réglage : ' . LRW_CLE . " : éteint\n")
        ->and(file_get_contents($d . '/.env'))->toBe(LRW_ENV . $note . "AUTRE=1\n" . LRW_CLE . "=false\n")
        ->and(file_get_contents($d . '/env-a-l-arret'))->toBe(file_get_contents($d . '/.env')); // éteint : écrit avant l'arrêt des files
})->with(['absente' => '', 'en double' => LRW_CLE . "=false\n export " . LRW_CLE . " = \n"]);

it('allumer : refusé si le secret du canal est absent, rien n\'est écrit ni arrêté', function (string $cle, string $secret) {
    $env = (string) preg_replace("/^{$secret}=.*$/m", "{$secret}=", LRW_ENV);
    $d = lrwServeur($env);
    $p = lrwDistant($d, 'allumer', $cle);
    lrwPropre($p, $d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toBe("refusé : secret nécessaire absent ou illisible : {$secret}\n")
        ->and(file_get_contents($d . '/.env'))->toBe($env)->and(file_get_contents($d . '/appels'))->not->toMatch('/verrou|arret|compose up/');
})->with(array_map(fn (string $c) => [$c, str_starts_with($c, 'CRM_PARTNERS_') || $c === 'CRM_INGEST_RESEAU_ENRICHISSEMENTS_ENABLED' ? 'CRM_PARTNERS_SITE_SECRETS' : 'SITE_SYNC_HMAC_SECRET'], LRW_MODIFIABLES));

it('allumer : contrôle en échec, le fichier de réglages revient à l\'identique et les services le relisent', function (string $panne) {
    $env = LRW_ENV . LRW_CLE . "=\n# note\n" . LRW_CLE . '=false';
    $d = lrwServeur($env, $panne);
    $p = lrwDistant($d, 'allumer');
    lrwPropre($p, $d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toBe("retour arrière : fait\n")
        ->and(file_get_contents($d . '/.env'))->toBe($env)->and(file_get_contents($d . '/charge'))->toBe($env);
})->with(['monte', 'sourd']);

it('les services ne redémarrent plus du tout : éteint reste écrit, et un retour arrière incomplet est dit', function (string $action, string $avant, string $apres, string $dit) {
    $d = lrwServeur(LRW_ENV . LRW_CLE . "={$avant}\n", 'toujours');
    $p = lrwDistant($d, $action);
    lrwPropre($p, $d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toBe($dit . "\n")
        ->and(file_get_contents($d . '/.env'))->toBe(LRW_ENV . LRW_CLE . "={$apres}\n");
})->with([['eteindre', 'true', 'false', 'échec ou refus : relancer « etat » pour voir où on en est'], ['allumer', 'false', 'false', 'retour arrière : À VÉRIFIER']]);

it('ports non conformes après la relance : c\'est dit, et le lancement est rouge', function () {
    $d = lrwServeur(LRW_ENV . LRW_CLE . "=true\n");
    touch($d . '/ports-ouverts');
    $p = lrwDistant($d, 'eteindre');
    lrwPropre($p, $d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith('réglage : ' . LRW_CLE . " : éteint\nports : NON CONFORMES\n");
});

it('allumer : le secret disparaît pendant l\'attente du verrou, rien n\'est écrit ni arrêté', function () {
    $d = lrwServeur(LRW_ENV, 'verrou');
    $p = lrwDistant($d, 'allumer');
    lrwPropre($p, $d);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toBe("refusé : secret nécessaire absent ou illisible : SITE_SYNC_HMAC_SECRET\n")
        ->and(file_get_contents($d . '/.env'))->toBe(LRW_ENV)->and(file_get_contents($d . '/appels'))->toContain('verrou')->not->toMatch('/arret|compose up/');
});

it('connexion perdue pendant la relance : Caddy est relancé, les services et le fichier de réglages disent la même chose', function (string $action, string $avant) {
    $d = lrwServeur(LRW_ENV . LRW_CLE . "={$avant}\n", 'coupure');
    lrwDistant($d, $action);

    expect(file_exists($d . '/coupe'))->toBeTrue()->and(file_get_contents($d . '/appels'))->toContain('compose restart caddy')
        ->and(file_get_contents($d . '/.env'))->toBe(file_get_contents($d . '/charge'))->and(glob($d . '/.env.*'))->toBe([]);
})->with([['allumer', 'false'], ['eteindre', 'true']]);

it('copie du fichier de réglages restée sur le serveur : son nom est dit, tout de suite et par etat, jamais son contenu', function () {
    $d = lrwServeur(LRW_ENV . LRW_CLE . "=false\n", 'copie');
    $p = lrwDistant($d, 'allumer');
    $copies = glob($d . '/.env.*') ?: [];
    expect($copies)->toHaveCount(1)->and(file_get_contents($copies[0]))->toBe(LRW_ENV . LRW_CLE . "=false\n")->and(fileperms($copies[0]) & 0777)->toBe(0600);
    $dit = '::warning::copie restée sur le serveur, À VÉRIFIER : ' . basename($copies[0]) . "\n";

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toBe($dit . "retour arrière : À VÉRIFIER\n")
        ->and($etat = lrwDistant($d, 'etat', 'aucun')->getOutput())->toContain($dit)->and($etat)->not->toContain(LRW_SECRET);
});

it('allumé mais canal fermé, ou route absente : un avertissement par service', function () {
    $env = "CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO=true\nCRM_PARTNERS_RESEAU_APPORTEUR_DECLARATION=true\nCRM_INGEST_RESEAU_ENRICHISSEMENTS_ENABLED=true\nCRM_INGEST_ENABLED=true\n";
    $avertis = fn (string $env) => array_values(preg_grep('/^::warning::api : SANS EFFET/', explode("\n", lrwDistant(lrwServeur($env), 'etat', 'aucun')->getOutput())) ?: []);
    $dit = fn (string $nom, string $raison) => "::warning::api : SANS EFFET : {$nom} : {$raison}";
    $ferme = 'CRM_PARTNERS_MODE vaut off';
    $route = 'route absente de CRM_PARTNERS_SITE_ROUTES';

    expect($avertis($env))->toBe([$dit('CRM_INGEST_RESEAU_ENRICHISSEMENTS_ENABLED', $ferme), $dit('CRM_PARTNERS_RESEAU_APPORTEUR_SYNCHRO', $ferme), $dit('CRM_PARTNERS_RESEAU_APPORTEUR_DECLARATION', $ferme)])
        ->and($avertis($env . "CRM_PARTNERS_MODE=essai\nCRM_PARTNERS_ENTRANT_SECRETS=partenaire:abcdefghijklmnopqrstuvwxyz0123456789\n"))
        ->toBe([$dit('CRM_INGEST_RESEAU_ENRICHISSEMENTS_ENABLED', $route), $dit('CRM_PARTNERS_RESEAU_APPORTEUR_DECLARATION', $route)]);
});

it('les deux interrupteurs que la mise en ligne repose : avertissement, sauf pour etat', function (string $cle, string $action, bool $averti) {
    $p = lrwJouer(0, ['ACTION' => $action, 'INTERRUPTEUR' => $cle, 'CONFIRMATION' => 'OUI', 'REF' => 'refs/heads/main']);

    expect($p->getExitCode())->toBe(0)->and(str_contains($p->getOutput(), '::warning::La prochaine mise en ligne'))->toBe($averti);
})->with([
    ['CRM_INGEST_DOSSIER_ENABLED', 'eteindre', true], ['CRM_INGEST_DEMANDES_PERSONNE_ENABLED', 'eteindre', true], ['CRM_INGEST_DOSSIER_ENABLED', 'allumer', true],
    ['CRM_INGEST_DOSSIER_ENABLED', 'etat', false], [LRW_CLE, 'eteindre', false],
]);
