<?php

/**
 * GARDE DE L'ATELIER `rotation-sauvegardes-reglage.yml` : à la main, depuis main, `etat` par défaut. Les étapes sont JOUÉES : faux `ssh`,
 * faux `sshpass` (liste d'archives), vrai `backup-postgres.sh` dans un projet déplacé, faux `.env`.
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const RRW_ENV = "SB_HOST=hote.invalid\nSB_USER=compte\nSB_PASSWORD=valeur-fictive\nAUTRE=1\n";
const RRW_CLE = 'CONFIRMER_ROTATION_HORS_SITE';
const RRW_ETAT = "sauvegarde récente : confirmée\narchives hors site : %d\nà effacer : %d\nmensuelles gardées : %d\ndernier tri : aucun\n";

/** @return array<mixed> */
function rrwAtelier(): array
{
    return (array) Yaml::parseFile(base_path('../.github/workflows/rotation-sauvegardes-reglage.yml'));
}

/** @return array{0: string, 1: int, 2: int} le bac (une archive par jour, 41 au plus), à effacer, mensuelles gardées */
function rrwServeur(string $env = RRW_ENV, int $depuis = 0): array
{
    $d = sys_get_temp_dir() . '/rrw-' . bin2hex(random_bytes(4));
    mkdir("{$d}/infra/scripts", 0755, true);
    mkdir("{$d}/sauvegardes");
    file_put_contents("{$d}/.env", $env);
    file_put_contents("{$d}/infra/scripts/backup-postgres.sh", str_replace('/opt/axion-crm-pro', $d, (string) file_get_contents(base_path('../infra/scripts/backup-postgres.sh'))));
    file_put_contents("{$d}/infra/scripts/arret-propre-files.sh", "verrouiller_mise_en_ligne() { echo verrou >> '{$d}/appels'; }\n");
    $lignes = '';
    $dernieres = []; // mois => âge de sa plus récente archive
    for ($j = $depuis; $j <= 40; $j++) {
        $date = time() - $j * 86400 + 600; // dix minutes de marge : celle de 30 jours ne bascule pas pendant l'essai
        $lignes .= sprintf("-rw-r--r-- 1 0 0 20000 Jan 1 03:00 axion_crm_%s.sql.gz.enc\n", gmdate('Ymd\THis\Z', $date));
        $dernieres[gmdate('Ym', $date)] ??= $j;
    }
    file_put_contents("{$d}/archives", $lignes);
    foreach ([
        'sshpass' => "cat >> '{$d}/demandes'; cat '{$d}/archives'",
        'crontab' => "cat '{$d}/cron' 2>/dev/null",
        'ssh' => 'echo BANNIERE-brute >&2; while [ "$1" != bash ]; do shift; done; exec "$@"',
    ] as $nom => $corps) {
        file_put_contents("{$d}/{$nom}", "#!/bin/bash\n{$corps}\n");
        chmod("{$d}/{$nom}", 0755);
    }
    file_put_contents("{$d}/cron", "0 3 * * * {$d}/infra/scripts/backup-postgres.sh >> journal 2>&1\n");
    // 10 archives ont plus de 30 jours (31 à 40) ; une mensuelle parmi elles reste.
    $aEffacer = 10 - count(array_filter($dernieres, static fn (int $j): bool => $j > 30));

    return [$d, $aEffacer, count($dernieres)];
}

/** @param array<string,string> $env */
function rrwJouer(int $etape, array $env, string $d = '/tmp'): Process
{
    $p = new Process(['bash', '-e', '-c', rrwAtelier()['jobs']['reglage']['steps'][$etape]['run']], $d, $env + [
        'PATH' => "{$d}:/usr/bin:/bin", 'HOST' => 'h', 'USER' => 'u', 'PROJET' => $d, 'SAUVEGARDES' => "{$d}/sauvegardes", 'JOURNAL' => "{$d}/journal",
    ]);
    $p->setTimeout(120);
    $p->run();

    return $p;
}

function rrwDistant(string $d, string $action, int|string $nombre = ''): Process
{
    $p = rrwJouer(2, ['ACTION' => $action, 'NOMBRE' => (string) $nombre], $d);
    expect($p->getErrorOutput())->toBe('')->and($p->getOutput())->not->toMatch('/valeur-fictive|hote\.invalid|BANNIERE|axion_crm|\/tmp|\/opt|compte|AUTRE/')
        ->and(glob("{$d}/.env.*"))->toBe([]);

    return $p;
}

function rrwAutorisation(string $d): ?string
{
    return is_file("{$d}/sauvegardes/rotation-autorisation") ? (string) file_get_contents("{$d}/sauvegardes/rotation-autorisation") : null;
}

it('à la main seulement, etat par défaut, droits en lecture, une exécution à la fois, rien d’inséré dans un script', function () {
    $w = rrwAtelier();
    $on = (array) ($w['on'] ?? $w[true]);
    $entrees = $on['workflow_dispatch']['inputs'];

    expect(array_keys($on))->toBe(['workflow_dispatch'])->and(array_keys($entrees))->toBe(['action', 'nombre_attendu', 'confirmation'])
        ->and($entrees['action']['options'])->toBe(['etat', 'allumer', 'eteindre'])->and($entrees['action']['default'])->toBe('etat')
        ->and($w['permissions'])->toBe(['contents' => 'read'])->and($w['concurrency'])->toBe(['group' => 'rotation-sauvegardes-reglage', 'cancel-in-progress' => false]);
    foreach ($w['jobs']['reglage']['steps'] as $etape) {
        expect($etape['run'] ?? '')->not->toContain('${{')->not->toContain('set -x');
    }
});

it('refuse avant la connexion : hors de main, sans OUI exact, sans nombre, action inconnue', function (string $action, string $confirmation, string $nombre, int $code, string $ref = 'refs/heads/main') {
    $p = rrwJouer(0, ['ACTION' => $action, 'CONFIRMATION' => $confirmation, 'NOMBRE' => $nombre, 'REF' => $ref]);

    expect($p->getExitCode())->toBe($code, $p->getOutput())->and($p->getOutput())->not->toContain('intrus');
})->with([
    ['etat', '', '', 0], ['allumer', 'OUI', '95', 0], ['eteindre', '', '', 0], // éteindre ne demande rien d'autre
    ['etat', '', '', 1, 'refs/heads/autre'], ['eteindre', 'OUI', '', 1, 'refs/tags/main'],
    ['allumer', '', '95', 1], ['allumer', 'oui', '95', 1], ['allumer', 'OUI ', '95', 1],
    ['allumer', 'OUI', '', 1], ['allumer', 'OUI', '-1', 1], ['allumer', 'OUI', '095', 1], ['allumer', 'OUI', '95; id', 1], ['allumer', 'OUI', "95\nintrus", 1], ['allumer', 'OUI', '99999', 1],
    ['detruire', 'OUI', '95', 1],
]);

it('etat : lecture seule, des mots et des nombres', function () {
    [$d, $aEffacer, $mensuelles] = rrwServeur();
    $p = rrwDistant($d, 'etat');

    expect($p->getExitCode())->toBe(0)->and($p->getOutput())->toBe("réglage : éteint\nautorisation unique : absente\n" . sprintf(RRW_ETAT, 41, $aEffacer, $mensuelles))
        ->and(file_get_contents("{$d}/.env"))->toBe(RRW_ENV)->and(rrwAutorisation($d))->toBeNull()
        ->and(file_get_contents("{$d}/demandes"))->toBe("cd /home/axion-crm-backups\nls -ln\n");
});

it('etat : le dernier tri du journal de nuit est redit, sans rien d’autre', function (string $journal, string $dit) {
    [$d] = rrwServeur(RRW_ENV . RRW_CLE . "=oui\n");
    file_put_contents("{$d}/journal", "[2027-01-01T03:00:00Z]   Suppression distante: axion_crm_x (hote.invalid)\n{$journal}");
    file_put_contents("{$d}/sauvegardes/rotation-autorisation", "97 1000000000\n");

    expect(rrwDistant($d, 'etat')->getOutput())->toContain("dernier tri {$dit}\n")->toContain('réglage : douteux')->toContain('autorisation unique : périmée');
})->with([
    ["[2027-01-02T03:04:05Z]   Rotation distante : 95 archive(s) réellement effacée(s), 2 encore présente(s).\n", '(2027-01-02) : 95 effacée(s), 2 encore présente(s)'],
    ["[2027-01-02T03:04:05Z]   ⚠️ Plafond de sécurité : 12 effacement(s) prévu(s), 5 au plus : AUCUNE archive effacée.\n", '(2027-01-02) : bloqué par le plafond, 12 prévu(s)'],
    ["[2027-01-02T03:04:05Z]   ⚠️ Relecture du dépôt impossible : nombre réellement effacé inconnu.\n", '(2027-01-02) : relecture impossible'],
]);

it('allumer : une seule ligne posée et relue, autorisation de nombre + 2, rien d’effacé ; puis eteindre', function (string $avant) {
    [$d, $aEffacer] = rrwServeur(RRW_ENV . $avant);
    $p = rrwDistant($d, 'allumer', $aEffacer);

    expect($p->getExitCode())->toBe(0, $p->getOutput())->and($p->getOutput())->toEndWith("réglage : allumé\nautorisation unique : en attente (" . ($aEffacer + 2) . " au plus)\n")
        ->and(file_get_contents("{$d}/.env"))->toBe(RRW_ENV . RRW_CLE . "=OUI\n")
        ->and(rrwAutorisation($d))->toMatch('/^' . ($aEffacer + 2) . " \\d{10}\n$/")
        ->and(file_get_contents("{$d}/demandes"))->not->toContain('rm ')->and(file_get_contents("{$d}/appels"))->toBe("verrou\n");

    $p = rrwDistant($d, 'eteindre');

    expect($p->getExitCode())->toBe(0)->and($p->getOutput())->toBe("réglage : éteint\nautorisation unique : absente\n")
        ->and(file_get_contents("{$d}/.env"))->toBe(RRW_ENV . RRW_CLE . "=NON\n")->and(rrwAutorisation($d))->toBeNull();
})->with(['absente' => '', 'en double' => RRW_CLE . "=NON\n export " . RRW_CLE . " = OUI\n"]);

it('allumer : refusé, et rien n’est écrit', function (string $cas, string $dit) {
    [$d, $aEffacer] = rrwServeur(RRW_ENV, $cas === 'ancienne' ? 2 : 0);
    $sauvegarde = "{$d}/infra/scripts/backup-postgres.sh";
    match ($cas) {
        'cron' => file_put_contents("{$d}/cron", "# 0 3 * * * backup-postgres.sh\n"),
        'version' => file_put_contents($sauvegarde, "echo vraie-sauvegarde >> '{$d}/appels'\n"),
        'liste' => file_put_contents("{$d}/archives", ''),
        'mensuelle' => file_put_contents($sauvegarde, str_replace('Archive mensuelle gardée', 'x', (string) file_get_contents($sauvegarde))),
        default => null,
    };
    $p = rrwDistant($d, 'allumer', $cas === 'nombre' ? $aEffacer + 1 : $aEffacer);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toContain("refusé : {$dit}\n")
        ->and(file_get_contents("{$d}/.env"))->toBe(RRW_ENV)->and(rrwAutorisation($d))->toBeNull()
        ->and((string) @file_get_contents("{$d}/appels"))->not->toContain('vraie-sauvegarde');
})->with([
    ['nombre', 'le nombre à effacer diffère du nombre attendu'],
    ['ancienne', 'sauvegarde récente non confirmée'],
    ['mensuelle', 'aucune archive mensuelle gardée'],
    ['liste', 'liste indisponible'],
    ['cron', 'sauvegarde de nuit non planifiée'],
    ['version', 'le serveur n’a pas encore la version qui trie'],
]);

it('allumer : écriture en échec, le fichier de réglages revient à l’identique et aucune autorisation ne reste', function (string $panne) {
    [$d, $aEffacer] = rrwServeur(RRW_ENV . RRW_CLE . "=NON\n# sans fin de ligne");
    $avant = file_get_contents("{$d}/.env");
    if ($panne === 'réglage') { // le retrait des anciennes lignes ne se fait pas : la relecture voit un doublon
        file_put_contents("{$d}/sed", "#!/bin/bash\n[ \"\$1\" = -i ] && exit 0\nexec /usr/bin/sed \"\$@\"\n");
        chmod("{$d}/sed", 0755);
    } else {
        mkdir("{$d}/sauvegardes/rotation-autorisation");
    }
    $p = rrwDistant($d, 'allumer', $aEffacer);

    expect($p->getExitCode())->toBe(1)->and($p->getOutput())->toContain("retour arrière : fait\n")
        ->and(file_get_contents("{$d}/.env"))->toBe($avant)->and(rrwAutorisation($d))->toBeNull();
})->with(['réglage', 'autorisation']);

it('eteindre marche même sans liste, sans planification et avec une version ancienne', function () {
    [$d] = rrwServeur(RRW_ENV . RRW_CLE . "=OUI\n");
    unlink("{$d}/cron");
    file_put_contents("{$d}/infra/scripts/backup-postgres.sh", "exit 1\n");

    expect(rrwDistant($d, 'eteindre')->getExitCode())->toBe(0)->and(file_get_contents("{$d}/.env"))->toBe(RRW_ENV . RRW_CLE . "=NON\n");
});

afterEach(function (): void {
    exec('rm -rf ' . escapeshellarg(sys_get_temp_dir()) . '/rrw-????????');
});
