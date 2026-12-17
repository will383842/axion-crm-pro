<?php

use App\Crm\Collecte\Classement\ClasseurCommerciaux;
use App\Crm\Taxonomy;

/*
 * V2-06 — classement par règles des commerciaux collectés. Pur : aucune base, aucun appel à une IA.
 * Données fictives seulement.
 */

it('classe par la recette en premier, avec une confiance haute', function () {
    $r = ClasseurCommerciaux::classer(['secteur_recette' => 'assurance', 'naf' => '68.31Z', 'texte' => 'Agent immobilier']);
    expect($r['secteur'])->toBe('assurance')->and($r['confiance'])->toBe('haute')->and($r['regles'])->toContain('recette');
});

it('ignore un secteur de recette hors liste fermée et passe au NAF', function () {
    $r = ClasseurCommerciaux::classer(['secteur_recette' => 'inventé', 'naf' => '6831Z']);
    expect($r['secteur'])->toBe('immobilier')->and($r['regles'])->toContain('naf')->and($r['confiance'])->toBe('haute');
});

it('classe par mots quand rien d\'autre, confiance moyenne', function () {
    $r = ClasseurCommerciaux::classer(['texte' => 'Conseillère en gestion de patrimoine et courtage en crédit']);
    expect($r['secteur'])->toBe('banque_finance')->and($r['confiance'])->toBe('moyenne')->and($r['regles'])->toContain('mots');
});

it('rend non_classe et confiance basse sans aucun indice', function () {
    $r = ClasseurCommerciaux::classer([]);
    expect($r['secteur'])->toBe(Taxonomy::SECTEUR_NON_CLASSE)->and($r['confiance'])->toBe('basse')->and($r['cible'])->toBe('non_determinee')->and($r['qualite_personne'])->toBe('inconnue');
});

it('détermine la cible et la qualité de la personne par les mots', function () {
    expect(ClasseurCommerciaux::classer(['texte' => 'Agent commercial indépendant, accompagne les particuliers'])['qualite_personne'])->toBe('agent_commercial');
    expect(ClasseurCommerciaux::classer(['texte' => 'accompagne les particuliers'])['cible'])->toBe('particuliers');
    expect(ClasseurCommerciaux::classer(['texte' => 'solutions pour les entreprises et les TPE'])['cible'])->toBe('entreprises');
    expect(ClasseurCommerciaux::classer(['texte' => 'particuliers et entreprises'])['cible'])->toBe('mixte');
    expect(ClasseurCommerciaux::classer(['texte' => 'Courtier en assurance'])['qualite_personne'])->toBe('courtier');
});

it('est déterministe et toujours dans les listes fermées', function () {
    $e = ['texte' => 'Conseiller en immobilier', 'naf' => '68.31Z'];
    $a = ClasseurCommerciaux::classer($e);
    expect(ClasseurCommerciaux::classer($e))->toBe($a);
    expect(Taxonomy::SECTEURS)->toHaveKey($a['secteur']);
    expect(ClasseurCommerciaux::CIBLES)->toContain($a['cible']);
    expect(ClasseurCommerciaux::QUALITES)->toContain($a['qualite_personne']);
});

it('ne touche jamais une correction manuelle', function () {
    $manuel = ['secteur' => 'sante', 'cible' => 'particuliers', 'qualite_personne' => 'dirigeant'];
    $auto = ClasseurCommerciaux::classer(['naf' => '68.31Z']);
    $final = ClasseurCommerciaux::appliquer(['manuel_le' => '2026-12-16T10:00:00Z'] + $manuel, $auto);
    expect($final)->toBe(['ecrit' => false, 'raison' => 'correction_manuelle']);
});

it('écrit le classement automatique quand aucune correction manuelle n\'existe', function () {
    $auto = ClasseurCommerciaux::classer(['naf' => '68.31Z']);
    $final = ClasseurCommerciaux::appliquer(null, $auto);
    expect($final['ecrit'])->toBeTrue()->and($final['valeurs']['auto_secteur'])->toBe('immobilier');
});
