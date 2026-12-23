<?php

use App\Envoi\Campagnes\ExclusionsLibres;

/** « Exclure aussi » : la règle unique, pure. Noms et domaines fictifs. */
test('organisation : mots entiers, sans tenir compte des accents, de la casse ni de la ponctuation', function (string $saisi, string $nom, bool $exclue) {
    expect(ExclusionsLibres::depuisListe([$saisi])->touche([$nom], [], null))->toBe($exclue);
})->with([
    'accents et casse' => ['societe fictive', 'SOCIÉTÉ FICTIVE SAS', true],
    'ponctuation' => ['L’Étoile d’Essai', "L'ETOILE D'ESSAI", true],
    'morceau de mot' => ['fict', 'Société Fictive', false],
    'mots séparés' => ['societe sas', 'Société Fictive SAS', false],
    'nom qui ressemble à un domaine' => ['Essai.com', 'ESSAI.COM SAS', true],
]);

test('domaine : lui-même et ses sous-domaines, dans l’adresse comme sur le site ; jamais un domaine voisin', function (string $saisi, ?string $email, ?string $site, bool $exclue) {
    expect(ExclusionsLibres::depuisListe([$saisi])->touche([], [$site], $email))->toBe($exclue);
})->with([
    'adresse' => ['fictive.example', 'a.b@fictive.example', null, true],
    'sous-domaine' => ['fictive.example', 'a.b@mail.Fictive.example', null, true],
    'domaine voisin' => ['fictive.example', 'a.b@nonfictive.example', null, false],
    'site complet' => ['fictive.example', null, 'https://www.fictive.example/contact', true],
    'site sans protocole' => ['fictive.example', null, 'fictive.example', true],
    'adresse web collée' => ['https://www.fictive.example/page', 'a@fictive.example', null, true],
    'accents (IDN)' => ['sociét é.example', 'a@autre.example', null, false],
    'IDN' => ['société.example', 'a@xn--socit-esab.example', null, true],
]);

test('exclusion illisible : refusée avec un message clair, jamais ignorée', function (mixed $liste) {
    ExclusionsLibres::depuisListe($liste);
})->with([
    'adresse e-mail' => [['personne@fictive.example']],
    'domaine avec arobase' => [['@fictive.example']],
    'une lettre' => [['a']],
    'ponctuation seule' => [['--']],
    'vide' => [['']],
    'pas un texte' => [[12]],
    'pas une liste' => ['fictive.example'],
    'trop long' => [[str_repeat('a', 201)]],
    'trop nombreuses' => [array_fill(0, 101, 'fictive')],
])->throws(InvalidArgumentException::class, 'Exclure aussi');

test('rien de saisi : aucune exclusion', function () {
    expect(ExclusionsLibres::depuisListe(null)->vide())->toBeTrue()
        ->and(ExclusionsLibres::deSaisie(['contenu' => ['cible' => ['type' => 'tous']]])->touche(['Société Fictive'], [], 'a@fictive.example'))->toBeFalse();
});
