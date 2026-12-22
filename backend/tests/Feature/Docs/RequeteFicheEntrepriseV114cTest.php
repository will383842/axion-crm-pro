<?php

/**
 * V1-14c : garde statique de la requête de lecture « fiche entreprise » (relecture #948).
 * Le fichier doit rester en lecture seule, ordonner la déclaration « ne pas démarcher »
 * (la plus récente d'abord), dire si elle est en vigueur et cloisonner chaque jointure par espace.
 */
function sqlFicheV114c(): string
{
    $racine = dirname(__DIR__, 4);

    return (string) file_get_contents($racine . '/docs/requetes/V1-14c-fiche-entreprise.sql');
}

function modeEmploiV114c(): string
{
    $racine = dirname(__DIR__, 4);

    return (string) file_get_contents($racine . '/docs/requetes/V1-14c-MODE-D-EMPLOI.md');
}

it('ne contient que de la lecture', function () {
    expect(sqlFicheV114c())->not->toMatch('/\b(INSERT|UPDATE|DELETE|DROP|TRUNCATE|ALTER|CREATE)\b\s/i');
});

it('trie la déclaration, la plus récente d abord, et expose en_vigueur', function () {
    $sql = sqlFicheV114c();
    expect($sql)->toContain('ORDER BY n.siret NULLS FIRST, n.recu_le DESC')
        ->and($sql)->toContain('en_vigueur')
        ->and($sql)->toContain('fin_le IS NULL OR');
});

it('ordonne explicitement les blocs', function () {
    expect(sqlFicheV114c())->toMatch('/ORDER BY\s+ordre\b/i');
});

it('cloisonne chaque jointure par espace', function () {
    $sql = sqlFicheV114c();
    expect($sql)->toContain('t.workspace_id = c.workspace_id')
        ->and($sql)->toContain('ct.workspace_id = c.workspace_id')
        ->and($sql)->toContain('k.workspace_id = c.workspace_id');
});

it('le mode d emploi précise fiche supprimée, répertoire et arrêt sur erreur', function () {
    $doc = modeEmploiV114c();
    expect($doc)->toContain('\set ON_ERROR_STOP on')
        ->and($doc)->toContain('racine du dépôt')
        ->and($doc)->toContain('supprimée')
        ->and($doc)->toContain('en_vigueur');
});
