<?php

/**
 * GARDE DE L'ACTION « compter » de `liaison-pose.yml` : lecture seule, résultat CHIFFRÉ en pièce jointe (1 jour), journal public
 * qui ne dit que « fait » ou « indisponible ». L'étape et le script du serveur sont JOUÉS ensemble (ssh et docker simulés, clé d'essai).
 */

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const LCW_SCRIPT = 'infra/scripts/compter-ne-pas-demarcher.sh';
const LCW_CERTIFICAT = 'infra/cles/controle-serveur-certificat.crt';
const LCW_EMPREINTE = 'A8:48:DB:BE:82:16:7B:C7:3D:C9:FB:19:F3:96:EE:32:8A:0D:8B:AC:B8:AC:F1:F9:5B:00:19:75:A8:E7:5D:B8';
const LCW_LIGNES = "espace commercial : lignes reçues : 4321\nespace commercial : entreprises distinctes : 4300\nespace commercial : dernière réception : 2026-03-04\nespace commercial : lignes issues d'un STOP : 7\nautre espace 1 : dernière réception : aucune";

/** @return list<array<mixed>> */
function lcwEtapes(string $fichier = 'liaison-pose.yml'): array
{
    return array_values((array) array_values((array) ((array) Yaml::parseFile(base_path('../.github/workflows/' . $fichier)))['jobs'])[0]['steps']);
}

/** @return array<mixed> */
function lcwEtape(string $id, string $fichier = 'liaison-pose.yml'): array
{
    return array_values(array_filter(lcwEtapes($fichier), static fn (array $e): bool => ($e['id'] ?? '') === $id))[0] ?? [];
}

/** Un bac : le script du dépôt, où seules l'empreinte attendue et l'adresse du projet sont celles de l'essai. */
function lcwBac(string $sortie = LCW_LIGNES . "\nfuite 123456782\n", int $code = 0): string
{
    $d = sys_get_temp_dir() . '/lcw-' . bin2hex(random_bytes(5));
    foreach (['bin', 'projet', 'runner', 'depot/infra/scripts', 'depot/infra/cles'] as $sous) {
        mkdir("{$d}/{$sous}", 0755, true);
    }
    exec("openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=essai -keyout {$d}/essai.cle -out {$d}/essai.pem 2>/dev/null");
    $empreinte = explode('=', trim((string) shell_exec("openssl x509 -noout -fingerprint -sha256 -in {$d}/essai.pem")))[1];
    $script = (string) file_get_contents(base_path('../' . LCW_SCRIPT));
    expect(substr_count($script, LCW_EMPREINTE))->toBe(1);
    file_put_contents("{$d}/depot/" . LCW_SCRIPT, str_replace([LCW_EMPREINTE, '/opt/axion-crm-pro'], [$empreinte, "{$d}/projet"], $script));
    copy("{$d}/essai.pem", "{$d}/depot/" . LCW_CERTIFICAT);
    file_put_contents("{$d}/rendu", $sortie);
    file_put_contents("{$d}/bin/docker", "#!/bin/sh\necho \"\$*\" >> {$d}/appels\ncat {$d}/rendu\necho ERREUR-brute >&2\nexit {$code}\n");
    file_put_contents("{$d}/bin/ssh", "#!/bin/sh\necho BANNIERE-brute >&2\nexec env -i PATH={$d}/bin:/usr/bin:/bin bash -s\n");
    chmod("{$d}/bin/docker", 0755);
    chmod("{$d}/bin/ssh", 0755);

    return $d;
}

/** @return array{0: Process, 1: ?string, 2: string} l'étape jouée, le fichier déposé, les appels à docker */
function lcwJouer(string $d): array
{
    $p = new Process(['bash', '-e', '-c', (string) (lcwEtape('compter')['run'] ?? 'exit 99')], "{$d}/depot", [
        'PATH' => "{$d}/bin:/usr/bin:/bin", 'HOST' => 'h', 'USER' => 'u', 'GITHUB_OUTPUT' => "{$d}/sorties", 'RUNNER_TEMP' => "{$d}/runner",
    ]);
    $p->run();
    $lire = static fn (string $f): ?string => is_file("{$d}/{$f}") ? (string) file_get_contents("{$d}/{$f}") : null;

    return [$p, $lire('runner/comptage-chiffre'), (string) $lire('appels')];
}

it('ne dépose que le chiffré : le journal ne dit rien, la clé d\'essai seule rend les nombres', function () {
    $d = lcwBac();
    [$p, $depose, $appels] = lcwJouer($d);

    expect($p->getExitCode())->toBe(0)->and($p->getOutput() . $p->getErrorOutput())->toBe('')->and((string) $depose)->not->toBe('')->not->toContain('4321')
        ->and($appels)->toMatch('/^compose exec -u www-data -T -e PGOPTIONS=-cdefault_transaction_read_only=on api .*php artisan crm:ne-pas-demarcher:compter\n$/')
        ->and(file_get_contents("{$d}/sorties"))->toBe("pret=oui\n");
    exec("openssl cms -decrypt -binary -inform DER -in {$d}/runner/comptage-chiffre -inkey {$d}/essai.cle -recip {$d}/essai.pem -out {$d}/clair 2>/dev/null", $rien, $code);
    expect($code)->toBe(0)->and(rtrim((string) file_get_contents("{$d}/clair")))->toBe(LCW_LIGNES);
});

it('échoue fermé : rien n\'est joint et rien n\'est dit', function (string $sortie, int $code, bool $autreCertificat) {
    $d = lcwBac($sortie, $code);
    if ($autreCertificat) {
        copy(lcwBac() . '/essai.pem', "{$d}/depot/" . LCW_CERTIFICAT);
    }
    [$p, $depose, $appels] = lcwJouer($d);

    expect($p->getOutput() . $p->getErrorOutput())->toBe('')->and($depose)->toBeNull()->and(is_file("{$d}/sorties"))->toBeFalse();
    if ($autreCertificat) {
        expect($appels)->toBe(''); // jugé avant de lancer quoi que ce soit
    }
})->with([
    'commande en échec' => [LCW_LIGNES, 1, false],
    'sortie inattendue' => ["fuite 123456782\n", 0, false],
    'autre certificat' => [LCW_LIGNES, 0, true],
]);

it('même contrôle du chiffré et même dépôt que la mesure des adresses ; seulement pour « compter »', function () {
    $modele = lcwEtape('mesure', 'mesure-adresses-generales.yml');
    $bloc = static fn (array $e): string => preg_match('/^plan\(\).*?^}$/ms', (string) ($e['run'] ?? ''), $m) ? $m[0] : '';
    $depot = lcwEtape('depot');
    $etapes = lcwEtapes();
    $fin = $etapes[count($etapes) - 1];

    expect($bloc(lcwEtape('compter')))->not->toBe('')->toBe($bloc($modele))
        ->and(lcwEtape('compter')['if'])->toBe("\${{ inputs.action == 'compter' }}")
        ->and($depot['if'])->toBe("\${{ steps.compter.outputs.pret == 'oui' }}")
        ->and($depot['uses'])->toBe(lcwEtape('depot', 'mesure-adresses-generales.yml')['uses'])
        ->and($depot['with'])->toBe(['name' => 'comptage-chiffre', 'path' => '${{ runner.temp }}/comptage-chiffre', 'retention-days' => 1, 'compression-level' => 0, 'if-no-files-found' => 'error'])
        ->and($fin['if'])->toBe("\${{ always() && inputs.action == 'compter' }}");
    foreach (['success' => 'fait', 'failure' => 'indisponible', '' => 'indisponible'] as $etat => $mot) {
        $p = new Process(['bash', '-e', '-c', (string) $fin['run']], null, ['DEPOT' => $etat]);
        $p->run();
        expect($p->getOutput())->toBe("comptage : {$mot}\n")->and($p->getExitCode())->toBe($mot === 'fait' ? 0 : 1);
    }
});

it('le script du serveur porte le certificat attendu, n\'écrit aucun fichier et passe shellcheck quand il est disponible', function () {
    expect((string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg(base_path('../' . LCW_CERTIFICAT))))->toContain(LCW_EMPREINTE);
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(base_path('../' . LCW_SCRIPT)));
    expect($code)->not->toBe('')->not->toMatch('/\b(mktemp|tee|mv|cp|mkdir|touch|rm)\b|<<</');
    if (trim((string) shell_exec('command -v shellcheck')) !== '') {
        exec('shellcheck ' . escapeshellarg(base_path('../' . LCW_SCRIPT)) . ' 2>&1', $sortie, $retour);
        expect(implode("\n", $sortie))->toBe('')->and($retour)->toBe(0);
    }
});
