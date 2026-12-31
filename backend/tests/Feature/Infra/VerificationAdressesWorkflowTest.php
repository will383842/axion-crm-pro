<?php

/**
 * GARDE DU BOUTON « vérifier les adresses » : à la main, à blanc par défaut, réel avec « OUI » seulement, bilan CHIFFRÉ en
 * pièce jointe, journal public muet. L'étape et le script du serveur sont JOUÉS ensemble dans un bac à sable (ssh et docker
 * simulés, clé d'essai). Aucun serveur, aucun lancement.
 */

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const VAW_CERTIFICAT = 'infra/cles/controle-serveur-certificat.crt';

const VAW_SCRIPT = 'infra/scripts/verifier-adresses-entreprises.sh';

const VAW_EMPREINTE = 'A8:48:DB:BE:82:16:7B:C7:3D:C9:FB:19:F3:96:EE:32:8A:0D:8B:AC:B8:AC:F1:F9:5B:00:19:75:A8:E7:5D:B8';

const VAW_SORTIE = "  entreprises, lot 1 : ids 12 à 987 — 3 valides\n| compteur | nombre |\n| adresses_verifiees | 4321 |\n| termine | 1 |\n| contact@zz-secret.test | 1 |\n| ZZ SECRET | zz |\n/opt/zz/secret.php\n";

function vawDepot(): string
{
    return realpath(base_path('..')) ?: base_path('..');
}

/** @return array<mixed> */
function vawWorkflow(string $fichier = 'verifier-adresses-entreprises.yml'): array
{
    return (array) Yaml::parseFile(vawDepot() . '/.github/workflows/' . $fichier);
}

/** @return list<array<mixed>> */
function vawEtapes(string $fichier = 'verifier-adresses-entreprises.yml'): array
{
    return array_values((array) array_values((array) vawWorkflow($fichier)['jobs'])[0]['steps']);
}

/** @return array<mixed> */
function vawEtape(string $id): array
{
    return array_values(array_filter(vawEtapes(), static fn (array $e): bool => ($e['id'] ?? '') === $id))[0] ?? [];
}

function vawPoser(string $fichier, string $contenu, int $droits = 0644): void
{
    is_dir(dirname($fichier)) || mkdir(dirname($fichier), 0755, true);
    file_put_contents($fichier, $contenu);
    chmod($fichier, $droits);
}

/** Un bac : le script du dépôt, où seules l'empreinte attendue et l'adresse du projet sont celles de l'essai. */
function vawBac(string $sortie = VAW_SORTIE, int $code = 0): string
{
    $bac = sys_get_temp_dir() . '/verifier-adresses-' . bin2hex(random_bytes(5));
    mkdir($bac);
    exec('openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=essai -keyout ' . escapeshellarg("{$bac}/essai.cle")
        . ' -out ' . escapeshellarg("{$bac}/essai.pem") . ' 2>/dev/null');
    $empreinte = substr(strstr(trim((string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg("{$bac}/essai.pem"))), '=') ?: '', 1);
    $script = (string) file_get_contents(vawDepot() . '/' . VAW_SCRIPT);
    expect(substr_count($script, VAW_EMPREINTE))->toBe(1)->and($script)->toContain('/opt/axion-crm-pro');
    vawPoser("{$bac}/depot/" . VAW_SCRIPT, str_replace([VAW_EMPREINTE, '/opt/axion-crm-pro'], [$empreinte, "{$bac}/projet"], $script));
    vawPoser("{$bac}/depot/" . VAW_CERTIFICAT, (string) file_get_contents("{$bac}/essai.pem"));
    mkdir("{$bac}/projet");
    mkdir("{$bac}/runner");
    vawPoser("{$bac}/rendu", $sortie);
    vawPoser("{$bac}/bin/docker", "#!/bin/sh\necho \"\$*\" >> \"{$bac}/appels\"\ncat \"{$bac}/rendu\"\necho ERREUR-zz-secret >&2\nexit {$code}\n", 0755);
    vawPoser("{$bac}/bin/ssh", "#!/bin/sh\necho \"\$*\" >> \"{$bac}/connexions\"\ncat > \"{$bac}/envoye\"\necho BANNIERE-zz-secret >&2\n"
        . "env -i PATH=\"{$bac}/bin:/usr/bin:/bin\" HOME=\"{$bac}\" bash -s < \"{$bac}/envoye\"\n", 0755);

    return $bac;
}

/** @return array{journal: string, code: int, depose: ?string, appels: string, connexions: int} */
function vawLancer(string $bac, string $confirmation = '', string $duree = '', string $ref = 'refs/heads/main'): array
{
    vawPoser("{$bac}/etape.sh", (string) (vawEtape('verification')['run'] ?? ''));
    $env = [
        'PATH' => "{$bac}/bin:/usr/bin:/bin", 'HOST' => 'h', 'USER' => 'u', 'LANG' => 'C.UTF-8', 'CONFIRMATION' => $confirmation,
        'DUREE' => $duree, 'GITHUB_REF' => $ref, 'GITHUB_OUTPUT' => "{$bac}/sorties", 'RUNNER_TEMP' => "{$bac}/runner",
    ];
    $p = proc_open(['bash', '-e', "{$bac}/etape.sh"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tubes, "{$bac}/depot", $env);
    assert(is_resource($p));
    $journal = stream_get_contents($tubes[1]) . stream_get_contents($tubes[2]);
    $code = proc_close($p);
    $lire = static fn (string $f): string => is_file("{$bac}/{$f}") ? (string) file_get_contents("{$bac}/{$f}") : '';

    return [
        'journal' => $journal, 'code' => $code, 'appels' => trim($lire('appels')),
        'depose' => is_file("{$bac}/runner/verification-chiffree") ? $lire('runner/verification-chiffree') : null,
        'connexions' => substr_count($lire('connexions'), "\n"),
    ];
}

it('se lance à la main seulement, à blanc par défaut, avec les secrets et protections des autres mesures', function (): void {
    $w = vawWorkflow();
    $declencheurs = (array) ($w['on'] ?? $w[true]);
    preg_match_all('/secrets\.([A-Z_]+)/', (string) file_get_contents(vawDepot() . '/.github/workflows/verifier-adresses-entreprises.yml'), $m);

    expect(array_keys($declencheurs))->toBe(['workflow_dispatch'])
        ->and(array_keys($declencheurs['workflow_dispatch']['inputs']))->toBe(['confirmation', 'duree'])
        ->and($declencheurs['workflow_dispatch']['inputs']['confirmation']['default'])->toBe('')
        ->and($w['permissions'])->toBe(['contents' => 'read'])
        ->and($w['concurrency']['cancel-in-progress'])->toBeFalse()
        ->and(array_values(array_unique($m[1])))->toBe(['HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER'])
        ->and(array_slice(vawEtapes(), 0, 2))->toBe(array_slice(vawEtapes('mesure-adresses-generales.yml'), 0, 2));
    foreach (vawEtapes() as $e) {
        expect((string) ($e['run'] ?? ''))->not->toContain('${{');
    }
});

it('reste à blanc tant que la confirmation n’est pas exactement OUI', function (string $confirmation, bool $reel): void {
    $r = vawLancer(vawBac(), $confirmation);
    $commande = 'php artisan crm:emails:verifier --source=entreprises --seulement-jamais-verifies --revoir-invalides'
        . ' --pause-ms=1000 --dns-debit=50 --dns-parallele=16 --duree-max=3600';

    expect($r['appels'])->toStartWith('compose exec -u www-data -T -e LANCEMENT_ATELIER=verifier-adresses api timeout -k 30 ')
        ->and($r['appels'])->toEndWith($commande . ($reel ? '' : ' --dry-run'))
        ->and($r['connexions'])->toBe(1);
})->with([['', false], ['oui', false], ['OUI ', false], ['non', false], ['OUI', true]]);

it('borne la durée demandée, en minutes', function (): void {
    expect(vawLancer(vawBac(), '', '5')['appels'])->toContain('--duree-max=300 ')
        ->and(vawLancer(vawBac(), '', '240')['appels'])->toContain('--duree-max=14400 ')
        ->and((int) vawWorkflow()['jobs']['verification']['timeout-minutes'])->toBeGreaterThan(240 + 15);
});

it('refuse une durée hors bornes avant toute connexion', function (string $duree): void {
    $r = vawLancer(vawBac(), 'OUI', $duree);

    expect($r['code'])->not->toBe(0)->and($r['connexions'])->toBe(0)->and($r['depose'])->toBeNull();
})->with(['0', '4', '241', '1000', '10;id', '$(id)', "10\nid"]);

it('ne dépose que le chiffré : seuls les nombres s’y lisent, et le journal ne dit rien', function (): void {
    $bac = vawBac();
    $r = vawLancer($bac, 'OUI');

    expect($r['code'])->toBe(0)->and($r['journal'])->toBe('')->and($r['depose'])->not->toBeNull()
        ->and(str_contains((string) $r['depose'], '4321'))->toBeFalse();
    exec('openssl cms -decrypt -binary -inform DER -in ' . escapeshellarg("{$bac}/runner/verification-chiffree") . ' -inkey ' . escapeshellarg("{$bac}/essai.cle")
        . ' -recip ' . escapeshellarg("{$bac}/essai.pem") . ' -out ' . escapeshellarg("{$bac}/clair") . ' 2>/dev/null', $rien, $code);
    expect($code)->toBe(0)->and(rtrim((string) file_get_contents("{$bac}/clair")))->toBe("| adresses_verifiees | 4321 |\n| termine | 1 |");
});

it('échoue fermé : rien n’est joint et rien n’est dit', function (string $sortie, int $code, bool $autreCertificat): void {
    $bac = vawBac($sortie, $code);
    if ($autreCertificat) {
        copy(vawBac() . '/essai.pem', "{$bac}/depot/" . VAW_CERTIFICAT);
    }
    $r = vawLancer($bac, 'OUI');

    expect($r['depose'])->toBeNull()->and($r['journal'])->toBe('')->and(glob("{$bac}/{runner,projet}/*", GLOB_BRACE))->toBe([]);
    if ($autreCertificat) {
        expect($r['appels'])->toBe(''); // jugé avant de lancer quoi que ce soit
    }
})->with([
    'commande en échec' => [VAW_SORTIE, 1, false],
    'bilan absent' => ["REFUS : résolveur.\n", 0, false],
    'autre certificat' => [VAW_SORTIE, 0, true],
]);

it('hors de la branche principale : aucune connexion', function (): void {
    $r = vawLancer(vawBac(), 'OUI', '', 'refs/heads/autre');

    expect($r['connexions'])->toBe(0)->and($r['depose'])->toBeNull();
});

it('annulé, le passage est arrêté proprement sur le serveur, et lui seul', function (): void {
    $etape = array_values(array_filter(vawEtapes(), static fn (array $e): bool => ($e['if'] ?? '') === '${{ cancelled() }}'))[0];
    $bac = vawBac();
    // Ici le faux ssh joue la commande distante reçue en argument, et le faux docker joue le « sh -c » du conteneur.
    vawPoser("{$bac}/bin/ssh", "#!/bin/sh\nfor a; do derniere=\$a; done\ncd \"{$bac}/projet\" && PATH=\"{$bac}/bin:/usr/bin:/bin\" sh -c \"\$derniere\"\n", 0755);
    vawPoser("{$bac}/bin/docker", "#!/bin/bash\nsh -c \"\${@: -1}\"\n", 0755);
    $dormir = static fn (array $env) => proc_open(['sleep', '30'], [], $t, null, $env);
    $vise = $dormir(['LANCEMENT_ATELIER' => 'verifier-adresses']);
    $autre = $dormir(['LANCEMENT_ATELIER' => 'verifier-sites']);
    usleep(100_000);
    exec('cd ' . escapeshellarg("{$bac}/depot") . ' && PATH=' . escapeshellarg("{$bac}/bin:/usr/bin:/bin") . ' HOST=h USER=u bash -euc '
        . escapeshellarg(str_replace('/opt/axion-crm-pro', "{$bac}/projet", (string) $etape['run'])) . ' 2>&1', $sortie, $code);
    usleep(200_000);

    expect($code)->toBe(0)->and($sortie)->toBe([])
        ->and(proc_get_status($vise)['running'])->toBeFalse()
        ->and(proc_get_status($autre)['running'])->toBeTrue();
    proc_terminate($autre);
});

it('dépose par l’action officielle, un jour, et ne dit que « déposée » ou « indisponible »', function (): void {
    $etapes = vawEtapes();
    $depot = vawEtape('depot');
    $fin = $etapes[count($etapes) - 1];
    $modele = array_values(array_filter(vawEtapes('mesure-adresses-generales.yml'), static fn (array $e): bool => ($e['id'] ?? '') === 'depot'))[0];

    expect($depot['uses'])->toBe($modele['uses'])
        ->and($depot['if'])->toBe("\${{ steps.verification.outputs.pret == 'oui' }}")
        ->and($depot['with'])->toBe(['name' => 'verification-chiffree', 'path' => '${{ runner.temp }}/verification-chiffree', 'retention-days' => 1, 'compression-level' => 0, 'if-no-files-found' => 'error'])
        ->and($fin['if'])->toBe('${{ always() }}');
    foreach (['success' => 'déposée', 'failure' => 'indisponible', 'skipped' => 'indisponible'] as $etat => $mot) {
        $resume = (string) tempnam(sys_get_temp_dir(), 'vaw');
        $sortie = [];
        exec('DEPOT=' . $etat . ' GITHUB_STEP_SUMMARY=' . escapeshellarg($resume) . ' bash -euc ' . escapeshellarg((string) $fin['run']) . ' 2>&1', $sortie, $code);
        expect($sortie)->toBe(["vérification : {$mot}"])->and($code)->toBe($mot === 'déposée' ? 0 : 1);
        unlink($resume);
    }
});

it('porte le certificat attendu, n’écrit aucun fichier sur le serveur et passe shellcheck quand il est disponible', function (): void {
    expect((string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg(vawDepot() . '/' . VAW_CERTIFICAT)))->toContain(VAW_EMPREINTE);
    $script = vawDepot() . '/' . VAW_SCRIPT;
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents($script));
    expect($code)->not->toMatch('/\b(mktemp|tee|mv|cp|mkdir|touch|rm)\b|<<</')->not->toMatch('/\|\s*grep\s+-[a-zA-Z]*q/');
    if (trim((string) shell_exec('command -v shellcheck')) !== '') {
        exec('shellcheck ' . escapeshellarg($script) . ' 2>&1', $sortie, $retour);
        expect(implode("\n", $sortie))->toBe('')->and($retour)->toBe(0);
    }
});
