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

/**
 * Relecture de #1053 : « jamais acceptée ET sans effet en silence ». Chaque écriture est soit refusée avec un message clair, soit appliquée à la
 * fiche témoin (nom, site, adresse) que la personne visait.
 */
test('écritures de « Exclure aussi » : refusées, ou appliquées à ce qu’elles visent', function (string $saisi, ?array $temoin) {
    if ($temoin === null) {
        expect(fn () => ExclusionsLibres::depuisListe(['Témoin valide', $saisi]))->toThrow(InvalidArgumentException::class, 'Exclure aussi');

        return;
    }
    $e = ExclusionsLibres::depuisListe(['Témoin valide', $saisi]);
    expect($e->touches([$temoin['n'] ?? null], [$temoin['s'] ?? null], $temoin['e'] ?? null))->toBe([1]);
})->with(function () {
    $adresse = ['e' => 'a.b@exemple.fr'];
    $sous = ['e' => 'a.b@mail.exemple.fr'];
    $sncf = ['n' => 'SNCF Fictive'];
    $points = ['n' => 'S.N.C.F. Fictive'];
    $cas = [
        // Le domaine, sous toutes ses écritures.
        ['exemple.fr', $adresse], ['EXEMPLE.FR', $adresse], [' exemple.fr ', $adresse], ["\u{00A0}exemple.fr\u{200B}", $adresse],
        ['*.exemple.fr', $adresse], ['*.exemple.fr', $sous], ['.exemple.fr', $adresse], ['.exemple.fr', $sous], ['exemple.fr.', $adresse], ['*.exemple.fr.', $adresse],
        ['www.exemple.fr', $adresse], ['www.exemple.fr.', $adresse], ['https://exemple.fr', $adresse], ['HTTPS://WWW.Exemple.fr/contact?a=1', $adresse],
        ['https://*.exemple.fr/', $adresse], ['exemple.fr/contact', $adresse], ['exemple.fr/index.html', $adresse], ['exemple.fr:8080', $adresse], ['exemple．fr', $adresse],
        ['exemple.fr', ['s' => 'http://www.exemple.fr./accueil']], ['*.exemple.fr', ['s' => 'boutique.exemple.fr']],
        // Une étoile ailleurs, un domaine incomplet ou mal formé.
        ['*exemple.fr', null], ['exemple.*', null], ['ex*mple.fr', null], ['*', null], ['*.*.exemple.fr', null], ['*.fr', null], ['.fr', null], ['Société *', null], ['* .exemple.fr', null],
        ['exemple..fr', null], ['-exemple.fr', null], ['exem_ple.fr', null], ['exemple.f', null], ['http://exemple', null], ['http//exemple.fr', null], ['192.0.2.10', null], ['(exemple.fr)', null],
        // Plusieurs mots dont l'un est un domaine.
        ['exemple.fr essai.fr', null], ['exemple.fr (siège)', null], ['exemple.fr et essai.fr', null], ['exemple.fr - siège', null], ['Société Fictive exemple.fr', null],
        ['https://exemple.fr siège', null], ["exemple.fr\nessai.fr", null], ['exemple.fr,essai.fr', null], ['exemple.fr;essai.fr', null], ['exemple.fr/essai.fr', null], ['exemple.fr|essai.fr', null],
        ['*.exemple.fr essai.fr', null], ['exemple .fr', null], ['exemple. fr', null], ['exemple.fr …', null], ['exemple..fr siège', null],
        // Des noms, qui restent acceptés.
        ['Essai.com SAS', ['n' => 'ESSAI.COM SAS']], ['Essai.com S.A.S.', ['n' => 'ESSAI.COM SAS']], ['Essai.com', ['n' => 'Essai.com SAS']], ['Groupe Essai.com', ['n' => 'GROUPE ESSAI.COM']],
        ['St. Fictif', ['n' => 'SAINT ET ST FICTIF']], ['E.Fictif Drive', ['n' => 'E.FICTIF DRIVE']], ['J.-C. Fictif', ['n' => 'J C FICTIF ET FILS']],
        // Sigles, avec ou sans points, dans les deux sens.
        ['SNCF', $points], ['S.N.C.F.', $sncf], ['S.N.C.F', $sncf], ['s.n.c.f.', $points], ['S N C F', $sncf], ['SNCF', ['n' => 'S N C F FICTIVE']], ['S.N.C.F. Fictive', $sncf],
    ];
    foreach ($cas as $i => [$saisi, $temoin]) {
        yield sprintf('%02d %s', $i, trim(json_encode($saisi, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '"')) => [$saisi, $temoin];
    }
});

test('sigles : fusionner les lettres ne fait perdre aucun nom déjà reconnu', function (string $saisi, string $nom, bool $exclue) {
    expect(ExclusionsLibres::depuisListe([$saisi])->touche([$nom], [], null))->toBe($exclue);
})->with([
    'initiale en plus dans la fiche' => ['B Fictif', 'A B Fictif', true],
    'esperluette : deux noms, pas un sigle' => ['HM', 'H & M', false],
    'morceau de sigle' => ['SNC', 'S.N.C.F.', false],
]);

test('le refus dit quel élément et pourquoi, sans recopier la saisie', function (string $saisi, string $motif) {
    try {
        ExclusionsLibres::depuisListe(['Société Fictive', $saisi]);
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('n° 2')->toContain($motif)->not->toContain($saisi);

        return;
    }
    $this->fail('Écriture acceptée : ' . $saisi);
})->with([
    'étoile' => ['ex*mple.fr', 'étoile'],
    'deux domaines' => ['exemple.org essai.fr', 'domaine seul'],
    'mal formé' => ['exemple..org', 'mal écrit'],
]);

test('chaque élément dit s’il touche une fiche', function () {
    $e = ExclusionsLibres::depuisListe(['Société Fictive', 'introuvable', '*.fictive.example']);
    expect($e->elements())->toBe(['Société Fictive', 'introuvable', '*.fictive.example'])
        ->and($e->touches(['SOCIETE FICTIVE'], [], 'a@fictive.example'))->toBe([0, 2]);
});
