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
        rm\ *)    [ "$argument" = "${FAUX_RM_EN_ECHEC:-}" ] || rm -f "${FAUX_DEPOT:?}/${argument:?}" ;;
    esac
done
SH;

// Horloge simulée : « maintenant » vaut $FAUX_MAINTENANT pour `date` sans -d et pour « il y a … ».
const ROTATION_HS_FAUX_DATE = <<<'SH'
#!/usr/bin/env bash
[ -n "${FAUX_MAINTENANT:-}" ] || exec /usr/bin/date "$@"
expr="$FAUX_MAINTENANT"
args=()
while [ $# -gt 0 ]; do
    if [ "$1" = -d ]; then
        case "$2" in [0-9][0-9][0-9][0-9]-*) expr="$2" ;; *) expr="$FAUX_MAINTENANT $2" ;; esac
        shift 2
    else args+=("$1"); shift; fi
done
exec /usr/bin/date -d "$expr" "${args[@]}"
SH;

// Horloge figée : les mensuelles gardées dépendent du calendrier.
const ROTATION_HS_MAINTENANT = '2027-03-15 12:00:00 UTC';

function rotationHsNom(int $jours, bool $chiffree = true): string
{
    return 'axion_crm_' . gmdate('Ymd\THis\Z', (int) strtotime(ROTATION_HS_MAINTENANT) - $jours * 86400) . '.sql.gz' . ($chiffree ? '.enc' : '');
}

/**
 * @param  array<string,int>  $depot  nom => taille
 * @param  array<string,string>  $env
 * @param  ?string  $autorisation  contenu du fichier d'autorisation unique (`{h-N}` = il y a N heures) ; null = aucun
 * @param  ?string  $reglages  `.env` du serveur simulé ; null = pas de fichier
 * @return array{code:int,sortie:string,effacees:list<string>,restantes:list<string>,local:bool,autorisation:bool}
 */
function rotationHsJouer(array $depot, array $env = [], ?string $autorisation = '9999 {h-1}', ?string $reglages = null): array
{
    $racine = sys_get_temp_dir() . '/rotation-hs-' . bin2hex(random_bytes(6));
    mkdir("{$racine}/bin", 0700, true);
    mkdir("{$racine}/depot");
    foreach (['docker' => ROTATION_HS_FAUX_DOCKER, 'sshpass' => ROTATION_HS_FAUX_SSHPASS, 'date' => ROTATION_HS_FAUX_DATE] as $nom => $corps) {
        file_put_contents("{$racine}/bin/{$nom}", $corps);
        chmod("{$racine}/bin/{$nom}", 0700);
    }
    foreach ($depot as $nom => $taille) {
        file_put_contents("{$racine}/depot/{$nom}", str_repeat('x', $taille));
    }

    mkdir("{$racine}/local");
    if ($autorisation !== null) {
        $maintenant = (int) strtotime($env['FAUX_MAINTENANT'] ?? ROTATION_HS_MAINTENANT);
        file_put_contents("{$racine}/local/rotation-autorisation", preg_replace_callback('/\{h-(\d+)\}/', static fn (array $m): string => (string) ($maintenant - 3600 * (int) $m[1]), $autorisation) . "\n");
    }
    // Le vrai script, son dossier de projet déplacé dans le bac : c'est ce `.env` qu'il lit.
    $script = "{$racine}/backup-postgres.sh";
    file_put_contents($script, str_replace('/opt/axion-crm-pro', $racine, (string) file_get_contents(base_path('../infra/scripts/backup-postgres.sh'))));
    if ($reglages !== null) {
        file_put_contents("{$racine}/.env", $reglages);
    }

    $processus = new Process(['bash', $script], null, $env + [
        'PATH' => "{$racine}/bin:" . getenv('PATH'),
        'FAUX_DEPOT' => "{$racine}/depot",
        'FAUX_MAINTENANT' => ROTATION_HS_MAINTENANT,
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
        'local' => (glob("{$racine}/local/axion_crm_*") ?: []) !== [],
        'autorisation' => is_file("{$racine}/local/rotation-autorisation"),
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

    // Un SEUL endroit peut la poser : l'atelier de réglage, à la main, avec confirmation.
    expect(explode("\n", trim($git->getOutput())))->toBe(['.github/workflows/rotation-sauvegardes-reglage.yml', 'infra/scripts/backup-postgres.sh']);
    // Le `.env` n'est jamais chargé en entier : deux familles de clés, et ce réglage lu à part.
    expect((string) file_get_contents("{$racine}/infra/scripts/backup-postgres.sh"))
        ->toContain("grep -E '^(SB_|BACKUP_ENCRYPTION_PASSPHRASE)'");
});

const ROTATION_HS_LISTE = ['ROTATION_A_BLANC_SEULE' => '1', 'BACKUP_ENCRYPTION_PASSPHRASE' => false];

test('passage à blanc seul — même liste que la rotation, sans sauvegarde, sans effacement, même avec OUI', function (array $env) {
    $depot = rotationHsDepot(0, 70);
    $r = rotationHsJouer($depot, ROTATION_HS_LISTE + $env);
    // Plus de 30 jours : 40 archives, dont celle du 31 janvier, gardée comme mensuelle.
    $attendues = array_diff(array_keys(array_slice($depot, -40, null, true)), [rotationHsNom(43, false)]);
    preg_match_all('/serait effacée : (\S+) /', $r['sortie'], $m);

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['effacees'])->toBe([])
        ->and($r['restantes'])->toHaveCount(71) // aucune archive ajoutée
        ->and($r['local'])->toBeFalse()->and($r['sortie'])->not->toContain('pg_dump')
        ->and($m[1])->toEqualCanonicalizing(array_values($attendues))
        ->and($r['sortie'])->toContain('À BLANC : 39 archive(s) à effacer, aucune effacée, 32 gardée(s).');
})->with(['sans confirmation' => [[]], 'avec OUI' => [ROTATION_HS_OUI]]);

test('passage à blanc seul — dernière archive trop ancienne ou trop petite : rien ne serait effacé', function (array $derniere) {
    $r = rotationHsJouer($derniere + rotationHsDepot(31, 70), ROTATION_HS_LISTE);

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['sortie'])->toContain('non confirmée')->toContain('À BLANC : 0 archive(s)');
})->with([
    'ancienne' => [fn (): array => [rotationHsNom(2) => 20000]],
    'trop petite' => [fn (): array => [rotationHsNom(0) => 50]],
    'dépôt illisible' => [fn (): array => []],
]);

/** Nom d'archive à une date donnée (« 2026-07-31 », heure « 030000 »). */
function rotationHsLe(string $jour, string $heure = '030000'): string
{
    return 'axion_crm_' . str_replace('-', '', $jour) . "T{$heure}Z.sql.gz.enc";
}

/**
 * Passage réel (« OUI ») à la date simulée : 30 archives récentes valides, plus les anciennes données.
 *
 * @param  array<string,int>  $anciennes
 * @return array{gardees:list<string>,sortie:string,mensuelles:list<string>}
 */
function rotationHsPaliers(string $maintenant, array $anciennes, int $recentes = 30): array
{
    $depot = $anciennes;
    for ($j = 1; $j <= $recentes; $j++) {
        $depot['axion_crm_' . gmdate('Ymd\THis\Z', (int) strtotime("{$maintenant} 03:00 UTC") - $j * 72000) . '.sql.gz.enc'] = 20000;
    }
    $r = rotationHsJouer($depot, ROTATION_HS_OUI + ['FAUX_MAINTENANT' => "{$maintenant} 12:00:00 UTC"]);
    expect($r['code'])->toBe(0, $r['sortie']);
    preg_match_all('/Archive mensuelle gardée : (\S+) /', $r['sortie'], $m);

    return ['gardees' => array_values(array_intersect(array_keys($anciennes), $r['restantes'])), 'sortie' => $r['sortie'], 'mensuelles' => $m[1]];
}

test('paliers — la dernière archive valable de chaque mois reste, les autres anciennes partent', function () {
    $anciennes = array_fill_keys([
        rotationHsLe('2026-09-29'), rotationHsLe('2026-09-30'),
        rotationHsLe('2026-10-30'), rotationHsLe('2026-10-31', '030000'), rotationHsLe('2026-10-31', '150000'),
        rotationHsLe('2026-11-02'),
    ], 20000);
    $r = rotationHsPaliers('2027-01-15', $anciennes);
    $attendues = [rotationHsLe('2026-09-30'), rotationHsLe('2026-10-31', '150000'), rotationHsLe('2026-11-02')];

    expect($r['gardees'])->toBe($attendues)->and(array_slice($r['mensuelles'], 0, 3))->toBe($attendues)
        ->and($r['sortie'])->toContain('(mois 2026-10, 20000 octets)');
});

test('paliers — une archive trop petite ne peut pas être celle du mois ; un mois sans archive valable n’en garde aucune', function () {
    $anciennes = [rotationHsLe('2026-09-20') => 20000, rotationHsLe('2026-09-30') => 50, rotationHsLe('2026-11-30') => 50];
    $r = rotationHsPaliers('2027-01-15', $anciennes);

    expect($r['gardees'])->toBe([rotationHsLe('2026-09-20')])
        ->and(implode(' ', $r['mensuelles']))->not->toContain('20260930')->not->toContain('20261130');
});

test('paliers — une archive tronquée (envoi coupé) ne prend pas la place de la bonne archive du mois', function () {
    $anciennes = [rotationHsLe('2026-10-29') => 30000, rotationHsLe('2026-10-30') => 30000, rotationHsLe('2026-10-31') => 12000];

    expect(rotationHsPaliers('2027-01-15', $anciennes)['gardees'])->toBe([rotationHsLe('2026-10-30')]);
});

test('paliers — limite des 6 mois, à cheval sur deux années', function (string $maintenant, array $gardees) {
    $anciennes = array_fill_keys(array_map(rotationHsLe(...), ['2026-06-30', '2026-07-31', '2026-08-31']), 20000);

    expect(rotationHsPaliers($maintenant, $anciennes)['gardees'])->toBe(array_map(rotationHsLe(...), $gardees));
})->with([
    'le dernier jour de janvier, juillet reste' => ['2027-01-31', ['2026-07-31', '2026-08-31']],
    'le premier février, juillet part' => ['2027-02-01', ['2026-08-31']],
    'en décembre, juin reste' => ['2026-12-31', ['2026-06-30', '2026-07-31', '2026-08-31']],
]);

test('paliers — moins de 30 archives valables : rien n’est effacé, même au-delà de 6 mois', function () {
    $anciennes = [rotationHsLe('2025-01-10') => 20000, rotationHsLe('2025-01-31') => 20000];

    expect(rotationHsPaliers('2027-01-15', $anciennes, 20)['gardees'])->toBe(array_keys($anciennes));
});

test('paliers — sauvegarde du jour non confirmée : ni effacement ni liste mensuelle', function () {
    $r = rotationHsJouer([rotationHsLe('2026-09-30') => 20000], ROTATION_HS_LISTE + ['FAUX_MAINTENANT' => '2027-01-15 12:00:00 UTC']);

    expect($r['sortie'])->toContain('non confirmée')->not->toContain('mensuelle gardée');
});

const ROTATION_HS_ENV_OUI = "AUTRE=1\nCONFIRMER_ROTATION_HORS_SITE=OUI\n";

test('réglage du serveur — la sauvegarde de nuit lit OUI dans le .env et trie', function () {
    $r = rotationHsJouer(rotationHsDepot(31, 70), reglages: ROTATION_HS_ENV_OUI);

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['effacees'])->toHaveCount(11)->and($r['restantes'])->toHaveCount(30)
        ->and($r['sortie'])->toContain('11 archive(s) réellement effacée(s), 0 encore présente(s).');
});

test('réglage du serveur — absent, vide, voisin, doublé ou illisible : à blanc, même si l’environnement dit OUI', function (string $reglages) {
    $r = rotationHsJouer(rotationHsDepot(31, 70), ROTATION_HS_OUI, reglages: $reglages);

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['effacees'])->toBe([])->and($r['autorisation'])->toBeTrue()
        ->and($r['sortie'])->toContain('serait effacée');
})->with([
    'absent' => "AUTRE=1\n", 'vide' => "CONFIRMER_ROTATION_HORS_SITE=\n", 'minuscules' => "CONFIRMER_ROTATION_HORS_SITE=oui\n",
    'guillemets' => "CONFIRMER_ROTATION_HORS_SITE=\"OUI\"\n", 'espace' => "CONFIRMER_ROTATION_HORS_SITE=OUI \n", 'retour DOS' => "CONFIRMER_ROTATION_HORS_SITE=OUI\r\n",
    'commenté' => "#CONFIRMER_ROTATION_HORS_SITE=OUI\n", 'doublé' => "CONFIRMER_ROTATION_HORS_SITE=OUI\nCONFIRMER_ROTATION_HORS_SITE=OUI\n",
    'contredit' => "CONFIRMER_ROTATION_HORS_SITE=OUI\n export CONFIRMER_ROTATION_HORS_SITE=NON\n",
]);

test('réglage du serveur — un passage à blanc seul n’efface jamais et garde l’autorisation', function () {
    $r = rotationHsJouer(rotationHsDepot(0, 70), ROTATION_HS_LISTE, reglages: ROTATION_HS_ENV_OUI);

    expect($r['effacees'])->toBe([])->and($r['autorisation'])->toBeTrue()->and($r['sortie'])->toContain('À BLANC : 39 archive(s)');
});

test('plafond — plus de 5 effacements prévus sans autorisation : aucun ; 5 passent', function () {
    $r = rotationHsJouer(rotationHsDepot(31, 65), autorisation: null, reglages: ROTATION_HS_ENV_OUI); // 6 prévus

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['effacees'])->toBe([])
        ->and($r['sortie'])->toContain('Plafond de sécurité : 6 effacement(s) prévu(s), 5 au plus : AUCUNE archive effacée.');

    $r = rotationHsJouer(rotationHsDepot(31, 64), autorisation: null, reglages: ROTATION_HS_ENV_OUI);

    expect($r['effacees'])->toHaveCount(5);
});

test('autorisation unique — elle sert une fois, jusqu’à son nombre, puis disparaît', function (string $autorisation, int $effacees, bool $reste) {
    $r = rotationHsJouer(rotationHsDepot(31, 70), autorisation: $autorisation, reglages: ROTATION_HS_ENV_OUI); // 11 prévus

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['effacees'])->toHaveCount($effacees)->and($r['autorisation'])->toBe($reste);
})->with([
    'suffisante, juste' => ['11 {h-1}', 11, false],
    'presque 48 h' => ['13 {h-47}', 11, false],
    'dépassée' => ['10 {h-1}', 0, true],
    'périmée' => ['13 {h-49}', 0, false],
    'datée du futur' => ['13 9999999999', 0, false],
    'illisible' => ['beaucoup', 0, false],
]);

test('autorisation unique — un petit tri la retire aussi ; une sauvegarde non confirmée la garde', function () {
    $r = rotationHsJouer(rotationHsDepot(31, 60), autorisation: '13 {h-1}', reglages: ROTATION_HS_ENV_OUI); // 1 prévu

    expect($r['effacees'])->toHaveCount(1)->and($r['autorisation'])->toBeFalse();

    $r = rotationHsJouer(rotationHsDepot(31, 70), ['FAUX_ENVOI_TRONQUE' => '1'], '13 {h-1}', ROTATION_HS_ENV_OUI);

    expect($r['effacees'])->toBe([])->and($r['autorisation'])->toBeTrue();
});

test('relecture — un effacement qui n’a pas eu lieu se voit, sans faire échouer la sauvegarde', function () {
    $depot = rotationHsDepot(31, 70);
    $r = rotationHsJouer($depot, ['FAUX_RM_EN_ECHEC' => array_key_last($depot)], reglages: ROTATION_HS_ENV_OUI);

    expect($r['code'])->toBe(0, $r['sortie'])->and($r['effacees'])->toHaveCount(10)
        ->and($r['sortie'])->toContain('10 archive(s) réellement effacée(s), 1 encore présente(s).')->toContain('Effacement incomplet');
});

test('tri réel en régime — ni mensuelle ni moins de 30 jours effacée, et le lendemain le tri continue', function () {
    $recentes = rotationHsDepot(1, 30); // celle de 30 jours juste : gardée ce jour-là
    $mensuelle = rotationHsNom(43, false); // 31 janvier
    $depot = $recentes + rotationHsDepot(31, 70);
    $r = rotationHsJouer($depot, autorisation: '42 {h-9}', reglages: ROTATION_HS_ENV_OUI);

    expect($r['effacees'])->toHaveCount(39)->and($r['restantes'])->toContain($mensuelle, ...array_keys($recentes))
        ->and($r['autorisation'])->toBeFalse();

    // Le lendemain, sans autorisation : l'archive qui vient de dépasser 30 jours part seule.
    $hier = array_diff_key($depot, array_flip($r['effacees'])) + [rotationHsNom(0) => 20000];
    $suite = rotationHsJouer($hier, ['FAUX_MAINTENANT' => '2027-03-16 12:00:00 UTC'], null, ROTATION_HS_ENV_OUI);

    expect($suite['effacees'])->toBe([rotationHsNom(30)])->and($suite['restantes'])->toContain($mensuelle);
});
