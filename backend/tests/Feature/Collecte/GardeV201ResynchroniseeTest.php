<?php

/*
 * La migration 040200 redéfinit la garde V2-01 (commerciaux_collectes_garde). Elle doit rester la version ACTUELLE de la base
 * (2026_12_16_000200) plus les seuls ajouts propres aux canaux : chaque ligne de la garde de la base doit se retrouver, dans l'ordre,
 * dans celle de 040200 (aux arguments e-mail près), et 040200 ne doit pas en retirer.
 */

function gardeV201(string $fichier): array
{
    $source = (string) file_get_contents(__DIR__ . '/../../../database/migrations/' . $fichier);
    expect(preg_match('/CREATE OR REPLACE FUNCTION commerciaux_collectes_garde\(\).*?END \$f\$ LANGUAGE plpgsql/s', $source, $m))->toBe(1);

    return array_values(array_filter(array_map(
        fn (string $l): string => trim(preg_replace(['/, (NEW|OLD)\.email_empreinte\)/', "/,'email_empreinte','canaux_disponibles'/", '/\s+/'], [')', '', ' '], $l)),
        explode("\n", $m[0]),
    ), fn (string $l): bool => $l !== '' && ! str_starts_with($l, '--')));
}

it('garde la version actuelle de la garde V2-01 de la base dans 040200', function (): void {
    $base = gardeV201('2026_12_16_000200_commerciaux_collectes.php');
    $canaux = gardeV201('2026_12_17_040200_commerciaux_collectes_canaux.php');

    $manquantes = array_values(array_diff($base, $canaux));
    expect($manquantes)->toBe([], 'lignes de la garde de la base absentes de 040200 : ' . implode(' | ', $manquantes));

    $position = -1;
    foreach ($base as $ligne) {
        $trouvee = array_search($ligne, array_slice($canaux, $position + 1, null, true), true);
        expect($trouvee)->not->toBeFalse();
        $position = $trouvee;
    }
});

it('limite les ajouts de 040200 à l\'e-mail', function (): void {
    $base = gardeV201('2026_12_16_000200_commerciaux_collectes.php');
    $ajouts = array_values(array_diff(gardeV201('2026_12_17_040200_commerciaux_collectes_canaux.php'), $base));
    foreach ($ajouts as $ligne) {
        expect($ligne)->toContain('email_empreinte');
    }
});
