<?php

/**
 * GARDE DE L'ATELIER « rotation hors site à blanc » : lecture seule, liste CHIFFRÉE en pièce jointe (1 jour), journal public qui ne dit
 * que « déposée » ou « indisponible ». L'étape et le script du serveur sont JOUÉS ensemble (ssh simulé, clé d'essai, fausse sauvegarde).
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const RAB_ATELIER = 'rotation-sauvegardes-a-blanc.yml';
const RAB_SCRIPT = 'infra/scripts/rotation-a-blanc.sh';
const RAB_CERTIFICAT = 'infra/cles/controle-serveur-certificat.crt';
const RAB_EMPREINTE = 'A8:48:DB:BE:82:16:7B:C7:3D:C9:FB:19:F3:96:EE:32:8A:0D:8B:AC:B8:AC:F1:F9:5B:00:19:75:A8:E7:5D:B8';
const RAB_BILAN = "[2026-01-01T03:00:00Z]   Rotation distante À BLANC : 1 archive(s) à effacer, aucune effacée, 40 gardée(s).\n";
const RAB_LISTE = "[2026-01-01T03:00:00Z]   41 archive(s) hors-site listée(s)\n"
    . "[2026-01-01T03:00:00Z]   À BLANC — serait effacée : axion_crm_20251001T030000Z.sql.gz.enc (date 2025-10-01 03:00 UTC, 20000 octets)\n"
    . "[2026-01-01T03:00:00Z]   Archive mensuelle gardée : axion_crm_20250930T030000Z.sql.gz.enc (mois 2025-09, 20000 octets)\n"
    . "fuite hote.invalid\n" . RAB_BILAN;

/** @return array<mixed> */
function rabAtelier(string $fichier = RAB_ATELIER): array
{
    return (array) Yaml::parseFile(base_path('../.github/workflows/' . $fichier));
}

/** @return array<mixed> */
function rabEtape(string $id, string $fichier = RAB_ATELIER): array
{
    $etapes = (array) array_values((array) rabAtelier($fichier)['jobs'])[0]['steps'];

    return array_values(array_filter($etapes, static fn (array $e): bool => ($e['id'] ?? '') === $id))[0] ?? [];
}

/** Un bac : le script du dépôt (empreinte et adresse du projet d'essai) et une fausse sauvegarde qui note comment elle est lancée. */
function rabBac(string $sortie = RAB_LISTE, int $code = 0, bool $modeConnu = true): string
{
    $d = sys_get_temp_dir() . '/rab-' . bin2hex(random_bytes(5));
    foreach (['bin', 'projet/infra/scripts', 'runner', 'depot/infra/scripts', 'depot/infra/cles'] as $sous) {
        mkdir("{$d}/{$sous}", 0755, true);
    }
    exec("openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=essai -keyout {$d}/essai.cle -out {$d}/essai.pem 2>/dev/null");
    $empreinte = explode('=', trim((string) shell_exec("openssl x509 -noout -fingerprint -sha256 -in {$d}/essai.pem")))[1];
    $script = (string) file_get_contents(base_path('../' . RAB_SCRIPT));
    expect(substr_count($script, RAB_EMPREINTE))->toBe(1);
    file_put_contents("{$d}/depot/" . RAB_SCRIPT, str_replace([RAB_EMPREINTE, '/opt/axion-crm-pro'], [$empreinte, "{$d}/projet"], $script));
    copy("{$d}/essai.pem", "{$d}/depot/" . RAB_CERTIFICAT);
    file_put_contents("{$d}/rendu", $sortie);
    $mode = $modeConnu ? 'if [ "${ROTATION_A_BLANC_SEULE:-}" = "1" ]; then' . "\n  :\nfi\n" : '';
    file_put_contents("{$d}/projet/infra/scripts/backup-postgres.sh", "#!/usr/bin/env bash\n{$mode}echo \"blanc=\${ROTATION_A_BLANC_SEULE:-}\" >> {$d}/appels\ncat {$d}/rendu\necho ERREUR-brute >&2\nexit {$code}\n");
    file_put_contents("{$d}/bin/ssh", "#!/bin/sh\necho connexion >> {$d}/connexions\necho BANNIERE-brute >&2\nexec env -i PATH={$d}/bin:/usr/bin:/bin bash -s\n");
    chmod("{$d}/bin/ssh", 0755);

    return $d;
}

/** @return array{0: Process, 1: ?string, 2: string} l'étape jouée, le fichier déposé, les lancements de la sauvegarde */
function rabJouer(string $d, string $ref = 'refs/heads/main'): array
{
    $p = new Process(['bash', '-e', '-c', (string) (rabEtape('liste')['run'] ?? 'exit 99')], "{$d}/depot", [
        'PATH' => "{$d}/bin:/usr/bin:/bin", 'HOST' => 'h', 'USER' => 'u', 'GITHUB_REF' => $ref, 'GITHUB_OUTPUT' => "{$d}/sorties", 'RUNNER_TEMP' => "{$d}/runner",
    ]);
    $p->run();
    $lire = static fn (string $f): ?string => is_file("{$d}/{$f}") ? (string) file_get_contents("{$d}/{$f}") : null;

    return [$p, $lire('runner/liste-chiffree'), (string) $lire('appels')];
}

it('ne dépose que le chiffré : le journal ne dit rien, la clé d’essai seule rend la liste', function () {
    $d = rabBac();
    [$p, $depose, $appels] = rabJouer($d);

    expect($p->getExitCode())->toBe(0)->and($p->getOutput() . $p->getErrorOutput())->toBe('')
        ->and((string) $depose)->not->toBe('')->and(str_contains((string) $depose, 'axion_crm_'))->toBeFalse()
        ->and($appels)->toBe("blanc=1\n")->and(file_get_contents("{$d}/sorties"))->toBe("pret=oui\n");
    exec("openssl cms -decrypt -binary -inform DER -in {$d}/runner/liste-chiffree -inkey {$d}/essai.cle -recip {$d}/essai.pem -out {$d}/clair 2>/dev/null", $rien, $code);
    expect($code)->toBe(0)->and(explode("\n", rtrim((string) file_get_contents("{$d}/clair"))))->toBe([
        '41 archive(s) hors-site listée(s)',
        'À BLANC — serait effacée : axion_crm_20251001T030000Z.sql.gz.enc (date 2025-10-01 03:00 UTC, 20000 octets)',
        'Archive mensuelle gardée : axion_crm_20250930T030000Z.sql.gz.enc (mois 2025-09, 20000 octets)',
        'Rotation distante À BLANC : 1 archive(s) à effacer, aucune effacée, 40 gardée(s).',
    ]);
});

it('échoue fermé : rien n’est joint et rien n’est dit', function (string $sortie, int $code) {
    $d = rabBac($sortie, $code);
    [$p, $depose] = rabJouer($d);

    expect($p->getOutput() . $p->getErrorOutput())->toBe('')->and($depose)->toBeNull()->and(is_file("{$d}/sorties"))->toBeFalse();
})->with([
    'script en échec' => [RAB_LISTE, 1],
    'passage interrompu, sans bilan' => [str_replace(RAB_BILAN, '', RAB_LISTE), 0],
    'aucune archive lue' => ["  0 archive(s) hors-site listée(s)\n" . RAB_BILAN, 0],
    'sortie inattendue' => ["fuite\n", 0],
]);

it('ne lance rien sur un serveur qui ne connaît pas ce mode, avec un autre certificat ou hors de la branche principale', function () {
    [, $depose, $appels] = rabJouer(rabBac(modeConnu: false));
    expect($depose)->toBeNull()->and($appels)->toBe(''); // sinon, ce serait une vraie sauvegarde

    $d = rabBac();
    copy(rabBac() . '/essai.pem', "{$d}/depot/" . RAB_CERTIFICAT);
    [, $depose, $appels] = rabJouer($d);
    expect($depose)->toBeNull()->and($appels)->toBe('');

    $d = rabBac();
    [$p, $depose] = rabJouer($d, 'refs/heads/autre');
    expect($p->getExitCode())->toBe(0)->and($depose)->toBeNull()->and(is_file("{$d}/connexions"))->toBeFalse();
});

it('le mode cherché est bien celui du script de sauvegarde du dépôt, qui rend toutes les lignes attendues', function () {
    $ligne = 'if [ "${ROTATION_A_BLANC_SEULE:-}" = "1" ]; then';
    $sauvegarde = (string) file_get_contents(base_path('../infra/scripts/backup-postgres.sh'));
    expect(explode("\n", $sauvegarde))->toContain($ligne)
        ->and((string) file_get_contents(base_path('../' . RAB_SCRIPT)))->toContain("'{$ligne}'");

    // Les deux VRAIS scripts ensemble, sur un faux dépôt d'archives.
    $d = rabBac();
    file_put_contents("{$d}/projet/infra/scripts/backup-postgres.sh", str_replace('/opt/axion-crm-pro', "{$d}/projet", $sauvegarde));
    file_put_contents("{$d}/projet/.env", "SB_HOST=depot.invalid\nSB_USER=essai\nSB_PASSWORD=essai\n");
    $lignes = '';
    $dernieres = []; // mois => âge de sa plus récente archive
    for ($jours = 0; $jours <= 40; $jours++) {
        // Une heure de marge : une archive de 30 jours pile changerait de côté si une seconde passe avant le script.
        $quand = time() - $jours * 86400 + ($jours > 0 ? 3600 : 0);
        $lignes .= sprintf("-rw-r--r-- 1 0 0 20000 Jan 1 03:00 axion_crm_%s.sql.gz.enc\n", gmdate('Ymd\THis\Z', $quand));
        $dernieres[gmdate('Ym', $quand)] ??= $jours;
    }
    // 10 archives ont plus de 30 jours ; une mensuelle parmi elles reste.
    $effacees = 10 - count(array_filter($dernieres, static fn (int $j): bool => $j > 30));
    file_put_contents("{$d}/archives", $lignes);
    file_put_contents("{$d}/bin/sshpass", "#!/bin/sh\ncat >> {$d}/demandes\ncat {$d}/archives\n");
    chmod("{$d}/bin/sshpass", 0755);
    [, $depose] = rabJouer($d);
    exec("openssl cms -decrypt -binary -inform DER -in {$d}/runner/liste-chiffree -inkey {$d}/essai.cle -recip {$d}/essai.pem -out {$d}/clair 2>/dev/null");
    $clair = (string) file_get_contents("{$d}/clair");

    expect($depose)->not->toBeNull()->and($clair)->toContain('41 archive(s)')->toContain('Cutoff')->toContain("À BLANC : {$effacees} archive(s)")
        ->toContain('Archive mensuelle gardée')->and(substr_count($clair, 'serait effacée'))->toBe($effacees)->and($clair)->not->toContain('depot.invalid')
        ->and((string) file_get_contents("{$d}/demandes"))->toBe("cd /home/axion-crm-backups\nls -ln\n");
});

it('à la main seulement, mêmes contrôles et même dépôt que la mesure des adresses', function () {
    $w = rabAtelier();
    $bloc = static fn (array $e): string => preg_match('/^plan\(\).*?^}$/ms', (string) ($e['run'] ?? ''), $m) ? $m[0] : '';
    $etapes = (array) $w['jobs']['liste']['steps'];
    $fin = $etapes[count($etapes) - 1];

    expect(array_keys((array) ($w['on'] ?? $w[true])))->toBe(['workflow_dispatch'])->and($w['permissions'])->toBe(['contents' => 'read'])
        ->and($bloc(rabEtape('liste')))->not->toBe('')->toBe($bloc(rabEtape('mesure', 'mesure-adresses-generales.yml')))
        ->and(rabEtape('depot')['if'])->toBe("\${{ steps.liste.outputs.pret == 'oui' }}")
        ->and(rabEtape('depot')['uses'])->toBe(rabEtape('depot', 'mesure-adresses-generales.yml')['uses'])
        ->and(rabEtape('depot')['with'])->toBe(['name' => 'liste-chiffree', 'path' => '${{ runner.temp }}/liste-chiffree', 'retention-days' => 1, 'compression-level' => 0, 'if-no-files-found' => 'error']);
    foreach ($etapes as $etape) {
        expect((string) ($etape['run'] ?? ''))->not->toContain('${{')->not->toContain('set -x');
    }
    foreach (['success' => 'déposée', 'failure' => 'indisponible', '' => 'indisponible'] as $etat => $mot) {
        $p = new Process(['bash', '-e', '-c', (string) $fin['run']], null, ['DEPOT' => $etat, 'GITHUB_STEP_SUMMARY' => '/dev/null']);
        $p->run();
        expect($p->getOutput())->toBe("liste : {$mot}\n")->and($p->getExitCode())->toBe($mot === 'déposée' ? 0 : 1);
    }
});

it('le script du serveur porte le certificat attendu, n’écrit aucun fichier et passe shellcheck quand il est disponible', function () {
    expect((string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg(base_path('../' . RAB_CERTIFICAT))))->toContain(RAB_EMPREINTE);
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(base_path('../' . RAB_SCRIPT)));
    expect($code)->not->toBe('')->not->toMatch('/\b(mktemp|tee|mv|cp|mkdir|touch|rm|scp|sftp)\b|<<</');
    if (trim((string) shell_exec('command -v shellcheck')) !== '') {
        exec('shellcheck ' . escapeshellarg(base_path('../' . RAB_SCRIPT)) . ' 2>&1', $sortie, $retour);
        expect(implode("\n", $sortie))->toBe('')->and($retour)->toBe(0);
    }
});

afterEach(function (): void {
    exec('rm -rf ' . escapeshellarg(sys_get_temp_dir()) . '/rab-??????????');
});
