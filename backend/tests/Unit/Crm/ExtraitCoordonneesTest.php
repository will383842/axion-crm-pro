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
