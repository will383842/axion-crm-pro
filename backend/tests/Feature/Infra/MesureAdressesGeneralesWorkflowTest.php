<?php

/**
 * GARDE DU BOUTON « mesure des adresses générales » : à la main seulement, lecture seule, résultat CHIFFRÉ en pièce jointe,
 * et un journal public qui ne dit que « mesure : déposée » ou « mesure : indisponible ».
 *
 * L'étape et le script du serveur sont JOUÉS ensemble dans un bac à sable (ssh et docker simulés, clé d'essai, valeurs inventées).
 * Aucun serveur, aucun lancement.
 */

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const MAGW_CERTIFICAT = 'infra/cles/controle-serveur-certificat.crt';

const MAGW_SCRIPT = 'infra/scripts/mesure-adresses-generales.sh';

const MAGW_EMPREINTE = 'A8:48:DB:BE:82:16:7B:C7:3D:C9:FB:19:F3:96:EE:32:8A:0D:8B:AC:B8:AC:F1:F9:5B:00:19:75:A8:E7:5D:B8';

const MAGW_TAILLE = 65536;

/** Ce que la commande rend sur le serveur, avec du bruit qui ne doit sortir nulle part. */
const MAGW_SORTIE = "| recevraient le message unique | 4321 |\n| écartée : santé | 87 |\n| ZZ SECRET SARL | zz-secret.test |\n| contact@zz-secret.test | 1 |\n/opt/zz/secret.php\n";

function magwDepot(): string
{
    return realpath(base_path('..')) ?: base_path('..');
}

/** @return array<mixed> */
function magwWorkflow(string $fichier = 'mesure-adresses-generales.yml'): array
{
    return (array) Yaml::parseFile(magwDepot() . '/.github/workflows/' . $fichier);
}

/** @return list<array<mixed>> */
function magwEtapes(string $fichier = 'mesure-adresses-generales.yml'): array
{
    return array_values((array) array_values((array) magwWorkflow($fichier)['jobs'])[0]['steps']);
}

/** @return array<mixed> l'étape qui porte cet identifiant, ou la dernière */
function magwEtape(string $id): array
{
    foreach (magwEtapes() as $e) {
        if (($e['id'] ?? '') === $id) {
            return $e;
        }
    }

    return [];
}

function magwPoser(string $fichier, string $contenu, int $droits = 0644): void
{
    is_dir(dirname($fichier)) || mkdir(dirname($fichier), 0755, true);
    file_put_contents($fichier, $contenu);
    chmod($fichier, $droits);
}

/** Une clé d'essai, fabriquée pour l'essai ; rend l'empreinte du certificat. */
function magwCle(string $dossier): string
{
    is_dir($dossier) || mkdir($dossier, 0755, true);
    exec('openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=essai -keyout ' . escapeshellarg("{$dossier}/essai.cle")
        . ' -out ' . escapeshellarg("{$dossier}/essai.pem") . ' 2>/dev/null', $rien, $code);
    assert($code === 0);

    return substr(strstr(trim((string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg("{$dossier}/essai.pem"))), '=') ?: '', 1);
}

/** Un bac : le script du dépôt, où seules l'empreinte attendue et l'adresse du projet sont celles de l'essai. */
function magwBac(string $sortie = MAGW_SORTIE, int $code = 0): string
{
    $bac = sys_get_temp_dir() . '/mesure-generales-' . bin2hex(random_bytes(5));
    $empreinte = magwCle($bac);
    $script = (string) file_get_contents(magwDepot() . '/' . MAGW_SCRIPT);
    expect(substr_count($script, MAGW_EMPREINTE))->toBe(1)->and($script)->toContain('/opt/axion-crm-pro');
    magwPoser("{$bac}/depot/" . MAGW_SCRIPT, str_replace([MAGW_EMPREINTE, '/opt/axion-crm-pro'], [$empreinte, "{$bac}/projet"], $script));
    magwPoser("{$bac}/depot/" . MAGW_CERTIFICAT, (string) file_get_contents("{$bac}/essai.pem"));
    mkdir("{$bac}/projet");
    mkdir("{$bac}/runner");
    mkdir("{$bac}/tmp");
    magwPoser("{$bac}/rendu", $sortie);
    magwPoser("{$bac}/bin/docker", "#!/bin/sh\necho \"\$*\" >> \"{$bac}/appels\"\ncat \"{$bac}/rendu\"\necho ERREUR-zz-secret >&2\nexit {$code}\n", 0755);
    magwPoser("{$bac}/bin/ssh", "#!/bin/sh\necho \"\$*\" >> \"{$bac}/connexions\"\ncat > \"{$bac}/envoye\"\nif [ -f \"{$bac}/retour\" ]; then cat \"{$bac}/retour\"; exit 0; fi\n"
        . "echo BANNIERE-zz-secret >&2\nenv -i PATH=\"{$bac}/bin:/usr/bin:/bin\" TMPDIR=\"{$bac}/tmp\" HOME=\"{$bac}\" bash -s < \"{$bac}/envoye\"\n", 0755);

    return $bac;
}

/** @return array{journal: string, code: int, sorties: string, depose: ?string, appels: string, connexions: int} */
function magwLancer(string $bac, string $segment = '', string $ref = 'refs/heads/main', string $tranche = ''): array
{
    magwPoser("{$bac}/etape.sh", (string) (magwEtape('mesure')['run'] ?? ''));
    $env = [
        'PATH' => "{$bac}/bin:/usr/bin:/bin", 'HOST' => 'h', 'USER' => 'u', 'LANG' => 'C.UTF-8', 'SEGMENT' => $segment, 'TRANCHE' => $tranche, 'GITHUB_REF' => $ref,
        'GITHUB_STEP_SUMMARY' => "{$bac}/resume", 'GITHUB_OUTPUT' => "{$bac}/sorties", 'RUNNER_TEMP' => "{$bac}/runner", 'TMPDIR' => "{$bac}/tmp",
    ];
    $p = proc_open(['bash', '-e', "{$bac}/etape.sh"], [1 => ['pipe', 'w'], 2 => ['file', "{$bac}/erreurs", 'w']], $tubes, "{$bac}/depot", $env);
    assert(is_resource($p));
    $journal = (string) stream_get_contents($tubes[1]);
    $code = proc_close($p);
    $lire = static fn (string $f): string => is_file("{$bac}/{$f}") ? (string) file_get_contents("{$bac}/{$f}") : '';
    $fichier = "{$bac}/runner/mesure-chiffree";

    return [
        'journal' => $journal . $lire('erreurs') . $lire('resume'), 'code' => $code, 'sorties' => $lire('sorties'),
        'depose' => is_file($fichier) ? (string) file_get_contents($fichier) : null, 'appels' => $lire('appels'),
        'connexions' => substr_count($lire('connexions'), "\n"),
    ];
}

function magwDechiffrer(string $bac, string $chiffre): string
{
    magwPoser("{$bac}/lu", $chiffre);
    exec('openssl cms -decrypt -binary -inform DER -in ' . escapeshellarg("{$bac}/lu") . ' -inkey ' . escapeshellarg("{$bac}/essai.cle")
        . ' -recip ' . escapeshellarg("{$bac}/essai.pem") . ' -out ' . escapeshellarg("{$bac}/clair") . ' 2>/dev/null', $rien, $code);
    expect($code)->toBe(0);

    return (string) file_get_contents("{$bac}/clair");
}

function magwCms(string $bac, string $clair, string $options = '-aes-256-gcm', ?string $certificat = null): string
{
    magwPoser("{$bac}/a-chiffrer", $clair);
    exec('openssl cms -encrypt -binary -outform DER -in ' . escapeshellarg("{$bac}/a-chiffrer") . ' -out ' . escapeshellarg("{$bac}/cms")
        . ' -recip ' . escapeshellarg($certificat ?? "{$bac}/essai.pem") . ' ' . $options, $rien, $code);
    assert($code === 0);

    return (string) file_get_contents("{$bac}/cms");
}

function magwArmure(string $octets): string
{
    return "-----MESURE-DEBUT-----\n" . chunk_split(base64_encode($octets), 76, "\n") . "-----MESURE-FIN-----\n";
}

it('se lance à la main seulement, avec les protections et les secrets du contrôle d’hygiène', function (): void {
    $w = magwWorkflow();
    $declencheurs = (array) ($w['on'] ?? $w[true]);
    $modele = magwEtapes('controle-serveur.yml');
    $texte = (string) file_get_contents(magwDepot() . '/.github/workflows/mesure-adresses-generales.yml');
    preg_match_all('/secrets\.([A-Z_]+)/', $texte, $m);

    expect(array_keys($declencheurs))->toBe(['workflow_dispatch'])
        ->and(array_keys($declencheurs['workflow_dispatch']['inputs']))->toBe(['segment', 'tranche'])
        ->and($w['permissions'])->toBe(['contents' => 'read'])
        ->and($w['concurrency']['cancel-in-progress'])->toBeFalse()
        ->and(array_values(array_unique($m[1])))->toBe(['HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER'])
        ->and(array_slice(magwEtapes(), 0, 2))->toBe(array_slice($modele, 0, 2));
    foreach (magwEtapes() as $e) {
        expect((string) ($e['run'] ?? ''))->not->toContain('${{');
    }
});

it('refuse un segment hors motif avant toute connexion', function (string $segment): void {
    $r = magwLancer(magwBac(), $segment);

    expect($r['code'])->not->toBe(0)->and($r['connexions'])->toBe(0)->and($r['depose'])->toBeNull()->and($r['sorties'])->toBe('');
})->with(['0', '1;id', "1\nid", '$(id)', '-1', '1 --force']);

it('refuse une tranche hors motif, ou avec un segment, avant toute connexion', function (string $tranche, string $segment): void {
    $r = magwLancer(magwBac(), $segment, tranche: $tranche);

    expect($r['code'])->not->toBe(0)->and($r['connexions'])->toBe(0)->and($r['depose'])->toBeNull()->and($r['sorties'])->toBe('');
})->with([['0/3', ''], ['1/3;id', ''], ["1/3\nid", ''], ['1/3 --segment=7', ''], ['1/300', ''], ['3', ''], ['1/3', '7']]);

it('dépose une tranche, dont les lignes se disent partielles', function (): void {
    $bac = magwBac("| recevraient le message unique (tranche 2 sur 6) | 7 |\n");

    expect(magwDechiffrer($bac, (string) magwLancer($bac, tranche: '2/6')['depose']))->toContain('(tranche 2 sur 6) | 7 |');
});

it('le script du serveur refuse lui aussi une valeur hors motif', function (string $segment, string $tranche): void {
    $bac = magwBac();
    $entree = 'SEGMENT=' . escapeshellarg($segment) . "\nTRANCHE=" . escapeshellarg($tranche) . "\nCERTIFICAT=" . escapeshellarg((string) file_get_contents("{$bac}/essai.pem")) . "\n"
        . file_get_contents("{$bac}/depot/" . MAGW_SCRIPT);
    magwPoser("{$bac}/entree", $entree);
    $sortie = shell_exec("env -i PATH={$bac}/bin:/usr/bin:/bin bash -s < {$bac}/entree 2>&1");

    expect((string) $sortie)->toBe('')->and(is_file("{$bac}/appels"))->toBeFalse();
})->with([['1 --force', ''], ['', '1/3 --force'], ['7', '1/3']]);

it('lance la seule commande de mesure, en lecture seule, en priorité basse et bornée en durée dans le conteneur', function (string $segment, string $fin, string $tranche = ''): void {
    $r = magwLancer(magwBac(), $segment, tranche: $tranche);

    expect(trim($r['appels']))->toMatch('/^compose exec -u www-data -T -e PGOPTIONS=-cdefault_transaction_read_only=on api timeout -k 10 [0-9]+ nice -n 19 php artisan crm:mesure:adresses-generales' . $fin . '$/')
        ->and($r['connexions'])->toBe(1);
})->with([['', ''], ['7', ' --segment=7'], ['', ' --tranche=2\/6', '2/6']]);

it('ne dépose que le chiffré : les nombres se lisent avec la clé, et nulle part ailleurs', function (): void {
    $bac = magwBac();
    $r = magwLancer($bac);

    expect($r['code'])->toBe(0)
        ->and($r['sorties'])->toBe("pret=oui\n")
        ->and($r['journal'])->toBe('') // l'étape elle-même ne dit rien
        ->and($r['depose'])->not->toBeNull();
    $clair = magwDechiffrer($bac, (string) $r['depose']);
    expect(strlen($clair))->toBe(MAGW_TAILLE)
        ->and(rtrim($clair))->toBe("| recevraient le message unique | 4321 |\n| écartée : santé | 87 |")
        // Aucun fichier de travail laissé, sur le serveur ni dans l'atelier ; rien en clair dans ce qui a circulé.
        ->and(glob("{$bac}/{tmp,projet}/*", GLOB_BRACE))->toBe([])
        ->and(glob("{$bac}/runner/*"))->toBe(["{$bac}/runner/mesure-chiffree"])
        ->and(fileperms("{$bac}/runner/mesure-chiffree") & 0077)->toBe(0)
        ->and(str_contains((string) $r['depose'], '4321'))->toBeFalse();
});

it('garde la même taille quel que soit le résultat', function (): void {
    // Le MÊME certificat pour les deux, comme en réel : d'un certificat à l'autre, le numéro de série peut changer la taille d'un octet.
    $bac = magwBac("| recevraient le message unique | 0 |\n");
    $petit = magwLancer($bac);
    magwPoser("{$bac}/rendu", "| recevraient le message unique | 9 |\n" . str_repeat("| forme juridique 5710 | 123456 |\n", 300));
    $grand = magwLancer($bac);

    expect($petit['depose'])->not->toBeNull()->and(strlen((string) $petit['depose']))->toBe(strlen((string) $grand['depose']))
        ->and(str_contains(magwDechiffrer($bac, (string) $grand['depose']), '| 9 |'))->toBeTrue(); // bien deux résultats différents
});

it('échoue fermé : rien n’est joint et rien n’est dit', function (Closure $preparer): void {
    $bac = $preparer();
    $r = magwLancer($bac);

    expect($r['depose'])->toBeNull()
        ->and($r['sorties'])->toBe('')
        ->and($r['journal'])->toBe('')
        ->and(glob("{$bac}/{tmp,runner}/*", GLOB_BRACE))->toBe([]);
})->with([
    'la commande échoue' => [fn (): string => magwBac("Segment introuvable.\n| recevraient le message unique | 4321 |\n", 1)],
    'la commande ne rend rien' => [fn (): string => magwBac('')],
    'le nombre principal manque' => [fn (): string => magwBac("| écartée : santé | 87 |\n")],
    'le résultat dépasse la taille fixe' => [fn (): string => magwBac("| recevraient le message unique | 1 |\n" . str_repeat("| forme juridique 5710 | 123456 |\n", 3000))],
    'autre certificat que celui attendu' => [function (): string {
        $bac = magwBac();
        magwCle("{$bac}/autre");
        copy("{$bac}/autre/essai.pem", "{$bac}/depot/" . MAGW_CERTIFICAT);

        return $bac;
    }],
    'openssl en échec sur le serveur' => [function (): string {
        $bac = magwBac();
        magwPoser("{$bac}/bin/openssl", "#!/bin/sh\necho zz-secret\nexit 1\n", 0755);

        return $bac;
    }],
    'projet introuvable' => [function (): string {
        $bac = magwBac();
        rmdir("{$bac}/projet");

        return $bac;
    }],
]);

it('un mauvais certificat arrête tout avant la mesure', function (): void {
    $bac = magwBac();
    magwCle("{$bac}/autre");
    copy("{$bac}/autre/essai.pem", "{$bac}/depot/" . MAGW_CERTIFICAT);

    expect(magwLancer($bac)['appels'])->toBe('');
});

it('jette sans un mot tout retour qui n’est pas le chiffré attendu', function (Closure $retour): void {
    $bac = magwBac();
    magwPoser("{$bac}/retour", $retour($bac));
    $r = magwLancer($bac);

    expect($r['depose'])->toBeNull()->and($r['sorties'])->toBe('')->and($r['journal'])->toBe('')
        ->and(glob("{$bac}/{tmp,runner}/*", GLOB_BRACE))->toBe([]);
})->with([
    'rien' => [fn (): string => ''],
    'nombres en clair' => [fn (): string => MAGW_SORTIE],
    'clair entre les repères' => [fn (): string => magwArmure(str_pad(MAGW_SORTIE, MAGW_TAILLE + 500))],
    'repère de fin absent' => [fn (string $bac): string => str_replace("-----MESURE-FIN-----\n", '', magwArmure(magwCms($bac, str_repeat("\n", MAGW_TAILLE))))],
    'autre taille' => [fn (string $bac): string => magwArmure(magwCms($bac, 'x'))],
    'sans authentification' => [fn (string $bac): string => magwArmure(magwCms($bac, str_repeat("\n", MAGW_TAILLE), '-aes-256-cbc'))],
    'pour une autre clé' => [function (string $bac): string {
        magwCle("{$bac}/tiers");

        return magwArmure(magwCms($bac, str_repeat("\n", MAGW_TAILLE), '-aes-256-gcm', "{$bac}/tiers/essai.pem"));
    }],
    'aussi pour une seconde clé' => [function (string $bac): string {
        magwCle("{$bac}/tiers");

        return magwArmure(magwCms($bac, str_repeat("\n", MAGW_TAILLE), '-aes-256-gcm -recip ' . escapeshellarg("{$bac}/tiers/essai.pem")));
    }],
    'suivi de texte clair' => [fn (string $bac): string => magwArmure(magwCms($bac, str_repeat("\n", MAGW_TAILLE)) . MAGW_SORTIE)],
    'enveloppe chiffrée, contenu en clair' => [function (string $bac): string {
        $cms = magwCms($bac, str_repeat("\n", MAGW_TAILLE));

        return magwArmure(substr_replace($cms, str_pad(MAGW_SORTIE, 60000), strlen($cms) - 18 - MAGW_TAILLE, 60000));
    }],
]);

it('accepte par la même voie un vrai chiffré : les refus ci-dessus ne viennent pas de l’essai', function (): void {
    $bac = magwBac();
    $cms = magwCms($bac, str_repeat("\n", MAGW_TAILLE));
    magwPoser("{$bac}/retour", magwArmure($cms));

    expect(magwLancer($bac)['depose'] === $cms)->toBeTrue();
});

it('hors de la branche principale : aucune connexion, aucun dépôt', function (): void {
    $r = magwLancer(magwBac(), '', 'refs/heads/autre');

    expect($r['connexions'])->toBe(0)->and($r['depose'])->toBeNull()->and($r['sorties'])->toBe('');
});

it('ne cherche jamais le nombre principal par un tube qui se ferme avant la fin', function (): void {
    // Sous `pipefail`, « printf … | grep -q » peut échouer alors que la ligne est là : grep sort dès qu'il la trouve.
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(magwDepot() . '/' . MAGW_SCRIPT));

    expect($code)->toContain('pipefail')->not->toMatch('/\|\s*grep\s+-[a-zA-Z]*q/');
});

it('retrouve le nombre principal où qu’il soit, et seulement écrit en entier', function (string $sortie, bool $depose): void {
    expect(magwLancer(magwBac($sortie))['depose'] !== null)->toBe($depose);
})->with([
    'en première ligne' => ["| recevraient le message unique | 7 |\n| plafond par jour | 5 |\n", true],
    'au milieu' => ["| écartée : santé | 87 |\n| recevraient le message unique | 7 |\n| plafond par jour | 5 |\n", true],
    'en dernière ligne' => ["| écartée : santé | 87 |\n| recevraient le message unique | 7 |\n", true],
    'une tranche' => ["| recevraient le message unique (tranche 2 sur 6) | 7 |\n", true],
    'tranche mal écrite' => ["| recevraient le message unique (tranche deux) | 7 |\n", false],
    'libellé allongé' => ["| ne recevraient le message unique | 7 |\n", false],
    'libellé suivi d’autre chose' => ["| recevraient le message unique bis | 7 |\n", false],
]);

it('porte le certificat public attendu', function (): void {
    expect((string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg(magwDepot() . '/' . MAGW_CERTIFICAT)))->toContain(MAGW_EMPREINTE);
});

it('n’écrit aucun fichier sur le serveur et passe shellcheck quand il est disponible', function (): void {
    $script = magwDepot() . '/' . MAGW_SCRIPT;
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents($script));

    expect($code)->not->toMatch('/\b(mktemp|tee|mv|cp|mkdir|touch)\b|<<</')
        ->and(array_values(array_unique(preg_match_all('/(?<![0-9&])[0-9]?>{1,2}\s*("?[^\s&]+)/', $code, $m) > 0 ? $m[1] : [])))->toBe(['/dev/null']);
    if (trim((string) shell_exec('command -v shellcheck')) !== '') {
        exec('shellcheck ' . escapeshellarg($script) . ' 2>&1', $sortie, $retour);
        expect(implode("\n", $sortie))->toBe('')->and($retour)->toBe(0);
    }
});

it('dépose par l’action officielle, un jour, et ne dit que « déposée » ou « indisponible »', function (): void {
    $etapes = magwEtapes();
    $depot = magwEtape('depot');
    $modele = array_values(array_filter(magwEtapes('controle-serveur.yml'), static fn (array $e): bool => ($e['id'] ?? '') === 'depot'))[0];
    $fin = $etapes[count($etapes) - 1];

    expect($depot['uses'])->toBe($modele['uses'])
        ->and($depot['if'])->toBe("\${{ steps.mesure.outputs.pret == 'oui' }}")
        ->and($depot['continue-on-error'])->toBeTrue()
        ->and($depot['with'])->toBe(['name' => 'mesure-chiffree', 'path' => '${{ runner.temp }}/mesure-chiffree', 'retention-days' => 1, 'compression-level' => 0, 'if-no-files-found' => 'error'])
        ->and($fin['if'])->toBe('${{ always() }}')
        ->and($fin['env'])->toBe(['DEPOT' => '${{ steps.depot.outcome }}']);
    foreach (['success' => 'déposée', 'failure' => 'indisponible', 'skipped' => 'indisponible', '' => 'indisponible'] as $etat => $mot) {
        $resume = (string) tempnam(sys_get_temp_dir(), 'mesure');
        $sortie = [];
        exec('DEPOT=' . escapeshellarg((string) $etat) . ' GITHUB_STEP_SUMMARY=' . escapeshellarg($resume) . ' bash -euc ' . escapeshellarg((string) $fin['run']) . ' 2>&1', $sortie, $code);
        expect($sortie)->toBe(["mesure : {$mot}"])
            ->and((string) file_get_contents($resume))->toBe("- mesure : {$mot}\n")
            ->and($code)->toBe($mot === 'déposée' ? 0 : 1); // un passage sans résultat se voit
        unlink($resume);
    }
});
