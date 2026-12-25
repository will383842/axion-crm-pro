<?php

/**
 * LE DEPLOIEMENT POSE LES CLES DU SITE (`CRM_PARTNERS_SITE_SECRETS`), SANS JAMAIS LES AFFICHER NI RIEN ALLUMER.
 *
 * Meme modele que `DeploiementPoseLAdresseDeLaConsoleTest` : le vrai script est JOUE, un faux `ssh` joue le vrai bloc distant sur un `.env`
 * fictif. Une valeur mal formee ferait refuser le demarrage du CRM : chaque refus est donc compare a la vraie classe.
 */

use App\Support\Partners\ConfigurationCanalPartners;
use Dotenv\Dotenv;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

const PCS_CLE = 'CRM_PARTNERS_SITE_SECRETS';

/** Secret FICTIF, calcule ici : rien qui ressemble a une vraie cle dans ce depot public. */
function pcsSecret(string $nom = 'a'): string
{
    return hash('sha256', 'cle fictive ' . $nom);
}

function pcsPaire(string $kid = 'site-fictif-1', string $nom = 'a'): string
{
    return $kid . ':' . pcsSecret($nom);
}

/** @return array<string, mixed> */
function pcsEtape(): array
{
    foreach (Yaml::parseFile(dirname(__DIR__, 4) . '/.github/workflows/deploy-direct-ssh.yml')['jobs']['deploy']['steps'] as $etape) {
        if (str_contains($etape['run'] ?? '', "'bash -s'")) {
            return $etape;
        }
    }
    test()->fail('Etape SSH introuvable.');
}

function pcsExtrait(string $debut, string $fin, string $depuis = ''): string
{
    $script = pcsEtape()['run'];
    $d = strpos($script, $debut);
    $f = $d === false ? false : strpos($script, $fin, $depuis === '' ? $d : (int) strpos($script, $depuis));
    if ($d === false || $f === false) {
        test()->fail("Extrait disparu du deploiement : {$debut}");
    }

    return substr($script, $d, $f - $d) . $fin;
}

function pcsControle(): string
{
    return pcsExtrait('# Clés du site (' . PCS_CLE, "| ssh \"\$@\"; }\n");
}

function pcsBloc(): string
{
    return pcsExtrait('echo "::group::cles ' . PCS_CLE, '::endgroup::"');
}

/**
 * `sortie` est ce que GitHub affiche : les commandes de masquage en sont retirees, et rendues a part.
 *
 * @return array{sortie: string, masques: list<string>, env: ?string, args: string, droits: ?int, fichiers: list<string>}
 */
function pcsJouer(?string $env, ?string $secret, string $avant = '', int $droits = 0640, string $avantLocal = ''): array
{
    $dossier = sys_get_temp_dir() . '/pcs-' . bin2hex(random_bytes(6));
    mkdir($dossier . '/bin', 0700, true);
    mkdir($dossier . '/serveur', 0700);
    file_put_contents($dossier . '/bin/ssh', "#!/bin/bash\nprintf '%s\\n' \"\$*\" > '{$dossier}/args'\ncd '{$dossier}/serveur' && exec env -u " . PCS_CLE . " bash -s\n");
    chmod($dossier . '/bin/ssh', 0700);
    if ($env !== null) {
        file_put_contents($dossier . '/serveur/.env', $env);
        chmod($dossier . '/serveur/.env', $droits);
    }
    // La pose commune est definie dans le groupe de CONSOLE_SITE_URL, juste avant : les deux groupes sont joues a la suite, comme en vrai.
    $distant = pcsExtrait('echo "::group::adresse CONSOLE_SITE_URL', '::endgroup::"', 'echo "::group::cles ' . PCS_CLE);
    $script = "set -euo pipefail\nCONSOLE_SITE_URL=''\n{$avantLocal}\n" . pcsControle()
        . "envoyer_script hote 'bash -s' <<'REMOTE'\nset -euo pipefail\n{$avant}\n{$distant}\necho FIN\nREMOTE\n";
    $p = new Process(['bash', '-c', $script], $dossier, ['PATH' => $dossier . '/bin:' . getenv('PATH'), PCS_CLE => $secret ?? '']);
    $p->run();
    clearstatcache();
    $lignes = preg_split('/\r\n|\r|\n/', $p->getOutput() . $p->getErrorOutput()) ?: [];
    $masques = array_values(array_filter($lignes, fn (string $l): bool => str_starts_with($l, '::add-mask::')));
    $rendu = [
        'sortie' => implode("\n", array_diff($lignes, $masques)),
        'masques' => array_map(fn (string $l): string => str_replace('%25', '%', substr($l, 12)), $masques),
        'env' => $env === null ? null : (string) file_get_contents($dossier . '/serveur/.env'),
        'args' => (string) file_get_contents($dossier . '/args'),
        'droits' => $env === null ? null : fileperms($dossier . '/serveur/.env') & 0777,
        'fichiers' => array_values(array_diff((array) scandir($dossier . '/serveur'), ['.', '..'])),
    ];
    (new Process(['rm', '-rf', $dossier]))->mustRun();
    expect($p->getExitCode())->toBe(0)->and($rendu['sortie'])->toContain('FIN'); // jamais un deploiement en echec

    return $rendu;
}

/** Ni la valeur, ni un morceau (identifiant, secret, 8 caracteres de suite), ni une longueur : ni au journal, ni en argument. */
function pcsSansTrace(array $r, string $valeur): void
{
    foreach (preg_split('/[,\s]/', $valeur) ?: [] as $entree) {
        foreach ([$entree, ...explode(':', $entree)] as $morceau) {
            foreach (strlen($morceau) > 8 ? array_map(fn (int $i): string => substr($morceau, $i, 8), range(0, strlen($morceau) - 8)) : [] as $bout) {
                expect(str_contains($r['sortie'] . $r['args'], $bout))->toBeFalse('Un morceau de la valeur est affiche.');
            }
        }
    }
    expect($r['sortie'])->not->toMatch('/\d+ (octets|caract)/')->not->toContain('INTRUS');
}

/** La vraie classe accepte-t-elle cette liste ? */
function pcsClasseAccepte(string $valeur): bool
{
    try {
        return count(ConfigurationCanalPartners::lireListe(PCS_CLE, $valeur, true)) > 0;
    } catch (RuntimeException) {
        return false;
    }
}

test('secret valide : la ligne est posee ou mise a jour, le reste du .env, ses droits et le silence sont gardes', function (string $avant, string $apres) {
    foreach ([pcsPaire(), pcsPaire() . ',' . pcsPaire('site-fictif-2', 'b')] as $valeur) {
        foreach ([0600, 0640] as $droits) {
            $r = pcsJouer($avant, $valeur, droits: $droits);
            expect($r['env'])->toBe(str_replace('@', PCS_CLE . "='" . $valeur . "'", $apres))->and($r['droits'])->toBe($droits)->and($r['fichiers'])->toBe(['.env'])
                ->and($r['sortie'])->toContain(PCS_CLE . ' : posée ou mise à jour')->not->toContain('::warning::')
                ->and($r['masques'])->toContain($valeur)->toContain(pcsSecret());
            pcsSansTrace($r, $valeur);
        }
        expect(pcsClasseAccepte($valeur))->toBeTrue();
    }
})->with([
    'absente' => ["A=1\nB=\"x y\"\n", "A=1\nB=\"x y\"\n@\n"],
    'absente, sans saut de ligne final' => ['A=1', "A=1\n@\n"],
    'vide, mode et routes intacts' => ["CRM_PARTNERS_MODE=off\n" . PCS_CLE . "=\nCRM_PARTNERS_SITE_ROUTES=ping\n", "CRM_PARTNERS_MODE=off\n@\nCRM_PARTNERS_SITE_ROUTES=ping\n"],
    'ancienne valeur, forme export' => ['export ' . PCS_CLE . " = \"site-ancien:ancienne\"\nB=2\r\n", "@\nB=2\r\n"],
    'commentaire et nom voisin intacts' => ['#' . PCS_CLE . "=x\nAUTRE_" . PCS_CLE . "=y\n", '#' . PCS_CLE . "=x\nAUTRE_" . PCS_CLE . "=y\n@\n"],
    '.env vide' => ['', "@\n"],
]);

test('deja a jour : rien n’est ecrit', function () {
    $r = pcsJouer($env = "A=1\n" . PCS_CLE . "='" . pcsPaire() . "'\n", pcsPaire());
    expect($r['env'])->toBe($env)->and($r['sortie'])->toContain('déjà à jour')->and($r['fichiers'])->toBe(['.env']);
    pcsSansTrace($r, pcsPaire());
});

test('secret absent : le .env n’est pas touche, et le journal le dit', function () {
    $r = pcsJouer($env = "A=1\n" . PCS_CLE . "='" . pcsPaire() . "'\n", null);
    expect($r['env'])->toBe($env)->and($r['masques'])->toBe([])
        ->and($r['sortie'])->toContain(PCS_CLE . ' : secret GitHub absent')->toContain(PCS_CLE . ' : aucune valeur reçue, .env non touché')->not->toContain('::warning::');
    pcsSansTrace($r, pcsPaire());
});

test('sans .env : rien n’est cree', function () {
    $r = pcsJouer(null, pcsPaire());
    expect($r['sortie'])->toContain(PCS_CLE . ' : .env absent, rien fait')->and($r['fichiers'])->toBe([]);
    pcsSansTrace($r, pcsPaire());
});

test('secret mal forme : refuse avant ssh, sans etre affiche, le .env ne bouge pas', function (string $valeur, bool $classeRefuse = true) {
    $r = pcsJouer($env = "A=1\n" . PCS_CLE . "=\n", $valeur);
    expect($r['env'])->toBe($env)->and($r['fichiers'])->toBe(['.env'])
        ->and($r['sortie'])->toContain('::warning::' . PCS_CLE . ' : secret GitHub refusé')->toContain('aucune valeur reçue');
    pcsSansTrace($r, $valeur);
    // `false` : refus plus severe que la classe, voulu (la classe rogne les blancs, les deux lecteurs du .env divergent sur le reste).
    expect(pcsClasseAccepte($valeur))->toBe(! $classeRefuse);
})->with([
    'sans separateur' => [pcsSecret()], 'identifiant vide' => [':' . pcsSecret()], 'majuscule' => [pcsPaire('Site-1')], 'souligne' => [pcsPaire('site_1')],
    'identifiant de 33' => [pcsPaire(str_repeat('k', 33))], 'paire a l’envers' => [pcsSecret() . ':site-fictif-1'],
    'trois cles' => [pcsPaire() . ',' . pcsPaire('s-2', 'b') . ',' . pcsPaire('s-3', 'c')], 'virgule finale' => [pcsPaire() . ','], 'virgule en tete' => [',' . pcsPaire()],
    'identifiant en double' => [pcsPaire() . ',' . pcsPaire(nom: 'b')], '31 octets' => ['site-fictif-1:' . substr(pcsSecret(), 0, 31)], 'secret vide' => ['site-fictif-1:'],
    '11 caracteres distincts' => ['site-fictif-1:' . str_repeat('0123456789a', 4)], 'deuxieme cle trop courte' => [pcsPaire() . ',s-2:' . substr(pcsSecret('b'), 0, 31)],
    'prefixe dev' => ['site-fictif-1:dev-' . pcsSecret()], 'prefixe en majuscules' => ['site-fictif-1:ChangeMe' . pcsSecret()],
    'retour a la ligne' => [pcsPaire() . "\nINTRUS=1", false], 'blancs seuls' => [" \n"],
    'meme secret deux fois' => [pcsPaire() . ',' . pcsPaire('s-2'), false], 'retour final' => [pcsPaire() . "\n", false], 'retour chariot' => [pcsPaire() . "\r", false],
    'espace apres le separateur' => ['site-fictif-1: ' . pcsSecret(), false], 'espace apres la virgule' => [pcsPaire() . ', ' . pcsPaire('s-2', 'b'), false], 'tabulation' => [pcsPaire() . "\t", false],
    'non ASCII' => [pcsPaire() . 'é', false], 'barre inverse' => [pcsPaire() . '\\', false], 'apostrophe et dollar' => [pcsPaire() . '\'$X', false],
]);

test('les prefixes interdits et les bornes du script sont ceux de la classe', function () {
    expect(preg_match('/for prefixe in ([^;]+);/', pcsControle(), $m))->toBe(1);
    expect(explode(' ', $m[1]))->toBe(ConfigurationCanalPartners::PREFIXES_INTERDITS)
        ->and(pcsControle())->toContain("motif_kid='" . trim(ConfigurationCanalPartners::MOTIF_KID, '/') . "'")
        ->toContain('"$nombre" -gt ' . ConfigurationCanalPartners::CLES_MAX)
        ->toContain('"${#secret}" -lt ' . ConfigurationCanalPartners::LONGUEUR_MIN_SECRET)
        ->toContain('"${#vus}" -ge ' . ConfigurationCanalPartners::CARACTERES_DISTINCTS_MIN);
});

test('secret ou identifiant deja utilise par un autre reglage : avertissement, .env non touche', function (string $ligne) {
    $r = pcsJouer($env = "A=1\n{$ligne}\n", pcsPaire('s-0', 'z') . ',' . pcsPaire());
    expect($r['env'])->toBe($env)->and($r['fichiers'])->toBe(['.env'])->and($r['sortie'])->toContain('::warning::' . PCS_CLE . ' : secret ou identifiant déjà utilisé');
    pcsSansTrace($r, pcsPaire('s-0', 'z') . ',' . pcsPaire());
})->with([
    'tel quel' => ['AUTRE=' . pcsSecret()], 'casse differente' => ['AUTRE=' . strtoupper(pcsSecret())], 'dans une liste' => ['AUTRE="x:1,y:' . pcsSecret() . '"'],
    'en base64' => ['APP_KEY=base64:' . base64_encode(pcsSecret())], 'sans saut final, apres export' => ["B=2\nexport AUTRE='" . pcsSecret() . "'"],
    'identifiant de Partners' => ['CRM_PARTNERS_ENTRANT_SECRETS="autre:x, site-fictif-1 :' . pcsSecret('p') . '"'],
    'identifiant de l’espace apporteur' => ['CRM_ESPACE_APPORTEUR_ENTRANT_SECRETS=site-fictif-1:' . pcsSecret('p')],
]);

test('un commentaire, sa propre ancienne ligne ou un identifiant voisin ne bloquent pas', function () {
    $r = pcsJouer('# ' . pcsPaire() . "\n" . PCS_CLE . '=' . pcsPaire() . "\nCRM_PARTNERS_ENTRANT_SECRETS=mon-site-fictif-1:" . pcsSecret('p') . "\n", pcsPaire());
    expect($r['sortie'])->toContain('posée ou mise à jour');
});

test('$ # = et guillemets sont relus a l’identique par Laravel et par docker compose', function (string $suffixe) {
    $valeur = pcsPaire() . $suffixe;
    $env = (string) pcsJouer("A=1\nX=mauvais\n", $valeur)['env'];
    expect(Dotenv::parse($env)[PCS_CLE])->toBe($valeur)->and(pcsClasseAccepte($valeur))->toBeTrue();

    $docker = new Process(['docker', 'compose', 'version']);
    if ($docker->run() !== 0) {
        return; // Laravel est verifie partout ; docker compose, la ou il est installe (c'est le cas de la CI).
    }
    $dossier = sys_get_temp_dir() . '/pcs-' . bin2hex(random_bytes(6));
    mkdir($dossier, 0700);
    file_put_contents($dossier . '/.env', $env);
    file_put_contents($dossier . '/docker-compose.yml', "services:\n  api:\n    image: fictive\n    env_file: .env\n");
    $p = new Process(['docker', 'compose', 'config', '--format', 'json'], $dossier);
    $p->run();
    (new Process(['rm', '-rf', $dossier]))->mustRun();
    $lue = json_decode($p->getOutput(), true)['services']['api']['environment'][PCS_CLE] ?? null;
    expect(str_replace('$$', '$', (string) $lue))->toBe($valeur); // `config` double les $ a l'affichage
})->with(['$X', '${X}', '#x', '=+/=', '"x"', "'x'", '%0Ax', '`x`', ':x;&|!*?', "'#x'="]);

test('meme sous la trace du shell, la valeur ne sort ni du poste ni du serveur', function () {
    foreach ([pcsPaire() . '$#="', pcsPaire() . "\nINTRUS"] as $valeur) {
        foreach (['set -x', 'set -xv'] as $trace) {
            pcsSansTrace($r = pcsJouer("A=1\n", $valeur, $trace, avantLocal: $trace), $valeur);
            expect($r['sortie'])->toContain('+ '); // temoin : la trace etait bien allumee
        }
    }
});

test('une ecriture ratee ou interrompue laisse le .env intact, sans fuite ni copie laissee', function (string $panne) {
    $r = pcsJouer($env = "A=1\nB=2\n", pcsPaire(), $panne);
    expect($r['env'])->toBe($env)->and($r['fichiers'])->toBe(['.env'])->and($r['sortie'])->toContain('::warning::')->toContain('.env non touché');
    pcsSansTrace($r, pcsPaire());
})->with([
    'copie impossible' => 'cp() { return 1; }', 'fichier temporaire impossible' => 'mktemp() { return 1; }', 'droits ou proprietaire perdus' => 'stat() { echo "$RANDOM$RANDOM$RANDOM"; }',
    'disque plein' => 'printf() { case "$2" in A=*) return 1 ;; *) builtin printf "$@" ;; esac; }', 'remplacement impossible' => 'mv() { return 1; }',
    'fichier plus court' => 'printf() { case "$2" in A=*|B=*) ;; *) builtin printf "$@" ;; esac; }', 'interruption' => 'mv() { kill -TERM $BASHPID; sleep 1; }',
    'copie base64 impossible' => 'base64() { return 1; }',
]);

test('la valeur vient du secret, avant la recreation des conteneurs, et l’etape n’allume rien', function () {
    $script = pcsEtape()['run'];
    $appel = (int) strpos($script, "'bash -s' --");
    expect(pcsEtape()['env'][PCS_CLE] ?? null)->toBe('${{ secrets.' . PCS_CLE . ' }}')
        ->and($script)->not->toContain('secrets.' . PCS_CLE)
        ->and(substr($script, $appel, strpos($script, "<<'REMOTE'") - $appel))->not->toContain(PCS_CLE)
        ->and(strpos($script, 'echo "::group::cles ' . PCS_CLE))->toBeLessThan(strpos($script, 'docker compose up -d --build --force-recreate --no-deps api app horizon scheduler'));
    foreach ([pcsControle(), pcsBloc()] as $bloc) {
        expect($bloc)->not->toMatch('/\becho\b[^\n]*\$\{?' . PCS_CLE . '/')->not->toMatch('/\b(sed|awk|tee|xtrace)\b/')->not->toMatch('/\bexport +[A-Z]/')
            ->not->toMatch('/CRM_PARTNERS_(MODE|SITE_ROUTES|KID_ESSAI|RESEAU)/');
    }
    // Le .env arrive aux trois conteneurs par `env_file`, et l'entree de l'image refait le cache de configuration apres.
    $services = Yaml::parseFile(dirname(__DIR__, 4) . '/docker-compose.yml')['services'];
    foreach (['api', 'horizon', 'scheduler'] as $service) {
        expect((array) $services[$service]['env_file'])->toContain('.env')->and(json_encode($services[$service]['environment'] ?? []))->not->toContain(PCS_CLE);
    }
    expect((string) file_get_contents(dirname(__DIR__, 4) . '/infra/docker/entrypoint-prod.sh'))->toContain('for etape in config route view');
});
