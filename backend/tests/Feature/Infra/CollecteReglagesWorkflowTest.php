<?php

/**
 * GARDE DU WORKFLOW `collecte-reglages.yml` — à la main, depuis main, `etat` par défaut, un SEUL réglage possible, refus avant toute
 * connexion, journal public réduit à des états et des nombres. Les scripts sont JOUÉS : un faux `ssh` exécute le script distant dans un
 * dossier jetable, avec un faux `docker`. Aucune connexion, aucun vrai conteneur.
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

function crwSource(): string
{
    return (string) file_get_contents((realpath(base_path('..')) ?: base_path('..')) . '/.github/workflows/collecte-reglages.yml');
}

/** @return array<mixed> */
function crwYaml(): array
{
    return (array) Yaml::parse(crwSource());
}

/** @param array<string, string> $env */
function crwJouer(int $etape, array $env, string $dossier = '/tmp'): Process
{
    $p = new Process(['bash', '-e', '-c', crwYaml()['jobs']['reglages']['steps'][$etape]['run']], $dossier, $env + ['PATH' => $dossier . ':/usr/bin:/bin', 'HOST' => 'hote.example.invalid', 'USER' => 'compte']);
    $p->setTimeout(50);
    $p->run();

    return $p;
}

/**
 * Faux serveur : un `.env`, un faux `docker` qui répond comme la commande de vérification et note ses appels.
 *
 * @param  string  $pasPret  service qui n'est pas prêt
 * @param  string  $quand  à partir de quand il ne l'est plus : « toujours », « verrou » (verrou de mise en ligne pris), « relance » (services recréés)
 * @param  bool  $monteEchoue  `docker compose up` échoue
 */
function crwServeur(string $env, string $pasPret = '', bool $monteEchoue = false, string $quand = 'toujours'): string
{
    $d = sys_get_temp_dir() . '/crw-' . bin2hex(random_bytes(4));
    mkdir($d . '/infra/scripts', 0755, true);
    mkdir($d . '/.git');
    file_put_contents($d . '/.env', $env);
    // Les vraies fonctions d'arrêt propre ont leurs propres essais : ici, on note seulement qu'elles sont appelées, et dans quel ordre.
    file_put_contents($d . '/infra/scripts/arret-propre-files.sh', "verrouiller_mise_en_ligne() { echo verrou >> appels; }\narreter_files_avant_maj() { echo \"arret \$*\" >> appels; }\ndesarmer_relance_files() { echo desarme >> appels; }\n");
    file_put_contents($d . '/infra/scripts/verifier-ports-publies.sh', "echo \"ports \$1\" >> appels\n[ ! -e ports-ouverts ] || { echo 'port interdit 0.0.0.0'; exit 1; }\n");
    file_put_contents($d . '/ssh', "#!/bin/bash\necho 'Warning: added hote.example.invalid' >&2\nwhile [ \"\$1\" != bash ]; do shift; done\nexec \"\$@\"\n");
    file_put_contents($d . '/docker', <<<SH
        #!/bin/bash
        echo "docker \$*" >> '{$d}/appels'
        case "\$*" in
          *"compose up"*) [ '{$monteEchoue}' != 1 ] || { echo 'erreur /opt/chemin'; exit 1; }; cp '{$d}/.env' '{$d}/charge'; exit 0 ;;
          *verifier-avant-allumage*)
            service=\$(echo "\$*" | grep -oE '(api|horizon|scheduler) php' | cut -d' ' -f1)
            etat=éteint; ! grep -q '^COLLECTE_SITES_REEL_ENABLED=true' '{$d}/charge' 2>/dev/null || etat=ALLUMÉ
            case '{$quand}' in verrou) grep -q '^verrou' '{$d}/appels' && mauvais=1 || mauvais=0 ;; relance) [ "\$etat" = ALLUMÉ ] && mauvais=1 || mauvais=0 ;; *) mauvais=1 ;; esac
            if [ "\$service" = '{$pasPret}' ] && [ "\$mauvais" = 1 ]; then
              echo "COLLECTE_SITES_REEL_ENABLED : \$etat, PAS PRÊT"; echo '  manque : espace nom-prive : 1 site'; echo '  manque : la notice'; exit 1
            fi
            echo "COLLECTE_SITES_REEL_ENABLED : \$etat, PRÊT"; echo '  à relire : espace nom-prive : 3 site(s)'; exit 0 ;;
        esac
        SH);
    chmod($d . '/ssh', 0755);
    chmod($d . '/docker', 0755);

    return $d;
}

/** Joue l'étape distante sur le faux serveur (le chemin du projet est celui du dossier jetable). */
function crwDistant(string $dossier, string $action): Process
{
    return crwJouer(2, ['ACTION' => $action, 'PROJET' => $dossier, 'PAUSE' => '0'], $dossier);
}

it('ne se lance qu\'à la main, etat par défaut, liste fermée, un seul à la fois', function () {
    $wf = crwYaml();
    $on = $wf['on'] ?? $wf[1];

    expect(array_keys($on))->toBe(['workflow_dispatch'])
        ->and(array_keys($on['workflow_dispatch']['inputs']))->toBe(['action', 'confirmation'])
        ->and($on['workflow_dispatch']['inputs']['action']['options'])->toBe(['etat', 'allumer', 'eteindre'])
        ->and($on['workflow_dispatch']['inputs']['action']['default'])->toBe('etat')
        ->and($wf['permissions'])->toBe(['contents' => 'read'])
        ->and($wf['concurrency'])->toBe(['group' => 'collecte-reglages', 'cancel-in-progress' => false]);
});

it('n\'insère aucune entrée dans un script, ne lit que les secrets de connexion, ne connaît qu\'un réglage', function () {
    foreach (crwYaml()['jobs']['reglages']['steps'] as $etape) {
        expect($etape['run'] ?? '')->not->toContain('${{');
    }
    preg_match_all('/secrets\.([A-Z_]+)/', crwSource(), $m);
    preg_match_all('/\b(?:COLLECTE|CRM|ENVOI|NOTICE)_[A-Z_]+\b/', crwSource(), $reglages);

    expect(array_values(array_unique($m[1])))->toBe(['HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER'])
        ->and(array_values(array_unique($reglages[0])))->toBe(['COLLECTE_SITES_REEL_ENABLED']);
});

it('refuse avant la connexion : hors de main, ou allumer et eteindre sans OUI exact', function (string $action, string $confirmation, string $ref, int $code) {
    expect(crwYaml()['jobs']['reglages']['steps'][1]['uses'])->toStartWith('webfactory/ssh-agent')
        ->and(crwJouer(0, ['ACTION' => $action, 'CONFIRMATION' => $confirmation, 'REF' => $ref])->getExitCode())->toBe($code);
})->with([
    ['etat', '', 'refs/heads/main', 0], ['allumer', 'OUI', 'refs/heads/main', 0], ['eteindre', 'OUI', 'refs/heads/main', 0],
    ['allumer', '', 'refs/heads/main', 1], ['allumer', 'oui', 'refs/heads/main', 1], ['eteindre', 'OUI ', 'refs/heads/main', 1], ['detruire', 'OUI', 'refs/heads/main', 1],
    ['etat', '', 'refs/heads/autre', 1], ['allumer', 'OUI', 'refs/heads/autre', 1], ['allumer', 'OUI', 'refs/tags/main', 1],
]);

it('etat : des états et des nombres seulement, rien n\'est changé', function () {
    $d = crwServeur("SECRET=abc\n", 'horizon');
    $p = crwDistant($d, 'etat');

    expect($p->getOutput() . $p->getErrorOutput())->toBe("api : COLLECTE_SITES_REEL_ENABLED : éteint, PRÊT\napi : manques : 0\n"
        . "horizon : COLLECTE_SITES_REEL_ENABLED : éteint, PAS PRÊT\nhorizon : manques : 2\nscheduler : COLLECTE_SITES_REEL_ENABLED : éteint, PRÊT\nscheduler : manques : 0\n")
        ->and(file_get_contents($d . '/.env'))->toBe("SECRET=abc\n")
        ->and(file_get_contents($d . '/appels'))->not->toContain('compose up');
});

it('allumer : refusé si un seul service n\'est pas prêt, rien n\'est écrit ni relancé', function (string $service) {
    $d = crwServeur("SECRET=abc\nCOLLECTE_SITES_REEL_ENABLED=false\n", $service);
    $p = crwDistant($d, 'allumer');

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith("refusé\n")->and($p->getOutput())->not->toContain('nom-prive')
        ->and(file_get_contents($d . '/.env'))->toBe("SECRET=abc\nCOLLECTE_SITES_REEL_ENABLED=false\n")
        ->and(file_get_contents($d . '/appels'))->not->toContain('compose up');
})->with(['api', 'horizon', 'scheduler']);

it('allumer puis eteindre : une seule ligne du .env change, les trois services la relisent, sous le verrou de mise en ligne', function () {
    $d = crwServeur("SECRET=abc\nCOLLECTE_SITES_REEL_ENABLED=false\nCOLLECTE_SITES_REEL_ENABLED=\nAUTRE=1"); // sans retour à la ligne final
    $p = crwDistant($d, 'allumer');
    $appels = (string) file_get_contents($d . '/appels');

    expect($p->getExitCode())->toBe(0, $p->getOutput() . $p->getErrorOutput())->and($p->getOutput())->toEndWith("réglage : ALLUMÉ\n")->and($p->getOutput())->not->toContain('abc')
        ->and(file_get_contents($d . '/.env'))->toBe("SECRET=abc\nAUTRE=1\nCOLLECTE_SITES_REEL_ENABLED=true\n")
        ->and($appels)->toMatch('/verrou\n.*arret axion-crm-horizon axion-crm-scheduler\n.*compose up -d --no-build --no-deps api horizon scheduler\ndesarme\n.*compose up -d --no-deps postgres redis\n.*compose restart caddy\n.*ports axion-crm-pro\n$/s');

    $p = crwDistant($d, 'eteindre');
    expect($p->getExitCode())->toBe(0)->and($p->getOutput())->toEndWith("réglage : éteint\n")
        ->and(file_get_contents($d . '/.env'))->toBe("SECRET=abc\nAUTRE=1\nCOLLECTE_SITES_REEL_ENABLED=false\n");
});

it('allumer : un service qui cesse d\'être prêt pendant l\'attente du verrou, rien n\'est écrit ni arrêté', function () {
    $d = crwServeur("SECRET=abc\n", 'scheduler', false, 'verrou');
    $p = crwDistant($d, 'allumer');

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith("refusé\n")
        ->and(file_get_contents($d . '/.env'))->toBe("SECRET=abc\n")
        ->and(file_get_contents($d . '/appels'))->toContain('verrou')->not->toContain('arret ')->not->toContain('compose up');
});

it('allumer : un service qui cesse d\'être prêt après le redémarrage, le réglage revient à éteint', function (string $service) {
    $d = crwServeur("SECRET=abc\n", $service, false, 'relance');
    $p = crwDistant($d, 'allumer');

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toEndWith("refusé\n")->and($p->getOutput())->not->toContain('réglage : ALLUMÉ')
        ->and(file_get_contents($d . '/.env'))->toBe("SECRET=abc\nCOLLECTE_SITES_REEL_ENABLED=false\n")
        ->and(file_get_contents($d . '/charge'))->toContain('COLLECTE_SITES_REEL_ENABLED=false'); // les services tournent bien éteints
})->with(['api', 'scheduler']);

it('allumer : les services ne redémarrent pas, le réglage revient à éteint', function () {
    $d = crwServeur("SECRET=abc\n", '', true);
    $p = crwDistant($d, 'allumer');

    expect($p->getExitCode())->not->toBe(0)->and($p->getOutput())->toEndWith("refusé\n")->and($p->getOutput())->not->toContain('/opt')
        ->and(file_get_contents($d . '/.env'))->toBe("SECRET=abc\nCOLLECTE_SITES_REEL_ENABLED=false\n");
});

it('ports non conformes après la relance : c\'est dit, et le lancement est rouge', function () {
    $d = crwServeur("COLLECTE_SITES_REEL_ENABLED=true\n");
    touch($d . '/ports-ouverts');
    $p = crwDistant($d, 'eteindre');

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toBe("réglage : éteint\nports : NON CONFORMES\n");
});

it('eteindre ne dépend pas de la vérification', function () {
    $d = crwServeur("COLLECTE_SITES_REEL_ENABLED=true\n", 'api');
    $p = crwDistant($d, 'eteindre');

    expect($p->getExitCode())->toBe(0)->and($p->getOutput())->toEndWith("réglage : éteint\n")->and(file_get_contents($d . '/.env'))->toBe("COLLECTE_SITES_REEL_ENABLED=false\n");
});
