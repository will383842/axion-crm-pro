<?php

/**
 * Rotation hors site de `backup-postgres.sh` : le script est JOUÉ en entier sur un faux
 * dépôt d'archives (faux `docker` et `sshpass` en tête du PATH, aucun réseau).
 * Effacement à blanc par défaut ; au moins 30 jours d'âge et 30 archives gardées.
 */

use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

const ROTATION_HS_FAUX_DOCKER = <<<'SH'
#!/usr/bin/env bash
case "$*" in
  *"SELECT extname"*) echo pgcrypto ;;
  *psql*)             echo 'CREATE EXTENSION IF NOT EXISTS pgcrypto WITH SCHEMA public;' ;;
  *pg_dumpall*)       echo 'CREATE ROLE axion_app;' ;;
  *pg_dump*)
    [ -n "${FAUX_SANS_DROITS:-}" ] || echo 'GRANT SELECT ON TABLE public.t TO axion_app;'
    echo 'CREATE EXTENSION IF NOT EXISTS pgcrypto WITH SCHEMA public;'
    head -c 40000 /dev/urandom | base64 ;;
esac
SH;

// `sshpass -p X scp|sftp …` : le dépôt distant est le dossier $FAUX_DEPOT.
const ROTATION_HS_FAUX_SSHPASS = <<<'SH'
#!/usr/bin/env bash
shift 2
if [ "$1" = scp ]; then
    [ -z "${FAUX_ENVOI_EN_ECHEC:-}" ] || exit 1
    source_locale="${@: -2:1}"
    cible="$FAUX_DEPOT/$(basename "$source_locale")"
    if [ -n "${FAUX_ENVOI_TRONQUE:-}" ]; then head -c 100 "$source_locale" > "$cible"; else cp "$source_locale" "$cible"; fi
    exit 0
fi
while read -r commande argument reste; do
    case "$commande $argument" in
        "ls -1")  ls -1 "$FAUX_DEPOT" ;;
        "ls -ln") for f in "$FAUX_DEPOT"/*; do
                      printf -- '-rw-r--r--    ? 1000     1000     %12s Jan  1 03:00 %s\n' "$(stat -c%s "$f")" "$(basename "$f")"
                  done ;;
        rm\ *)    rm -f "$FAUX_DEPOT/$argument" ;;
    esac
done
SH;

function rotationHsNom(int $jours, bool $chiffree = true): string
{
    return 'axion_crm_' . gmdate('Ymd\THis\Z', time() - $jours * 86400) . '.sql.gz' . ($chiffree ? '.enc' : '');
}

/**
 * @param  array<string,int>  $depot  nom => taille
 * @param  array<string,string>  $env
 * @return array{code:int,sortie:string,effacees:list<string>,restantes:list<string>,local:bool}
 */
function rotationHsJouer(array $depot, array $env = []): array
{
    $racine = sys_get_temp_dir() . '/rotation-hs-' . bin2hex(random_bytes(6));
    mkdir("{$racine}/bin", 0700, true);
    mkdir("{$racine}/depot");
    foreach (['docker' => ROTATION_HS_FAUX_DOCKER, 'sshpass' => ROTATION_HS_FAUX_SSHPASS] as $nom => $corps) {
        file_put_contents("{$racine}/bin/{$nom}", $corps);
        chmod("{$racine}/bin/{$nom}", 0700);
    }
    foreach ($depot as $nom => $taille) {
        file_put_contents("{$racine}/depot/{$nom}", str_repeat('x', $taille));
    }

    $processus = new Process(['bash', base_path('../infra/scripts/backup-postgres.sh')], null, $env + [
        'PATH' => "{$racine}/bin:" . getenv('PATH'),
        'FAUX_DEPOT' => "{$racine}/depot",
        'BACKUP_DIR' => "{$racine}/local",
        'SB_HOST' => 'depot.invalid',
        'SB_USER' => 'essai',
        'SB_PASSWORD' => 'essai',
        'BACKUP_ENCRYPTION_PASSPHRASE' => 'essai',
        'CONFIRMER_ROTATION_HORS_SITE' => false,
        'SAUVEGARDE_ESSAI_LOCAL' => false,
    ]);
    $processus->run();

    $restantes = array_values(array_diff(scandir("{$racine}/depot") ?: [], ['.', '..']));
    $resultat = [
        'code' => (int) $processus->getExitCode(),
        'sortie' => $processus->getOutput() . $processus->getErrorOutput(),
        'effacees' => array_values(array_diff(array_keys($depot), $restantes)),
        'local' => is_dir("{$racine}/local"),
        'restantes' => $restantes,
    ];
    (new Process(['rm', '-rf', $racine]))->run();

    return $resultat;
}

/** @return array<string,int> archives âgées de $de à $a jours, une sur deux non chiffrée */
function rotationHsDepot(int $de, int $a, int $taille = 20000): array
{
    $depot = [];
    foreach (range($de, $a) as $jours) {
        $depot[rotationHsNom($jours, $jours % 2 === 0)] = $taille;
    }

    return $depot;
}

const ROTATION_HS_OUI = ['CONFIRMER_ROTATION_HORS_SITE' => 'OUI'];

test('rotation hors site — à blanc par défaut : liste nom, date et taille, n’efface rien', function () {
    $depot = rotationHsDepot(31, 70);
    $r = rotationHsJouer($depot);

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['effacees'])->toBe([]);
    // 41 archives avec celle du jour : 11 seraient effacées, les plus anciennes d'abord.
    expect(substr_count($r['sortie'], 'serait effacée'))->toBe(11);
    foreach (array_slice(array_keys($depot), -2) as $nom) { // une chiffrée, une non chiffrée ; noms déjà tirés, l'horloge avance
        $date = substr($nom, 10, 4) . '-' . substr($nom, 14, 2) . '-' . substr($nom, 16, 2);
        expect($r['sortie'])->toMatch('/serait effacée : ' . preg_quote($nom, '/') . " \\(date {$date} .*20000 octets\\)/");
    }
});

test('rotation hors site — seule la valeur OUI exacte efface', function (string $valeur) {
    $r = rotationHsJouer(rotationHsDepot(31, 70), ['CONFIRMER_ROTATION_HORS_SITE' => $valeur]);

    expect($r['effacees'])->toBe([])->and($r['sortie'])->toContain('serait effacée');
})->with(['oui', '1', 'true', 'NON', '']);

test('rotation hors site — confirmée : les chiffrées aussi, les plus anciennes, 30 archives gardées', function () {
    $depot = rotationHsDepot(31, 70);
    $r = rotationHsJouer($depot, ROTATION_HS_OUI);
    $attendues = array_keys(array_slice($depot, -11, null, true));

    expect($r['code'])->toBe(0, $r['sortie']);
    expect($r['effacees'])->toEqualCanonicalizing($attendues);
    expect($r['restantes'])->toHaveCount(30);
    expect(array_filter($r['effacees'], fn (string $n): bool => str_ends_with($n, '.enc')))->not->toBeEmpty();
});

test('rotation hors site — jamais moins de 30 jours, même avec beaucoup d’archives ou un réglage plus court', function () {
    $recentes = [];
    foreach (range(1, 29) as $jours) {
        $recentes[rotationHsNom($jours)] = 20000;
        $recentes[rotationHsNom($jours, false)] = 20000;
    }
    $anciennes = rotationHsDepot(40, 42);
    $r = rotationHsJouer($recentes + $anciennes, ROTATION_HS_OUI + ['RETENTION_REMOTE_DAYS' => '1']);

    expect($r['effacees'])->toEqualCanonicalizing(array_keys($anciennes));
});

test('rotation hors site — 30 archives au plus : tout est gardé, même ancien', function () {
    $r = rotationHsJouer(rotationHsDepot(100, 128), ROTATION_HS_OUI); // 29 + celle du jour

    expect($r['effacees'])->toBe([])->and($r['restantes'])->toHaveCount(30);
});

test('rotation hors site — une archive trop petite ne compte pas parmi les 30 gardées', function () {
    $tronquees = rotationHsDepot(1, 10, 50);
    $r = rotationHsJouer($tronquees + rotationHsDepot(100, 128), ROTATION_HS_OUI);

    expect($r['effacees'])->toBe([]);
});

test('rotation hors site — un autre fichier du dépôt n’est ni compté ni effacé', function () {
    $r = rotationHsJouer(rotationHsDepot(31, 59) + ['notes.txt' => 20000, 'autre_20000101T000000Z.sql.gz' => 20000], ROTATION_HS_OUI);

    expect($r['effacees'])->toBe([]);
});

test('rotation hors site — sauvegarde du jour en échec ou non contrôlée : rien n’est effacé', function (string $panne, int $code) {
    $r = rotationHsJouer(rotationHsDepot(31, 70), ROTATION_HS_OUI + [$panne => '1']);

    expect($r['effacees'])->toBe([])->and($r['code'])->toBe($code, $r['sortie']);
})->with([
    'envoi en échec' => ['FAUX_ENVOI_EN_ECHEC', 1],
    'contrôle des droits en échec' => ['FAUX_SANS_DROITS', 1],
    'archive du jour tronquée hors site' => ['FAUX_ENVOI_TRONQUE', 0],
]);

test('rotation hors site — l’effacement réel n’est allumé nulle part', function () {
    $racine = base_path('..');
    $git = new Process(['git', '-C', $racine, 'grep', '-l', 'CONFIRMER_ROTATION_HORS_SITE', '--', '.', ':!backend/tests']);
    $git->run();

    expect(trim($git->getOutput()))->toBe('infra/scripts/backup-postgres.sh');
    // Le `.env` du serveur ne peut pas l'allumer : le script n'en lit que deux familles de clés.
    expect((string) file_get_contents("{$racine}/infra/scripts/backup-postgres.sh"))
        ->toContain("grep -E '^(SB_|BACKUP_ENCRYPTION_PASSPHRASE)'");
});

const ROTATION_HS_LISTE = ['ROTATION_A_BLANC_SEULE' => '1', 'BACKUP_ENCRYPTION_PASSPHRASE' => false];

test('passage à blanc seul — même liste que la rotation, sans sauvegarde, sans effacement, même avec OUI', function (array $env) {
    $depot = rotationHsDepot(0, 70);
    $r = rotationHsJouer($depot, ROTATION_HS_LISTE + $env);
    preg_match_all('/serait effacée : (\S+) /', $r['sortie'], $m);

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['effacees'])->toBe([])
        ->and($r['restantes'])->toHaveCount(71) // aucune archive ajoutée
        ->and($r['local'])->toBeFalse()->and($r['sortie'])->not->toContain('pg_dump')
        ->and($m[1])->toEqualCanonicalizing(array_keys(array_slice($depot, -40, null, true)))
        ->and($r['sortie'])->toContain('À BLANC : 40 archive(s) à effacer, aucune effacée, 31 gardée(s).');
})->with(['sans confirmation' => [[]], 'avec OUI' => [ROTATION_HS_OUI]]);

test('passage à blanc seul — dernière archive trop ancienne ou trop petite : rien ne serait effacé', function (array $derniere) {
    $r = rotationHsJouer($derniere + rotationHsDepot(31, 70), ROTATION_HS_LISTE);

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['sortie'])->toContain('non confirmée')->toContain('À BLANC : 0 archive(s)');
})->with([
    'ancienne' => [fn (): array => [rotationHsNom(2) => 20000]],
    'trop petite' => [fn (): array => [rotationHsNom(0) => 50]],
    'dépôt illisible' => [fn (): array => []],
]);
