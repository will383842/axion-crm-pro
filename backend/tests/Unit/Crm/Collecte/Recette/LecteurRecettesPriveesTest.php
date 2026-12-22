<?php

// V1-45 — lecture du JSON privé de recettes : données INVENTÉES (exemple.test), aucun réseau, aucune base.

use App\Crm\Collecte\Recette\LecteurRecettesPrivees;
use Tests\TestCase;

function fichierPrive(array $contenu): string
{
    $f = tempnam(sys_get_temp_dir(), 'rp');
    file_put_contents($f, json_encode($contenu));
    $GLOBALS['fichiersPrivesTest'][] = $f;

    return $f;
}

/** Même contenu que `docs/collecte/recettes-privees.exemple.json` (inventé), clé « identite » = champ « nom ». */
function exempleInvente(): array
{
    return [
        'format' => 'recettes-privees.v1',
        'sites' => [
            [
                'domaine' => 'exemple.test',
                'clic_autorise' => false,
                'recette' => [
                    'format' => 'recette.v2',
                    'site' => 'exemple.test',
                    'moteur' => 'http',
                    'decouverte' => [
                        'mode' => 'sitemap',
                        'depart' => 'https://exemple.test/sitemap.xml',
                        'filtre_url' => '^/conseiller/[a-z0-9-]+$',
                    ],
                    'fiche' => [
                        'champs' => [
                            'nom' => [
                                [
                                    'jsonld' => 'familyName',
                                ],
                                [
                                    'css' => 'h1 .nom',
                                ],
                            ],
                            'telephone' => [
                                [
                                    'attr' => 'a[href^=\'tel:\']@href',
                                ],
                            ],
                        ],
                    ],
                    'controle' => [
                        'champs_attendus' => [
                            'nom',
                            'telephone',
                        ],
                        'seuil_casse_pct' => 50,
                    ],
                ],
            ],
        ],
    ];
}

function entreeInventee(array $surcharge = []): array
{
    return array_replace_recursive(exempleInvente()['sites'][0], $surcharge);
}

afterEach(function () {
    foreach ($GLOBALS['fichiersPrivesTest'] ?? [] as $f) {
        @unlink($f);
    }
    $GLOBALS['fichiersPrivesTest'] = [];
});

test('l\'exemple du dépôt est lu et valide', function () {
    $l = new LecteurRecettesPrivees;
    $e = $l->lire(fichierPrive(exempleInvente()));
    expect($e)->toHaveCount(1)->and($l->erreurs($e[0]))->toBe([]);
});

test('le fichier d\'exemple du dépôt est lu, valide, sans clé nominative, et « identite » devient « nom »', function () {
    $chemin = base_path('../docs/collecte/recettes-privees.exemple.json');
    expect((string) file_get_contents($chemin))->not->toMatch('/"(nom|prenom|prénom|first_name|last_name|full_name|fullname|nom_complet)"\s*:/i');
    $l = new LecteurRecettesPrivees;
    $e = $l->lire($chemin);
    expect($e)->toHaveCount(1)
        ->and($e[0]['recette']['fiche']['champs'])->toHaveKey('nom')->not->toHaveKey('identite')
        ->and($e[0]['recette']['controle']['champs_attendus'])->toBe(['nom', 'telephone'])
        ->and($l->erreurs($e[0]))->toBe([]);
});

test('format global faux, fichier absent ou trop gros → exception', function () {
    $l = new LecteurRecettesPrivees;
    expect(fn () => $l->lire('/nulle/part.json'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $l->lire(fichierPrive(['format' => 'autre', 'sites' => []])))->toThrow(InvalidArgumentException::class);
    expect(fn () => $l->lire(fichierPrive(['format' => 'recettes-privees.v1', 'sites' => 'x'])))->toThrow(InvalidArgumentException::class);
    expect(fn () => $l->lire(fichierPrive(['format' => 'recettes-privees.v1', 'sites' => array_fill(0, 201, [])])))->toThrow(InvalidArgumentException::class);
});

test('une entrée fausse est signalée sans bloquer les autres', function () {
    $l = new LecteurRecettesPrivees;
    $mauvaise = entreeInventee(['domaine' => 'autre.test']); // recette.site ≠ domaine
    $f = fichierPrive(['format' => 'recettes-privees.v1', 'sites' => [entreeInventee(), $mauvaise, ['domaine' => 5]]]);
    $e = $l->lire($f);
    expect($e)->toHaveCount(3)
        ->and($l->erreurs($e[0]))->toBe([])
        ->and($l->erreurs($e[1]))->not->toBe([])
        ->and($l->erreurs($e[2]))->toBe(['recette : objet JSON attendu']);
});

test('l\'import à blanc n\'écrit rien et n\'essaie pas le clic', function () {
    $nav = entreeInventee(['recette' => ['moteur' => 'navigateur', 'fiche' => ['etapes' => [['action' => 'cliquer', 'selecteur' => 'button.voir', 'si_present' => true]]]], 'clic_autorise' => true]);
    $f = fichierPrive(['format' => 'recettes-privees.v1', 'sites' => [entreeInventee(), $nav]]);
    $this->artisan('crm:collecte:recettes-importer', ['chemin' => $f, '--sans-reseau' => true])
        ->expectsOutputToContain('ESSAI À BLANC')
        ->expectsOutputToContain('clic en attente de l\'exécuteur (V2-17d)')
        ->assertExitCode(0);
})->uses(TestCase::class);

test('l\'affichage des erreurs ne recopie ni clé inconnue ni texte cité', function () {
    $l = new LecteurRecettesPrivees;
    $e = entreeInventee();
    $e['recette']['CLE_SECRETE_XYZ'] = 1;
    $e['recette']['fiche']['champs']['CHAMP_SECRET_XYZ'] = [['css' => 'h1']];
    $texte = implode("\n", $l->erreursAffichables($e));
    expect($texte)->not->toBe('')->and($texte)->not->toContain('SECRET_XYZ');
});
