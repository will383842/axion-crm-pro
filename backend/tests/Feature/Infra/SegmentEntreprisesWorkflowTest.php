<?php

/**
 * GARDE DU WORKFLOW `segment-entreprises.yml` : à la main, `etat` par défaut, `ouvrir` depuis main avec OUI seulement, `fermer` toujours,
 * journal en liste fermée. Les scripts sont JOUÉS (faux `ssh`, faux `docker`) ; le programme PHP tourne ici, sur la base d'essai. Valeurs
 * inventées, aucun envoi.
 */

use App\Console\Commands\EnvoiSegmentEntreprises;
use App\Crm\Campagnes\Segments;
use App\Envoi\Campagnes\DepotCampagnes;
use App\Socle\Espace\FonctionsEspace;
use App\Support\ListeSuppression;
use App\Support\WorkspaceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\AuteurRegistre;
use Tests\Support\DoublonsFixtures as F;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const SEW_SERVEUR = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';

function sewSource(): string
{
    return (string) file_get_contents(base_path('../.github/workflows/segment-entreprises.yml'));
}

/** @return array<mixed> */
function sewEtapes(): array
{
    return ((array) Yaml::parse(sewSource()))['jobs']['segment']['steps'];
}

/** @param array<string, string> $env */
function sewJouer(int $etape, array $env, string $dossier = '/tmp'): Process
{
    $p = new Process(['bash', '-e', '-c', sewEtapes()[$etape]['run']], $dossier, $env + ['PATH' => $dossier . ':/usr/bin:/bin', 'HOST' => 'hote.example.invalid', 'USER' => 'compte', 'CLE_SERVEUR' => SEW_SERVEUR, 'RUNNER_TEMP' => sys_get_temp_dir()]);
    $p->setTimeout(60);
    $p->run();

    return $p;
}

/** Faux serveur : `docker` note ses arguments et rend ce qu'on lui dit. */
function sewServeur(string $rendu, int $code = 0): string
{
    $d = sys_get_temp_dir() . '/sew-' . bin2hex(random_bytes(4));
    mkdir($d);
    file_put_contents($d . '/ssh', "#!/bin/bash\necho 'Warning: added hote.example.invalid' >&2\nprintf '%s ' \"\$@\" > '{$d}/connexion'\nwhile [ \"\$1\" != bash ]; do shift; done\nexec \"\$@\"\n");
    file_put_contents($d . '/rendu', $rendu);
    file_put_contents($d . '/docker', "#!/bin/bash\ncat > '{$d}/programme'\nprintf '%s\\n' \"\$@\" > '{$d}/arguments'\ncat '{$d}/rendu'\nexit {$code}\n");
    chmod($d . '/ssh', 0755);
    chmod($d . '/docker', 0755);

    return $d;
}

/** @param array<string, string> $env */
function sewDistant(string $d, array $env): Process
{
    return sewJouer(2, $env + ['ACTION' => 'etat', 'PHRASE' => 'aucune', 'PAR' => 'aucun', 'LE' => '', 'EXC' => 'aucun', 'ACTEUR' => 'compte-fictif', 'PROJET' => $d], $d);
}

/**
 * Le programme PHP de l'atelier, joué dans l'application d'essai.
 *
 * @param  array<string, string>  $env
 * @return array{0: int, 1: string}
 */
function sewProgramme(array $env): array
{
    preg_match("/<<'PHP'\n(.*?)\n\s*PHP\n/s", sewEtapes()[2]['run'], $m);
    $code = (string) preg_replace('/^\s*(<\?php|require .*|\$app.*)$/m', '', $m[1]);
    $code = str_replace('exit($code);', 'return $code;', $code);
    foreach ($env + ['SE_PHRASE' => 'aucune', 'SE_PAR' => 'aucun', 'SE_LE' => 'aucune', 'SE_EXC' => 'aucun', 'SE_ACTEUR' => 'compte-fictif'] as $nom => $valeur) {
        putenv("{$nom}={$valeur}");
    }
    ob_start();
    try {
        $rendu = eval($code);
    } finally {
        $sortie = (string) ob_get_clean();
    }

    return [$rendu, $sortie];
}

function sewEspace(): string
{
    $ws = AuteurRegistre::espace('zz-sew');
    config(['crm.ingest.business_workspace' => F::slug($ws)]);

    return $ws;
}

/** @param list<string> $adresses */
function sewApporteur(array $adresses): void
{
    $reseau = (string) DB::table('workspaces')->where('slug', 'reseau-apporteurs')->value('id');
    WorkspaceContext::run($reseau, fn () => DB::table('reseau_apporteurs')->insert(['id' => $id = (string) Str::uuid(), 'workspace_id' => $reseau,
        'reference_externe' => 'sew-' . substr($id, 0, 12), 'type' => 'societe', 'statut' => 'actif',
        'empreintes' => '{' . implode(',', array_map(ListeSuppression::empreinte(...), $adresses)) . '}']));
}

function sewOuvert(string $ws): bool
{
    return WorkspaceContext::run($ws, fn (): bool => FonctionsEspace::ouverte($ws, 'segment.' . Segments::ENTREPRISES));
}

it('à la main, etat par défaut, listes fermées, aucun secret autre que la connexion, rien d’inséré dans un script', function () {
    $wf = (array) Yaml::parse(sewSource());
    $entrees = ($wf['on'] ?? $wf[1])['workflow_dispatch']['inputs'];
    preg_match_all('/secrets\.([A-Z_]+)/', sewSource(), $m);

    expect(array_keys($entrees))->toBe(['action', 'phrase', 'confirmee_par', 'confirmee_le', 'exceptions_par', 'confirmation'])
        ->and($entrees['action']['options'])->toBe(['etat', 'ouvrir', 'fermer'])->and($entrees['action']['default'])->toBe('etat')
        ->and($wf['permissions'])->toBe(['contents' => 'read'])
        ->and(array_values(array_unique($m[1])))->toBe(['HETZNER_HOST_KEY', 'HETZNER_SSH_PRIVATE_KEY', 'HETZNER_HOST', 'HETZNER_USER'])
        ->and(sewSource())->not->toMatch('/ENVOI_REEL_ACTIF|set -x/');
    foreach (sewEtapes() as $etape) {
        expect($etape['run'] ?? '')->not->toContain('${{');
    }
});

it('ouvrir : refusé avant la connexion sans main, OUI, phrase, signataires et date ; etat et fermer toujours', function (array $env, int $code) {
    $p = sewJouer(0, $env + ['ACTION' => 'ouvrir', 'PHRASE' => 'complete', 'PAR' => 'proprietaire', 'LE' => '2026-12-30', 'EXC' => 'aucun', 'CONFIRMATION' => 'OUI', 'REF' => 'refs/heads/main']);

    expect($p->getExitCode())->toBe($code, $p->getOutput());
})->with([
    'tout est là' => [[], 0],
    'avec exceptions signées' => [['PHRASE' => 'exceptions', 'EXC' => 'responsable'], 0],
    'hors de main' => [['REF' => 'refs/heads/autre'], 1],
    'sans OUI' => [['CONFIRMATION' => ''], 1],
    'oui en minuscules' => [['CONFIRMATION' => 'oui'], 1],
    'sans phrase' => [['PHRASE' => 'aucune'], 1],
    'sans signataire' => [['PAR' => 'aucun'], 1],
    'signataire libre' => [['PAR' => 'quelqu’un'], 1],
    'sans date' => [['LE' => ''], 1],
    'date piégée' => [['LE' => "2026-12-30\nintrus"], 1],
    'identité du serveur absente' => [['CLE_SERVEUR' => ''], 1],
    'identité du serveur mal formée' => [['CLE_SERVEUR' => SEW_SERVEUR . "\n* " . SEW_SERVEUR], 1],
    'etat sans identité du serveur' => [['ACTION' => 'etat', 'CLE_SERVEUR' => ''], 0],
    'fermer sans identité du serveur' => [['ACTION' => 'fermer', 'CLE_SERVEUR' => ''], 0],
    'exceptions non signées' => [['PHRASE' => 'exceptions'], 1],
    'action inconnue' => [['ACTION' => 'detruire'], 1],
    'etat sans rien' => [['ACTION' => 'etat', 'CONFIRMATION' => '', 'REF' => 'refs/heads/autre'], 0],
    'fermer sans rien' => [['ACTION' => 'fermer', 'CONFIRMATION' => '', 'PHRASE' => 'aucune', 'PAR' => 'aucun', 'LE' => '', 'REF' => 'refs/heads/autre'], 0],
]);

it('connexion : ouvrir exige l’identité attendue du serveur ; etat et fermer passent toujours', function (string $action, bool $stricte) {
    $d = sewServeur("type entreprises : fermé\n");
    $p = sewDistant($d, ['ACTION' => $action, 'PHRASE' => 'complete', 'PAR' => 'proprietaire', 'LE' => '2026-12-30', 'RUNNER_TEMP' => $d]);
    $connexion = (string) file_get_contents($d . '/connexion');

    expect($p->getExitCode())->toBe(0, $p->getOutput());
    $stricte
        ? expect($connexion)->toContain("StrictHostKeyChecking=yes -o HostKeyAlias=serveur -o HostKeyAlgorithms=ssh-ed25519 -o GlobalKnownHostsFile=/dev/null -o UserKnownHostsFile={$d}/serveur-connu compte@")->not->toContain('StrictHostKeyChecking=no')
        : expect($connexion)->toContain('StrictHostKeyChecking=no');
})->with([['ouvrir', true], ['etat', false], ['fermer', false]]);

it('ouvrir : la clé attendue est écrite avant la connexion, et la limite des apporteurs est dite', function () {
    $d = sewServeur('');
    $p = sewJouer(0, ['ACTION' => 'ouvrir', 'PHRASE' => 'exceptions', 'PAR' => 'proprietaire', 'EXC' => 'responsable', 'LE' => '2026-12-30', 'CONFIRMATION' => 'OUI', 'REF' => 'refs/heads/main', 'RUNNER_TEMP' => $d]);

    expect($p->getExitCode())->toBe(0)->and(file_get_contents($d . '/serveur-connu'))->toBe('serveur ' . SEW_SERVEUR . "\n")
        ->and($p->getOutput())->toContain('ses collègues ne sont pas écartés');
});

it('journal : seules les lignes connues passent, ni identifiant, ni nombre, ni trace ; le code de sortie est gardé', function () {
    $rendu = "type entreprises : fermé\ncampagnes dans cet espace : 4\napporteurs connus : oui\napporteurs connus : 12\nespace 0b8c7a52-1111-4222-8333-944455556666\n/opt/chemin\nrefusé : aucun apporteur connu\n";
    $p = sewDistant(sewServeur($rendu, 1), []);

    expect($p->getExitCode())->toBe(1)->and($p->getErrorOutput())->toBe('')
        ->and($p->getOutput())->toBe("type entreprises : fermé\napporteurs connus : oui\nrefusé : aucun apporteur connu\n");
    expect(sewDistant(sewServeur("bruit\n"), [])->getOutput())->toBe("échec : relancer « etat » pour voir où on en est\n");
});

it('vers le serveur : des mots fixes et une date, jamais la saisie brute', function () {
    $d = sewServeur("type entreprises : fermé\n");
    sewDistant($d, ['ACTION' => 'ouvrir', 'PHRASE' => 'exceptions', 'PAR' => 'proprietaire', 'LE' => '2026-12-30', 'EXC' => 'responsable', 'ACTEUR' => 'compte; touch intrus [bot]']);

    expect((string) file_get_contents($d . '/arguments'))->toContain("SE_ACTION=ouvrir\n")->toContain("SE_PHRASE=exceptions\n")->toContain("SE_LE=2026-12-30\n")
        ->toContain("SE_ACTEUR=comptetouchintrusbot\n")->and(file_exists($d . '/intrus'))->toBeFalse();

    $d = sewServeur('');
    expect(sewDistant($d, ['ACTION' => 'ouvrir', 'PHRASE' => 'complete', 'PAR' => 'proprietaire', 'LE' => '$(touch intrus)'])->getExitCode())->toBe(1)
        ->and(file_exists($d . '/arguments'))->toBeFalse();
});

it('programme : etat ne change rien ; ouvrir suit les refus de la commande ; fermer marche toujours', function () {
    $ws = sewEspace();
    $ouvrir = ['SE_ACTION' => 'ouvrir', 'SE_PHRASE' => 'complete', 'SE_PAR' => 'proprietaire', 'SE_LE' => now('Europe/Paris')->format('Y-m-d')];

    expect(sewProgramme(['SE_ACTION' => 'etat']))->toBe([0, "type entreprises : fermé\ncampagnes dans cet espace : aucune\napporteurs connus : aucun\napporteurs sans adresse connue : aucun\n"]);
    expect(sewProgramme($ouvrir))->toBe([1, "refusé : aucun apporteur connu\ntype entreprises : fermé\ncampagnes dans cet espace : aucune\napporteurs connus : aucun\napporteurs sans adresse connue : aucun\n"]);

    sewApporteur(['apporteur@sew.example.test']);
    [$code, $sortie] = sewProgramme(['SE_PHRASE' => 'exceptions', 'SE_EXC' => 'responsable'] + $ouvrir);
    expect($code)->toBe(0)->and($sortie)->toStartWith("commande : ouvert (journalisé)\ntype entreprises : ouvert\n")->not->toContain($ws)->and(sewOuvert($ws))->toBeTrue();
    $journal = WorkspaceContext::run($ws, fn () => DB::table('envoi_journal_commandes')->where('workspace_id', $ws)->latest('id')->first());
    expect($journal->auteur)->toBe('atelier compte-fictif')->and(json_decode((string) $journal->details, true))
        ->toMatchArray(['confirmation' => EnvoiSegmentEntreprises::CONFIRMATION_EXCEPTIONS, 'exceptions_acceptees_par' => 'le responsable du projet']);

    sewApporteur([]);
    expect(sewProgramme(['SE_ACTION' => 'fermer'])[1])->toStartWith("commande : fermé (journalisé)\ntype entreprises : fermé\n")->and(sewOuvert($ws))->toBeFalse();
    expect(sewProgramme($ouvrir)[1])->toStartWith("refusé : au moins un apporteur sans adresse connue\n")->and(sewOuvert($ws))->toBeFalse();
});

it('programme : espace introuvable ou à la corbeille, refusé sans rien changer ; les campagnes de l’espace visé sont dites', function () {
    $ws = sewEspace();
    app(DepotCampagnes::class)->creer($ws, 'Campagne fictive', ['type' => 'liste', 'reference' => '1', 'libelle' => 'Cible fictive'], [], 1, [], 'test');
    expect(sewProgramme(['SE_ACTION' => 'etat'])[1])->toContain("campagnes dans cet espace : oui\n");

    foreach (['', 'zz-absent'] as $slug) {
        config(['crm.ingest.business_workspace' => $slug]);
        expect(sewProgramme(['SE_ACTION' => 'fermer']))->toBe([1, "refusé : espace des entreprises introuvable\n"]);
    }
    config(['crm.ingest.business_workspace' => F::slug($ws)]);
    DB::table('workspaces')->where('id', $ws)->update(['deleted_at' => now()]);
    expect(sewProgramme(['SE_ACTION' => 'fermer']))->toBe([1, "refusé : espace des entreprises introuvable\n"]);
});
