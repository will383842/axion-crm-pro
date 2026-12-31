<?php

/**
 * GARDE DU BOUTON « origine des adresses générales » : à la main, À BLANC par défaut, réel seulement avec `confirmation = OUI`,
 * résultat CHIFFRÉ en pièce jointe, et un journal public qui ne dit que « origine : déposée » ou « origine : indisponible ».
 * Modèle : la mesure des adresses générales.
 *
 * L'étape et le script du serveur sont JOUÉS ensemble dans un bac à sable (ssh et docker simulés, clé d'essai, valeurs inventées).
 * Aucun serveur, aucun lancement.
 */

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const ORIGW_CERTIFICAT = 'infra/cles/controle-serveur-certificat.crt';

const ORIGW_SCRIPT = 'infra/scripts/origine-adresse.sh';

const ORIGW_EMPREINTE = 'A8:48:DB:BE:82:16:7B:C7:3D:C9:FB:19:F3:96:EE:32:8A:0D:8B:AC:B8:AC:F1:F9:5B:00:19:75:A8:E7:5D:B8';

const ORIGW_TAILLE = 65536;

/** Ce que la commande rend sur le serveur, avec du bruit qui ne doit sortir nulle part. */
const ORIGW_SORTIE = "| origine à poser | 4321 |\n| écartée : santé | 87 |\n| ZZ SECRET SARL | zz-secret.test |\n| contact@zz-secret.test | 1 |\n/opt/zz/secret.php\n";

function origwDepot(): string
{
    return realpath(base_path('..')) ?: base_path('..');
}

/** @return array<mixed> */
function origwWorkflow(string $fichier = 'origine-adresse.yml'): array
{
    return (array) Yaml::parseFile(origwDepot() . '/.github/workflows/' . $fichier);
}

/** @return list<array<mixed>> */
function origwEtapes(string $fichier = 'origine-adresse.yml'): array
{
    return array_values((array) array_values((array) origwWorkflow($fichier)['jobs'])[0]['steps']);
}

/** @return array<mixed> l'étape qui porte cet identifiant, ou la dernière */
function origwEtape(string $id): array
{
    foreach (origwEtapes() as $e) {
        if (($e['id'] ?? '') === $id) {
            return $e;
        }
    }

    return [];
}

function origwPoser(string $fichier, string $contenu, int $droits = 0644): void
{
    is_dir(dirname($fichier)) || mkdir(dirname($fichier), 0755, true);
    file_put_contents($fichier, $contenu);
    chmod($fichier, $droits);
}

/** Une clé d'essai, fabriquée pour l'essai ; rend l'empreinte du certificat. */
function origwCle(string $dossier): string
{
    is_dir($dossier) || mkdir($dossier, 0755, true);
    exec('openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=essai -keyout ' . escapeshellarg("{$dossier}/essai.cle")
        . ' -out ' . escapeshellarg("{$dossier}/essai.pem") . ' 2>/dev/null', $rien, $code);
    assert($code === 0);

    return substr(strstr(trim((string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg("{$dossier}/essai.pem"))), '=') ?: '', 1);
}

/** Un bac : le script du dépôt, où seules l'empreinte attendue et l'adresse du projet sont celles de l'essai. */
function origwBac(string $sortie = ORIGW_SORTIE, int $code = 0): string
{
    $bac = sys_get_temp_dir() . '/origine-adresse-' . bin2hex(random_bytes(5));
    $empreinte = origwCle($bac);
    $script = (string) file_get_contents(origwDepot() . '/' . ORIGW_SCRIPT);
    expect(substr_count($script, ORIGW_EMPREINTE))->toBe(1)->and($script)->toContain('/opt/axion-crm-pro');
    origwPoser("{$bac}/depot/" . ORIGW_SCRIPT, str_replace([ORIGW_EMPREINTE, '/opt/axion-crm-pro'], [$empreinte, "{$bac}/projet"], $script));
    origwPoser("{$bac}/depot/" . ORIGW_CERTIFICAT, (string) file_get_contents("{$bac}/essai.pem"));
    mkdir("{$bac}/projet");
    mkdir("{$bac}/runner");
    mkdir("{$bac}/tmp");
    origwPoser("{$bac}/rendu", $sortie);
    origwPoser("{$bac}/bin/docker", "#!/bin/sh\necho \"\$*\" >> \"{$bac}/appels\"\ncat \"{$bac}/rendu\"\necho ERREUR-zz-secret >&2\nexit {$code}\n", 0755);
    origwPoser("{$bac}/bin/ssh", "#!/bin/sh\necho \"\$*\" >> \"{$bac}/connexions\"\ncat > \"{$bac}/envoye\"\nif [ -f \"{$bac}/retour\" ]; then cat \"{$bac}/retour\"; exit 0; fi\n"
        . "echo BANNIERE-zz-secret >&2\nenv -i PATH=\"{$bac}/bin:/usr/bin:/bin\" TMPDIR=\"{$bac}/tmp\" HOME=\"{$bac}\" bash -s < \"{$bac}/envoye\"\n", 0755);

    return $bac;
}

/** @return array{journal: string, code: int, sorties: string, depose: ?string, appels: string, connexions: int} */
function origwLancer(string $bac, string $confirmation = '', string $ref = 'refs/heads/main', string $geste = 'poser'): array
{
    origwPoser("{$bac}/etape.sh", (string) (origwEtape('origine')['run'] ?? ''));
    $env = [
        'PATH' => "{$bac}/bin:/usr/bin:/bin", 'HOST' => 'h', 'USER' => 'u', 'LANG' => 'C.UTF-8', 'CONFIRMATION' => $confirmation, 'GESTE' => $geste, 'GITHUB_REF' => $ref,
        'GITHUB_STEP_SUMMARY' => "{$bac}/resume", 'GITHUB_OUTPUT' => "{$bac}/sorties", 'RUNNER_TEMP' => "{$bac}/runner", 'TMPDIR' => "{$bac}/tmp",
    ];
    $p = proc_open(['bash', '-e', "{$bac}/etape.sh"], [1 => ['pipe', 'w'], 2 => ['file', "{$bac}/erreurs", 'w']], $tubes, "{$bac}/depot", $env);
    assert(is_resource($p));
    $journal = (string) stream_get_contents($tubes[1]);
    $code = proc_close($p);
    $lire = static fn (string $f): string => is_file("{$bac}/{$f}") ? (string) file_get_contents("{$bac}/{$f}") : '';
    $fichier = "{$bac}/runner/origine-chiffree";

    return [
        'journal' => $journal . $lire('erreurs') . $lire('resume'), 'code' => $code, 'sorties' => $lire('sorties'),
        'depose' => is_file($fichier) ? (string) file_get_contents($fichier) : null, 'appels' => $lire('appels'),
        'connexions' => substr_count($lire('connexions'), "\n"),
    ];
}

function origwDechiffrer(string $bac, string $chiffre): string
{
    origwPoser("{$bac}/lu", $chiffre);
    exec('openssl cms -decrypt -binary -inform DER -in ' . escapeshellarg("{$bac}/lu") . ' -inkey ' . escapeshellarg("{$bac}/essai.cle")
        . ' -recip ' . escapeshellarg("{$bac}/essai.pem") . ' -out ' . escapeshellarg("{$bac}/clair") . ' 2>/dev/null', $rien, $code);
    expect($code)->toBe(0);

    return (string) file_get_contents("{$bac}/clair");
}

function origwCms(string $bac, string $clair, string $options = '-aes-256-gcm', ?string $certificat = null): string
{
    origwPoser("{$bac}/a-chiffrer", $clair);
    exec('openssl cms -encrypt -binary -outform DER -in ' . escapeshellarg("{$bac}/a-chiffrer") . ' -out ' . escapeshellarg("{$bac}/cms")
        . ' -recip ' . escapeshellarg($certificat ?? "{$bac}/essai.pem") . ' ' . $options, $rien, $code);
    assert($code === 0);

    return (string) file_get_contents("{$bac}/cms");
}

function origwArmure(string $octets): string
{
    return "-----ORIGINE-DEBUT-----\n" . chunk_split(base64_encode($octets), 76, "\n") . "-----ORIGINE-FIN-----\n";
}

it('se lance à la main seulement, avec les protections et les secrets du contrôle d’hygiène', function (): void {
    $w = origwWorkflow();
    $declencheurs = (array) ($w['on'] ?? $w[true]);
    $modele = origwEtapes('controle-serveur.yml');
    $texte = (string) file_get_contents(origwDepot() . '/.github/workflows/origine-adresse.yml');
    preg_match_all('/secrets\.([A-Z_]+)/', $texte, $m);

    expect(array_keys($declencheurs))->toBe(['workflow_dispatch'])
        ->and(array_keys($declencheurs['workflow_dispatch']['inputs']))->toBe(['geste', 'confirmation'])
        ->and($declencheurs['workflow_dispatch']['inputs']['geste'])->toMatchArray(['type' => 'choice', 'options' => ['poser', 'defaire'], 'default' => 'poser'])
        ->and($declencheurs['workflow_dispatch']['inputs']['confirmation']['default'])->toBe('')
        ->and($w['permissions'])->toBe(['contents' => 'read'])
        ->and($w['concurrency']['cancel-in-progress'])->toBeFalse()
        ->and(array_values(array_unique($m[1])))->toBe(['HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER'])
        ->and(array_slice(origwEtapes(), 0, 2))->toBe(array_slice($modele, 0, 2));
    foreach (origwEtapes() as $e) {
        expect((string) ($e['run'] ?? ''))->not->toContain('${{');
    }
});

it('refuse une confirmation hors motif avant toute connexion', function (string $confirmation): void {
    $r = origwLancer(origwBac(), $confirmation);

    expect($r['code'])->not->toBe(0)->and($r['connexions'])->toBe(0)->and($r['depose'])->toBeNull()->and($r['sorties'])->toBe('');
})->with(['oui', 'OUI;id', "OUI\nid", '$(id)', 'NON', 'OUI --paquet=1']);

it('refuse un geste hors liste avant toute connexion', function (string $geste): void {
    $r = origwLancer(origwBac(), 'OUI', geste: $geste);

    expect($r['code'])->not->toBe(0)->and($r['connexions'])->toBe(0)->and($r['depose'])->toBeNull()->and($r['sorties'])->toBe('');
})->with(['', 'Defaire', 'defaire;id', "poser\nid"]);

it('le script du serveur refuse lui aussi une valeur hors motif', function (string $geste, string $confirmation): void {
    $bac = origwBac();
    $entree = 'GESTE=' . escapeshellarg($geste) . "\nCONFIRMATION=" . escapeshellarg($confirmation) . "\nCERTIFICAT=" . escapeshellarg((string) file_get_contents("{$bac}/essai.pem")) . "\n"
        . file_get_contents("{$bac}/depot/" . ORIGW_SCRIPT);
    origwPoser("{$bac}/entree", $entree);
    $sortie = shell_exec("env -i PATH={$bac}/bin:/usr/bin:/bin bash -s < {$bac}/entree 2>&1");

    expect((string) $sortie)->toBe('')->and(is_file("{$bac}/appels"))->toBeFalse();
})->with([['poser', 'oui'], ['autre', 'OUI'], ['', 'OUI']]);

it('à blanc par défaut, en session de lecture seule ; réel seulement avec la confirmation', function (string $confirmation, string $appel, string $geste = 'poser'): void {
    $r = origwLancer(origwBac(), $confirmation, geste: $geste);

    expect(trim($r['appels']))->toMatch('/^compose exec -u www-data -T ' . $appel . '$/')->and($r['connexions'])->toBe(1);
})->with([
    'à blanc' => ['', '-e PGOPTIONS=-cdefault_transaction_read_only=on api timeout -k 10 [0-9]+ nice -n 19 php artisan crm:entreprises:origine-adresse'],
    'réel' => ['OUI', 'api timeout -k 10 [0-9]+ nice -n 19 php artisan crm:entreprises:origine-adresse --ecrire --confirmation=OUI'],
    'défaire, à blanc' => ['', '-e PGOPTIONS=-cdefault_transaction_read_only=on api timeout -k 10 [0-9]+ nice -n 19 php artisan crm:entreprises:origine-adresse --defaire', 'defaire'],
    'défaire, réel' => ['OUI', 'api timeout -k 10 [0-9]+ nice -n 19 php artisan crm:entreprises:origine-adresse --defaire --ecrire --confirmation=OUI', 'defaire'],
]);

it('défaire : le résultat se dépose de même, reconnu à son propre nombre principal', function (): void {
    $bac = origwBac("| origines posées par ce passage | 5 |\n| origine à retirer | 4 |\n| origines retirées | 0 |\n");

    expect(rtrim(origwDechiffrer($bac, (string) origwLancer($bac, geste: 'defaire')['depose'])))->toContain('| origine à retirer | 4 |')
        ->and(origwLancer(origwBac(), geste: 'defaire')['depose'])->toBeNull(); // la sortie de l'autre geste
});

it('ne dépose que le chiffré : les nombres se lisent avec la clé, et nulle part ailleurs', function (): void {
    $bac = origwBac();
    $r = origwLancer($bac);

    expect($r['code'])->toBe(0)
        ->and($r['sorties'])->toBe("pret=oui\n")
        ->and($r['journal'])->toBe('') // l'étape elle-même ne dit rien
        ->and($r['depose'])->not->toBeNull();
    $clair = origwDechiffrer($bac, (string) $r['depose']);
    expect(strlen($clair))->toBe(ORIGW_TAILLE)
        ->and(rtrim($clair))->toBe("| origine à poser | 4321 |\n| écartée : santé | 87 |")
        // Aucun fichier de travail laissé, sur le serveur ni dans l'atelier ; rien en clair dans ce qui a circulé.
        ->and(glob("{$bac}/{tmp,projet}/*", GLOB_BRACE))->toBe([])
        ->and(glob("{$bac}/runner/*"))->toBe(["{$bac}/runner/origine-chiffree"])
        ->and(fileperms("{$bac}/runner/origine-chiffree") & 0077)->toBe(0)
        ->and(str_contains((string) $r['depose'], '4321'))->toBeFalse();
});

it('garde la même taille quel que soit le résultat', function (): void {
    // Le MÊME certificat pour les deux, comme en réel : d'un certificat à l'autre, le numéro de série peut changer la taille d'un octet.
    $bac = origwBac("| origine à poser | 0 |\n");
    $petit = origwLancer($bac);
    origwPoser("{$bac}/rendu", "| origine à poser | 9 |\n" . str_repeat("| forme juridique 5710 | 123456 |\n", 300));
    $grand = origwLancer($bac);

    expect($petit['depose'])->not->toBeNull()->and(strlen((string) $petit['depose']))->toBe(strlen((string) $grand['depose']))
        ->and(str_contains(origwDechiffrer($bac, (string) $grand['depose']), '| 9 |'))->toBeTrue(); // bien deux résultats différents
});

it('échoue fermé : rien n’est joint et rien n’est dit', function (Closure $preparer): void {
    $bac = $preparer();
    $r = origwLancer($bac);

    expect($r['depose'])->toBeNull()
        ->and($r['sorties'])->toBe('')
        ->and($r['journal'])->toBe('')
        ->and(glob("{$bac}/{tmp,runner}/*", GLOB_BRACE))->toBe([]);
})->with([
    'la commande échoue' => [fn (): string => origwBac("Segment introuvable.\n| origine à poser | 4321 |\n", 1)],
    'la commande ne rend rien' => [fn (): string => origwBac('')],
    'le nombre principal manque' => [fn (): string => origwBac("| écartée : santé | 87 |\n")],
    'le résultat dépasse la taille fixe' => [fn (): string => origwBac("| origine à poser | 1 |\n" . str_repeat("| forme juridique 5710 | 123456 |\n", 3000))],
    'autre certificat que celui attendu' => [function (): string {
        $bac = origwBac();
        origwCle("{$bac}/autre");
        copy("{$bac}/autre/essai.pem", "{$bac}/depot/" . ORIGW_CERTIFICAT);

        return $bac;
    }],
    'openssl en échec sur le serveur' => [function (): string {
        $bac = origwBac();
        origwPoser("{$bac}/bin/openssl", "#!/bin/sh\necho zz-secret\nexit 1\n", 0755);

        return $bac;
    }],
    'projet introuvable' => [function (): string {
        $bac = origwBac();
        rmdir("{$bac}/projet");

        return $bac;
    }],
]);

it('un mauvais certificat arrête tout avant la mesure', function (): void {
    $bac = origwBac();
    origwCle("{$bac}/autre");
    copy("{$bac}/autre/essai.pem", "{$bac}/depot/" . ORIGW_CERTIFICAT);

    expect(origwLancer($bac)['appels'])->toBe('');
});

it('jette sans un mot tout retour qui n’est pas le chiffré attendu', function (Closure $retour): void {
    $bac = origwBac();
    origwPoser("{$bac}/retour", $retour($bac));
    $r = origwLancer($bac);

    expect($r['depose'])->toBeNull()->and($r['sorties'])->toBe('')->and($r['journal'])->toBe('')
        ->and(glob("{$bac}/{tmp,runner}/*", GLOB_BRACE))->toBe([]);
})->with([
    'rien' => [fn (): string => ''],
    'nombres en clair' => [fn (): string => ORIGW_SORTIE],
    'clair entre les repères' => [fn (): string => origwArmure(str_pad(ORIGW_SORTIE, ORIGW_TAILLE + 500))],
    'repère de fin absent' => [fn (string $bac): string => str_replace("-----ORIGINE-FIN-----\n", '', origwArmure(origwCms($bac, str_repeat("\n", ORIGW_TAILLE))))],
    'autre taille' => [fn (string $bac): string => origwArmure(origwCms($bac, 'x'))],
    'sans authentification' => [fn (string $bac): string => origwArmure(origwCms($bac, str_repeat("\n", ORIGW_TAILLE), '-aes-256-cbc'))],
    'pour une autre clé' => [function (string $bac): string {
        origwCle("{$bac}/tiers");

        return origwArmure(origwCms($bac, str_repeat("\n", ORIGW_TAILLE), '-aes-256-gcm', "{$bac}/tiers/essai.pem"));
    }],
    'aussi pour une seconde clé' => [function (string $bac): string {
        origwCle("{$bac}/tiers");

        return origwArmure(origwCms($bac, str_repeat("\n", ORIGW_TAILLE), '-aes-256-gcm -recip ' . escapeshellarg("{$bac}/tiers/essai.pem")));
    }],
    'suivi de texte clair' => [fn (string $bac): string => origwArmure(origwCms($bac, str_repeat("\n", ORIGW_TAILLE)) . ORIGW_SORTIE)],
    'enveloppe chiffrée, contenu en clair' => [function (string $bac): string {
        $cms = origwCms($bac, str_repeat("\n", ORIGW_TAILLE));

        return origwArmure(substr_replace($cms, str_pad(ORIGW_SORTIE, 60000), strlen($cms) - 18 - ORIGW_TAILLE, 60000));
    }],
]);

it('accepte par la même voie un vrai chiffré : les refus ci-dessus ne viennent pas de l’essai', function (): void {
    $bac = origwBac();
    $cms = origwCms($bac, str_repeat("\n", ORIGW_TAILLE));
    origwPoser("{$bac}/retour", origwArmure($cms));

    expect(origwLancer($bac)['depose'] === $cms)->toBeTrue();
});

it('hors de la branche principale : aucune connexion, aucun dépôt', function (): void {
    $r = origwLancer(origwBac(), '', 'refs/heads/autre');

    expect($r['connexions'])->toBe(0)->and($r['depose'])->toBeNull()->and($r['sorties'])->toBe('');
});

it('ne cherche jamais le nombre principal par un tube qui se ferme avant la fin', function (): void {
    // Sous `pipefail`, « printf … | grep -q » peut échouer alors que la ligne est là : grep sort dès qu'il la trouve.
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(origwDepot() . '/' . ORIGW_SCRIPT));

    expect($code)->toContain('pipefail')->not->toMatch('/\|\s*grep\s+-[a-zA-Z]*q/');
});

it('retrouve le nombre principal où qu’il soit, et seulement écrit en entier', function (string $sortie, bool $depose): void {
    expect(origwLancer(origwBac($sortie))['depose'] !== null)->toBe($depose);
})->with([
    'en première ligne' => ["| origine à poser | 7 |\n| plafond par jour | 5 |\n", true],
    'au milieu' => ["| écartée : santé | 87 |\n| origine à poser | 7 |\n| plafond par jour | 5 |\n", true],
    'en dernière ligne' => ["| écartée : santé | 87 |\n| origine à poser | 7 |\n", true],
    'libellé allongé' => ["| sans origine à poser | 7 |\n", false],
    'libellé suivi d’autre chose' => ["| origine à poser bis | 7 |\n", false],
]);

it('porte le certificat public attendu', function (): void {
    expect((string) shell_exec('openssl x509 -noout -fingerprint -sha256 -in ' . escapeshellarg(origwDepot() . '/' . ORIGW_CERTIFICAT)))->toContain(ORIGW_EMPREINTE);
});

it('n’écrit aucun fichier sur le serveur et passe shellcheck quand il est disponible', function (): void {
    $script = origwDepot() . '/' . ORIGW_SCRIPT;
    $code = (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents($script));

    expect($code)->not->toMatch('/\b(mktemp|tee|mv|cp|mkdir|touch)\b|<<</')
        ->and(array_values(array_unique(preg_match_all('/(?<![0-9&])[0-9]?>{1,2}\s*("?[^\s&]+)/', $code, $m) > 0 ? $m[1] : [])))->toBe(['/dev/null']);
    if (trim((string) shell_exec('command -v shellcheck')) !== '') {
        exec('shellcheck ' . escapeshellarg($script) . ' 2>&1', $sortie, $retour);
        expect(implode("\n", $sortie))->toBe('')->and($retour)->toBe(0);
    }
});

it('dépose par l’action officielle, un jour, et ne dit que « déposée » ou « indisponible »', function (): void {
    $etapes = origwEtapes();
    $depot = origwEtape('depot');
    $modele = array_values(array_filter(origwEtapes('controle-serveur.yml'), static fn (array $e): bool => ($e['id'] ?? '') === 'depot'))[0];
    $fin = $etapes[count($etapes) - 1];

    expect($depot['uses'])->toBe($modele['uses'])
        ->and($depot['if'])->toBe("\${{ steps.origine.outputs.pret == 'oui' }}")
        ->and($depot['continue-on-error'])->toBeTrue()
        ->and($depot['with'])->toBe(['name' => 'origine-chiffree', 'path' => '${{ runner.temp }}/origine-chiffree', 'retention-days' => 1, 'compression-level' => 0, 'if-no-files-found' => 'error'])
        ->and($fin['if'])->toBe('${{ always() }}')
        ->and($fin['env'])->toBe(['DEPOT' => '${{ steps.depot.outcome }}']);
    foreach (['success' => 'déposée', 'failure' => 'indisponible', 'skipped' => 'indisponible', '' => 'indisponible'] as $etat => $mot) {
        $resume = (string) tempnam(sys_get_temp_dir(), 'origine');
        $sortie = [];
        exec('DEPOT=' . escapeshellarg((string) $etat) . ' GITHUB_STEP_SUMMARY=' . escapeshellarg($resume) . ' bash -euc ' . escapeshellarg((string) $fin['run']) . ' 2>&1', $sortie, $code);
        expect($sortie)->toBe(["origine : {$mot}"])
            ->and((string) file_get_contents($resume))->toBe("- origine : {$mot}\n")
            ->and($code)->toBe($mot === 'déposée' ? 0 : 1); // un passage sans résultat se voit
        unlink($resume);
    }
});
