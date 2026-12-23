<?php

/** V3-17, étape C : ce qui part à Claude. Données fictives. */

use App\Crm\Sites\ExtraitCoordonnees as E;

it('ne garde que les lignes à coordonnée, avec des mots d\'une liste fermée', function (string $texte, string $attendu) {
    expect(E::rediger($texte))->toBe($attendu);
})->with([
    'rien à relever' => ["Bienvenue\nSIREN 123 456 789", ''],
    'étiquette sur la ligne' => ['Tél. : 01 99 00 00 21', 'Tél. : 01 99 00 00 21'],
    'étiquette sur la ligne d\'avant' => ["Téléphone\n01 99 00 00 21", 'Téléphone / 01 99 00 00 21'],
    'nom de personne inconnu' => ['Zzprenom Zznom : 01 99 00 00 21', '[…] : 01 99 00 00 21'],
    'numéro d\'une personne' => ["Mme Zznom : 01 99 00 00 21\nM. Zznom 01 99 00 00 22\nDirectrice : 01 99 00 00 23", ''],
    'adresse nominative' => ["zzprenom.zznom@zz.test\nAccueil contact@zz.test", 'Accueil contact@zz.test'],
    'écriture inhabituelle' => ['Appelez le 0199 000 021', 'Appelez le 0199 000 021'],
    'hébergeur et fax gardés comme indices' => ["Hébergeur : Zz Host, 01 99 00 00 21\nFax 01 99 00 00 22", "Hébergeur : […], 01 99 00 00 21\nFax 01 99 00 00 22"],
    'chiffres du contexte retirés' => ['SIRET 94 01 99 00 00 21', 'SIRET […] 01 99 00 00 21'],
]);

it('retire les valeurs opposées, telles qu\'écrites ; une ligne qui n\'a plus rien ne part pas', function () {
    $texte = "Tél. 01.99.00.00.31 ou 01 99 00 00 21\n01.99.00.00.31\ninfo@zz.test";

    expect(E::valeurs($texte))->toBe(['adresses' => ['info@zz.test'], 'numeros' => ['01.99.00.00.31', '01 99 00 00 21']])
        ->and(E::rediger($texte, ['01.99.00.00.31', 'info@zz.test']))->toBe('Tél. [retiré] ou 01 99 00 00 21');
});

it('contexte court et longueur bornée', function () {
    expect(E::rediger(str_repeat('mot ', 500) . 'Tél. 01 99 00 00 21 ' . str_repeat('mot ', 500)))->toBe('… […] Tél. 01 99 00 00 21 […] …')
        ->and(mb_strlen(E::rediger(str_repeat("Tél. 01 99 00 00 21\n", 400))))->toBeLessThanOrEqual(E::MAX);
});

it('une ligne trop longue est tronquée, jamais vidée, sans couper un numéro ni une adresse', function (string $ligne, string $premiere) {
    $extrait = E::rediger($ligne);
    $envoyees = E::valeurs($extrait);

    expect($extrait)->toContain($premiere)->and(mb_strlen($extrait))->toBeLessThanOrEqual(E::MAX)
        ->and(array_diff([...$envoyees['adresses'], ...$envoyees['numeros']], [...E::valeurs($ligne)['adresses'], ...E::valeurs($ligne)['numeros']]))->toBe([])
        ->and(preg_match('/\d{2}(?: \d{2}){0,3}$/', $extrait) === 1 && preg_match('/0\d(?: \d{2}){4}$/', $extrait) !== 1)->toBeFalse();
})->with([
    'numéros' => [implode(' ', array_map(static fn (int $n): string => sprintf('Tél. 01 99 00 01 %02d', $n), range(10, 99))) . str_repeat(' Tél. 01 99 00 02 10', 60), 'Tél. 01 99 00 01 10'],
    'numéros, décalés' => [str_repeat('Standard : 01 99 00 00 21 ', 200), 'Standard : 01 99 00 00 21'],
    'adresses' => [str_repeat('Accueil contact@zz-extrait.test ; ', 200), 'contact@zz-extrait.test'],
    'une seule bonne, après beaucoup de nominatives' => [str_repeat('zzprenom.zznom@zz.test ', 400) . 'Accueil contact@zz.test', 'contact@zz.test'],
]);

it('une ligne trop longue, puis une courte : le début de la longue part, dans la limite', function () {
    $extrait = E::rediger("Accueil contact@zz.test\n" . str_repeat('Tél. 01 99 00 00 21 ', 200));

    expect($extrait)->toStartWith("Accueil contact@zz.test\nTél. 01 99 00 00 21")->and(mb_strlen($extrait))->toBeLessThanOrEqual(E::MAX);
});
