<?php

use App\Crm\Taxonomy;

/**
 * V2-05 — listes FERMÉES « cible » et « qualité de la personne », avec garde.
 * Les secteurs n'en font pas partie (ils vivent dans `Taxonomy::SECTEURS`).
 */
test('la cible est une liste fermée de quatre valeurs', function () {
    expect(Taxonomy::CIBLES)->toBe(['b2b', 'b2c', 'mixte', 'inconnue']);
});

test('la qualité de la personne est une liste fermée de trois valeurs', function () {
    expect(Taxonomy::QUALITES_PERSONNE)->toBe(['salarie', 'mandataire', 'dirigeant']);
});

test('la garde accepte une valeur de la liste et la rend telle quelle', function () {
    expect(Taxonomy::garderCible('mixte'))->toBe('mixte')
        ->and(Taxonomy::garderQualitePersonne('dirigeant'))->toBe('dirigeant');
});

test('la garde refuse toute valeur hors liste', function (string $valeur) {
    expect(fn () => Taxonomy::garderCible($valeur))->toThrow(InvalidArgumentException::class);
    expect(fn () => Taxonomy::garderQualitePersonne($valeur))->toThrow(InvalidArgumentException::class);
})->with(['', 'B2B', ' b2b', 'client', 'sect:ia', 'btp']);

test('les secteurs ne sont dans aucune de ces deux listes', function () {
    expect(array_intersect(array_keys(Taxonomy::SECTEURS), Taxonomy::CIBLES))->toBe([])
        ->and(array_intersect(array_keys(Taxonomy::SECTEURS), Taxonomy::QUALITES_PERSONNE))->toBe([]);
});
