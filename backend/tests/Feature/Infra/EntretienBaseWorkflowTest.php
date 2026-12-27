<?php

/**
 * GARDE DU BOUTON « ENTRETIEN DE LA BASE » : à la main, « voir » par défaut, OUI exigé avant toute connexion, journal public filtré.
 * L'étape SSH est EXÉCUTÉE, `ssh` étant remplacé par un simulacre local (aucun serveur touché).
 */

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

uses(TestCase::class);

const ENTRETIEN_LIGNE = 'n°1 : âge 400 min ; instruction depuis 400 min ; repère 12345-1766780000 ; processus client backend ; état active ; instruction UPDATE ; tables verrouillées en écriture : cible, media ; rattachement des médias aux entreprises : oui';

/** @return array<string, mixed> */
function entretienWorkflow(string $fichier = 'entretien-base.yml'): array
{
    return (array) Yaml::parseFile(base_path('../.github/workflows/' . $fichier));
}

/** @return array{0: string, 1: int} journal et code de sortie de l'étape */
function entretienEtape(string $nom, string $action, string $confirmation = '', string $sortieSsh = '', int $codeSsh = 0, string $repere = '12345-1766780000'): array
{
    $etape = (string) collect(entretienWorkflow()['jobs']['entretien']['steps'])->firstWhere('name', $nom)['run'];
    // L'appel reçu part sur le descripteur 3, hors de la sortie que l'étape capture et filtre.
    $simulacre = 'ssh(){ printf "%s\n" ' . escapeshellarg($sortieSsh) . '; printf "APPEL %s\n" "${@: -1}" >&3; return ' . $codeSsh . "; }\n";
    exec('USER=u HOST=h ACTION=' . escapeshellarg($action) . ' CONFIRMATION=' . escapeshellarg($confirmation) . ' REPERE=' . escapeshellarg($repere) . ' bash -c ' . escapeshellarg($simulacre . $etape) . ' 3>&1 2>&1', $lignes, $code);

    return [implode("\n", $lignes), $code];
}

it('se lance à la main seulement, « voir » par défaut, liste fermée, droits minimaux', function () {
    $w = entretienWorkflow();
    expect(array_keys($w['on']))->toBe(['workflow_dispatch'])
        ->and(array_keys($w['on']['workflow_dispatch']['inputs']))->toBe(['action', 'confirmation', 'repere'])
        ->and($w['on']['workflow_dispatch']['inputs']['action'])->toMatchArray(['type' => 'choice', 'options' => ['voir', 'arreter', 'poser-index-listes'], 'default' => 'voir'])
        ->and($w['on']['workflow_dispatch']['inputs']['confirmation']['default'])->toBe('')
        ->and($w['permissions'])->toBe(['contents' => 'read'])
        ->and($w['concurrency'])->toBe(['group' => 'entretien-base', 'cancel-in-progress' => false])
        ->and($w['jobs']['entretien']['if'])->toBe("github.ref == 'refs/heads/main'");
});

it('reprend les secrets de pharmacies-sites, et n\'insère aucune entrée dans un script', function () {
    $etapes = collect(entretienWorkflow()['jobs']['entretien']['steps']);
    $modele = collect(entretienWorkflow('pharmacies-sites.yml')['jobs']['sites']['steps']);
    $secrets = static fn ($e): array => array_filter($e->last()['env'], static fn (string $v): bool => str_contains($v, 'secrets.'));

    expect($etapes->pluck('name')->all())->toBe(['Vérifier les entrées', 'Setup SSH agent', 'Lancer la commande sur la prod'])
        ->and($etapes[1])->toBe($modele[1])->and($secrets($etapes))->toBe($secrets($modele));
    foreach ($etapes->pluck('run')->filter() as $script) {
        expect($script)->not->toContain('${{');
    }
});

it('refuse avant toute connexion ce qui agit sans OUI exact, et toute action inconnue', function (string $action, string $confirmation, int $attendu) {
    expect(entretienEtape('Vérifier les entrées', $action, $confirmation)[1])->toBe($attendu);
})->with([
    ['voir', '', 0], ['arreter', 'OUI', 0], ['poser-index-listes', 'OUI', 0],
    ['arreter', '', 1], ['arreter', 'oui', 1], ['arreter', 'OUI ', 1], ['poser-index-listes', '', 1], ['autre', 'OUI', 1],
]);

it('refuse avant toute connexion un arrêt sans repère bien formé', function (string $repere, int $attendu) {
    expect(entretienEtape('Vérifier les entrées', 'arreter', 'OUI', repere: $repere)[1])->toBe($attendu)
        ->and(entretienEtape('Vérifier les entrées', 'voir', repere: $repere)[1])->toBe(0); // voir n'en a pas besoin
})->with([
    ['12345-1766780000', 0], ['', 1], ['12345', 1], ['12345-176678000', 1], ['12345-1766780000 ', 1],
    ["12345-1766780000\n", 1], ["12345-1766780000\nx", 1], ['12345-1766780000;id', 1], ['$(id)', 1], ['12345678901-1766780000', 1],
]);

it('lance la bonne commande, et aucune pour une action inconnue', function () {
    $appel = static fn (string $a): string => entretienEtape('Lancer la commande sur la prod', $a, 'OUI')[0];
    expect($appel('voir'))->toContain('php artisan base:operation-longue voir')->not->toContain('confirmer')
        ->and($appel('arreter'))->toContain('php artisan base:operation-longue arreter --confirmer=OUI --repere=12345-1766780000')
        ->and($appel('poser-index-listes'))->toContain('php artisan crm:listes:poser-index')
        ->and($appel('autre'))->not->toContain('APPEL');
});

it('n\'affiche que les lignes connues et rend toujours le code d\'échec', function (string $action, string $sortie, int $codeSsh, array $dit, int $attendu) {
    [$journal, $code] = entretienEtape('Lancer la commande sur la prod', $action, 'OUI', $sortie . "\nFUITE SQLSTATE[57014] UPDATE media SET x inventee@example.test", $codeSsh);

    expect($code)->toBe($attendu)->and($journal)->toContain(...$dit)->not->toContain('FUITE')->not->toContain('SQLSTATE');
})->with([
    ['voir', "Transactions ouvertes depuis plus de 360 min : 1\n" . ENTRETIEN_LIGNE, 0, ['plus de 360 min : 1', ENTRETIEN_LIGNE], 0],
    ['arreter', 'Cible : ' . substr(ENTRETIEN_LIGNE, 7) . "\nAnnulation demandée.\nRésultat : plus ouverte", 0, ['Cible : âge 400', 'repère 12345-1766780000', 'Annulation demandée.', 'Résultat : plus ouverte'], 0],
    ['arreter', "Fermeture de la session demandée.\nRésultat : toujours là", 1, ['Fermeture', 'toujours là', 'échec, code 1'], 1],
    ['arreter', 'REFUS : il faut exactement une UPDATE active de plus de 360 min, il y en a 0.', 1, ['REFUS : il faut', 'échec, code 1'], 1],
    ['arreter', "REFUS : aucune annulation demandée, l'instruction a changé ou s'est terminée.", 1, ["l'instruction a changé", 'échec, code 1'], 1],
    ['voir', "ÉCHEC : erreur de la base, code 08006. Relancer voir pour connaître l'état.", 1, ['ÉCHEC : erreur de la base, code 08006'], 1],
    ['voir', '', 255, ['échec, code 255'], 255],
    ['voir', '', 0, ['sortie inattendue'], 1], // un succès muet n'est pas un succès
    ['poser-index-listes', 'Index des listes en place et utilisables. Statistiques : posées maintenant.', 0, ['en place et utilisables. Statistiques : posées maintenant.'], 0],
    ['poser-index-listes', 'Index des listes en place et utilisables. Statistiques : déjà là, recalculées.', 0, ['Statistiques : déjà là, recalculées.'], 0],
    ['poser-index-listes', 'Posé mais pas encore utilisable : idx_companies_ws_note_id. Une transaction plus ancienne est ouverte ; les statistiques attendent. Relancer plus tard.', 1, ['Posé mais pas encore utilisable : idx_companies_ws_note_id', 'échec, code 1'], 1],
    ['poser-index-listes', 'Pas encore posé : idx_companies_ws_note_id. Relancer plus tard.', 1, ['Pas encore posé : idx_companies_ws_note_id'], 1],
    ['poser-index-listes', '   ERROR  There are no commands defined in the "crm:listes" namespace. Did you mean one of these?', 1, ['Commande absente', 'échec, code 1'], 1],
    ['poser-index-listes', '   ERROR  Command "crm:listes:poser-index" is not defined.', 1, ['Commande absente', 'échec, code 1'], 1],
]);
